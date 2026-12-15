<?php

namespace App\Livewire\Students;

use App\Actions\Fees\AddManualCharge;
use App\Actions\Fees\AssignEnrollmentConcession;
use App\Actions\Fees\AssignEnrollmentOptionalHead;
use App\Actions\Fees\CancelFeeCharge;
use App\Actions\Fees\Data\CancelFeeReceiptResult;
use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Fees\RemoveEnrollmentConcession;
use App\Actions\Fees\RemoveEnrollmentOptionalHead;
use App\Enums\AttendanceStatus;
use App\Enums\ConcessionKind;
use App\Livewire\Fees\Concerns\InteractsWithReceiptCancellation;
use App\Livewire\Students\Concerns\InteractsWithStudentScreens;
use App\Models\AcademicYear;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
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
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * @property-read School $school
 * @property-read Student $student
 * @property-read Collection<int, AcademicYear> $academicYears
 * @property-read Collection<int, SchoolClass> $activeClasses
 * @property-read bool $canManage
 * @property-read bool $canViewSensitive
 * @property-read bool $canViewAttendance
 * @property-read bool $canViewFees
 * @property-read bool $canManageFees
 * @property-read bool $canCollectFees
 * @property-read bool $canCancelReceipts
 * @property-read Collection<int, ConcessionType> $activeConcessionTypes
 * @property-read Collection<int, FeeHead> $activeOptionalFeeHeads
 * @property-read Collection<int, FeeHead> $activeFeeHeads
 * @property-read bool $canAddBounceChargeOnCancel
 * @property-read array{academic_year_name: string|null, totals: array{present: int, absent: int, late: int, half_day: int, leave: int, days_marked: int}, percentage: float|null, below_threshold: bool, months: list<array{month_key: string, month_label: string, present: int, absent: int, late: int, half_day: int, leave: int, days_marked: int, percentage: float|null, missed_dates: list<array{date: string, status_label: string, short_label: string, status_value: string, remark: string|null}>}>} $attendanceSummary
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
#[Title('Student profile')]
class Show extends Component
{
    use InteractsWithReceiptCancellation;
    use InteractsWithStudentScreens;

    #[Locked]
    public string $studentId = '';

    #[Locked]
    public string $activeTab = 'profile';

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

    public string $selectedFeeEnrollmentId = '';

    public string $assignConcessionTypeId = '';

    public string $assignConcessionReason = '';

    public string $optionalFeeHeadId = '';

    public string $optionalOverrideInput = '';

    public string $manualFeeHeadId = '';

    public string $manualAmountInput = '';

    public string $manualDueDate = '';

    public string $manualDescription = '';

    public string $cancelChargeReason = '';

    public bool $showAssignConcessionModal = false;

    public bool $showOptionalHeadModal = false;

    public bool $showManualChargeModal = false;

    public bool $showCancelChargeModal = false;

    /**
     * Re-authorize viewing the student record on every Livewire request once bound.
     */
    public function boot(): void
    {
        if ($this->studentId !== '') {
            if (! Str::isUlid($this->studentId)) {
                throw (new ModelNotFoundException)->setModel(Student::class, [$this->studentId]);
            }

            $this->authorize('view', $this->student);
        }
    }

    /**
     * Authorize viewing the student record and store only the locked primary key on component state.
     */
    public function mount(Student $student): void
    {
        $this->authorize('view', $student);

        $this->studentId = $student->id;

        $defaultEnrollment = $this->student->enrollments
            ->sortByDesc(static fn (Enrollment $row): string => ($row->academicYear->is_current ? '1' : '0').$row->academicYear->starts_on->format('Y-m-d'))
            ->first();

        $this->selectedFeeEnrollmentId = $defaultEnrollment instanceof Enrollment ? $defaultEnrollment->id : '';
    }

    /**
     * Refresh the fee ledger when changing the inspected enrollment year.
     */
    public function updatedSelectedFeeEnrollmentId(): void
    {
        $this->skippedPaidChargesNotice = [];
        $this->resetValidation();
        unset($this->feeLedger);
    }

    /**
     * Switch the active profile tab cleanly with permission enforcement for Fees.
     */
    public function setTab(mixed $tab = 'profile'): void
    {
        $resolvedTab = is_string($tab) && in_array($tab, ['profile', 'guardians', 'history', 'fees'], true)
            ? $tab
            : 'profile';

        if ($resolvedTab === 'fees') {
            $this->authorize('viewAny', FeeCharge::class);
        }

        $this->activeTab = $resolvedTab;
        $this->resetValidation();
    }

