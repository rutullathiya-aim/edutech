<?php

namespace App\Livewire\Students\Show;

use App\Actions\Fees\AddManualCharge;
use App\Actions\Fees\AssignEnrollmentConcession;
use App\Actions\Fees\AssignEnrollmentOptionalHead;
use App\Actions\Fees\CancelFeeCharge;
use App\Actions\Fees\Data\CancelFeeReceiptResult;
use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Fees\RemoveEnrollmentConcession;
use App\Actions\Fees\RemoveEnrollmentOptionalHead;
use App\Enums\ConcessionKind;
use App\Livewire\Fees\Concerns\InteractsWithReceiptCancellation;
use App\Models\ConcessionType;
use App\Models\Enrollment;
use App\Models\EnrollmentConcession;
use App\Models\EnrollmentOptionalHead;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeReceipt;
use App\Models\FeeStructureLine;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Fees tab managing per-enrollment charges, concessions, optional heads, manual charges, and receipt cancellations.
 *
 * @property-read School $school
 * @property-read Student $student
 * @property-read bool $canViewFees
 * @property-read bool $canManageFees
 * @property-read bool $canCollectFees
 * @property-read bool $canCancelReceipts
 * @property-read Collection<int, ConcessionType> $activeConcessionTypes
 * @property-read Collection<int, FeeHead> $activeOptionalFeeHeads
 * @property-read Collection<int, FeeHead> $activeFeeHeads
 * @property-read bool $canAddBounceChargeOnCancel
 * @property-read array{
 *     enrollment: Enrollment|null,
 *     is_year_closed: bool,
 *     groups: list<array{
 *         key: string,
 *         installment_name: string,
 *         due_date_label: string|null,
 *         charges: list<FeeCharge>,
 *         subtotal: array{amount_paise: int, concession_paise: int, paid_paise: int, owed_paise: int},
 *     }>,
 *     totals: array{amount_paise: int, concession_paise: int, paid_paise: int, owed_paise: int},
 *     concessions: Collection<int, EnrollmentConcession>,
 *     optional_heads: Collection<int, EnrollmentOptionalHead>,
 *     receipts: Collection<int, FeeReceipt>,
 * } $feeLedger
 */
class Fees extends Component
{
    use InteractsWithReceiptCancellation;

    #[Locked]
    public string $studentId = '';

    #[Locked]
    public string $cancellingChargeId = '';

    /**
     * Paid charges left untouched during the most recent Sync charges run.
     *
     * @var list<array{
     *     fee_charge_id: string,
     *     enrollment_id: string,
     *     fee_head_name: string,
     *     installment_name: string|null,
     *     amount_paise: int,
     *     paid_paise: int,
     *     current_concession_paise: int,
     *     planned_amount_paise: int|null,
     *     planned_concession_paise: int|null,
     * }>
     */
    #[Locked]
    public array $skippedPaidChargesNotice = [];

    public mixed $selectedFeeEnrollmentId = '';

    public mixed $assignConcessionTypeId = '';

    public mixed $assignConcessionReason = '';

    public mixed $optionalFeeHeadId = '';

    public mixed $optionalOverrideInput = '';

    public mixed $manualFeeHeadId = '';

    public mixed $manualAmountInput = '';

    public mixed $manualDueDate = '';

    public mixed $manualDescription = '';

    public mixed $cancelChargeReason = '';

    public bool $showAssignConcessionModal = false;

    public bool $showOptionalHeadModal = false;

    public bool $showManualChargeModal = false;

    public bool $showCancelChargeModal = false;

    private ?Student $resolvedStudent = null;

    /**
     * Re-authorize viewing both the student and Fees ledger on every Livewire request.
     */
    public function boot(): void
    {
        if ($schoolId = CurrentSchool::id()) {
            setPermissionsTeamId($schoolId);
        }

        $this->authorize('viewAny', FeeCharge::class);

        if ($this->studentId !== '') {
            if (! Str::isUlid($this->studentId)) {
                abort(404);
            }

            $this->authorize('view', $this->student);
        }
    }

