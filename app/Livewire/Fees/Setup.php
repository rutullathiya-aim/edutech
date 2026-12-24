<?php

namespace App\Livewire\Fees;

use App\Actions\Fees\ApplyLateFees;
use App\Actions\Fees\DeleteFeeHead;
use App\Actions\Fees\DeleteFeeInstallment;
use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Fees\SaveConcessionType;
use App\Actions\Fees\SaveFeeHead;
use App\Actions\Fees\SaveFeeInstallment;
use App\Actions\Fees\SaveFeeStructure;
use App\Actions\Fees\SetConcessionTypeActive;
use App\Actions\Fees\SetFeeHeadActive;
use App\Actions\Fees\UpdateReceiptPrefix;
use App\Enums\ConcessionKind;
use App\Enums\FeeHeadAppliesTo;
use App\Models\AcademicYear;
use App\Models\ConcessionType;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeStructureLine;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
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
 * Configure school fee heads, academic-year instalments, and per-class fee structure grids.
 *
 * @property-read Collection<int, AcademicYear> $academicYears
 * @property-read AcademicYear|null $selectedAcademicYear
 * @property-read bool $isSelectedYearClosed
 * @property-read Collection<int, SchoolClass> $activeClasses
 * @property-read SchoolClass|null $selectedClass
 * @property-read Collection<int, FeeHead> $feeHeads
 * @property-read Collection<int, ConcessionType> $concessionTypes
 * @property-read Collection<int, FeeInstallment> $installments
 * @property-read Collection<int, FeeStructureLine> $structureLines
 * @property-read Collection<int, FeeHead> $gridHeads
 * @property-read array{head_totals: array<string, int>, installment_totals: array<string, int>, grand_total_paise: int} $gridTotals
 */
#[Title('Fee setup')]
class Setup extends Component
{
    #[Locked]
    public ?string $editingHeadId = null;

    #[Locked]
    public ?string $editingInstallmentId = null;

    #[Locked]
    public ?string $editingConcessionId = null;

    #[Locked]
    public int $previewChargesCount = 0;

    #[Locked]
    public int $previewCreatedCount = 0;

    #[Locked]
    public int $previewUpdatedCount = 0;

    #[Locked]
    public int $previewReinstatedCount = 0;

    #[Locked]
    public int $previewCancelledCount = 0;

    #[Locked]
    public int $previewSkippedPaidCount = 0;

    #[Locked]
    public int $previewStudentsCount = 0;

    #[Locked]
    public int $previewGrossPaise = 0;

    #[Locked]
    public int $previewConcessionPaise = 0;

    #[Locked]
    public int $previewNetPaise = 0;

    #[Locked]
    public int $lateFeePreviewCount = 0;

    #[Locked]
    public int $lateFeePreviewStudents = 0;

    #[Locked]
    public int $lateFeePreviewTotalPaise = 0;

    #[Locked]
    public int $lateFeePreviewSkipped = 0;

    public string $activeTab = 'structure';

    public string $selectedAcademicYearId = '';

    public string $selectedClassId = '';

    /**
     * Editable rupee input values keyed by [fee_head_id][fee_installment_id].
     *
     * @var array<string, array<string, string>>
     */
    public array $gridInputs = [];

    public string $headName = '';

    public string $headCode = '';

    public string $headAppliesTo = FeeHeadAppliesTo::All->value;

    public bool $headIsOptional = false;

    public int|string $headSortOrder = 1;

    public bool $headIsActive = true;

    public string $installmentName = '';

    public string $installmentDueDate = '';

    public int|string $installmentGraceDays = 0;

    public string $installmentLateFee = '0';

    public int|string $installmentSortOrder = 1;

    public string $concessionName = '';

    public string $concessionKind = ConcessionKind::Percent->value;

    public string $concessionValueInput = '';

    /**
     * Fee head ULIDs covered by the concession form.
     *
     * @var list<string>
     */
    public array $concessionFeeHeadIds = [];

    public bool $concessionIsActive = true;

    public string $generateScope = 'all';

    public string $receiptPrefixInput = 'REC';

    public string $lateFeeHeadId = '';

    public string $lateFeeInstallmentId = '';

    public string $lateFeeAsOfDate = '';

    public bool $showHeadModal = false;

    public bool $showInstallmentModal = false;

    public bool $showConcessionModal = false;

    public bool $showGenerateModal = false;

    public bool $showLateFeeModal = false;

