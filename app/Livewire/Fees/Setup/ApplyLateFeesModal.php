<?php

namespace App\Livewire\Fees\Setup;

use App\Actions\Fees\ApplyLateFees;
use App\Actions\Fees\Data\ApplyLateFeesResult;
use App\Enums\FeeHeadCategory;
use App\Models\AcademicYear;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Preview-then-confirm modal that adds overdue late fee charges for an academic year, embedded by the Instalments tab.
 *
 * @property-read Collection<int, FeeHead> $activeFeeHeads
 * @property-read Collection<int, FeeInstallment> $lateFeeInstallments
 * @property-read array{result: ApplyLateFeesResult|null, errors: array<string, string>} $preview
 */
class ApplyLateFeesModal extends Component
{
    /**
     * Browser event that opens the modal, with an `academicYearId` parameter.
     */
    public const string OPEN_EVENT = 'open-late-fees-apply';

    /**
     * Fee head code picked by default when the school has a dedicated late fee head.
     */
    private const string LATE_FEE_HEAD_CODE = 'LATE';

    /** Server-locked ULID of the academic year to apply late fees in. */
    #[Locked]
    public ?string $academicYearId = null;

    /** Fee head the late fee charges are recorded under. Not locked because it is bound with wire:model.live. */
    public mixed $feeHeadId = '';

    /** Optional instalment filter; blank means every overdue instalment. Not locked because it is bound with wire:model.live. */
    public mixed $installmentId = '';

    /** Date overdue status is measured against, in YYYY-MM-DD format. Not locked because it is bound with wire:model.live. */
    public mixed $asOfDate = '';

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showModal = false;

    /**
     * Re-authorize late fee charging on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeCharge::class);
    }

    /**
     * Clear the modal when it closes, or block a tampered client open that has no target year.
     */
    public function updatedShowModal(mixed $value): void
    {
        if ($value !== true || $this->academicYearId === null) {
            $this->resetModal();
        }
    }

    /**
     * Open the preview for an open academic year of the current school.
     */
    #[On(self::OPEN_EVENT)]
    public function openModal(mixed $academicYearId): void
    {
        $academicYear = $this->findAcademicYearOrFail($academicYearId);

        $this->resetModal();

        if ($academicYear->isClosed()) {
            Flux::toast(variant: 'danger', text: __('Late fees cannot be applied in a closed academic year.'));

            return;
        }

        $defaultHead = $this->activeFeeHeads->first(
            static fn (FeeHead $head): bool => $head->category === FeeHeadCategory::LateFee,
        ) ?? $this->activeFeeHeads->first(
            static fn (FeeHead $head): bool => mb_strtoupper($head->code) === self::LATE_FEE_HEAD_CODE,
        );

        $this->academicYearId = $academicYear->id;
        $this->feeHeadId = $defaultHead instanceof FeeHead ? $defaultHead->id : '';
        $this->asOfDate = CurrentSchool::getOrFail()->today()->toDateString();
        $this->showModal = true;
    }

