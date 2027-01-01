<?php

namespace App\Livewire\Fees\Setup;

use App\Actions\Fees\SaveFeeStructure;
use App\Livewire\Fees\Setup\Concerns\SelectsFeeAcademicYear;
use App\Models\AcademicYear;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeStructureLine;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Edit one class's fee head × instalment amount grid for an academic year, and start charge generation for it.
 *
 * @property-read Collection<int, SchoolClass> $activeClasses
 * @property-read SchoolClass|null $selectedClass
 * @property-read Collection<int, FeeHead> $feeHeads
 * @property-read Collection<int, FeeInstallment> $installments
 * @property-read Collection<int, FeeStructureLine> $structureLines
 * @property-read Collection<int, FeeHead> $gridHeads
 * @property-read array{head_totals: array<string, int>, installment_totals: array<string, int>, grand_total_paise: int} $gridTotals
 */
class Structure extends Component
{
    use SelectsFeeAcademicYear;

    /** Selected class ULID. Not locked because it is bound with wire:model.live. */
    #[Url(as: 'class', except: '')]
    public mixed $class_id = '';

    /** Editable rupee amounts keyed by [fee_head_id][fee_installment_id]. Not locked because the grid inputs bind to it. */
    public mixed $gridInputs = [];

    /** Server-locked version token of the saved grid the inputs were loaded from. */
    #[Locked]
    public ?string $gridVersion = null;

    /**
     * Re-authorize fee structure access on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeStructureLine::class);
    }

    /**
     * Select a valid academic year and class, then load the saved grid.
     */
    public function mount(): void
    {
        $this->normalizeAcademicYearId();
        $this->normalizeClassId();
        $this->loadGrid();
    }

    /**
     * Reload the grid when switching academic years.
     */
    public function updatedAcademicYearId(): void
    {
        $this->normalizeAcademicYearId();
        $this->resetValidation();
        $this->loadGrid();
    }

    /**
     * Reload the grid when switching classes.
     */
    public function updatedClassId(): void
    {
        $this->normalizeClassId();
        $this->resetValidation();
        $this->loadGrid();
    }

    /**
     * Recompute live totals when a grid cell changes.
     */
    public function updatedGridInputs(): void
    {
        unset($this->gridTotals);
    }

    /**
     * Persist the edited grid for the selected class and academic year, refusing a grid changed in another session.
     */
    public function saveStructure(SaveFeeStructure $saveFeeStructure): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $year = $this->selectedAcademicYear;
        $schoolClass = $this->selectedClass;

        if (! $year instanceof AcademicYear || ! $schoolClass instanceof SchoolClass) {
            Flux::toast(variant: 'danger', text: __('Select an academic year and class first.'));

            return;
        }

        $this->resetValidation();

        try {
            $result = $saveFeeStructure->handle($actor, $year, $schoolClass, $this->submittedLines(), $this->gridVersion);
        } catch (ValidationException $exception) {
            $staleMessage = $exception->errors()['fee_structure'][0] ?? null;

            if (is_string($staleMessage)) {
                $this->loadGrid();
                Flux::toast(variant: 'danger', text: $staleMessage);

                return;
            }

            throw $exception;
        }

        $this->loadGrid();

        if (! $result->changed) {
            Flux::toast(text: __('No fee structure changes to save.'));

            return;
        }