    /**
     * Re-authorize Fee setup access on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeHead::class);
    }

    /**
     * Authorize Fee setup access and initialize default year, class, and structure grid inputs.
     */
    public function mount(): void
    {
        $school = CurrentSchool::getOrFail();
        $this->receiptPrefixInput = $school->receiptPrefix();
        $this->lateFeeAsOfDate = $school->today()->toDateString();

        $defaultYear = $this->academicYears->firstWhere('is_current', true) ?? $this->academicYears->first();
        $this->selectedAcademicYearId = $defaultYear instanceof AcademicYear ? $defaultYear->id : '';

        $defaultClass = $this->activeClasses->first();
        $this->selectedClassId = $defaultClass instanceof SchoolClass ? $defaultClass->id : '';

        $this->loadGridInputs();
    }

    /**
     * Keep activeTab restricted to supported Fee setup tabs when bound directly.
     */
    public function updatedActiveTab(): void
    {
        if (! in_array($this->activeTab, ['structure', 'heads', 'installments', 'concessions'], true)) {
            $this->activeTab = 'structure';
        }
    }

    /**
     * Reload instalments and class grid inputs when changing academic year.
     */
    public function updatedSelectedAcademicYearId(): void
    {
        $this->resetValidation();
        unset(
            $this->selectedAcademicYear,
            $this->isSelectedYearClosed,
            $this->installments,
            $this->structureLines,
            $this->gridHeads,
            $this->gridTotals,
        );
        $this->loadGridInputs();
    }

    /**
     * Reload class grid inputs when switching the selected class.
     */
    public function updatedSelectedClassId(): void
    {
        $this->resetValidation();
        unset($this->selectedClass, $this->structureLines, $this->gridHeads, $this->gridTotals);
        $this->loadGridInputs();
    }

    /**
     * Recompute the generation preview when toggling between all classes and the selected class.
     */
    public function updatedGenerateScope(GenerateFeeCharges $generateFeeCharges): void
    {
        if (! in_array($this->generateScope, ['all', 'class'], true)) {
            $this->generateScope = 'all';
        }

        if ($this->showGenerateModal) {
            $this->refreshGeneratePreview($generateFeeCharges);
        }
    }

    /**
     * Recompute overdue late-fee counts when changing the target fee head.
     */
    public function updatedLateFeeHeadId(ApplyLateFees $applyLateFees): void
    {
        if ($this->showLateFeeModal) {
            $this->refreshLateFeePreview($applyLateFees);
        }
    }

    /**
     * Recompute overdue late-fee preview when switching target instalment filter.
     */
    public function updatedLateFeeInstallmentId(ApplyLateFees $applyLateFees): void
    {
        if ($this->showLateFeeModal) {
            $this->refreshLateFeePreview($applyLateFees);
        }
    }

    /**
     * Recompute overdue late-fee preview when editing the as-of date.
     */
    public function updatedLateFeeAsOfDate(ApplyLateFees $applyLateFees): void
    {
        if ($this->showLateFeeModal) {
            $this->refreshLateFeePreview($applyLateFees);
        }
    }

    /**
     * Switch cleanly between Fee structure, Fee heads, Instalments, and Concessions tabs.
     */
    public function setTab(mixed $tab = 'structure'): void
    {
        $this->activeTab = is_string($tab) && in_array($tab, ['structure', 'heads', 'installments', 'concessions'], true)
            ? $tab
            : 'structure';
        $this->resetValidation();
    }