    /**
     * Open the modal to assign a concession to the selected student enrollment.
     */
    public function openAssignConcessionModal(): void
    {
        $this->authorize('create', EnrollmentConcession::class);

        $this->resetValidation();
        $this->assignConcessionTypeId = '';
        $this->assignConcessionReason = '';
        $this->showAssignConcessionModal = true;
    }

    /**
     * Save a new student concession assignment.
     */
    public function saveEnrollmentConcession(AssignEnrollmentConcession $assignEnrollmentConcession): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('create', EnrollmentConcession::class);

        $enrollment = $this->resolveSelectedFeeEnrollment();

        if (! $enrollment instanceof Enrollment) {
            Flux::toast(variant: 'danger', text: __('Select an enrollment first.'));

            return;
        }

        if ($this->assignConcessionTypeId === '') {
            throw ValidationException::withMessages([
                'assignConcessionTypeId' => __('Select a concession type.'),
            ]);
        }

        if (! Str::isUlid($this->assignConcessionTypeId)) {
            throw (new ModelNotFoundException)->setModel(ConcessionType::class, [$this->assignConcessionTypeId]);
        }

        $concessionType = ConcessionType::query()->findOrFail($this->assignConcessionTypeId);

        try {
            $assignEnrollmentConcession->handle(
                actor: $actor,
                enrollment: $enrollment,
                concessionType: $concessionType,
                reason: $this->assignConcessionReason,
            );
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetKey = match ($key) {
                    'concession_type_id' => 'assignConcessionTypeId',
                    'reason' => 'assignConcessionReason',
                    default => $key,
                };
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->showAssignConcessionModal = false;
        unset($this->feeLedger);

        Flux::toast(variant: 'success', text: __('Concession assigned. Reapply concessions to update unpaid charges.'));
    }

    /**
     * Remove an assigned concession belonging to the currently displayed student.
     */
    public function removeEnrollmentConcession(mixed $assignmentId, RemoveEnrollmentConcession $removeEnrollmentConcession): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        if (! is_string($assignmentId) || ! Str::isUlid($assignmentId)) {
            throw (new ModelNotFoundException)->setModel(EnrollmentConcession::class, [$assignmentId]);
        }

        $assignment = EnrollmentConcession::query()
            ->whereHas('enrollment', fn ($query) => $query->where('student_id', $this->studentId))
            ->findOrFail($assignmentId);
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