        Flux::toast(
            variant: 'success',
            text: $result->hasUnpaidStructureCharges
                ? __('Fee structure saved. Existing unpaid charges were left unchanged — regenerate charges to apply updated amounts.')
                : __('Fee structure saved (:total).', ['total' => Money::format($result->newTotalPaise)]),
        );
    }

    /**
     * Load active classes ordered for the class picker.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function activeClasses(): Collection
    {
        return SchoolClass::query()
            ->select(['id', 'school_id', 'name', 'sort_order'])
            ->active()
            ->ordered()
            ->get();
    }

    /**
     * Get the selected class, or null when the school has no active class.
     */
    #[Computed]
    public function selectedClass(): ?SchoolClass
    {
        return is_string($this->class_id) && $this->class_id !== ''
            ? $this->activeClasses->firstWhere('id', $this->class_id)
            : null;
    }

    /**
     * Load the school's fee heads in display order.
     *
     * @return Collection<int, FeeHead>
     */
    #[Computed]
    public function feeHeads(): Collection
    {
        return FeeHead::query()
            ->select(['id', 'school_id', 'name', 'code', 'applies_to', 'is_optional', 'is_active', 'sort_order'])
            ->ordered()
            ->get();
    }

    /**
     * Load the instalments of the selected academic year.
     *
     * @return Collection<int, FeeInstallment>
     */
    #[Computed]
    public function installments(): Collection
    {
        $year = $this->selectedAcademicYear;

        if (! $year instanceof AcademicYear) {
            return new Collection;
        }

        return FeeInstallment::query()
            ->select(['id', 'school_id', 'academic_year_id', 'name', 'due_date', 'sort_order'])
            ->where('academic_year_id', $year->id)
            ->ordered()
            ->get();
    }

    /**
     * Load the saved structure lines of the selected academic year and class.
     *
     * @return Collection<int, FeeStructureLine>
     */
    #[Computed]
    public function structureLines(): Collection
    {
        $year = $this->selectedAcademicYear;
        $schoolClass = $this->selectedClass;

        if (! $year instanceof AcademicYear || ! $schoolClass instanceof SchoolClass) {
            return new Collection;
        }

        return FeeStructureLine::query()
            ->where('academic_year_id', $year->id)
            ->where('class_id', $schoolClass->id)
            ->get();
    }

    /**
     * List grid rows: active heads plus inactive heads that already hold saved amounts.
     *
     * @return Collection<int, FeeHead>
     */
    #[Computed]
    public function gridHeads(): Collection
    {
        $usedLookup = array_flip($this->structureLines->pluck('fee_head_id')->all());

        return $this->feeHeads
            ->filter(static fn (FeeHead $head): bool => $head->is_active || isset($usedLookup[$head->id]))
            ->values();
    }

    /**
     * Compute live row, column, and annual totals in paise from the grid inputs.
     *
     * @return array{head_totals: array<string, int>, installment_totals: array<string, int>, grand_total_paise: int}
     */
    #[Computed]
    public function gridTotals(): array
    {
        $headTotals = [];
        $installmentTotals = array_fill_keys($this->installments->pluck('id')->all(), 0);
        $grandTotal = 0;

        foreach ($this->gridHeads as $head) {
            $rowSum = 0;

            foreach ($this->installments as $installment) {
                try {
                    $paise = Money::toPaise($this->cellInput($head->id, $installment->id));
                } catch (InvalidArgumentException) {
                    $paise = 0;
                }

                $rowSum += $paise;
                $installmentTotals[$installment->id] += $paise;
                $grandTotal += $paise;
            }

            $headTotals[$head->id] = $rowSum;
        }

        return [
            'head_totals' => $headTotals,
            'installment_totals' => $installmentTotals,
            'grand_total_paise' => $grandTotal,
        ];
    }

    /**
     * Render the fee structure tab.
     */
    public function render(): View
    {
        return view('livewire.fees.setup.structure');
    }

    /**
     * Turn grid inputs into structure lines, reporting each unparseable cell under its own input.
     *
     * @return list<array{fee_head_id: string, fee_installment_id: string, amount_paise: int}>
     *
     * @throws ValidationException
     */
    private function submittedLines(): array
    {
        $lines = [];
        $parseErrors = [];

        foreach ($this->gridHeads as $head) {
            foreach ($this->installments as $installment) {
                $raw = trim($this->cellInput($head->id, $installment->id));

                try {
                    $paise = $raw === '' ? 0 : Money::toPaise($raw);
                } catch (InvalidArgumentException) {
                    $parseErrors["gridInputs.{$head->id}.{$installment->id}"] = __('Enter a valid rupee amount (e.g. 5000 or 5,000.50).');

                    continue;
                }

                $lines[] = [
                    'fee_head_id' => $head->id,
                    'fee_installment_id' => $installment->id,
                    'amount_paise' => $paise,
                ];
            }
        }

        if ($parseErrors !== []) {
            throw ValidationException::withMessages($parseErrors);
        }

        return $lines;
    }

    /**
     * Read one grid cell, treating missing or tampered values as blank.
     */
    private function cellInput(string $headId, string $installmentId): string
    {
        $value = is_array($this->gridInputs) && is_array($this->gridInputs[$headId] ?? null)
            ? ($this->gridInputs[$headId][$installmentId] ?? '')
            : '';

        return is_string($value) ? $value : '';
    }

    /**
     * Replace a missing, tampered, or inactive class selection with the first active class.
     */
    private function normalizeClassId(): void
    {
        $classId = is_string($this->class_id) ? trim($this->class_id) : '';

        if ($classId === '' || ! $this->activeClasses->contains('id', $classId)) {
            $firstClass = $this->activeClasses->first();
            $classId = $firstClass instanceof SchoolClass ? $firstClass->id : '';
        }

        $this->class_id = $classId;
        unset($this->selectedClass);
    }

    /**
     * Re-read the saved grid and fill the inputs and version token from it.
     */
    private function loadGrid(): void
    {
        unset($this->feeHeads, $this->installments, $this->structureLines, $this->gridHeads, $this->gridTotals);

        $saved = [];

        foreach ($this->structureLines as $line) {
            $saved[$line->fee_head_id][$line->fee_installment_id] = Money::toRupeeInput($line->amount_paise);
        }

        $matrix = [];

        foreach ($this->gridHeads as $head) {
            foreach ($this->installments as $installment) {
                $matrix[$head->id][$installment->id] = $saved[$head->id][$installment->id] ?? '';
            }
        }

        $this->gridInputs = $matrix;
        $this->gridVersion = $this->selectedClass instanceof SchoolClass && $this->selectedAcademicYear instanceof AcademicYear
            ? FeeStructureLine::gridVersionToken($this->structureLines)
            : null;
    }
}