    /**
     * Apply the previewed late fees to every matching student.
     */
    public function confirm(ApplyLateFees $applyLateFees): void
    {
        $actor = $this->actor();

        if ($this->academicYearId === null) {
            $this->resetModal();

            return;
        }

        $feeHead = $this->selectedFeeHead();

        if (! $feeHead instanceof FeeHead) {
            throw ValidationException::withMessages([
                'feeHeadId' => __('Select a fee head for recording late fee charges.'),
            ]);
        }

        try {
            $result = $applyLateFees->handle(
                $actor,
                $this->findAcademicYearOrFail($this->academicYearId),
                is_string($this->asOfDate) ? $this->asOfDate : '',
                $feeHead,
                $this->selectedInstallment(),
            );
        } catch (AuthorizationException) {
            $this->closeWithError(__('You no longer have permission to apply late fees.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeWithError(__('The selected academic year no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $mapped[match ($key) {
                    'fee_head_id' => 'feeHeadId',
                    'fee_installment_id' => 'installmentId',
                    'as_of_date' => 'asOfDate',
                    default => $key,
                }] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->resetModal();

        if (! $result->hasChanges()) {
            Flux::toast(text: __('No new late fees applied.'));

            return;
        }

        Flux::toast(
            variant: 'success',
            text: __('Applied :count late fee charges and raised :raised (:total) for :students students.', [
                'count' => $result->chargesCreated,
                'raised' => $result->chargesUpdated,
                'total' => Money::format($result->totalAmountPaise),
                'students' => $result->studentsAffected,
            ]),
        );
    }

    /**
     * Load active fee heads for the late fee head picker.
     *
     * @return Collection<int, FeeHead>
     */
    #[Computed]
    public function activeFeeHeads(): Collection
    {
        return FeeHead::query()
            ->select(['id', 'school_id', 'name', 'code', 'category', 'is_active', 'sort_order'])
            ->active()
            ->ordered()
            ->get();
    }

    /**
     * Load the target year's instalments that carry a late fee.
     *
     * @return Collection<int, FeeInstallment>
     */
    #[Computed]
    public function lateFeeInstallments(): Collection
    {
        if ($this->academicYearId === null) {
            return new Collection;
        }

        return FeeInstallment::query()
            ->where('academic_year_id', $this->academicYearId)
            ->where('late_fee_paise', '>', 0)
            ->ordered()
            ->get();
    }

    /**
     * Preview the late fees the current choices would add, with any input errors to show beside the fields.
     *
     * @return array{result: ApplyLateFeesResult|null, errors: array<string, string>}
     */
    #[Computed]
    public function preview(): array
    {
        $feeHead = $this->selectedFeeHead();

        if (! $this->showModal || $this->academicYearId === null || ! $feeHead instanceof FeeHead) {
            return ['result' => null, 'errors' => []];
        }

        try {
            return [
                'result' => app(ApplyLateFees::class)->preview(
                    $this->actor(),
                    $this->findAcademicYearOrFail($this->academicYearId),
                    is_string($this->asOfDate) ? $this->asOfDate : '',
                    $feeHead,
                    $this->selectedInstallment(),
                ),
                'errors' => [],
            ];
        } catch (ValidationException $exception) {
            $asOfError = $exception->errors()['as_of_date'][0] ?? null;

            return ['result' => null, 'errors' => is_string($asOfError) ? ['asOfDate' => $asOfError] : []];
        }
    }

    /**
     * Render the late fees modal.
     */
    public function render(): View
    {
        return view('livewire.fees.setup.apply-late-fees-modal');
    }

    /**
     * Get the chosen late fee head from the active heads, or null for a blank or tampered choice.
     */
    private function selectedFeeHead(): ?FeeHead
    {
        return is_string($this->feeHeadId) && $this->feeHeadId !== ''
            ? $this->activeFeeHeads->firstWhere('id', $this->feeHeadId)
            : null;
    }

    /**
     * Get the chosen instalment filter, or null for every overdue instalment.
     */
    private function selectedInstallment(): ?FeeInstallment
    {
        return is_string($this->installmentId) && $this->installmentId !== ''
            ? $this->lateFeeInstallments->firstWhere('id', $this->installmentId)
            : null;
    }

    /**
     * Clear the target and choices and close the modal.
     */
    private function resetModal(): void
    {
        $this->reset(['academicYearId', 'feeHeadId', 'installmentId', 'asOfDate']);
        $this->resetValidation();
        $this->showModal = false;
        unset($this->lateFeeInstallments, $this->preview);
    }

    /**
     * Close the modal and explain why the late fees were not applied.
     */
    private function closeWithError(string $message): void
    {
        $this->resetModal();
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve the signed-in user or abort.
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
     * Resolve an academic year of the current school or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<AcademicYear>
     */
    private function findAcademicYearOrFail(mixed $academicYearId): AcademicYear
    {
        if (! is_string($academicYearId) || ! Str::isUlid($academicYearId)) {
            abort(404);
        }

        return AcademicYear::query()->findOrFail($academicYearId);
    }
}