        $this->resetValidation();
        $this->optionalFeeHeadId = '';
        $this->optionalOverrideInput = '';
        $this->showOptionalHeadModal = true;
    }

    /**
     * Assign or update an optional fee head (and optional amount override) on the selected enrollment.
     */
    public function saveOptionalHead(AssignEnrollmentOptionalHead $assignEnrollmentOptionalHead): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('create', EnrollmentOptionalHead::class);

        $enrollment = $this->resolveSelectedFeeEnrollment();

        if (! $enrollment instanceof Enrollment) {
            Flux::toast(variant: 'danger', text: __('Select an enrollment first.'));

            return;
        }

        if ($this->optionalFeeHeadId === '') {
            throw ValidationException::withMessages([
                'optionalFeeHeadId' => __('Select an optional fee head.'),
            ]);
        }

        if (! Str::isUlid($this->optionalFeeHeadId)) {
            throw (new ModelNotFoundException)->setModel(FeeHead::class, [$this->optionalFeeHeadId]);
        }

        $feeHead = FeeHead::query()->findOrFail($this->optionalFeeHeadId);
        $rawOverride = trim($this->optionalOverrideInput);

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
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetKey = match ($key) {
                    'fee_head_id' => 'optionalFeeHeadId',
                    'amount_paise' => 'optionalOverrideInput',
                    default => $key,
                };
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->showOptionalHeadModal = false;
        unset($this->feeLedger);

        Flux::toast(variant: 'success', text: __('Optional fee head saved.'));
    }

    /**
     * Remove an optional fee head assignment belonging to the currently displayed student.
     */
    public function removeOptionalHead(mixed $assignmentId, RemoveEnrollmentOptionalHead $removeEnrollmentOptionalHead): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        if (! is_string($assignmentId) || ! Str::isUlid($assignmentId)) {
            throw (new ModelNotFoundException)->setModel(EnrollmentOptionalHead::class, [$assignmentId]);
        }

        $assignment = EnrollmentOptionalHead::query()
            ->whereHas('enrollment', fn ($query) => $query->where('student_id', $this->studentId))
            ->findOrFail($assignmentId);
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
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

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

        $firstFeeHead = $this->activeFeeHeads->first();
        $this->manualFeeHeadId = $firstFeeHead instanceof FeeHead ? $firstFeeHead->id : '';
        $this->manualAmountInput = '';
        $this->manualDueDate = $this->school->today()->toDateString();
        $this->manualDescription = '';
        $this->resetValidation();
        $this->showManualChargeModal = true;
    }

    /**
     * Save a manual charge onto the selected enrollment.
     */
    public function saveManualCharge(AddManualCharge $addManualCharge): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('create', FeeCharge::class);

        $enrollment = $this->resolveSelectedFeeEnrollment();

        if (! $enrollment instanceof Enrollment) {
            Flux::toast(variant: 'danger', text: __('Select an enrollment first.'));

            return;
        }

        $trimmedAmount = trim($this->manualAmountInput);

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

        $feeHead = Str::isUlid($this->manualFeeHeadId)
            ? FeeHead::query()->find($this->manualFeeHeadId)
            : null;

        if (! $feeHead instanceof FeeHead) {
            throw ValidationException::withMessages([
                'manualFeeHeadId' => __('Select a fee head.'),
            ]);
        }

        try {
            $addManualCharge->handle(
                actor: $actor,
                enrollment: $enrollment,
                feeHead: $feeHead,
                amountPaise: $amountPaise,
                dueDate: $this->manualDueDate,
                description: $this->manualDescription,
            );
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetKey = match ($key) {
                    'amount_paise' => 'manualAmountInput',
                    'due_date' => 'manualDueDate',
                    'description', 'academic_year_id' => 'manualDescription',
                    'fee_head_id', 'fee_head' => 'manualFeeHeadId',
                    default => $key,
                };
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->reset(['showManualChargeModal', 'manualFeeHeadId', 'manualAmountInput', 'manualDueDate', 'manualDescription']);
        unset($this->feeLedger);

        Flux::toast(variant: 'success', text: __('Manual fee charge added.'));
    }

    /**
     * Open the confirmation modal to cancel an unpaid fee charge belonging to this student.
     */
    public function openCancelChargeModal(mixed $chargeId): void
    {
        $charge = $this->findStudentChargeOrFail($chargeId);
        $this->authorize('delete', $charge);

        $this->cancellingChargeId = $charge->id;
        $this->cancelChargeReason = '';
        $this->resetValidation();
        $this->showCancelChargeModal = true;
    }

    /**
     * Confirm cancelling an unpaid fee charge with an explicit audit reason.
     */
    public function confirmCancelCharge(CancelFeeCharge $cancelFeeCharge): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $charge = $this->findStudentChargeOrFail($this->cancellingChargeId);
        $this->authorize('delete', $charge);

        try {
            $cancelFeeCharge->handle($actor, $charge, $this->cancelChargeReason);
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetKey = match ($key) {
                    'reason', 'fee_charge', 'academic_year_id' => 'cancelChargeReason',
                    default => $key,
                };
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->reset(['showCancelChargeModal', 'cancellingChargeId', 'cancelChargeReason']);
        unset($this->feeLedger);

        Flux::toast(variant: 'success', text: __('Fee charge cancelled.'));
    }

    /**
     * Determine whether the signed-in user may edit this student record.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('update', $this->student) ?? false;
    }

    /**
     * Determine whether the signed-in user may view sensitive fields on this student.
     */
    #[Computed]
    public function canViewSensitive(): bool
    {
        return auth()->user()?->can('viewSensitive', $this->student) ?? false;
    }

    /**
     * Determine whether the signed-in user can view student attendance records.
     */
    #[Computed]
    public function canViewAttendance(): bool
    {
        return auth()->user()?->can('viewAny', AttendanceSession::class) ?? false;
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
            ->active()
            ->orderBy('name')
            ->get();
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
            ->active()
            ->where('is_optional', true)
            ->ordered()
            ->get();
    }

    /**
     * Load the student profile selecting sensitive columns only when permitted by policy.
     */
    #[Computed]
    public function student(): Student
    {
        $selectColumns = [
            'id',
            'school_id',
            'admission_no',
            'admission_date',
            'name',
            'date_of_birth',
            'gender',
            'nationality',
            'mother_tongue',
            'blood_group',
            'address_line',
            'city',
            'state',
            'pincode',
            'previous_school',
            'previous_tc_no',
            'status',
            'consent_recorded_at',
            'consent_recorded_by',
            'created_at',
            'updated_at',
        ];

        if (auth()->user()?->can('viewSensitive', Student::class) ?? false) {
            $selectColumns = array_merge($selectColumns, Student::VIEW_SENSITIVE_FIELDS);
        }

        return Student::query()
            ->select($selectColumns)
            ->with([
                'consentRecordedBy:id,name',
                'enrollments' => static function ($query): void {
                    $query->with([
                        'academicYear:id,school_id,name,starts_on,ends_on,is_current,closed_at',
                        'section:id,school_id,class_id,academic_year_id,name',
                        'section.schoolClass:id,school_id,name,sort_order',
                    ]);
                },
                'studentGuardians' => static function ($query): void {
                    $query->orderByDesc('is_primary')
                        ->with([
                            'guardian:id,school_id,name,mobile,email,occupation',
                            'guardian.studentGuardians' => static function ($siblingLinkQuery): void {
                                $siblingLinkQuery->with([
                                    'student:id,school_id,admission_no,name',
                                    'student.enrollments' => static function ($siblingEnrollmentQuery): void {
                                        $siblingEnrollmentQuery->with([
                                            'academicYear:id,school_id,is_current,starts_on',
                                            'section:id,school_id,class_id,academic_year_id,name',
                                            'section.schoolClass:id,school_id,name',
                                        ]);
                                    },
                                ]);
                            },
                        ]);
                },
            ])
            ->findOrFail($this->studentId);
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

        /** @var Collection<int, FeeCharge> $charges */
        $charges = FeeCharge::query()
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
            ->where('enrollment_id', $enrollment->id)
            ->with(['concessionType', 'approvedBy:id,name'])
            ->orderBy('created_at')
            ->get();

        $optionalHeads = EnrollmentOptionalHead::query()
            ->where('enrollment_id', $enrollment->id)
            ->with('feeHead:id,school_id,name,code')
            ->orderBy('created_at')
            ->get();

        $receipts = FeeReceipt::query()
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
     * Summarize the student's current-year attendance counts, weighted percentage, monthly percentages, and absences.
     *
     * @return array{academic_year_name: string|null, totals: array{present: int, absent: int, late: int, half_day: int, leave: int, days_marked: int}, percentage: float|null, below_threshold: bool, months: list<array{month_key: string, month_label: string, present: int, absent: int, late: int, half_day: int, leave: int, days_marked: int, percentage: float|null, missed_dates: list<array{date: string, status_label: string, short_label: string, status_value: string, remark: string|null}>}>}
     */
    #[Computed]
    public function attendanceSummary(): array
    {
        $empty = [
            'academic_year_name' => null,
            'totals' => [
                'present' => 0,
                'absent' => 0,
                'late' => 0,
                'half_day' => 0,
                'leave' => 0,
                'days_marked' => 0,
            ],
            'percentage' => null,
            'below_threshold' => false,
            'months' => [],
        ];

        if (! $this->canViewAttendance) {
            return $empty;
        }

        /** @var Enrollment|null $targetEnrollment */
        $targetEnrollment = $this->student->enrollments
            ->sortByDesc(static fn (Enrollment $row): string => ($row->academicYear->is_current ? '1' : '0').$row->academicYear->starts_on->format('Y-m-d'))
            ->first();

        if (! $targetEnrollment instanceof Enrollment) {
            return $empty;
        }

        $records = AttendanceRecord::query()
            ->where('enrollment_id', $targetEnrollment->id)
            ->orderBy('date')
            ->get(['id', 'date', 'status', 'remark']);

        $yearCounts = [
            'present' => 0,
            'absent' => 0,
            'late' => 0,
            'half_day' => 0,
            'leave' => 0,
        ];

        /** @var array<string, array{month_key: string, month_label: string, present: int, absent: int, late: int, half_day: int, leave: int, missed_dates: list<array{date: string, status_label: string, short_label: string, status_value: string, remark: string|null}>}> $groupedMonths */
        $groupedMonths = [];

        foreach ($records as $record) {
            $status = $record->status;
            $statusKey = $status->value;
            $yearCounts[$statusKey]++;

            $monthKey = $record->date->format('Y-m');

            if (! isset($groupedMonths[$monthKey])) {
                $groupedMonths[$monthKey] = [
                    'month_key' => $monthKey,
                    'month_label' => $record->date->format('F Y'),
                    'present' => 0,
                    'absent' => 0,
                    'late' => 0,
                    'half_day' => 0,
                    'leave' => 0,
                    'missed_dates' => [],
                ];
            }

            $groupedMonths[$monthKey][$statusKey]++;

            if (in_array($status, [AttendanceStatus::Absent, AttendanceStatus::HalfDay, AttendanceStatus::Leave], true)) {
                $groupedMonths[$monthKey]['missed_dates'][] = [
                    'date' => $record->date->format('d/m/Y'),
                    'status_label' => $status->label(),
                    'short_label' => $status->shortLabel(),
                    'status_value' => $status->value,
                    'remark' => $record->remark,
                ];
            }
        }

        $daysMarked = $records->count();
        $yearPercentage = AttendanceStatus::weightedPercentage(
            $yearCounts['present'],
            $yearCounts['absent'],
            $yearCounts['late'],
            $yearCounts['half_day'],
            $yearCounts['leave'],
        );

        /** @var list<array{month_key: string, month_label: string, present: int, absent: int, late: int, half_day: int, leave: int, days_marked: int, percentage: float|null, missed_dates: list<array{date: string, status_label: string, short_label: string, status_value: string, remark: string|null}>}> $months */
        $months = [];

        foreach ($groupedMonths as $month) {
            $monthDaysMarked = $month['present'] + $month['absent'] + $month['late'] + $month['half_day'] + $month['leave'];
            $months[] = [
                'month_key' => $month['month_key'],
                'month_label' => $month['month_label'],
                'present' => $month['present'],
                'absent' => $month['absent'],
                'late' => $month['late'],
                'half_day' => $month['half_day'],
                'leave' => $month['leave'],
                'days_marked' => $monthDaysMarked,
                'percentage' => AttendanceStatus::weightedPercentage(
                    $month['present'],
                    $month['absent'],
                    $month['late'],
                    $month['half_day'],
                    $month['leave'],
                ),
                'missed_dates' => $month['missed_dates'],
            ];
        }

        return [
            'academic_year_name' => $targetEnrollment->academicYear->name,
            'totals' => [
                ...$yearCounts,
                'days_marked' => $daysMarked,
            ],
            'percentage' => $yearPercentage,
            'below_threshold' => $yearPercentage !== null && $yearPercentage < AttendanceStatus::MINIMUM_PERCENTAGE,
            'months' => $months,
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

        /** @var Collection<int, FeeInstallment> $yearInstallments */
        $yearInstallments = FeeInstallment::query()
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

        if ($this->optionalFeeHeadId !== '' && Str::isUlid($this->optionalFeeHeadId)) {
            $structureAmountsByInst = FeeStructureLine::query()
                ->where('academic_year_id', $enrollment->academic_year_id)
                ->where('class_id', $enrollment->section->class_id)
                ->where('fee_head_id', $this->optionalFeeHeadId)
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
        $rawOverride = trim($this->optionalOverrideInput);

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
     * Render the student profile view.
     */
    public function render(): View
    {
        return view('livewire.students.show');
    }

    /**
     * Restrict receipt cancellation lookup to receipts belonging to the displayed student.
     *
     * @throws ModelNotFoundException<FeeReceipt>
     */
    protected function findCancellableReceiptOrFail(mixed $receiptId): FeeReceipt
    {
        if (! is_string($receiptId) || ! Str::isUlid($receiptId)) {
            throw (new ModelNotFoundException)->setModel(FeeReceipt::class, [$receiptId]);
        }

        return FeeReceipt::query()
            ->whereHas('enrollment', fn ($query) => $query->where('student_id', $this->studentId))
            ->findOrFail($receiptId);
    }

    /**
     * Refresh the fee ledger after a receipt is cancelled from the student profile screen.
     */
    protected function afterReceiptCancelled(CancelFeeReceiptResult $result): void
    {
        unset($this->feeLedger);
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

        if ($this->selectedFeeEnrollmentId !== '') {
            $matched = $enrollments->firstWhere('id', $this->selectedFeeEnrollmentId);

            if ($matched instanceof Enrollment) {
                return $matched;
            }
        }

        return $enrollments
            ->sortByDesc(static fn (Enrollment $row): string => ($row->academicYear->is_current ? '1' : '0').$row->academicYear->starts_on->format('Y-m-d'))
            ->first();
    }

    /**
     * Resolve a fee charge belonging to the displayed student or fail with 404.
     *
     * @throws ModelNotFoundException<FeeCharge>
     */
    private function findStudentChargeOrFail(mixed $chargeId): FeeCharge
    {
        if (! is_string($chargeId) || ! Str::isUlid($chargeId)) {
            throw (new ModelNotFoundException)->setModel(FeeCharge::class, [$chargeId]);
        }

        return FeeCharge::query()
            ->whereHas('enrollment', fn ($query) => $query->where('student_id', $this->studentId))
            ->findOrFail($chargeId);
    }
}