    /**
     * Mount the Fees tab, reusing the parent's loaded Student to avoid duplicate queries.
     */
    public function mount(Student $student): void
    {
        if ($student->school_id !== $this->school->id) {
            abort(404);
        }

        $this->authorize('view', $student);
        $this->authorize('viewAny', FeeCharge::class);

        $this->studentId = $student->id;
        $this->resolvedStudent = $student;
        unset($this->student);

        $defaultEnrollment = $this->student->enrollments
            ->sortByDesc(static fn (Enrollment $row): string => ($row->academicYear->is_current ? '1' : '0').$row->academicYear->starts_on->format('Y-m-d'))
            ->first();

        $this->selectedFeeEnrollmentId = $defaultEnrollment instanceof Enrollment ? $defaultEnrollment->id : '';
    }

    /**
     * Validate enrollment selection and refresh the fee ledger when changing the inspected year.
     */
    public function updatedSelectedFeeEnrollmentId(): void
    {
        $enrollmentId = is_string($this->selectedFeeEnrollmentId) ? trim($this->selectedFeeEnrollmentId) : '';

        $matched = $enrollmentId !== '' && Str::isUlid($enrollmentId)
            ? $this->student->enrollments->firstWhere('id', $enrollmentId)
            : null;

        if (! $matched instanceof Enrollment) {
            $fallback = $this->resolveSelectedFeeEnrollment();
            $this->selectedFeeEnrollmentId = $fallback instanceof Enrollment ? $fallback->id : '';
        } else {
            $this->selectedFeeEnrollmentId = $matched->id;
        }

        $this->skippedPaidChargesNotice = [];
        $this->resetValidation();
        unset($this->feeLedger);
    }

    /**
     * Clear concession modal state when closed or block unauthorized opens.
     */
    public function updatedShowAssignConcessionModal(mixed $value): void
    {
        if ($value !== true || ! $this->canManageFees) {
            $this->resetAssignConcessionModal();
        }
    }

    /**
     * Clear optional-head modal state when closed or block unauthorized opens.
     */
    public function updatedShowOptionalHeadModal(mixed $value): void
    {
        if ($value !== true || ! $this->canManageFees) {
            $this->resetOptionalHeadModal();
        }
    }

    /**
     * Clear manual-charge modal state when closed or block unauthorized opens.
     */
    public function updatedShowManualChargeModal(mixed $value): void
    {
        if ($value !== true || ! $this->canManageFees) {
            $this->resetManualChargeModal();
        }
    }

    /**
     * Clear charge-cancellation modal state when closed or block unauthorized opens.
     */
    public function updatedShowCancelChargeModal(mixed $value): void
    {
        if ($value !== true || ! $this->canManageFees) {
            $this->resetCancelChargeModal();
        }
    }

    /**
     * Clear receipt-cancellation modal state when closed or block unauthorized opens.
     */
    public function updatedShowCancelReceiptModal(mixed $value): void
    {
        if ($value !== true || ! $this->canCancelReceipts) {
            $this->reset(['showCancelReceiptModal', 'cancellingReceiptId', 'cancelReceiptReason', 'cancelReceiptAddBounce', 'cancelReceiptBounceHeadId', 'cancelReceiptBounceAmountInput']);
            $this->resetValidation();
        }
    }

    /**
     * Open the modal to assign a concession to the selected student enrollment.
     */
    public function openAssignConcessionModal(): void
    {
        $this->authorize('create', EnrollmentConcession::class);

        $this->resetAssignConcessionModal();
        $this->showAssignConcessionModal = true;
    }

    /**
     * Reset the assign-concession modal inputs and validation state.
     */
    public function resetAssignConcessionModal(): void
    {
        $this->reset(['showAssignConcessionModal', 'assignConcessionTypeId', 'assignConcessionReason']);
        $this->resetValidation();
    }

