<?php

namespace App\Livewire\Fees;

use App\Actions\Fees\DeleteFeeHead;
use App\Actions\Fees\DeleteFeeInstallment;
use App\Actions\Fees\SaveFeeHead;
use App\Actions\Fees\SaveFeeInstallment;
use App\Actions\Fees\SaveFeeStructure;
use App\Actions\Fees\SetFeeHeadActive;
use App\Enums\FeeHeadAppliesTo;
use App\Models\AcademicYear;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeStructureLine;
use App\Models\Grade;
use App\Models\User;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Configure school fee heads, academic-year instalments, and per-grade fee structure grids.
 *
 * @property-read Collection<int, AcademicYear> $academicYears
 * @property-read Collection<int, Grade> $activeGrades
 * @property-read Collection<int, FeeHead> $feeHeads
 * @property-read Collection<int, FeeInstallment> $installments
 * @property-read Collection<int, FeeStructureLine> $structureLines
 * @property-read Collection<int, FeeHead> $gridHeads
 * @property-read array{head_totals: array<string, int>, installment_totals: array<string, int>, grand_total_paise: int} $gridTotals
 */
#[Title('Fee setup')]
class Setup extends Component
{
    public string $activeTab = 'structure';

    public string $selectedAcademicYearId = '';

    public string $selectedGradeId = '';

    /**
     * Editable rupee input values keyed by [fee_head_id][fee_installment_id].
     *
     * @var array<string, array<string, string>>
     */
    public array $gridInputs = [];

    #[Locked]
    public ?string $editingHeadId = null;

    public bool $showHeadModal = false;

    public string $headName = '';

    public string $headCode = '';

    public string $headAppliesTo = FeeHeadAppliesTo::All->value;

    public bool $headIsOptional = false;

    public int|string $headSortOrder = 1;

    public bool $headIsActive = true;

    #[Locked]
    public ?string $editingInstallmentId = null;

    public bool $showInstallmentModal = false;

    public string $installmentName = '';

    public string $installmentDueDate = '';

    public int|string $installmentGraceDays = 0;

    public string $installmentLateFee = '0';

    public int|string $installmentSortOrder = 1;

    /**
     * Authorize Fee setup access and initialize default year, grade, and structure grid inputs.
     */
    public function mount(): void
    {
        $this->authorize('create', FeeHead::class);

        $defaultYear = $this->academicYears->firstWhere('is_current', true) ?? $this->academicYears->first();
        $this->selectedAcademicYearId = $defaultYear instanceof AcademicYear ? $defaultYear->id : '';

        $defaultGrade = $this->activeGrades->first();
        $this->selectedGradeId = $defaultGrade instanceof Grade ? $defaultGrade->id : '';

        $this->loadGridInputs();
    }

    /**
     * Switch cleanly between Fee structure, Fee heads, and Instalments tabs.
     */
    public function setTab(string $tab): void
    {
        $this->activeTab = in_array($tab, ['structure', 'heads', 'installments'], true) ? $tab : 'structure';
        $this->resetValidation();
    }

    /**
     * Reload instalments and grade grid inputs when changing academic year.
     */
    public function updatedSelectedAcademicYearId(): void
    {
        $this->resetValidation();
        unset($this->installments, $this->structureLines, $this->gridHeads, $this->gridTotals);
        $this->loadGridInputs();
    }

    /**
     * Reload grade grid inputs when switching the selected grade.
     */
    public function updatedSelectedGradeId(): void
    {
        $this->resetValidation();
        unset($this->structureLines, $this->gridHeads, $this->gridTotals);
        $this->loadGridInputs();
    }

    /**
     * Load all school academic years newest first.
     *
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::query()
            ->orderByDesc('starts_on')
            ->get();
    }

    /**
     * Get the currently selected academic year, if valid.
     */
    public function selectedAcademicYear(): ?AcademicYear
    {
        if ($this->selectedAcademicYearId === '') {
            return null;
        }

        return $this->academicYears->firstWhere('id', $this->selectedAcademicYearId);
    }

    /**
     * Determine whether the selected academic year is closed.
     */
    public function isSelectedYearClosed(): bool
    {
        return $this->selectedAcademicYear()?->isClosed() ?? false;
    }

    /**
     * Load all active grades ordered by sort_order.
     *
     * @return Collection<int, Grade>
     */
    #[Computed]
    public function activeGrades(): Collection
    {
        return Grade::query()
            ->active()
            ->ordered()
            ->get();
    }

