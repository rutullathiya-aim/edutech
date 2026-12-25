<?php

namespace App\Livewire\Students\Show;

use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Fees\RemoveEnrollmentConcession;
use App\Actions\Fees\RemoveEnrollmentOptionalHead;
use App\Livewire\Fees\CancelReceiptModal;
use App\Models\Enrollment;
use App\Models\EnrollmentConcession;
use App\Models\EnrollmentOptionalHead;
use App\Models\FeeCharge;
use App\Models\FeeReceipt;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Student Fees tab: the per-enrollment ledger, charge sync, and removal of concessions and optional heads.
 *
 * Assigning concessions and optional heads, adding manual charges, and cancelling charges or receipts run in their own
 * modal components, which send LEDGER_CHANGED_EVENT (or CancelReceiptModal::RECEIPT_CANCELLED_EVENT) when done.
 *
 * @property-read School $school
 * @property-read Student $student
 * @property-read bool $canManageFees
 * @property-read bool $canCollectFees
 * @property-read bool $canCancelReceipts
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
    /**
     * Browser event the fee modals send after changing the ledger, so this tab re-reads it.
     */
    public const string LEDGER_CHANGED_EVENT = 'student-fee-ledger-changed';

    private const string REMOVING_CONCESSION = 'concession';

    private const string REMOVING_OPTIONAL_HEAD = 'optional_head';

    private const array ZERO_TOTALS = [
        'amount_paise' => 0,
        'concession_paise' => 0,
        'paid_paise' => 0,
        'owed_paise' => 0,
    ];

    /** Server-locked ULID of the displayed student. */
    #[Locked]
    public string $studentId = '';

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

    /** Server-locked kind of assignment staged for removal: 'concession' or 'optional_head'. */
    #[Locked]
    public ?string $removingKind = null;

    /** Server-locked ULID of the assignment staged for removal. */
    #[Locked]
    public ?string $removingId = null;

    /** Server-locked name shown in the removal confirmation. */
    #[Locked]
    public ?string $removingLabel = null;

    /** Whether the removal confirmation is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showRemoveModal = false;

    /** Enrollment ULID whose ledger is shown. Not locked because it is bound with wire:model.live. */
    public mixed $selectedFeeEnrollmentId = '';

    private ?Student $resolvedStudent = null;

    /**
     * Re-authorize the fee ledger and the student on every Livewire request.
     *
     * Relies on SetCurrentSchool persistent middleware to set the Spatie team context.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', FeeCharge::class);

        if ($this->studentId !== '') {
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

        $this->studentId = $student->id;
        $this->resolvedStudent = $student;
        unset($this->student);

        $defaultEnrollment = $this->defaultEnrollment();
        $this->selectedFeeEnrollmentId = $defaultEnrollment instanceof Enrollment ? $defaultEnrollment->id : '';
    }

    /**
     * Validate the enrollment selection and refresh the fee ledger when changing the inspected year.
     */
    public function updatedSelectedFeeEnrollmentId(): void
    {
        $enrollment = $this->resolveSelectedFeeEnrollment();
        $this->selectedFeeEnrollmentId = $enrollment instanceof Enrollment ? $enrollment->id : '';

        $this->skippedPaidChargesNotice = [];
        $this->resetValidation();
        unset($this->feeLedger);
    }

    /**
     * Clear the removal confirmation when it closes, or block a tampered client open that has no target.
     */
    public function updatedShowRemoveModal(mixed $value): void
    {
        if ($value !== true || $this->removingId === null) {
            $this->resetRemoveModal();
        }
    }

    /**
     * Re-read the ledger after a fee modal changed it.
     */
    #[On(self::LEDGER_CHANGED_EVENT)]
    #[On(CancelReceiptModal::RECEIPT_CANCELLED_EVENT)]
    public function refreshLedger(): void
    {
        unset($this->feeLedger);
    }

    /**
     * Stage a concession or optional head assignment of this student for removal and ask for confirmation.
     *
     * Checks FeesManage (403) before resolving the ID (404) so unauthorized actors cannot probe IDs.
     */
    public function confirmRemove(mixed $kind, mixed $assignmentId): void
    {
        $this->authorize('create', FeeCharge::class);

        $assignment = match ($kind) {
            self::REMOVING_CONCESSION => $this->findStudentConcessionOrFail($assignmentId),
            self::REMOVING_OPTIONAL_HEAD => $this->findStudentOptionalHeadOrFail($assignmentId),
            default => abort(404),
        };
        $this->authorize('delete', $assignment);

        $this->removingKind = $kind;
        $this->removingId = $assignment->id;
        $this->removingLabel = $assignment instanceof EnrollmentConcession
            ? $assignment->concessionType->name
            : $assignment->feeHead->name;
        $this->showRemoveModal = true;
    }

    /**
     * Remove the staged assignment, refreshing the ledger when it changed in another session.
     */
    public function remove(RemoveEnrollmentConcession $removeEnrollmentConcession, RemoveEnrollmentOptionalHead $removeEnrollmentOptionalHead): void
    {
        $actor = $this->actor();

        if ($this->removingId === null) {
            $this->resetRemoveModal();

            return;
        }

        try {
            if ($this->removingKind === self::REMOVING_CONCESSION) {
                $concession = $this->findStudentConcessionOrFail($this->removingId);
                $this->authorize('delete', $concession);
                $removeEnrollmentConcession->handle($actor, $concession);
                $successMessage = __('Concession removed. Reapply concessions to update unpaid charges.');
            } else {
                $optionalHead = $this->findStudentOptionalHeadOrFail($this->removingId);
                $this->authorize('delete', $optionalHead);
                $removeEnrollmentOptionalHead->handle($actor, $optionalHead);
                $successMessage = __('Optional fee head removed.');
            }
        } catch (AuthorizationException) {
            $this->finishRemove('danger', __('You no longer have permission to change this student\'s fees.'));

            return;
        } catch (ModelNotFoundException) {
            $this->finishRemove('danger', __('This assignment was already removed in another session. The page has been refreshed.'));

            return;
        } catch (ValidationException $exception) {
            $this->finishRemove('danger', collect($exception->errors())->flatten()->first() ?? __('This assignment could not be removed.'));

            return;
        }

        $this->finishRemove('success', $successMessage);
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
     * Determine whether the signed-in user can cancel fee receipts.
     */
    #[Computed]
    public function canCancelReceipts(): bool
    {
        return auth()->user()?->can('cancel', FeeReceipt::class) ?? false;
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
        $enrollment = $this->resolveSelectedFeeEnrollment();

        if (! $enrollment instanceof Enrollment) {
            return [
                'enrollment' => null,
                'is_year_closed' => false,
                'groups' => [],
                'totals' => self::ZERO_TOTALS,
                'concessions' => new Collection,
                'optional_heads' => new Collection,
                'receipts' => new Collection,
            ];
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
        $totals = self::ZERO_TOTALS;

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
                    'subtotal' => self::ZERO_TOTALS,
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
            ->with(['concessionType:id,school_id,name,kind,value', 'approvedBy:id,name'])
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
     * Render the Fees tab view.
     */
    public function render(): View
    {
        return view('livewire.students.show.fees');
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
     * Pick the current year's enrollment, else the latest one.
     */
    private function defaultEnrollment(): ?Enrollment
    {
        return $this->student->enrollments
            ->sortByDesc(static fn (Enrollment $row): string => ($row->academicYear->is_current ? '1' : '0').$row->academicYear->starts_on->format('Y-m-d'))
            ->first();
    }

    /**
     * Resolve the currently inspected enrollment, falling back to the default for a missing or tampered selection.
     */
    private function resolveSelectedFeeEnrollment(): ?Enrollment
    {
        $selectedId = is_string($this->selectedFeeEnrollmentId) ? trim($this->selectedFeeEnrollmentId) : '';
        $matched = $selectedId !== '' ? $this->student->enrollments->firstWhere('id', $selectedId) : null;

        return $matched instanceof Enrollment ? $matched : $this->defaultEnrollment();
    }

    /**
     * Close the removal confirmation, refresh the ledger, and report the outcome.
     */
    private function finishRemove(string $variant, string $message): void
    {
        $this->resetRemoveModal();
        unset($this->feeLedger);
        Flux::toast(variant: $variant, text: $message);
    }

    /**
     * Clear the staged removal and close the confirmation.
     */
    private function resetRemoveModal(): void
    {
        $this->reset(['removingKind', 'removingId', 'removingLabel']);
        $this->showRemoveModal = false;
    }

    /**
     * Resolve a concession assignment of this student in the current school.
     *
     * @throws ModelNotFoundException<EnrollmentConcession>
     */
    private function findStudentConcessionOrFail(mixed $assignmentId): EnrollmentConcession
    {
        if (! is_string($assignmentId) || ! Str::isUlid($assignmentId)) {
            throw (new ModelNotFoundException)->setModel(EnrollmentConcession::class, [$assignmentId]);
        }

        $schoolId = $this->school->id;

        return EnrollmentConcession::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereHas('enrollment', fn (Builder $query): Builder => $this->scopeToStudentEnrollments($query, $schoolId))
            ->with('concessionType:id,school_id,name')
            ->findOrFail($assignmentId);
    }

    /**
     * Resolve an optional head assignment of this student in the current school.
     *
     * @throws ModelNotFoundException<EnrollmentOptionalHead>
     */
    private function findStudentOptionalHeadOrFail(mixed $assignmentId): EnrollmentOptionalHead
    {
        if (! is_string($assignmentId) || ! Str::isUlid($assignmentId)) {
            throw (new ModelNotFoundException)->setModel(EnrollmentOptionalHead::class, [$assignmentId]);
        }

        $schoolId = $this->school->id;

        return EnrollmentOptionalHead::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereHas('enrollment', fn (Builder $query): Builder => $this->scopeToStudentEnrollments($query, $schoolId))
            ->with('feeHead:id,school_id,name')
            ->findOrFail($assignmentId);
    }

    /**
     * Limit an enrollment query to this student's enrollments in the given school.
     *
     * @param  Builder<Enrollment>  $query
     * @return Builder<Enrollment>
     */
    private function scopeToStudentEnrollments(Builder $query, string $schoolId): Builder
    {
        return $query->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('student_id', $this->studentId);
    }
}