    /**
     * Save a new student concession assignment.
     */
    public function saveEnrollmentConcession(AssignEnrollmentConcession $assignEnrollmentConcession): void
    {
        $actor = $this->actor();
        $this->authorize('create', EnrollmentConcession::class);

        $enrollment = $this->resolveSelectedFeeEnrollment();

        if (! $enrollment instanceof Enrollment) {
            Flux::toast(variant: 'danger', text: __('Select an enrollment first.'));

            return;
        }

        $concessionTypeId = is_string($this->assignConcessionTypeId) ? trim($this->assignConcessionTypeId) : '';

        if ($concessionTypeId === '') {
            throw ValidationException::withMessages([
                'assignConcessionTypeId' => __('Select a concession type.'),
            ]);
        }

        if (! Str::isUlid($concessionTypeId)) {
            abort(404);
        }

        $concessionType = ConcessionType::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->findOrFail($concessionTypeId);

        $reason = is_string($this->assignConcessionReason) ? $this->assignConcessionReason : '';

        try {
            $assignEnrollmentConcession->handle(
                actor: $actor,
                enrollment: $enrollment,
                concessionType: $concessionType,
                reason: $reason,
            );
        } catch (ValidationException $exception) {
            $this->rethrowMappedValidation($exception, [
                'concession_type_id' => 'assignConcessionTypeId',
                'reason' => 'assignConcessionReason',
            ]);
        }

        $this->resetAssignConcessionModal();
        unset($this->feeLedger);

        Flux::toast(variant: 'success', text: __('Concession assigned. Reapply concessions to update unpaid charges.'));
    }

