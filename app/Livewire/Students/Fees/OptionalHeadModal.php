<?php

namespace App\Livewire\Students\Fees;

use App\Actions\Fees\AssignEnrollmentOptionalHead;
use App\Livewire\Students\Fees\Concerns\InteractsWithStudentFeeEnrollment;
use App\Models\Enrollment;
use App\Models\EnrollmentOptionalHead;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeStructureLine;
use App\Models\Scopes\SchoolScope;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Modal that opts one enrollment into an optional fee head, with an optional per-instalment amount, from the student Fees tab.
 *
 * @property-read Enrollment|null $enrollment
 * @property-read Collection<int, FeeHead> $optionalFeeHeads
 * @property-read array{installment_count: int, per_installment_paise: int|null, yearly_total_paise: int|null, is_override: bool, parse_error: bool} $preview
 */
class OptionalHeadModal extends Component
{
    use InteractsWithStudentFeeEnrollment;

    /**
     * Browser event that opens the modal, with an `enrollmentId` parameter.
     */
    public const string OPEN_EVENT = 'open-student-optional-head-assign';

    private const array EMPTY_PREVIEW = [
        'installment_count' => 0,
        'per_installment_paise' => null,
        'yearly_total_paise' => null,
        'is_override' => false,
        'parse_error' => false,
    ];

    /** Optional fee head ULID. Not locked because it is bound with wire:model.live. */
    public mixed $feeHeadId = '';

    /** Per-instalment override in rupees, blank for the class structure amount. Not locked because it is bound with wire:model.live. */
    public mixed $overrideAmount = '';

    /**
     * Re-authorize optional head management on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', EnrollmentOptionalHead::class);
    }

    /**
     * Open the modal for an enrollment of the host's student.
     */
    #[On(self::OPEN_EVENT)]
    public function openModal(mixed $enrollmentId): void
    {
        $enrollment = $this->findStudentEnrollmentOrFail($enrollmentId);

        if ($enrollment->academicYear->isClosed()) {
            $this->closeAfterConflict(__('This academic year is closed. Optional fee heads can no longer be changed.'));

            return;
        }

        $this->resetModal();
        $this->enrollmentId = $enrollment->id;
        $this->showModal = true;
    }

    /**
     * Assign or update the optional fee head on the enrollment.
     */
    public function save(AssignEnrollmentOptionalHead $assignEnrollmentOptionalHead): void
    {
        $actor = $this->actor();

        if ($this->enrollmentId === null) {
            $this->resetModal();

            return;
        }

        $this->resetValidation();
        $feeHead = $this->optionalFeeHeads->firstWhere('id', is_string($this->feeHeadId) ? $this->feeHeadId : null);

        if (! $feeHead instanceof FeeHead) {
            $this->addError('feeHeadId', __('Select an optional fee head.'));

            return;
        }

        $rawOverride = is_string($this->overrideAmount) ? trim($this->overrideAmount) : '';
        $amountPaise = null;

        if ($rawOverride !== '') {
            try {
                $amountPaise = Money::toPaise($rawOverride);
            } catch (InvalidArgumentException) {
                $this->addError('overrideAmount', __('Enter a valid rupee amount or leave blank for class default.'));

                return;
            }
        }

        try {
            $assignEnrollmentOptionalHead->handle(
                actor: $actor,
                enrollment: $this->findStudentEnrollmentOrFail($this->enrollmentId),
                feeHead: $feeHead,
                amountPaise: $amountPaise,
            );
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to change this student\'s optional fee heads.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This enrollment no longer exists. The page has been refreshed.'));

            return;
        } catch (ValidationException $exception) {
            $yearMessage = $exception->errors()['academic_year_id'][0] ?? null;

            if (is_string($yearMessage)) {
                $this->closeAfterConflict($yearMessage);

                return;
            }

            unset($this->optionalFeeHeads);
            $this->applyMappedErrors($exception->errors(), [
                'fee_head_id' => 'feeHeadId',
                'amount_paise' => 'overrideAmount',
            ], 'feeHeadId');

            return;
        }

        $this->finishWithSuccess(__('Optional fee head saved.'));
    }

    /**
     * Resolve the target enrollment for the preview, or null when the modal is closed.
     */
    #[Computed]
    public function enrollment(): ?Enrollment
    {
        if ($this->enrollmentId === null) {
            return null;
        }

        try {
            return $this->findStudentEnrollmentOrFail($this->enrollmentId);
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    /**
     * Load active optional fee heads for the picker.
     *
     * @return Collection<int, FeeHead>
     */
    #[Computed]
    public function optionalFeeHeads(): Collection
    {
        return FeeHead::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->active()
            ->where('is_optional', true)
            ->ordered()
            ->get(['id', 'school_id', 'name', 'code', 'sort_order']);
    }

    /**
     * Count the instalments the head would be charged on and preview the yearly total.
     *
     * @return array{installment_count: int, per_installment_paise: int|null, yearly_total_paise: int|null, is_override: bool, parse_error: bool}
     */
    #[Computed]
    public function preview(): array
    {
        $enrollment = $this->enrollment;

        if (! $enrollment instanceof Enrollment) {
            return self::EMPTY_PREVIEW;
        }

        $schoolId = CurrentSchool::idOrFail();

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
        $feeHead = $this->optionalFeeHeads->firstWhere('id', is_string($this->feeHeadId) ? $this->feeHeadId : null);

        if ($feeHead instanceof FeeHead) {
            $structureAmountsByInstallment = FeeStructureLine::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->where('academic_year_id', $enrollment->academic_year_id)
                ->where('class_id', $enrollment->section->class_id)
                ->where('fee_head_id', $feeHead->id)
                ->pluck('amount_paise', 'fee_installment_id');

            if ($structureAmountsByInstallment->isNotEmpty()) {
                $matched = [];
                $structureSum = 0;

                foreach ($eligibleInstallments as $installment) {
                    $lineAmount = $structureAmountsByInstallment->get($installment->id);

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
        $rawOverride = is_string($this->overrideAmount) ? trim($this->overrideAmount) : '';

        if ($rawOverride === '') {
            return [...self::EMPTY_PREVIEW, 'installment_count' => $count, 'yearly_total_paise' => $structureTotalPaise];
        }

        try {
            $perInstallmentPaise = Money::toPaise($rawOverride);
        } catch (InvalidArgumentException) {
            return [...self::EMPTY_PREVIEW, 'installment_count' => $count, 'is_override' => true, 'parse_error' => true];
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
     * Render the optional fee head modal.
     */
    public function render(): View
    {
        return view('livewire.students.fees.optional-head-modal');
    }

    /**
     * Clear the target and inputs and close the modal.
     */
    protected function resetModal(): void
    {
        $this->reset(['enrollmentId', 'feeHeadId', 'overrideAmount']);
        $this->resetValidation();
        $this->showModal = false;
        unset($this->enrollment, $this->preview);
    }
}