    /**
     * Persist the edited fee head × instalment amount grid for the selected class and academic year.
     */
    public function saveStructure(SaveFeeStructure $saveFeeStructure): void
    {
        $this->authorize('create', FeeStructureLine::class);

        $year = $this->selectedAcademicYear();
        $schoolClass = $this->selectedClass();

        if (! $year instanceof AcademicYear || ! $schoolClass instanceof SchoolClass) {
            Flux::toast(variant: 'danger', text: __('Select an academic year and class first.'));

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

        $result = $saveFeeStructure->handle($actor, $year, $schoolClass, $lines);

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
    public function openEditHeadModal(mixed $headId): void
    {
        $head = $this->findSchoolHeadOrFail($headId);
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
            ? $this->findSchoolHeadOrFail($this->editingHeadId)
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
    public function toggleHeadActive(mixed $headId, SetFeeHeadActive $setFeeHeadActive): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $head = $this->findSchoolHeadOrFail($headId);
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
    public function deleteHead(mixed $headId, DeleteFeeHead $deleteFeeHead): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $head = $this->findSchoolHeadOrFail($headId);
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
    public function openEditInstallmentModal(mixed $installmentId): void
    {
        $installment = $this->findSchoolInstallmentOrFail($installmentId);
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
            ? $this->findSchoolInstallmentOrFail($this->editingInstallmentId)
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
    public function deleteInstallment(mixed $installmentId, DeleteFeeInstallment $deleteFeeInstallment): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $installment = $this->findSchoolInstallmentOrFail($installmentId);
        $this->authorize('delete', $installment);

        $deleteFeeInstallment->handle($actor, $installment);

        unset($this->installments, $this->structureLines, $this->gridTotals);
        $this->loadGridInputs();

        Flux::toast(variant: 'success', text: __('Instalment deleted.'));
    }

    /**
     * Open the modal to create a new concession rule.
     */
    public function openCreateConcessionModal(): void
    {
        $this->authorize('create', ConcessionType::class);

        $this->resetValidation();
        $this->editingConcessionId = null;
        $this->concessionName = '';
        $this->concessionKind = ConcessionKind::Percent->value;
        $this->concessionValueInput = '';
        $this->concessionFeeHeadIds = [];
        $this->concessionIsActive = true;
        $this->showConcessionModal = true;
    }

    /**
     * Open the modal to edit an existing concession rule.
     */
    public function openEditConcessionModal(mixed $concessionTypeId): void
    {
        $concession = $this->findSchoolConcessionOrFail($concessionTypeId);
        $this->authorize('update', $concession);

        $this->resetValidation();
        $this->editingConcessionId = $concession->id;
        $this->concessionName = $concession->name;
        $this->concessionKind = $concession->kind->value;
        $this->concessionValueInput = $concession->kind === ConcessionKind::Percent
            ? $this->formatBasisPoints($concession->value)
            : Money::toRupeeInput($concession->value);
        $this->concessionFeeHeadIds = $concession->fee_head_ids;
        $this->concessionIsActive = $concession->is_active;
        $this->showConcessionModal = true;
    }

    /**
     * Persist a new or edited concession type from modal inputs.
     */
    public function saveConcessionType(SaveConcessionType $saveConcessionType): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $existing = $this->editingConcessionId !== null
            ? $this->findSchoolConcessionOrFail($this->editingConcessionId)
            : null;

        $this->authorize($existing instanceof ConcessionType ? 'update' : 'create', $existing ?? ConcessionType::class);

        $kind = ConcessionKind::tryFrom($this->concessionKind) ?? ConcessionKind::Percent;
        $rawValue = trim($this->concessionValueInput);

        if ($kind === ConcessionKind::Percent) {
            try {
                $value = $this->parseBasisPointsInput($rawValue);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([
                    'concessionValueInput' => __('Enter a percentage between 0.01 and 100 (up to 2 decimal places).'),
                ]);
            }
        } else {
            try {
                $value = Money::toPaise($rawValue);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([
                    'concessionValueInput' => __('Enter a valid rupee amount (e.g. 500 or 500.50).'),
                ]);
            }
        }

        try {
            $saveConcessionType->handle(
                actor: $actor,
                name: $this->concessionName,
                kind: $kind,
                value: $value,
                feeHeadIds: array_map('strval', $this->concessionFeeHeadIds),
                isActive: $this->concessionIsActive,
                existing: $existing,
            );
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetKey = match ($key) {
                    'name' => 'concessionName',
                    'kind' => 'concessionKind',
                    'value' => 'concessionValueInput',
                    'fee_head_ids' => 'concessionFeeHeadIds',
                    default => $key,
                };
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->showConcessionModal = false;
        $this->editingConcessionId = null;
        unset($this->concessionTypes);

        Flux::toast(
            variant: 'success',
            text: $existing instanceof ConcessionType ? __('Concession updated.') : __('Concession created.'),
        );
    }

    /**
     * Toggle a concession type between active and inactive states.
     */
    public function toggleConcessionActive(mixed $concessionTypeId, SetConcessionTypeActive $setConcessionTypeActive): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $concession = $this->findSchoolConcessionOrFail($concessionTypeId);
        $this->authorize('update', $concession);

        $updated = $setConcessionTypeActive->handle($actor, $concession, ! $concession->is_active);
        unset($this->concessionTypes);

        Flux::toast(
            variant: 'success',
            text: $updated->is_active ? __('Concession activated.') : __('Concession deactivated.'),
        );
    }

    /**
     * Preview pending charges for the selected academic year and open confirmation modal.
     */
    public function openGenerateModal(GenerateFeeCharges $generateFeeCharges): void
    {
        $this->authorize('create', FeeCharge::class);

        $year = $this->selectedAcademicYear();

        if (! $year instanceof AcademicYear) {
            Flux::toast(variant: 'danger', text: __('Select an academic year first.'));

            return;
        }

        $this->resetValidation();
        $this->generateScope = 'all';
        $this->refreshGeneratePreview($generateFeeCharges);
        $this->showGenerateModal = true;
    }

    /**
     * Execute idempotent charge generation for the selected year and scope after user confirmation.
     */
    public function confirmGenerateCharges(GenerateFeeCharges $generateFeeCharges): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('create', FeeCharge::class);

        $year = $this->selectedAcademicYear();

        if (! $year instanceof AcademicYear) {
            Flux::toast(variant: 'danger', text: __('Select an academic year first.'));

            return;
        }

        $schoolClass = $this->generateScope === 'class' ? $this->selectedClass() : null;
        $result = $generateFeeCharges->handle($actor, $year, $schoolClass);

        $this->showGenerateModal = false;
        unset($this->installments, $this->feeHeads);

        if (! $result->hasChanges()) {
            Flux::toast(
                variant: $result->chargesSkippedPaid > 0 ? 'warning' : null,
                text: $result->chargesSkippedPaid > 0
                    ? __('No unpaid charges changed; :count paid charge(s) were left untouched.', ['count' => $result->chargesSkippedPaid])
                    : __('Fee charges are already in sync — no changes needed.'),
            );

            return;
        }

        Flux::toast(
            variant: 'success',
            text: __('Synced charges (:summary) for :students students.', [
                'summary' => $result->summaryText(includeSkippedPaid: true),
                'students' => $result->studentsAffected,
            ]),
        );
    }

    /**
     * Update the school's custom receipt numbering prefix.
     */
    public function saveReceiptPrefix(UpdateReceiptPrefix $updateReceiptPrefix): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('create', FeeHead::class);

        try {
            $updated = $updateReceiptPrefix->handle($actor, $this->receiptPrefixInput);
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetKey = $key === 'receipt_prefix' ? 'receiptPrefixInput' : $key;
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->receiptPrefixInput = $updated->receiptPrefix();

        Flux::toast(
            variant: 'success',
            text: __('Receipt numbering prefix saved (:prefix). New receipts will use this prefix.', ['prefix' => $this->receiptPrefixInput]),
        );
    }

    /**
     * Open the modal to preview and apply overdue late fees for the selected academic year.
     */
    public function openLateFeeModal(ApplyLateFees $applyLateFees): void
    {
        $this->authorize('create', FeeCharge::class);

        $year = $this->selectedAcademicYear();

        if (! $year instanceof AcademicYear) {
            Flux::toast(variant: 'danger', text: __('Select an academic year first.'));

            return;
        }

        $this->resetValidation();
        $activeHeads = $this->feeHeads->filter(static fn (FeeHead $head): bool => $head->is_active)->values();
        $defaultHead = $activeHeads->first(static fn (FeeHead $head): bool => str_contains(mb_strtoupper($head->code), 'LATE') || str_contains(mb_strtolower($head->name), 'late'))
            ?? $activeHeads->first();

        $this->lateFeeHeadId = $defaultHead instanceof FeeHead ? $defaultHead->id : '';
        $this->lateFeeInstallmentId = '';
        $this->lateFeeAsOfDate = CurrentSchool::getOrFail()->today()->toDateString();
        $this->refreshLateFeePreview($applyLateFees);
        $this->showLateFeeModal = true;
    }

    /**
     * Apply overdue late fees manually for all matching students after confirmation.
     */
    public function confirmApplyLateFees(ApplyLateFees $applyLateFees): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('create', FeeCharge::class);

        $year = $this->selectedAcademicYear();

        if (! $year instanceof AcademicYear) {
            Flux::toast(variant: 'danger', text: __('Select an academic year first.'));

            return;
        }

        if ($this->lateFeeHeadId === '') {
            throw ValidationException::withMessages([
                'lateFeeHeadId' => __('Select a fee head for recording late fee charges.'),
            ]);
        }

        $head = $this->findSchoolHeadOrFail($this->lateFeeHeadId);

        $installment = $this->lateFeeInstallmentId !== ''
            ? $this->findSchoolInstallmentOrFail($this->lateFeeInstallmentId)
            : null;

        try {
            $result = $applyLateFees->handle($actor, $year, $this->lateFeeAsOfDate, $head, $installment);
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetKey = match ($key) {
                    'fee_head_id' => 'lateFeeHeadId',
                    'fee_installment_id' => 'lateFeeInstallmentId',
                    'as_of_date' => 'lateFeeAsOfDate',
                    default => $key,
                };
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->showLateFeeModal = false;

        if ($result->chargesCreated === 0) {
            Flux::toast(text: __('No new late fees applied.'));

            return;
        }

        Flux::toast(
            variant: 'success',
            text: __('Applied :count late fee charges (:total) for :students students.', [
                'count' => $result->chargesCreated,
                'total' => Money::format($result->totalAmountPaise),
                'students' => $result->studentsAffected,
            ]),
        );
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
    #[Computed]
    public function selectedAcademicYear(): ?AcademicYear
    {
        if ($this->selectedAcademicYearId === '' || ! Str::isUlid($this->selectedAcademicYearId)) {
            return null;
        }

        return $this->academicYears->firstWhere('id', $this->selectedAcademicYearId);
    }

    /**
     * Determine whether the selected academic year is closed.
     */
    #[Computed]
    public function isSelectedYearClosed(): bool
    {
        return $this->selectedAcademicYear()?->isClosed() ?? false;
    }

    /**
     * Load all active classes ordered by sort_order.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function activeClasses(): Collection
    {
        return SchoolClass::query()
            ->active()
            ->ordered()
            ->get();
    }

    /**
     * Get the currently selected class, if valid.
     */
    #[Computed]
    public function selectedClass(): ?SchoolClass
    {
        if ($this->selectedClassId === '' || ! Str::isUlid($this->selectedClassId)) {
            return null;
        }

        return $this->activeClasses->firstWhere('id', $this->selectedClassId);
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
            ->withCount(['structureLines', 'feeCharges', 'optionalAssignments'])
            ->ordered()
            ->get();
    }

    /**
     * Load all concession types configured for the school.
     *
     * @return Collection<int, ConcessionType>
     */
    #[Computed]
    public function concessionTypes(): Collection
    {
        return ConcessionType::query()
            ->orderBy('name')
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
            ->withCount(['structureLines', 'feeCharges'])
            ->ordered()
            ->get();
    }

    /**
     * Load existing fee structure lines for the selected academic year and class.
     *
     * @return Collection<int, FeeStructureLine>
     */
    #[Computed]
    public function structureLines(): Collection
    {
        $year = $this->selectedAcademicYear();
        $schoolClass = $this->selectedClass();

        if (! $year instanceof AcademicYear || ! $schoolClass instanceof SchoolClass) {
            return new Collection;
        }

        return FeeStructureLine::query()
            ->where('academic_year_id', $year->id)
            ->where('class_id', $schoolClass->id)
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
     * Determine whether the instalment currently open in the edit modal already has fee charges.
     */
    public function isEditingInstallmentScheduleLocked(): bool
    {
        if ($this->editingInstallmentId === null) {
            return false;
        }

        $installment = $this->installments->firstWhere('id', $this->editingInstallmentId);

        return $installment instanceof FeeInstallment && (($installment->fee_charges_count ?? 0) > 0);
    }

    /**
     * Format basis points (100 = 1%) cleanly as an integer or minimal decimal string.
     */
    public function formatBasisPoints(int $basisPoints): string
    {
        $whole = intdiv($basisPoints, 100);
        $remainder = $basisPoints % 100;

        if ($remainder === 0) {
            return (string) $whole;
        }

        $fraction = rtrim(sprintf('%02d', $remainder), '0');

        return "{$whole}.{$fraction}";
    }

    /**
     * Render the fee setup screen.
     */
    public function render(): View
    {
        return view('livewire.fees.setup');
    }

    /**
     * Compute live preview totals from GenerateFeeCharges without writing rows.
     */
    private function refreshGeneratePreview(GenerateFeeCharges $generateFeeCharges): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $year = $this->selectedAcademicYear();

        if (! $year instanceof AcademicYear) {
            return;
        }

        $schoolClass = $this->generateScope === 'class' ? $this->selectedClass() : null;
        $result = $generateFeeCharges->preview($actor, $year, $schoolClass);

        $this->previewCreatedCount = $result->chargesCreated;
        $this->previewUpdatedCount = $result->chargesUpdated;
        $this->previewReinstatedCount = $result->chargesReinstated;
        $this->previewCancelledCount = $result->chargesCancelled;
        $this->previewSkippedPaidCount = $result->chargesSkippedPaid;
        $this->previewChargesCount = $result->chargesCreated + $result->chargesUpdated + $result->chargesReinstated + $result->chargesCancelled;
        $this->previewStudentsCount = $result->studentsAffected;
        $this->previewGrossPaise = $result->grossAmountPaise;
        $this->previewConcessionPaise = $result->concessionAmountPaise;
        $this->previewNetPaise = $result->netAmountPaise;
    }

    /**
     * Preview late-fee totals safely without committing changes.
     */
    private function refreshLateFeePreview(ApplyLateFees $applyLateFees): void
    {
        $actor = auth()->user();
        $year = $this->selectedAcademicYear();
        $head = $this->lateFeeHeadId !== '' ? $this->feeHeads->firstWhere('id', $this->lateFeeHeadId) : null;

        if (! $actor instanceof User || ! $year instanceof AcademicYear || ! $head instanceof FeeHead) {
            $this->lateFeePreviewCount = 0;
            $this->lateFeePreviewStudents = 0;
            $this->lateFeePreviewTotalPaise = 0;
            $this->lateFeePreviewSkipped = 0;

            return;
        }

        $installment = $this->lateFeeInstallmentId !== ''
            ? $this->installments->firstWhere('id', $this->lateFeeInstallmentId)
            : null;

        try {
            $result = $applyLateFees->preview($actor, $year, $this->lateFeeAsOfDate, $head, $installment);
            $this->resetValidation('lateFeeAsOfDate');
        } catch (ValidationException $exception) {
            $this->lateFeePreviewCount = 0;
            $this->lateFeePreviewStudents = 0;
            $this->lateFeePreviewTotalPaise = 0;
            $this->lateFeePreviewSkipped = 0;

            $asOfErrors = $exception->errors()['as_of_date'] ?? null;

            if (is_array($asOfErrors) && $asOfErrors !== []) {
                $this->addError('lateFeeAsOfDate', (string) $asOfErrors[0]);
            }

            return;
        }

        $this->lateFeePreviewCount = $result->chargesCreated;
        $this->lateFeePreviewStudents = $result->studentsAffected;
        $this->lateFeePreviewTotalPaise = $result->totalAmountPaise;
        $this->lateFeePreviewSkipped = $result->skippedExistingCount;
    }

    /**
     * Parse a percentage string ("10" or "12.5") into integer basis points without floating-point math.
     */
    private function parseBasisPointsInput(string $raw): int
    {
        $normalized = trim(str_replace('%', '', $raw));

        if ($normalized === '' || preg_match('/^\d+(?:\.\d{1,2})?$/', $normalized) !== 1) {
            throw new InvalidArgumentException('Percentage must have at most 2 decimal places.');
        }

        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '');

        if (strlen($whole) > 6) {
            throw new InvalidArgumentException('Percentage value is too large.');
        }

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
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

    /**
     * Resolve a school-scoped fee head or fail with 404.
     *
     * @throws ModelNotFoundException<FeeHead>
     */
    private function findSchoolHeadOrFail(mixed $headId): FeeHead
    {
        if (! is_string($headId) || ! Str::isUlid($headId)) {
            throw (new ModelNotFoundException)->setModel(FeeHead::class, [$headId]);
        }

        return FeeHead::query()->findOrFail($headId);
    }

    /**
     * Resolve a school-scoped fee instalment or fail with 404.
     *
     * @throws ModelNotFoundException<FeeInstallment>
     */
    private function findSchoolInstallmentOrFail(mixed $installmentId): FeeInstallment
    {
        if (! is_string($installmentId) || ! Str::isUlid($installmentId)) {
            throw (new ModelNotFoundException)->setModel(FeeInstallment::class, [$installmentId]);
        }

        return FeeInstallment::query()->findOrFail($installmentId);
    }

    /**
     * Resolve a school-scoped concession type or fail with 404.
     *
     * @throws ModelNotFoundException<ConcessionType>
     */
    private function findSchoolConcessionOrFail(mixed $concessionTypeId): ConcessionType
    {
        if (! is_string($concessionTypeId) || ! Str::isUlid($concessionTypeId)) {
            throw (new ModelNotFoundException)->setModel(ConcessionType::class, [$concessionTypeId]);
        }

        return ConcessionType::query()->findOrFail($concessionTypeId);
    }
}