    /**
     * Remove an assigned concession belonging to the displayed student, authorizing before querying to prevent 404 oracles.
     */
    public function removeEnrollmentConcession(mixed $assignmentId, RemoveEnrollmentConcession $removeEnrollmentConcession): void
    {
        $actor = $this->actor();
        $this->authorize('create', EnrollmentConcession::class);

        $trimmedId = is_string($assignmentId) ? trim($assignmentId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        $schoolId = $this->school->id;

        $assignment = EnrollmentConcession::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereHas('enrollment', fn ($query) => $query->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->where('student_id', $this->studentId))
            ->findOrFail($trimmedId);
        $this->authorize('delete', $assignment);

        $removeEnrollmentConcession->handle($actor, $assignment);
        unset($this->feeLedger);

        Flux::toast(variant: 'success', text: __('Concession removed. Reapply concessions to update unpaid charges.'));
    }

    /**
     * Open the modal to opt the selected student enrollment into an optional fee head.
     */
    public function openOptionalHeadModal(): void
    {
        $this->authorize('create', EnrollmentOptionalHead::class);

        $this->resetOptionalHeadModal();
        $this->showOptionalHeadModal = true;
    }

    /**
     * Reset the optional-head modal inputs and validation state.
     */
    public function resetOptionalHeadModal(): void
    {
        $this->reset(['showOptionalHeadModal', 'optionalFeeHeadId', 'optionalOverrideInput']);
        $this->resetValidation();
    }

    /**
     * Assign or update an optional fee head (and optional amount override) on the selected enrollment.
     */
    public function saveOptionalHead(AssignEnrollmentOptionalHead $assignEnrollmentOptionalHead): void
    {
        $actor = $this->actor();
        $this->authorize('create', EnrollmentOptionalHead::class);

        $enrollment = $this->resolveSelectedFeeEnrollment();

        if (! $enrollment instanceof Enrollment) {
            Flux::toast(variant: 'danger', text: __('Select an enrollment first.'));

            return;
        }

        $feeHeadId = is_string($this->optionalFeeHeadId) ? trim($this->optionalFeeHeadId) : '';

        if ($feeHeadId === '') {
            throw ValidationException::withMessages([
                'optionalFeeHeadId' => __('Select an optional fee head.'),
            ]);
        }

        if (! Str::isUlid($feeHeadId)) {
            abort(404);
        }

        $feeHead = FeeHead::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->findOrFail($feeHeadId);

        $rawOverride = is_string($this->optionalOverrideInput) ? trim($this->optionalOverrideInput) : '';
        $amountPaise = null;

        if ($rawOverride !== '') {
            try {
                $amountPaise = Money::toPaise($rawOverride);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([
                    'optionalOverrideInput' => __('Enter a valid rupee amount or leave blank for class default.'),
                ]);
            }
        }

        try {
            $assignEnrollmentOptionalHead->handle(
                actor: $actor,
                enrollment: $enrollment,
                feeHead: $feeHead,
                amountPaise: $amountPaise,
            );
        } catch (ValidationException $exception) {
            $this->rethrowMappedValidation($exception, [
                'fee_head_id' => 'optionalFeeHeadId',
                'amount_paise' => 'optionalOverrideInput',
            ]);
        }

        $this->resetOptionalHeadModal();
        unset($this->feeLedger);

        Flux::toast(variant: 'success', text: __('Optional fee head saved.'));
    }

    /**
     * Remove an optional fee head assignment belonging to the displayed student, authorizing before querying.
     */
    public function removeOptionalHead(mixed $assignmentId, RemoveEnrollmentOptionalHead $removeEnrollmentOptionalHead): void
    {
        $actor = $this->actor();
        $this->authorize('create', EnrollmentOptionalHead::class);

        $trimmedId = is_string($assignmentId) ? trim($assignmentId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        $schoolId = $this->school->id;

        $assignment = EnrollmentOptionalHead::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereHas('enrollment', fn ($query) => $query->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->where('student_id', $this->studentId))
            ->findOrFail($trimmedId);
        $this->authorize('delete', $assignment);

        $removeEnrollmentOptionalHead->handle($actor, $assignment);
        unset($this->feeLedger);

        Flux::toast(variant: 'success', text: __('Optional fee head removed.'));
    }

    /**
     * Sync structure charges (creating missing, updating unpaid, cancelling removed) for the selected enrollment.
     */
    public function syncStudentCharges(GenerateFeeCharges $generateFeeCharges): void
    {
        $actor = $this->actor();
        $this->authorize('create', FeeCharge::class);

        $enrollment = $this->resolveSelectedFeeEnrollment();

        if (! $enrollment instanceof Enrollment) {
            Flux::toast(variant: 'danger', text: __('Select an enrollment first.'));

            return;
        }

        $result = $generateFeeCharges->handle($actor, $enrollment->academicYear, enrollment: $enrollment);
        $this->skippedPaidChargesNotice = $result->skippedPaidCharges;
        unset($this->feeLedger);

        if (! $result->hasChanges()) {
            Flux::toast(
                variant: $result->chargesSkippedPaid > 0 ? 'warning' : null,
                text: $result->chargesSkippedPaid > 0
                    ? __('No unpaid charges updated; :count paid charge(s) were left untouched.', ['count' => $result->chargesSkippedPaid])
                    : __('All charges already match current fee structure, optional heads, and concessions.'),
            );

            return;
        }

        Flux::toast(
            variant: 'success',
            text: __('Student charges synced (:summary).', ['summary' => $result->summaryText(includeSkippedPaid: false)]),
        );
    }

    /**
     * Open the modal to add an ad-hoc manual charge to the selected enrollment.
     */
    public function openManualChargeModal(): void
    {
        $this->authorize('create', FeeCharge::class);

        $this->resetManualChargeModal();
        $firstFeeHead = $this->activeFeeHeads->first();
        $this->manualFeeHeadId = $firstFeeHead instanceof FeeHead ? $firstFeeHead->id : '';
        $this->manualDueDate = $this->school->today()->toDateString();
        $this->showManualChargeModal = true;
    }

    /**
     * Reset manual-charge modal inputs and validation state.
     */
    public function resetManualChargeModal(): void
    {
        $this->reset(['showManualChargeModal', 'manualFeeHeadId', 'manualAmountInput', 'manualDueDate', 'manualDescription']);
        $this->resetValidation();
    }

    /**
     * Save a manual charge onto the selected enrollment.
     */
    public function saveManualCharge(AddManualCharge $addManualCharge): void
    {
        $actor = $this->actor();
        $this->authorize('create', FeeCharge::class);

        $enrollment = $this->resolveSelectedFeeEnrollment();

        if (! $enrollment instanceof Enrollment) {
            Flux::toast(variant: 'danger', text: __('Select an enrollment first.'));

            return;
        }

        $trimmedAmount = is_string($this->manualAmountInput) ? trim($this->manualAmountInput) : '';

        if ($trimmedAmount === '') {
            throw ValidationException::withMessages([
                'manualAmountInput' => __('Please enter a charge amount.'),
            ]);
        }

        try {
            $amountPaise = Money::toPaise($trimmedAmount);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'manualAmountInput' => $exception->getMessage(),
            ]);
        }

        $feeHeadId = is_string($this->manualFeeHeadId) ? trim($this->manualFeeHeadId) : '';
        $feeHead = Str::isUlid($feeHeadId)
            ? FeeHead::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $this->school->id)
                ->find($feeHeadId)
            : null;

        if (! $feeHead instanceof FeeHead) {
            throw ValidationException::withMessages([
                'manualFeeHeadId' => __('Select a fee head.'),
            ]);
        }

