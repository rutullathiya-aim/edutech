<div class="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 py-4">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="space-y-1">
            <flux:heading size="xl">{{ __('Fee setup') }}</flux:heading>
            <flux:subheading>
                {{ __('Configure school fee heads, billing instalments, and annual class-wise fee amounts.') }}
            </flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:button
                :variant="$activeTab === 'structure' ? 'primary' : 'outline'"
                wire:click="setTab('structure')"
                data-test="tab-structure"
            >
                {{ __('Fee structure') }}
            </flux:button>

            <flux:button
                :variant="$activeTab === 'heads' ? 'primary' : 'outline'"
                wire:click="setTab('heads')"
                data-test="tab-heads"
            >
                {{ __('Fee heads') }}
            </flux:button>

            <flux:button
                :variant="$activeTab === 'installments' ? 'primary' : 'outline'"
                wire:click="setTab('installments')"
                data-test="tab-installments"
            >
                {{ __('Instalments') }}
            </flux:button>

            <flux:button
                :variant="$activeTab === 'concessions' ? 'primary' : 'outline'"
                wire:click="setTab('concessions')"
                data-test="tab-concessions"
            >
                {{ __('Concessions') }}
            </flux:button>
        </div>
    </div>

    @if ($errors->has('academic_year_id') || $errors->has('fee_head') || $errors->has('fee_installment') || $errors->has('lines'))
        <flux:callout
            variant="danger"
            icon="exclamation-triangle"
            :heading="$errors->first('academic_year_id') ?: $errors->first('fee_head') ?: $errors->first('fee_installment') ?: $errors->first('lines')"
            data-test="fee-setup-error-banner"
        />
    @endif

    @if ($activeTab === 'structure')
        @if ($this->academicYears->isEmpty())
            <flux:card class="p-6">
                <div class="py-10 text-center">
                    <flux:heading>{{ __('No academic years configured') }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ __('Create an academic year before configuring instalments and fee structures.') }}
                    </flux:text>
                </div>
            </flux:card>
        @else
            <flux:card class="space-y-6 p-6">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                    <div class="flex flex-wrap items-end gap-4">
                        <div class="min-w-48">
                            <flux:select
                                wire:model.live="selectedAcademicYearId"
                                :label="__('Academic year')"
                                data-test="structure-year-select"
                            >
                                @foreach ($this->academicYears as $yearOption)
                                    <flux:select.option :value="$yearOption->id" wire:key="structure-year-{{ $yearOption->id }}">
                                        {{ $yearOption->name }}@if ($yearOption->is_current) ({{ __('Current') }})@elseif ($yearOption->isClosed()) ({{ __('Closed') }})@endif
                                    </flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>

                        <div class="min-w-48">
                            <flux:select
                                wire:model.live="selectedClassId"
                                :label="__('Class')"
                                data-test="structure-class-select"
                            >
                                @foreach ($this->activeClasses as $classOption)
                                    <flux:select.option :value="$classOption->id" wire:key="structure-class-{{ $classOption->id }}">
                                        {{ $classOption->name }}
                                    </flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-4">
                        @if ($this->selectedClass() !== null && $this->installments->isNotEmpty() && $this->gridHeads->isNotEmpty())
                            <div class="text-right">
                                <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Annual total') }}</flux:text>
                                <div class="text-xl font-semibold text-zinc-900 dark:text-white" data-test="structure-grand-total">
                                    {{ \App\Support\Money::format($this->gridTotals['grand_total_paise']) }}
                                </div>
                            </div>
                        @endif

                        @if ($this->selectedAcademicYear() !== null && ! $this->isSelectedYearClosed())
                            <flux:button
                                variant="outline"
                                icon="bolt"
                                wire:click="openGenerateModal"
                                data-test="open-generate-charges-button"
                            >
                                {{ __('Generate charges') }}
                            </flux:button>
                        @endif
                    </div>
                </div>

                @if ($this->isSelectedYearClosed())
                    <flux:callout
                        variant="warning"
                        icon="lock-closed"
                        :heading="__('Closed academic year')"
                        :text="__('Fee structure and instalments in a closed academic year are read-only.')"
                        data-test="closed-year-notice"
                    />
                @endif

                @if ($this->activeClasses->isEmpty())
                    <div class="py-10 text-center">
                        <flux:heading>{{ __('No active classes available') }}</flux:heading>
                        <flux:text class="mt-1">
                            {{ __('Create classes under Academics before configuring fee amounts.') }}
                        </flux:text>
                    </div>
                @elseif ($this->installments->isEmpty())
                    <div class="space-y-3 py-10 text-center">
                        <flux:heading>{{ __('No instalments defined for :year', ['year' => $this->selectedAcademicYear()?->name ?? __('this year')]) }}</flux:heading>
                        <flux:text>
                            {{ __('Define at least one billing instalment before entering the fee structure grid.') }}
                        </flux:text>
                        <div>
                            <flux:button variant="outline" wire:click="setTab('installments')" data-test="go-to-installments-button">
                                {{ __('Configure instalments') }}
                            </flux:button>
                        </div>
                    </div>
                @elseif ($this->gridHeads->isEmpty())
                    <div class="space-y-3 py-10 text-center">
                        <flux:heading>{{ __('No active fee heads available') }}</flux:heading>
                        <flux:text>
                            {{ __('Create fee heads such as Tuition or Admission before setting amounts.') }}
                        </flux:text>
                        <div>
                            <flux:button variant="outline" wire:click="setTab('heads')" data-test="go-to-heads-button">
                                {{ __('Configure fee heads') }}
                            </flux:button>
                        </div>
                    </div>
                @else
                    <form wire:submit="saveStructure" class="space-y-4">
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[42rem] divide-y divide-zinc-200 text-sm dark:divide-zinc-700" data-test="fee-structure-grid">
                                <thead>
                                    <tr class="text-left text-xs font-semibold uppercase tracking-wide text-zinc-500">
                                        <th class="py-2 pe-4">{{ __('Fee head') }}</th>
                                        @foreach ($this->installments as $installment)
                                            <th class="px-2 py-2" wire:key="grid-col-{{ $installment->id }}">
                                                <div>{{ $installment->name }}</div>
                                                <div class="font-normal normal-case text-zinc-400">
                                                    {{ __('Due :date', ['date' => $installment->due_date->format('d/m/Y')]) }}
                                                </div>
                                            </th>
                                        @endforeach
                                        <th class="py-2 ps-4 text-right">{{ __('Head total') }}</th>
                                    </tr>
                                </thead>

                                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                    @foreach ($this->gridHeads as $head)
                                        <tr wire:key="grid-row-{{ $head->id }}" data-test="structure-row-{{ $head->id }}">
                                            <td class="py-3 pe-4 align-top">
                                                <div class="font-medium text-zinc-900 dark:text-white">{{ $head->name }}</div>
                                                <div class="text-xs text-zinc-500">
                                                    {{ $head->code }}
                                                    @if ($head->is_optional) · {{ __('Optional') }} @endif
                                                    @if ($head->applies_to === \App\Enums\FeeHeadAppliesTo::NewAdmissions) · {{ __('New admissions') }} @endif
                                                    @if (! $head->is_active) · {{ __('Inactive') }} @endif
                                                </div>
                                            </td>

                                            @foreach ($this->installments as $installment)
                                                @php
                                                    $cellField = "gridInputs.{$head->id}.{$installment->id}";
                                                @endphp
                                                <td class="px-2 py-2.5 align-top" wire:key="grid-cell-{{ $head->id }}-{{ $installment->id }}">
                                                    <flux:input
                                                        type="text"
                                                        inputmode="decimal"
                                                        wire:model.live.debounce.250ms="gridInputs.{{ $head->id }}.{{ $installment->id }}"
                                                        :disabled="$this->isSelectedYearClosed()"
                                                        placeholder="0"
                                                        aria-label="{{ $head->name }} — {{ $installment->name }}"
                                                        data-test="grid-input-{{ $head->id }}-{{ $installment->id }}"
                                                    />
                                                    @error($cellField)
                                                        <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p>
                                                    @enderror
                                                </td>
                                            @endforeach

                                            <td class="py-3 ps-4 text-right align-middle font-semibold text-zinc-900 dark:text-white" data-test="head-total-{{ $head->id }}">
                                                {{ \App\Support\Money::format($this->gridTotals['head_totals'][$head->id] ?? 0) }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>

                                <tfoot>
                                    <tr class="border-t-2 border-zinc-200 font-semibold text-zinc-900 dark:border-zinc-700 dark:text-white">
                                        <td class="py-3 pe-4">{{ __('Instalment total') }}</td>
                                        @foreach ($this->installments as $installment)
                                            <td class="px-2 py-3" data-test="installment-total-{{ $installment->id }}">
                                                {{ \App\Support\Money::format($this->gridTotals['installment_totals'][$installment->id] ?? 0) }}
                                            </td>
                                        @endforeach
                                        <td class="py-3 ps-4 text-right" data-test="grid-footer-total">
                                            {{ \App\Support\Money::format($this->gridTotals['grand_total_paise']) }}
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-3 pt-2">
                            <flux:text class="text-xs text-zinc-500">
                                {{ __('Leave blank or enter 0 where a head is not charged for an instalment. Saved amounts are copied onto student charges when generated.') }}
                            </flux:text>

                            @if (! $this->isSelectedYearClosed())
                                <flux:button
                                    type="submit"
                                    variant="primary"
                                    data-test="save-fee-structure-button"
                                >
                                    {{ __('Save fee structure') }}
                                </flux:button>
                            @endif
                        </div>
                    </form>
                @endif
            </flux:card>
        @endif
    @elseif ($activeTab === 'heads')
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div></div>

            <flux:button
                variant="primary"
                icon="plus"
                wire:click="openCreateHeadModal"
                data-test="add-fee-head-button"
            >
                {{ __('Add fee head') }}
            </flux:button>
        </div>

        <flux:card class="p-6">
            @if ($this->feeHeads->isEmpty())
                <div class="py-10 text-center">
                    <flux:heading>{{ __('No fee heads configured yet') }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ __('Create fee categories such as Tuition Fee, Admission Fee, and Transport Fee.') }}
                    </flux:text>
                </div>
            @else
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Order') }}</flux:table.column>
                        <flux:table.column>{{ __('Fee head') }}</flux:table.column>
                        <flux:table.column>{{ __('Code') }}</flux:table.column>
                        <flux:table.column>{{ __('Applies to') }}</flux:table.column>
                        <flux:table.column>{{ __('Optional') }}</flux:table.column>
                        <flux:table.column>{{ __('Status') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->feeHeads as $head)
                            <flux:table.row :key="'head-'.$head->id" data-test="fee-head-row-{{ $head->id }}">
                                <flux:table.cell>{{ $head->sort_order }}</flux:table.cell>
                                <flux:table.cell variant="strong">{{ $head->name }}</flux:table.cell>
                                <flux:table.cell class="font-mono text-xs">{{ $head->code }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge
                                        :color="$head->applies_to === \App\Enums\FeeHeadAppliesTo::NewAdmissions ? 'amber' : 'zinc'"
                                        size="sm"
                                    >
                                        {{ $head->applies_to->label() }}
                                    </flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>{{ $head->is_optional ? __('Optional') : __('Mandatory') }}</flux:table.cell>
                                <flux:table.cell>
                                    @if ($head->is_active)
                                        <flux:badge color="green" size="sm">{{ __('Active') }}</flux:badge>
                                    @else
                                        <flux:badge color="zinc" size="sm">{{ __('Inactive') }}</flux:badge>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <div class="flex items-center justify-end gap-2">
                                        <flux:button
                                            size="sm"
                                            variant="ghost"
                                            wire:click="openEditHeadModal({{ \Illuminate\Support\Js::from($head->id) }})"
                                            data-test="edit-fee-head-{{ $head->id }}"
                                        >
                                            {{ __('Edit') }}
                                        </flux:button>

                                        <flux:button
                                            size="sm"
                                            variant="outline"
                                            wire:click="toggleHeadActive({{ \Illuminate\Support\Js::from($head->id) }})"
                                            data-test="toggle-fee-head-{{ $head->id }}"
                                        >
                                            {{ $head->is_active ? __('Deactivate') : __('Activate') }}
                                        </flux:button>

                                        @if ((($head->structure_lines_count ?? 0) + ($head->fee_charges_count ?? 0) + ($head->optional_assignments_count ?? 0)) === 0)
                                            <flux:button
                                                size="sm"
                                                variant="ghost"
                                                wire:click="deleteHead({{ \Illuminate\Support\Js::from($head->id) }})"
                                                wire:confirm="{{ __('Delete fee head :name?', ['name' => $head->name]) }}"
                                                data-test="delete-fee-head-{{ $head->id }}"
                                            >
                                                {{ __('Delete') }}
                                            </flux:button>
                                        @endif
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            @endif
        </flux:card>
    @elseif ($activeTab === 'installments')
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            @if ($this->academicYears->isNotEmpty())
                <div class="min-w-48">
                    <flux:select
                        wire:model.live="selectedAcademicYearId"
                        :label="__('Academic year')"
                        data-test="installment-year-select"
                    >
                        @foreach ($this->academicYears as $yearOption)
                            <flux:select.option :value="$yearOption->id" wire:key="inst-year-{{ $yearOption->id }}">
                                {{ $yearOption->name }}@if ($yearOption->is_current) ({{ __('Current') }})@elseif ($yearOption->isClosed()) ({{ __('Closed') }})@endif
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            @endif

            @if ($this->selectedAcademicYear() !== null && ! $this->isSelectedYearClosed())
                <div class="flex flex-wrap items-center gap-2">
                    <flux:button
                        variant="outline"
                        icon="clock"
                        wire:click="openLateFeeModal"
                        data-test="open-late-fees-modal-button"
                    >
                        {{ __('Apply late fees') }}
                    </flux:button>

                    <flux:button
                        variant="primary"
                        icon="plus"
                        wire:click="openCreateInstallmentModal"
                        data-test="add-installment-button"
                    >
                        {{ __('Add instalment') }}
                    </flux:button>
                </div>
            @endif
        </div>

        @if ($this->isSelectedYearClosed())
            <flux:callout
                variant="warning"
                icon="lock-closed"
                :heading="__('Closed academic year')"
                :text="__('Instalments in a closed academic year cannot be added, edited, or removed.')"
                data-test="closed-year-notice"
            />
        @endif

        <flux:card class="p-6">
            @if ($this->academicYears->isEmpty())
                <div class="py-10 text-center">
                    <flux:heading>{{ __('No academic years configured') }}</flux:heading>
                </div>
            @elseif ($this->installments->isEmpty())
                <div class="py-10 text-center">
                    <flux:heading>{{ __('No instalments in :year yet', ['year' => $this->selectedAcademicYear()?->name ?? __('this year')]) }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ __('Add quarterly or termly due dates with strictly increasing dates within the academic year.') }}
                    </flux:text>
                </div>
            @else
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Order') }}</flux:table.column>
                        <flux:table.column>{{ __('Instalment') }}</flux:table.column>
                        <flux:table.column>{{ __('Due date') }}</flux:table.column>
                        <flux:table.column>{{ __('Period ends') }}</flux:table.column>
                        <flux:table.column>{{ __('Grace days') }}</flux:table.column>
                        <flux:table.column>{{ __('Late fee') }}</flux:table.column>
                        @if (! $this->isSelectedYearClosed())
                            <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                        @endif
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->installments as $installment)
                            @php
                                $selectedYear = $this->selectedAcademicYear();
                                $periodEnd = $selectedYear instanceof \App\Models\AcademicYear
                                    ? $installment->periodEndDate($this->installments, $selectedYear)->format('d/m/Y')
                                    : '—';
                            @endphp
                            <flux:table.row :key="'inst-'.$installment->id" data-test="installment-row-{{ $installment->id }}">
                                <flux:table.cell>{{ $installment->sort_order }}</flux:table.cell>
                                <flux:table.cell variant="strong">{{ $installment->name }}</flux:table.cell>
                                <flux:table.cell>{{ $installment->due_date->format('d/m/Y') }}</flux:table.cell>
                                <flux:table.cell>{{ $periodEnd }}</flux:table.cell>
                                <flux:table.cell>{{ $installment->grace_days }}</flux:table.cell>
                                <flux:table.cell>{{ \App\Support\Money::format($installment->late_fee_paise) }}</flux:table.cell>

                                @if (! $this->isSelectedYearClosed())
                                    <flux:table.cell align="end">
                                        <div class="flex items-center justify-end gap-2">
                                            <flux:button
                                                size="sm"
                                                variant="ghost"
                                                wire:click="openEditInstallmentModal({{ \Illuminate\Support\Js::from($installment->id) }})"
                                                data-test="edit-installment-{{ $installment->id }}"
                                            >
                                                {{ __('Edit') }}
                                            </flux:button>

                                            @if ((($installment->structure_lines_count ?? 0) + ($installment->fee_charges_count ?? 0)) === 0)
                                                <flux:button
                                                    size="sm"
                                                    variant="ghost"
                                                    wire:click="deleteInstallment({{ \Illuminate\Support\Js::from($installment->id) }})"
                                                    wire:confirm="{{ __('Delete instalment :name?', ['name' => $installment->name]) }}"
                                                    data-test="delete-installment-{{ $installment->id }}"
                                                >
                                                    {{ __('Delete') }}
                                                </flux:button>
                                            @endif
                                        </div>
                                    </flux:table.cell>
                                @endif
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            @endif
        </flux:card>
    @else
        @php
            $headNamesById = $this->feeHeads->pluck('name', 'id');
        @endphp

        <div class="flex flex-wrap items-center justify-between gap-4">
            <flux:text class="text-sm text-zinc-600 dark:text-zinc-400">
                {{ __('Configure percentage or fixed concessions per student and fee head. Deactivating a concession prevents new assignments, while students who already have it assigned continue to receive it.') }}
            </flux:text>

            <flux:button
                variant="primary"
                icon="plus"
                wire:click="openCreateConcessionModal"
                data-test="add-concession-button"
            >
                {{ __('Add concession') }}
            </flux:button>
        </div>

        <flux:card class="p-6">
            @if ($this->concessionTypes->isEmpty())
                <div class="py-10 text-center">
                    <flux:heading>{{ __('No concession rules defined yet') }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ __('Add concessions such as RTE Exemption (100%) or Sibling Discount (10%).') }}
                    </flux:text>
                </div>
            @else
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Concession') }}</flux:table.column>
                        <flux:table.column>{{ __('Type') }}</flux:table.column>
                        <flux:table.column>{{ __('Value') }}</flux:table.column>
                        <flux:table.column>{{ __('Covered fee heads') }}</flux:table.column>
                        <flux:table.column>{{ __('Status') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->concessionTypes as $concession)
                            <flux:table.row :key="'conc-'.$concession->id" data-test="concession-row-{{ $concession->id }}">
                                <flux:table.cell variant="strong">{{ $concession->name }}</flux:table.cell>
                                <flux:table.cell>{{ $concession->kind->label() }}</flux:table.cell>
                                <flux:table.cell>
                                    {{ $concession->kind === \App\Enums\ConcessionKind::Percent ? $this->formatBasisPoints($concession->value).'%' : \App\Support\Money::format($concession->value) }}
                                </flux:table.cell>
                                <flux:table.cell>
                                    <div class="flex flex-wrap gap-1">
                                        @foreach ($concession->fee_head_ids as $headId)
                                            <flux:badge size="sm" color="zinc">
                                                {{ $headNamesById->get($headId, __('Unknown')) }}
                                            </flux:badge>
                                        @endforeach
                                    </div>
                                </flux:table.cell>
                                <flux:table.cell>
                                    @if ($concession->is_active)
                                        <flux:badge color="green" size="sm">{{ __('Active') }}</flux:badge>
                                    @else
                                        <flux:badge color="zinc" size="sm">{{ __('Inactive') }}</flux:badge>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <div class="flex items-center justify-end gap-2">
                                        <flux:button
                                            size="sm"
                                            variant="ghost"
                                            wire:click="openEditConcessionModal({{ \Illuminate\Support\Js::from($concession->id) }})"
                                            data-test="edit-concession-{{ $concession->id }}"
                                        >
                                            {{ __('Edit') }}
                                        </flux:button>

                                        <flux:button
                                            size="sm"
                                            variant="outline"
                                            wire:click="toggleConcessionActive({{ \Illuminate\Support\Js::from($concession->id) }})"
                                            data-test="toggle-concession-{{ $concession->id }}"
                                        >
                                            {{ $concession->is_active ? __('Deactivate') : __('Activate') }}
                                        </flux:button>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            @endif
        </flux:card>
    @endif

    <flux:modal wire:model.self="showHeadModal" class="w-full max-w-lg">
        <form wire:submit="saveHead" class="space-y-5">
            <div>
                <flux:heading size="lg">
                    {{ $editingHeadId !== null ? __('Edit fee head') : __('Add fee head') }}
                </flux:heading>
                <flux:subheading>{{ __('Define billing heads for the school fee structure.') }}</flux:subheading>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:field class="sm:col-span-2">
                    <flux:label :required="true">{{ __('Name') }}</flux:label>
                    <flux:input type="text" wire:model="headName" maxlength="60" :placeholder="__('Tuition Fee')" data-test="head-name-input" />
                    <flux:error name="headName" />
                </flux:field>

                <flux:field>
                    <flux:label :required="true">{{ __('Code') }}</flux:label>
                    <flux:input type="text" wire:model="headCode" maxlength="10" :placeholder="__('TUI')" data-test="head-code-input" />
                    <flux:error name="headCode" />
                </flux:field>

                <flux:field>
                    <flux:label :required="true">{{ __('Sort order') }}</flux:label>
                    <flux:input type="number" min="0" max="65535" wire:model="headSortOrder" data-test="head-sort-input" />
                    <flux:error name="headSortOrder" />
                </flux:field>

                <flux:field class="sm:col-span-2">
                    <flux:label>{{ __('Applies to') }}</flux:label>
                    <flux:select wire:model="headAppliesTo" data-test="head-applies-to-select">
                        @foreach (\App\Enums\FeeHeadAppliesTo::cases() as $option)
                            <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="headAppliesTo" />
                </flux:field>

                <div class="sm:col-span-2 flex flex-wrap gap-6">
                    <flux:checkbox wire:model="headIsOptional" :label="__('Optional head (assigned per student)')" data-test="head-optional-checkbox" />
                    <flux:checkbox wire:model="headIsActive" :label="__('Active')" data-test="head-active-checkbox" />
                </div>
            </div>

            <div class="flex justify-end gap-2 pt-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showHeadModal', false)">
                    {{ __('Cancel') }}
                </flux:button>
                <flux:button type="submit" variant="primary" data-test="save-fee-head-button">
                    {{ __('Save fee head') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal wire:model.self="showInstallmentModal" class="w-full max-w-lg">
        @php
            $installmentScheduleLocked = $this->isEditingInstallmentScheduleLocked();
        @endphp

        <form wire:submit="saveInstallment" class="space-y-5">
            <div>
                <flux:heading size="lg">
                    {{ $editingInstallmentId !== null ? __('Edit instalment') : __('Add instalment') }}
                </flux:heading>
                <flux:subheading>{{ __('Instalment due dates must increase strictly in sort order inside the academic year.') }}</flux:subheading>
            </div>

            @if ($installmentScheduleLocked)
                <flux:callout
                    variant="warning"
                    icon="lock-closed"
                    :heading="__('Schedule locked')"
                    :text="__('Due date and sort order cannot be edited after student fee charges have been generated.')"
                    data-test="installment-schedule-locked-notice"
                />
            @endif

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:field class="sm:col-span-2">
                    <flux:label :required="true">{{ __('Name') }}</flux:label>
                    <flux:input type="text" wire:model="installmentName" maxlength="60" :placeholder="__('Q1 Apr–Jun')" data-test="installment-name-input" />
                    <flux:error name="installmentName" />
                </flux:field>

                <flux:field>
                    <flux:label :required="true">{{ __('Due date') }}</flux:label>
                    <x-date-picker wire:model="installmentDueDate" :disabled="$installmentScheduleLocked" required data-test="installment-due-date-input" />
                    <flux:error name="installmentDueDate" />
                </flux:field>

                <flux:field>
                    <flux:label :required="true">{{ __('Sort order') }}</flux:label>
                    <flux:input type="number" min="1" max="65535" wire:model="installmentSortOrder" :disabled="$installmentScheduleLocked" data-test="installment-sort-input" />
                    <flux:error name="installmentSortOrder" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Grace days') }}</flux:label>
                    <flux:input type="number" min="0" max="365" wire:model="installmentGraceDays" data-test="installment-grace-input" />
                    <flux:error name="installmentGraceDays" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Late fee (₹)') }}</flux:label>
                    <flux:input type="text" inputmode="decimal" wire:model="installmentLateFee" data-test="installment-late-fee-input" />
                    <flux:error name="installmentLateFee" />
                </flux:field>
            </div>

            <div class="flex justify-end gap-2 pt-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showInstallmentModal', false)">
                    {{ __('Cancel') }}
                </flux:button>
                <flux:button type="submit" variant="primary" data-test="save-installment-button">
                    {{ __('Save instalment') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal wire:model.self="showConcessionModal" class="w-full max-w-lg">
        <form wire:submit="saveConcessionType" class="space-y-5">
            <div>
                <flux:heading size="lg">
                    {{ $editingConcessionId !== null ? __('Edit concession') : __('Add concession') }}
                </flux:heading>
                <flux:subheading>{{ __('Define percentage discounts or fixed per-instalment waivers for specific fee heads.') }}</flux:subheading>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:field class="sm:col-span-2">
                    <flux:label :required="true">{{ __('Name') }}</flux:label>
                    <flux:input type="text" wire:model="concessionName" maxlength="60" :placeholder="__('RTE Exemption')" data-test="concession-name-input" />
                    <flux:error name="concessionName" />
                </flux:field>

                <flux:field>
                    <flux:label :required="true">{{ __('Discount type') }}</flux:label>
                    <flux:select wire:model.live="concessionKind" data-test="concession-kind-select">
                        @foreach (\App\Enums\ConcessionKind::cases() as $option)
                            <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="concessionKind" />
                </flux:field>

                <flux:field>
                    <flux:label :required="true">
                        {{ $concessionKind === \App\Enums\ConcessionKind::Percent->value ? __('Percentage (%)') : __('Amount per instalment (₹)') }}
                    </flux:label>
                    <flux:input
                        type="text"
                        inputmode="decimal"
                        wire:model="concessionValueInput"
                        :placeholder="$concessionKind === \App\Enums\ConcessionKind::Percent->value ? '10' : '1500'"
                        data-test="concession-value-input"
                    />
                    <flux:error name="concessionValueInput" />
                </flux:field>

                <flux:field class="sm:col-span-2">
                    <flux:label :required="true">{{ __('Applies to fee heads') }}</flux:label>
                    <div class="mt-1 grid gap-2 sm:grid-cols-2">
                        @foreach ($this->feeHeads as $headOption)
                            <flux:checkbox
                                wire:model="concessionFeeHeadIds"
                                :value="$headOption->id"
                                :label="$headOption->name.' ('.$headOption->code.')'"
                                :data-test="'concession-head-checkbox-'.$headOption->id"
                            />
                        @endforeach
                    </div>
                    <flux:error name="concessionFeeHeadIds" />
                </flux:field>

                <div class="sm:col-span-2">
                    <flux:checkbox wire:model="concessionIsActive" :label="__('Active')" data-test="concession-active-checkbox" />
                </div>
            </div>

            <div class="flex justify-end gap-2 pt-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showConcessionModal', false)">
                    {{ __('Cancel') }}
                </flux:button>
                <flux:button type="submit" variant="primary" data-test="save-concession-button">
                    {{ __('Save concession') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal wire:model.self="showGenerateModal" class="w-full max-w-lg">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Generate & sync student fee charges') }}</flux:heading>
                <flux:subheading>
                    {{ __('Academic year: :year. Creates missing charges and syncs unpaid charges; charges with payments recorded are never altered.', ['year' => $this->selectedAcademicYear()?->name ?? '—']) }}
                </flux:subheading>
            </div>

            <flux:field>
                <flux:label>{{ __('Scope') }}</flux:label>
                <flux:select wire:model.live="generateScope" data-test="generate-scope-select">
                    <flux:select.option value="all">{{ __('All classes in this academic year') }}</flux:select.option>
                    @if ($this->selectedClass() !== null)
                        <flux:select.option value="class">{{ __('Only :class', ['class' => $this->selectedClass()->name]) }}</flux:select.option>
                    @endif
                </flux:select>
            </flux:field>

            <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700" data-test="generate-preview-summary">
                @if ($previewChargesCount === 0 && $previewSkippedPaidCount === 0)
                    <flux:text>
                        {{ __('Fee charges are already in sync for this selection.') }}
                    </flux:text>
                @else
                    <dl class="grid grid-cols-2 gap-2 text-sm">
                        <dt class="text-zinc-500">{{ __('New charges') }}</dt>
                        <dd class="text-right font-semibold" data-test="preview-created-count">{{ $previewCreatedCount }}</dd>

                        <dt class="text-zinc-500">{{ __('Updated unpaid charges') }}</dt>
                        <dd class="text-right font-semibold" data-test="preview-updated-count">{{ $previewUpdatedCount }}</dd>

                        <dt class="text-zinc-500">{{ __('Reinstated cancelled charges') }}</dt>
                        <dd class="text-right font-semibold" data-test="preview-reinstated-count">{{ $previewReinstatedCount }}</dd>

                        <dt class="text-zinc-500">{{ __('Cancelled (no longer due)') }}</dt>
                        <dd class="text-right font-semibold" data-test="preview-cancelled-count">{{ $previewCancelledCount }}</dd>

                        @if ($previewSkippedPaidCount > 0)
                            <dt class="text-amber-700 dark:text-amber-400">{{ __('Skipped (paid charges untouched)') }}</dt>
                            <dd class="text-right font-semibold text-amber-700 dark:text-amber-400" data-test="preview-skipped-paid-count">{{ $previewSkippedPaidCount }}</dd>
                        @endif

                        <dt class="text-zinc-500">{{ __('Students affected') }}</dt>
                        <dd class="text-right font-semibold" data-test="preview-students-count">{{ $previewStudentsCount }}</dd>

                        <dt class="text-zinc-500">{{ __('Gross amount (created/updated)') }}</dt>
                        <dd class="text-right">{{ \App\Support\Money::format($previewGrossPaise) }}</dd>

                        <dt class="text-zinc-500">{{ __('Concessions') }}</dt>
                        <dd class="text-right">{{ \App\Support\Money::format($previewConcessionPaise) }}</dd>

                        <dt class="border-t border-zinc-200 pt-2 font-semibold dark:border-zinc-700">{{ __('Net receivable (created/updated)') }}</dt>
                        <dd class="border-t border-zinc-200 pt-2 text-right font-semibold text-zinc-900 dark:border-zinc-700 dark:text-white" data-test="preview-net-total">
                            {{ \App\Support\Money::format($previewNetPaise) }}
                        </dd>
                    </dl>
                @endif
            </div>

            <div class="flex justify-end gap-2 pt-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showGenerateModal', false)">
                    {{ __('Cancel') }}
                </flux:button>
                <flux:button
                    type="button"
                    variant="primary"
                    wire:click="confirmGenerateCharges"
                    :disabled="$previewChargesCount === 0"
                    data-test="confirm-generate-charges-button"
                >
                    {{ __('Sync charges') }}
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:card class="space-y-3 p-5" data-test="receipt-prefix-card">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <flux:heading size="md">{{ __('Receipt numbering prefix') }}</flux:heading>
                <flux:text class="text-xs text-zinc-500">
                    {{ __('Prefix shown before academic year and serial number on future receipts (e.g. SPS/2026-27/0001). Previously issued receipts keep their stored number.') }}
                </flux:text>
            </div>

            <form wire:submit="saveReceiptPrefix" class="flex items-start gap-2">
                <flux:field>
                    <flux:label :required="true">{{ __('Receipt prefix') }}</flux:label>
                    <flux:input
                        type="text"
                        wire:model="receiptPrefixInput"
                        maxlength="10"
                        placeholder="REC"
                        aria-label="{{ __('Receipt prefix') }}"
                        data-test="receipt-prefix-input"
                    />
                    <flux:error name="receiptPrefixInput" />
                </flux:field>

                <flux:button type="submit" variant="outline" data-test="save-receipt-prefix-button">
                    {{ __('Save prefix') }}
                </flux:button>
            </form>
        </div>
    </flux:card>

    <flux:modal wire:model.self="showLateFeeModal" class="w-full max-w-lg">
        <form wire:submit="confirmApplyLateFees" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Apply overdue late fees') }}</flux:heading>
                <flux:subheading>
                    {{ __('Adds one-time late fee charges to students with unpaid overdue instalments past their grace period. Safe to re-run without duplicating fines.') }}
                </flux:subheading>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:field class="sm:col-span-2">
                    <flux:label :required="true">{{ __('Late fee head') }}</flux:label>
                    <flux:select wire:model.live="lateFeeHeadId" data-test="late-fee-head-select">
                        <flux:select.option value="">{{ __('Select fee head...') }}</flux:select.option>
                        @foreach ($this->feeHeads->where('is_active', true) as $headOption)
                            <flux:select.option :value="$headOption->id">{{ $headOption->name }} ({{ $headOption->code }})</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="lateFeeHeadId" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Instalment') }}</flux:label>
                    <flux:select wire:model.live="lateFeeInstallmentId" data-test="late-fee-installment-select">
                        <flux:select.option value="">{{ __('All overdue instalments') }}</flux:select.option>
                        @foreach ($this->installments->where('late_fee_paise', '>', 0) as $instOption)
                            <flux:select.option :value="$instOption->id">
                                {{ $instOption->name }} ({{ \App\Support\Money::format($instOption->late_fee_paise) }})
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="lateFeeInstallmentId" />
                </flux:field>

                <flux:field>
                    <flux:label :required="true">{{ __('As of date') }}</flux:label>
                    <x-date-picker wire:model.live="lateFeeAsOfDate" required data-test="late-fee-as-of-input" />
                    <flux:error name="lateFeeAsOfDate" />
                </flux:field>
            </div>

            <div class="rounded-lg border border-zinc-200 p-4 text-sm dark:border-zinc-700" data-test="late-fee-preview-summary">
                <dl class="grid grid-cols-2 gap-2">
                    <dt class="text-zinc-500">{{ __('Late fees to apply') }}</dt>
                    <dd class="text-right font-semibold" data-test="late-fee-preview-count">{{ $lateFeePreviewCount }}</dd>

                    <dt class="text-zinc-500">{{ __('Students affected') }}</dt>
                    <dd class="text-right font-semibold">{{ $lateFeePreviewStudents }}</dd>

                    <dt class="text-zinc-500">{{ __('Already fined (skipped)') }}</dt>
                    <dd class="text-right">{{ $lateFeePreviewSkipped }}</dd>

                    <dt class="border-t border-zinc-200 pt-2 font-semibold dark:border-zinc-700">{{ __('Total late fee amount') }}</dt>
                    <dd class="border-t border-zinc-200 pt-2 text-right font-semibold text-zinc-900 dark:border-zinc-700 dark:text-white" data-test="late-fee-preview-total">
                        {{ \App\Support\Money::format($lateFeePreviewTotalPaise) }}
                    </dd>
                </dl>
            </div>

            <div class="flex justify-end gap-2 pt-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showLateFeeModal', false)">
                    {{ __('Cancel') }}
                </flux:button>
                <flux:button
                    type="submit"
                    variant="primary"
                    :disabled="$lateFeePreviewCount === 0"
                    data-test="confirm-apply-late-fees-button"
                >
                    {{ __('Apply late fees') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>
</div>
