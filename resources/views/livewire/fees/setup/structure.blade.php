<div class="flex flex-col gap-5">
    <flux:heading class="text-xl">{{ __('Fee structure') }}</flux:heading>

    @if ($errors->has('academic_year_id') || $errors->has('lines'))
        <flux:callout
            variant="danger"
            icon="exclamation-triangle"
            :heading="$errors->first('academic_year_id') ?: $errors->first('lines')"
            data-test="fee-setup-error-banner"
        />
    @endif

    @if ($this->academicYears->isEmpty())
        <flux:card>
            <div class="py-10 text-center">
                <flux:heading>{{ __('No academic years configured') }}</flux:heading>
                <flux:text class="mt-1">
                    {{ __('Create an academic year before configuring instalments and fee structures.') }}
                </flux:text>
            </div>
        </flux:card>
    @else
        <flux:card class="space-y-5">
            <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between flex-wrap">
                <div class="flex flex-col gap-3 md:flex-row md:items-center">
                    <div class="w-full md:w-48">
                        <flux:select wire:model.live="academic_year_id" :aria-label="__('Academic year')" data-test="structure-year-select">
                            @foreach ($this->academicYears as $yearOption)
                                <flux:select.option :value="$yearOption->id" wire:key="structure-year-{{ $yearOption->id }}">
                                    {{ $yearOption->name }}@if ($yearOption->is_current) ({{ __('Current') }})@elseif ($yearOption->isClosed()) ({{ __('Closed') }})@endif
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>

                    <div class="w-full md:w-48">
                        <flux:select wire:model.live="class_id" :aria-label="__('Class')" data-test="structure-class-select">
                            @foreach ($this->activeClasses as $classOption)
                                <flux:select.option :value="$classOption->id" wire:key="structure-class-{{ $classOption->id }}">
                                    {{ $classOption->name }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-4">
                    @if ($this->selectedClass !== null && $this->installments->isNotEmpty() && $this->gridHeads->isNotEmpty())
                        <div class="flex items-baseline gap-2">
                            <flux:text>{{ __('Annual total') }}</flux:text>
                            <span class="text-lg font-semibold text-zinc-900 dark:text-white" data-test="structure-grand-total">
                                {{ \App\Support\Money::format($this->gridTotals['grand_total_paise']) }}
                            </span>
                        </div>
                    @endif

                    @if ($this->selectedAcademicYear !== null && ! $this->isSelectedYearClosed)
                        @can('create', \App\Models\FeeCharge::class)
                            <flux:button
                                variant="outline"
                                icon="bolt"
                                wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Fees\Setup\GenerateChargesModal::OPEN_EVENT) }}, { academicYearId: {{ \Illuminate\Support\Js::from($this->selectedAcademicYear->id) }}, classId: {{ \Illuminate\Support\Js::from($this->selectedClass?->id) }} })"
                                data-test="open-generate-charges-button"
                            >
                                {{ __('Generate charges') }}
                            </flux:button>
                        @endcan
                    @endif
                </div>
            </div>

            @if ($this->isSelectedYearClosed)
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
                    <flux:heading>{{ __('No instalments defined for :year', ['year' => $this->selectedAcademicYear?->name ?? __('this year')]) }}</flux:heading>
                    <flux:text>
                        {{ __('Define at least one billing instalment before entering the fee structure grid.') }}
                    </flux:text>
                    <div>
                        <flux:button variant="outline" wire:click="$parent.setTab('installments')" data-test="go-to-installments-button">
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
                        <flux:button variant="outline" wire:click="$parent.setTab('heads')" data-test="go-to-heads-button">
                            {{ __('Configure fee heads') }}
                        </flux:button>
                    </div>
                </div>
            @else
                <form novalidate wire:submit="saveStructure" class="space-y-4">
                    <div class="overflow-x-auto" data-drag-scroll>
                        <table class="w-full min-w-[42rem] divide-y divide-zinc-200 text-sm dark:divide-zinc-700" data-test="fee-structure-grid">
                            <thead>
                                <tr class="text-left text-sm font-medium text-zinc-800 dark:text-white">
                                    <th class="py-2 pe-4">{{ __('Fee head') }}</th>
                                    @foreach ($this->installments as $installment)
                                        <th class="px-2 py-2" wire:key="grid-col-{{ $installment->id }}">
                                            <div>{{ $installment->name }}</div>
                                            <div class="text-xs font-normal text-zinc-500 dark:text-zinc-400">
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
                                            @php($cellField = "gridInputs.{$head->id}.{$installment->id}")
                                            <td class="px-2 py-2.5 align-top" wire:key="grid-cell-{{ $head->id }}-{{ $installment->id }}">
                                                <flux:input
                                                    type="text"
                                                    inputmode="decimal"
                                                    wire:model.live.debounce.250ms="{{ $cellField }}"
                                                    :disabled="$this->isSelectedYearClosed"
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
                                        <td class="px-2 py-3" wire:key="grid-total-{{ $installment->id }}" data-test="installment-total-{{ $installment->id }}">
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

                        @if (! $this->isSelectedYearClosed)
                            <flux:button type="submit" variant="primary" :loading="true" data-test="save-fee-structure-button">
                                {{ __('Save fee structure') }}
                            </flux:button>
                        @endif
                    </div>
                </form>
            @endif
        </flux:card>
    @endif

    @can('create', \App\Models\FeeCharge::class)
        <livewire:fees.setup.generate-charges-modal :key="'generate-charges-modal'" />
    @endcan
</div>