    /**
     * Get the currently selected grade, if valid.
     */
    public function selectedGrade(): ?Grade
    {
        if ($this->selectedGradeId === '') {
            return null;
        }

        return $this->activeGrades->firstWhere('id', $this->selectedGradeId);
    }

    /**
     * Load all fee heads configured for the school along with usage counts for delete vs deactivate UI.
     *
     * @return Collection<int, FeeHead>
     */
    #[Computed]
    public function feeHeads(): Collection
    {
        return FeeHead::query()
            ->withCount('structureLines')
            ->ordered()
            ->get();
    }

    /**
     * Load all instalments configured for the selected academic year.
     *
     * @return Collection<int, FeeInstallment>
     */
    #[Computed]
    public function installments(): Collection
    {
        $year = $this->selectedAcademicYear();

        if (! $year instanceof AcademicYear) {
            return new Collection;
        }

        return FeeInstallment::query()
            ->where('academic_year_id', $year->id)
            ->withCount('structureLines')
            ->ordered()
            ->get();
    }

    /**
     * Load existing fee structure lines for the selected academic year and grade.
     *
     * @return Collection<int, FeeStructureLine>
     */
    #[Computed]
    public function structureLines(): Collection
    {
        $year = $this->selectedAcademicYear();
        $grade = $this->selectedGrade();

        if (! $year instanceof AcademicYear || ! $grade instanceof Grade) {
            return new Collection;
        }

        return FeeStructureLine::query()
            ->where('academic_year_id', $year->id)
            ->where('grade_id', $grade->id)
            ->get();
    }

    /**
     * List fee heads appearing as rows in the structure grid (active heads + inactive heads that already hold saved amounts).
     *
     * @return Collection<int, FeeHead>
     */
    #[Computed]
    public function gridHeads(): Collection
    {
        $usedHeadIds = $this->structureLines->pluck('fee_head_id')->all();
        $usedLookup = array_flip($usedHeadIds);

        return $this->feeHeads
            ->filter(static fn (FeeHead $head): bool => $head->is_active || isset($usedLookup[$head->id]))
            ->values();
    }