        $dueDate = is_string($this->manualDueDate) ? $this->manualDueDate : '';
        $description = is_string($this->manualDescription) ? $this->manualDescription : '';

        try {
            $addManualCharge->handle(
                actor: $actor,
                enrollment: $enrollment,
                feeHead: $feeHead,
                amountPaise: $amountPaise,
                dueDate: $dueDate,
                description: $description,
            );
        } catch (ValidationException $exception) {
            $this->rethrowMappedValidation($exception, [
                'amount_paise' => 'manualAmountInput',
                'due_date' => 'manualDueDate',
                'description' => 'manualDescription',
                'academic_year_id' => 'manualDescription',
                'fee_head_id' => 'manualFeeHeadId',
                'fee_head' => 'manualFeeHeadId',
            ]);
        }

        $this->resetManualChargeModal();
        unset($this->feeLedger);

        Flux::toast(variant: 'success', text: __('Manual fee charge added.'));
    }

    /**
     * Open the confirmation modal to cancel an unpaid fee charge belonging to this student, authorizing first.
     */
    public function openCancelChargeModal(mixed $chargeId): void
    {
        $this->authorize('create', FeeCharge::class);

        $charge = $this->findStudentChargeOrFail($chargeId);
        $this->authorize('delete', $charge);

        $this->resetCancelChargeModal();
        $this->cancellingChargeId = $charge->id;
        $this->showCancelChargeModal = true;
    }

    /**
     * Reset charge-cancellation modal inputs and validation state.
     */
    public function resetCancelChargeModal(): void
    {
        $this->reset(['showCancelChargeModal', 'cancellingChargeId', 'cancelChargeReason']);
        $this->resetValidation();
    }

    /**
     * Confirm cancelling an unpaid fee charge with an explicit audit reason.
     */
    public function confirmCancelCharge(CancelFeeCharge $cancelFeeCharge): void
    {
        $actor = $this->actor();
        $this->authorize('create', FeeCharge::class);

        $charge = $this->findStudentChargeOrFail($this->cancellingChargeId);
        $this->authorize('delete', $charge);

        $reason = is_string($this->cancelChargeReason) ? $this->cancelChargeReason : '';

        try {
            $cancelFeeCharge->handle($actor, $charge, $reason);
        } catch (ValidationException $exception) {
            $this->rethrowMappedValidation($exception, [
                'reason' => 'cancelChargeReason',
                'fee_charge' => 'cancelChargeReason',
                'academic_year_id' => 'cancelChargeReason',
            ]);
        }

        $this->resetCancelChargeModal();
        unset($this->feeLedger);

        Flux::toast(variant: 'success', text: __('Fee charge cancelled.'));
    }

    /**
     * Resolve the active tenant school.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Load the student's enrollments and identifiers strictly within the school without sensitive columns.
     */
    #[Computed]
    public function student(): Student
    {
        if ($this->resolvedStudent instanceof Student && $this->resolvedStudent->id === $this->studentId) {
            return $this->resolvedStudent;
        }

        $schoolId = $this->school->id;

        return $this->resolvedStudent = Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->select(['id', 'school_id', 'name', 'admission_no', 'status'])
            ->with([
                'enrollments' => static function ($query) use ($schoolId): void {
                    $query->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->with([
                            'academicYear:id,school_id,name,starts_on,ends_on,is_current,closed_at',
                            'section:id,school_id,class_id,academic_year_id,name',
                            'section.schoolClass:id,school_id,name,sort_order',
                        ]);
                },
            ])
            ->findOrFail($this->studentId);
    }

    /**
     * Determine whether the signed-in user can view student fee ledgers.
     */
    #[Computed]
    public function canViewFees(): bool
    {
        return auth()->user()?->can('viewAny', FeeCharge::class) ?? false;
    }

    /**
     * Determine whether the signed-in user can manage concessions, optional heads, and charge adjustments.
     */
    #[Computed]
    public function canManageFees(): bool
    {
        return auth()->user()?->can('create', FeeCharge::class) ?? false;
    }

    /**
     * Determine whether the signed-in user can collect fee payments and issue receipts.
     */
    #[Computed]
    public function canCollectFees(): bool
    {
        return auth()->user()?->can('create', FeeReceipt::class) ?? false;
    }

    /**
     * Load active school concession types for assignment forms.
     *
     * @return Collection<int, ConcessionType>
     */
    #[Computed]
    public function activeConcessionTypes(): Collection
    {
        if (! $this->canViewFees) {
            return new Collection;
        }

        return ConcessionType::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->active()
            ->orderBy('name')
            ->get(['id', 'school_id', 'name', 'kind', 'value']);
    }

    /**
     * Load active optional fee heads for per-student opt-in assignment.
     *
     * @return Collection<int, FeeHead>
     */
    #[Computed]
    public function activeOptionalFeeHeads(): Collection
    {
        if (! $this->canViewFees) {
            return new Collection;
        }

        return FeeHead::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->active()
            ->where('is_optional', true)
            ->ordered()
            ->get(['id', 'school_id', 'name', 'code', 'sort_order']);
    }

    /**
     * Build the fee ledger, grouped charges, concessions, and optional heads for the selected enrollment.
     *
     * @return array{
     *     enrollment: Enrollment|null,
     *     is_year_closed: bool,
     *     groups: list<array{
     *         key: string,
     *         installment_name: string,
     *         due_date_label: string|null,
     *         charges: list<FeeCharge>,
     *         subtotal: array{amount_paise: int, concession_paise: int, paid_paise: int, owed_paise: int},
     *     }>,
     *     totals: array{amount_paise: int, concession_paise: int, paid_paise: int, owed_paise: int},
     *     concessions: Collection<int, EnrollmentConcession>,
     *     optional_heads: Collection<int, EnrollmentOptionalHead>,
     *     receipts: Collection<int, FeeReceipt>,
     * }
     */
    #[Computed]
    public function feeLedger(): array
    {
        $empty = [
            'enrollment' => null,
            'is_year_closed' => false,
            'groups' => [],
            'totals' => [
                'amount_paise' => 0,
                'concession_paise' => 0,
                'paid_paise' => 0,
                'owed_paise' => 0,
            ],
            'concessions' => new Collection,
            'optional_heads' => new Collection,
            'receipts' => new Collection,
        ];

        if (! $this->canViewFees) {
            return $empty;
        }

        $enrollment = $this->resolveSelectedFeeEnrollment();

        if (! $enrollment instanceof Enrollment) {
            return $empty;
        }

        $schoolId = $this->school->id;

        /** @var Collection<int, FeeCharge> $charges */
        $charges = FeeCharge::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('enrollment_id', $enrollment->id)
            ->with([
                'feeHead:id,school_id,name,code,sort_order',
                'installment:id,school_id,name,sort_order,due_date',
            ])
            ->get()
            ->sortBy(static function (FeeCharge $charge): string {
                $installmentOrder = $charge->installment !== null
                    ? sprintf('0-%05d-%s', $charge->installment->sort_order, $charge->installment->due_date->toDateString())
                    : '1-99999-'.$charge->due_date->toDateString();

                return sprintf('%s-%05d-%s', $installmentOrder, $charge->feeHead->sort_order, $charge->feeHead->name);
            })
            ->values();

        /** @var array<string, array{
         *     key: string,
         *     installment_name: string,
         *     due_date_label: string|null,
         *     charges: list<FeeCharge>,
         *     subtotal: array{amount_paise: int, concession_paise: int, paid_paise: int, owed_paise: int},
         * }> $grouped
         */
        $grouped = [];

        $totals = [
            'amount_paise' => 0,
            'concession_paise' => 0,
            'paid_paise' => 0,
            'owed_paise' => 0,
        ];

        foreach ($charges as $charge) {
            $groupKey = $charge->fee_installment_id ?? 'manual';

            if (! isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'key' => $groupKey,
                    'installment_name' => $charge->installment !== null
                        ? $charge->installment->name
                        : __('Manual & additional charges'),
                    'due_date_label' => $charge->installment?->due_date->format('d/m/Y'),
                    'charges' => [],
                    'subtotal' => [
                        'amount_paise' => 0,
                        'concession_paise' => 0,
                        'paid_paise' => 0,
                        'owed_paise' => 0,
                    ],
                ];
            }

            $grouped[$groupKey]['charges'][] = $charge;

            if (! $charge->isCancelled()) {
                $owed = $charge->owedPaise();

                $grouped[$groupKey]['subtotal']['amount_paise'] += $charge->amount_paise;
                $grouped[$groupKey]['subtotal']['concession_paise'] += $charge->concession_paise;
                $grouped[$groupKey]['subtotal']['paid_paise'] += $charge->paid_paise;
                $grouped[$groupKey]['subtotal']['owed_paise'] += $owed;

                $totals['amount_paise'] += $charge->amount_paise;
                $totals['concession_paise'] += $charge->concession_paise;
                $totals['paid_paise'] += $charge->paid_paise;
                $totals['owed_paise'] += $owed;
            }
        }

        $concessions = EnrollmentConcession::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('enrollment_id', $enrollment->id)
            ->with(['concessionType', 'approvedBy:id,name'])
            ->orderBy('created_at')
            ->get();

        $optionalHeads = EnrollmentOptionalHead::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('enrollment_id', $enrollment->id)
            ->with('feeHead:id,school_id,name,code')
            ->orderBy('created_at')
            ->get();

        $receipts = FeeReceipt::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('enrollment_id', $enrollment->id)
            ->with(['collectedBy:id,name', 'academicYear:id,name,closed_at'])
            ->orderByDesc('paid_on')
            ->orderByDesc('receipt_number')
            ->get();

        return [
            'enrollment' => $enrollment,
            'is_year_closed' => $enrollment->academicYear->isClosed(),
            'groups' => array_values($grouped),
            'totals' => $totals,
            'concessions' => $concessions,
            'optional_heads' => $optionalHeads,
            'receipts' => $receipts,
        ];
    }

    /**
     * Format a ConcessionType value as a human-readable percentage or rupee amount.
     */
    public function formatConcessionValue(ConcessionType $concessionType): string
    {
        if ($concessionType->kind === ConcessionKind::FixedPaise) {
            return Money::format($concessionType->value);
        }

        $whole = intdiv($concessionType->value, 100);
        $remainder = $concessionType->value % 100;

        if ($remainder === 0) {
            return "{$whole}%";
        }

        $fraction = rtrim(sprintf('%02d', $remainder), '0');

        return "{$whole}.{$fraction}%";
    }

    /**
     * Compute instalment count and live yearly total preview for the optional head modal.
     *
     * @return array{
     *     installment_count: int,
     *     per_installment_paise: int|null,
     *     yearly_total_paise: int|null,
     *     is_override: bool,
     *     parse_error: bool,
     * }
     */
    public function optionalHeadPreviewSummary(): array
    {
        $empty = [
            'installment_count' => 0,
            'per_installment_paise' => null,
            'yearly_total_paise' => null,
            'is_override' => false,
            'parse_error' => false,
        ];

        if (! $this->showOptionalHeadModal) {
            return $empty;
        }

        $enrollment = $this->resolveSelectedFeeEnrollment();

        if (! $enrollment instanceof Enrollment) {
            return $empty;
        }

        $schoolId = $this->school->id;

        /** @var Collection<int, FeeInstallment> $yearInstallments */
        $yearInstallments = FeeInstallment::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('academic_year_id', $enrollment->academic_year_id)
            ->ordered()
            ->get();

        $enrolledOn = $enrollment->enrolled_on->startOfDay();
        $leftOn = $enrollment->left_on?->startOfDay();

        /** @var list<FeeInstallment> $eligibleInstallments */
        $eligibleInstallments = [];

        foreach ($yearInstallments as $installment) {
            $periodEnd = $installment->periodEndDate($yearInstallments, $enrollment->academicYear);

            if (! $periodEnd->greaterThan($enrolledOn)) {
                continue;
            }

            if ($leftOn instanceof CarbonImmutable && $installment->due_date->startOfDay()->greaterThan($leftOn)) {
                continue;
            }

            $eligibleInstallments[] = $installment;
        }

        $structureTotalPaise = null;
        $feeHeadId = is_string($this->optionalFeeHeadId) ? trim($this->optionalFeeHeadId) : '';

        if ($feeHeadId !== '' && Str::isUlid($feeHeadId)) {
            $structureAmountsByInst = FeeStructureLine::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->where('academic_year_id', $enrollment->academic_year_id)
                ->where('class_id', $enrollment->section->class_id)
                ->where('fee_head_id', $feeHeadId)
                ->pluck('amount_paise', 'fee_installment_id');

            if ($structureAmountsByInst->isNotEmpty()) {
                $matched = [];
                $structureSum = 0;

                foreach ($eligibleInstallments as $installment) {
                    $lineAmount = $structureAmountsByInst->get($installment->id);

                    if ($lineAmount !== null && $lineAmount > 0) {
                        $matched[] = $installment;
                        $structureSum += (int) $lineAmount;
                    }
                }

                $eligibleInstallments = $matched;
                $structureTotalPaise = $structureSum;
            }
        }

        $count = count($eligibleInstallments);
        $rawOverride = is_string($this->optionalOverrideInput) ? trim($this->optionalOverrideInput) : '';

        if ($rawOverride === '') {
            return [
                'installment_count' => $count,
                'per_installment_paise' => null,
                'yearly_total_paise' => $structureTotalPaise,
                'is_override' => false,
                'parse_error' => false,
            ];
        }

        try {
            $perInstallmentPaise = Money::toPaise($rawOverride);
        } catch (InvalidArgumentException) {
            return [
                'installment_count' => $count,
                'per_installment_paise' => null,
                'yearly_total_paise' => null,
                'is_override' => true,
                'parse_error' => true,
            ];
        }

        return [
            'installment_count' => $count,
            'per_installment_paise' => $perInstallmentPaise,
            'yearly_total_paise' => $perInstallmentPaise * $count,
            'is_override' => true,
            'parse_error' => false,
        ];
    }

    /**
     * Render the Fees tab view.
     */
    public function render(): View
    {
        return view('livewire.students.show.fees');
    }

    /**
     * Authorize receipt cancellation before querying to avoid 404 existence oracles across schools/students.
     */
    protected function findCancellableReceiptOrFail(mixed $receiptId): FeeReceipt
    {
        $this->authorize('cancel', FeeReceipt::class);

        $trimmedId = is_string($receiptId) ? trim($receiptId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        $schoolId = $this->school->id;

        return FeeReceipt::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereHas('enrollment', fn ($query) => $query->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->where('student_id', $this->studentId))
            ->findOrFail($trimmedId);
    }

    /**
     * Refresh the fee ledger after a receipt is cancelled from the student Fees tab.
     */
    protected function afterReceiptCancelled(CancelFeeReceiptResult $result): void
    {
        unset($this->feeLedger);
    }

    /**
     * Resolve the authenticated user instance or abort.
     */
    private function actor(): User
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    /**
     * Resolve the currently inspected enrollment row on the Fees ledger tab.
     */
    private function resolveSelectedFeeEnrollment(): ?Enrollment
    {
        $enrollments = $this->student->enrollments;

        if ($enrollments->isEmpty()) {
            return null;
        }

        $selectedId = is_string($this->selectedFeeEnrollmentId) ? trim($this->selectedFeeEnrollmentId) : '';

        if ($selectedId !== '' && Str::isUlid($selectedId)) {
            $matched = $enrollments->firstWhere('id', $selectedId);

            if ($matched instanceof Enrollment) {
                return $matched;
            }
        }

        return $enrollments
            ->sortByDesc(static fn (Enrollment $row): string => ($row->academicYear->is_current ? '1' : '0').$row->academicYear->starts_on->format('Y-m-d'))
            ->first();
    }

    /**
     * Resolve a fee charge belonging to the displayed student inside the current school or fail cleanly with 404.
     */
    private function findStudentChargeOrFail(mixed $chargeId): FeeCharge
    {
        $trimmedId = is_string($chargeId) ? trim($chargeId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        $schoolId = $this->school->id;

        return FeeCharge::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereHas('enrollment', fn ($query) => $query->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->where('student_id', $this->studentId))
            ->findOrFail($trimmedId);
    }

    /**
     * Remap action validation exception field names onto component property keys cleanly.
     *
     * @param  array<string, string>  $fieldMap
     *
     * @throws ValidationException
     */
    private function rethrowMappedValidation(ValidationException $exception, array $fieldMap): never
    {
        $mapped = [];

        foreach ($exception->errors() as $key => $messages) {
            $mapped[$fieldMap[$key] ?? $key] = $messages;
        }

        throw ValidationException::withMessages($mapped);
    }
}