    /**
     * Compute live row totals, column totals, and annual grand total in paise from the grid input matrix.
     *
     * @return array{head_totals: array<string, int>, installment_totals: array<string, int>, grand_total_paise: int}
     */
    #[Computed]
    public function gridTotals(): array
    {
        $headTotals = [];
        $installmentTotals = [];
        $grandTotal = 0;

        foreach ($this->installments as $installment) {
            $installmentTotals[$installment->id] = 0;
        }

        foreach ($this->gridHeads as $head) {
            $rowSum = 0;

            foreach ($this->installments as $installment) {
                $raw = trim((string) ($this->gridInputs[$head->id][$installment->id] ?? ''));

                if ($raw === '') {
                    continue;
                }

                try {
                    $paise = Money::toPaise($raw);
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
     * Persist the edited fee head × instalment amount grid for the selected grade and academic year.
     */
    public function saveStructure(SaveFeeStructure $saveFeeStructure): void
    {
        $this->authorize('create', FeeStructureLine::class);

        $year = $this->selectedAcademicYear();
        $grade = $this->selectedGrade();

        if (! $year instanceof AcademicYear || ! $grade instanceof Grade) {
            Flux::toast(variant: 'danger', text: __('Select an academic year and grade first.'));

            return;
        }

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->resetValidation();

        /** @var list<array{fee_head_id: string, fee_installment_id: string, amount_paise: int}> $lines */
        $lines = [];

        /** @var array<string, string> $parseErrors */
        $parseErrors = [];

        foreach ($this->gridHeads as $head) {
            foreach ($this->installments as $installment) {
                $raw = trim((string) ($this->gridInputs[$head->id][$installment->id] ?? ''));

                if ($raw === '') {
                    $lines[] = [
                        'fee_head_id' => $head->id,
                        'fee_installment_id' => $installment->id,
                        'amount_paise' => 0,
                    ];

                    continue;
                }

                try {
                    $paise = Money::toPaise($raw);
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

        $result = $saveFeeStructure->handle($actor, $year, $grade, $lines);

        unset($this->structureLines, $this->gridHeads, $this->gridTotals, $this->feeHeads, $this->installments);
        $this->loadGridInputs();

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
     * Open the modal to add a new school fee head.
     */
    public function openCreateHeadModal(): void
    {
        $this->authorize('create', FeeHead::class);

        $this->resetValidation();
        $this->editingHeadId = null;
        $this->headName = '';
        $this->headCode = '';
        $this->headAppliesTo = FeeHeadAppliesTo::All->value;
        $this->headIsOptional = false;
        $this->headSortOrder = ((int) ($this->feeHeads->max('sort_order') ?? 0)) + 1;
        $this->headIsActive = true;
        $this->showHeadModal = true;
    }

    /**
     * Open the modal to edit an existing fee head.
     */
    public function openEditHeadModal(string $headId): void
    {
        $head = FeeHead::query()->findOrFail($headId);
        $this->authorize('update', $head);

        $this->resetValidation();
        $this->editingHeadId = $head->id;
        $this->headName = $head->name;
        $this->headCode = $head->code;
        $this->headAppliesTo = $head->applies_to->value;
        $this->headIsOptional = $head->is_optional;
        $this->headSortOrder = $head->sort_order;
        $this->headIsActive = $head->is_active;
        $this->showHeadModal = true;
    }

    /**
     * Create or update a fee head from modal inputs.
     */
    public function saveHead(SaveFeeHead $saveFeeHead): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $existing = $this->editingHeadId !== null
            ? FeeHead::query()->findOrFail($this->editingHeadId)
            : null;

        $this->authorize($existing instanceof FeeHead ? 'update' : 'create', $existing ?? FeeHead::class);

        $appliesTo = FeeHeadAppliesTo::tryFrom($this->headAppliesTo);

        if (! $appliesTo instanceof FeeHeadAppliesTo) {
            throw ValidationException::withMessages([
                'headAppliesTo' => __('Choose who this fee head applies to.'),
            ]);
        }

        if (! is_numeric($this->headSortOrder)) {
            throw ValidationException::withMessages([
                'headSortOrder' => __('Sort order must be a whole number.'),
            ]);
        }

        try {
            $saveFeeHead->handle(
                actor: $actor,
                name: $this->headName,
                code: $this->headCode,
                appliesTo: $appliesTo,
                isOptional: $this->headIsOptional,
                sortOrder: (int) $this->headSortOrder,
                isActive: $this->headIsActive,
                existing: $existing,
            );
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetKey = match ($key) {
                    'name' => 'headName',
                    'code' => 'headCode',
                    'sort_order' => 'headSortOrder',
                    default => $key,
                };
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->showHeadModal = false;
        $this->editingHeadId = null;
        unset($this->feeHeads, $this->gridHeads, $this->gridTotals);
        $this->loadGridInputs();

        Flux::toast(
            variant: 'success',
            text: $existing instanceof FeeHead ? __('Fee head updated.') : __('Fee head added.'),
        );
    }

    /**
     * Toggle a fee head between active and inactive states.
     */
    public function toggleHeadActive(string $headId, SetFeeHeadActive $setFeeHeadActive): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $head = FeeHead::query()->findOrFail($headId);
        $this->authorize('update', $head);

        $updated = $setFeeHeadActive->handle($actor, $head, ! $head->is_active);

        unset($this->feeHeads, $this->gridHeads, $this->gridTotals);
        $this->loadGridInputs();

        Flux::toast(
            variant: 'success',
            text: $updated->is_active ? __('Fee head activated.') : __('Fee head deactivated.'),
        );
    }

    /**
     * Delete an unused fee head cleanly.
     */
    public function deleteHead(string $headId, DeleteFeeHead $deleteFeeHead): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $head = FeeHead::query()->findOrFail($headId);
        $this->authorize('delete', $head);

        $deleteFeeHead->handle($actor, $head);

        unset($this->feeHeads, $this->gridHeads, $this->gridTotals);
        $this->loadGridInputs();

        Flux::toast(variant: 'success', text: __('Fee head deleted.'));
    }

    /**
     * Open the modal to add a new instalment for the selected academic year.
     */
    public function openCreateInstallmentModal(): void
    {
        $this->authorize('create', FeeInstallment::class);

        $year = $this->selectedAcademicYear();

        if (! $year instanceof AcademicYear) {
            Flux::toast(variant: 'danger', text: __('Select an academic year first.'));

            return;
        }

        $this->resetValidation();
        $this->editingInstallmentId = null;
        $this->installmentName = '';
        $this->installmentDueDate = $year->starts_on->toDateString();
        $this->installmentGraceDays = 0;
        $this->installmentLateFee = '0';
        $this->installmentSortOrder = ((int) ($this->installments->max('sort_order') ?? 0)) + 1;
        $this->showInstallmentModal = true;
    }

    /**
     * Open the modal to edit an existing instalment.
     */
    public function openEditInstallmentModal(string $installmentId): void
    {
        $installment = FeeInstallment::query()->findOrFail($installmentId);
        $this->authorize('update', $installment);

        $this->resetValidation();
        $this->editingInstallmentId = $installment->id;
        $this->installmentName = $installment->name;
        $this->installmentDueDate = $installment->due_date->toDateString();
        $this->installmentGraceDays = $installment->grace_days;
        $this->installmentLateFee = Money::toRupeeInput($installment->late_fee_paise);
        $this->installmentSortOrder = $installment->sort_order;
        $this->showInstallmentModal = true;
    }

    /**
     * Create or update an academic-year instalment from modal inputs.
     */
    public function saveInstallment(SaveFeeInstallment $saveFeeInstallment): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $year = $this->selectedAcademicYear();

        if (! $year instanceof AcademicYear) {
            Flux::toast(variant: 'danger', text: __('Select an academic year first.'));

            return;
        }

        $existing = $this->editingInstallmentId !== null
            ? FeeInstallment::query()->findOrFail($this->editingInstallmentId)
            : null;

        $this->authorize($existing instanceof FeeInstallment ? 'update' : 'create', $existing ?? FeeInstallment::class);

        $lateFeeRaw = trim($this->installmentLateFee);

        try {
            $lateFeePaise = $lateFeeRaw === '' ? 0 : Money::toPaise($lateFeeRaw);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'installmentLateFee' => __('Enter a valid non-negative late fee amount (e.g. 250 or 250.50).'),
            ]);
        }

        if (! is_numeric($this->installmentGraceDays)) {
            throw ValidationException::withMessages([
                'installmentGraceDays' => __('Grace days must be a whole number.'),
            ]);
        }

        if (! is_numeric($this->installmentSortOrder)) {
            throw ValidationException::withMessages([
                'installmentSortOrder' => __('Sort order must be a whole number.'),
            ]);
        }

        try {
            $saveFeeInstallment->handle(
                actor: $actor,
                academicYear: $year,
                name: $this->installmentName,
                dueDate: $this->installmentDueDate,
                graceDays: (int) $this->installmentGraceDays,
                lateFeePaise: $lateFeePaise,
                sortOrder: (int) $this->installmentSortOrder,
                existing: $existing,
            );
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetKey = match ($key) {
                    'name' => 'installmentName',
                    'due_date' => 'installmentDueDate',
                    'grace_days' => 'installmentGraceDays',
                    'late_fee_paise' => 'installmentLateFee',
                    'sort_order' => 'installmentSortOrder',
                    default => $key,
                };
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->showInstallmentModal = false;
        $this->editingInstallmentId = null;
        unset($this->installments, $this->gridTotals);
        $this->loadGridInputs();

        Flux::toast(
            variant: 'success',
            text: $existing instanceof FeeInstallment ? __('Instalment updated.') : __('Instalment added.'),
        );
    }

    /**
     * Delete an unused instalment cleanly.
     */
    public function deleteInstallment(string $installmentId, DeleteFeeInstallment $deleteFeeInstallment): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $installment = FeeInstallment::query()->findOrFail($installmentId);
        $this->authorize('delete', $installment);

        $deleteFeeInstallment->handle($actor, $installment);

        unset($this->installments, $this->structureLines, $this->gridTotals);
        $this->loadGridInputs();

        Flux::toast(variant: 'success', text: __('Instalment deleted.'));
    }

    /**
     * Hydrate editable gridInputs strings from persisted positive fee structure lines.
     */
    private function loadGridInputs(): void
    {
        $existingMap = [];

        foreach ($this->structureLines as $line) {
            $existingMap["{$line->fee_head_id}|{$line->fee_installment_id}"] = Money::toRupeeInput($line->amount_paise);
        }

        /** @var array<string, array<string, string>> $matrix */
        $matrix = [];

        foreach ($this->gridHeads as $head) {
            $matrix[$head->id] = [];

            foreach ($this->installments as $installment) {
                $matrix[$head->id][$installment->id] = $existingMap["{$head->id}|{$installment->id}"] ?? '';
            }
        }

        $this->gridInputs = $matrix;
    }

    public function render(): View
    {
        return view('livewire.fees.setup');
    }
}
