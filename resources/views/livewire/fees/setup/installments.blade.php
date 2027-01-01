<div class="flex flex-col gap-5">
    <flux:heading class="text-xl">{{ __('Instalments') }}</flux:heading>

    @if ($this->isSelectedYearClosed)
        <flux:callout
            variant="warning"
            icon="lock-closed"
            :heading="__('Closed academic year')"
            :text="__('Instalments in a closed academic year cannot be added, edited, or removed.')"
            data-test="closed-year-notice"
        />
    @endif

    <flux:card>
        @if ($this->academicYears->isNotEmpty())
            <div class="mb-5 flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
                <div class="w-full md:w-48">
                    <flux:select wire:model.live="academic_year_id" :aria-label="__('Academic year')" data-test="installment-year-select">
                        @foreach ($this->academicYears as $yearOption)
                            <flux:select.option :value="$yearOption->id" wire:key="inst-year-{{ $yearOption->id }}">
                                {{ $yearOption->name }}@if ($yearOption->is_current) ({{ __('Current') }})@elseif ($yearOption->isClosed()) ({{ __('Closed') }})@endif
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                @if ($this->selectedAcademicYear !== null && ! $this->isSelectedYearClosed)
                    @php($yearIdJs = \Illuminate\Support\Js::from($this->selectedAcademicYear->id))
                    <div class="flex w-full flex-col gap-3 md:ml-auto md:w-auto md:flex-row md:items-center">
                        @can('create', \App\Models\FeeCharge::class)
                            <flux:button
                                variant="outline"
                                icon="clock"
                                class="w-full md:w-auto"
                                wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Fees\Setup\ApplyLateFeesModal::OPEN_EVENT) }}, { academicYearId: {{ $yearIdJs }} })"
                                data-test="open-late-fees-modal-button"
                            >
                                {{ __('Apply late fees') }}
                            </flux:button>
                        @endcan

                        <flux:button
                            variant="primary"
                            icon="plus"
                            class="w-full md:w-auto"
                            wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Fees\Setup\InstallmentFormModal::OPEN_CREATE_EVENT) }}, { academicYearId: {{ $yearIdJs }} })"
                            data-test="add-installment-button"
                        >
                            {{ __('Add instalment') }}
                        </flux:button>
                    </div>
                @endif
            </div>
        @endif

        @if ($this->academicYears->isEmpty())
            <div class="py-10 text-center">
                <flux:heading>{{ __('No academic years configured') }}</flux:heading>
            </div>
        @elseif ($this->installments->isEmpty())
            <div class="py-10 text-center">
                <flux:heading>{{ __('No instalments in :year yet', ['year' => $this->selectedAcademicYear?->name ?? __('this year')]) }}</flux:heading>
                <flux:text class="mt-1">
                    {{ __('Add quarterly or termly due dates with strictly increasing dates within the academic year.') }}
                </flux:text>
            </div>
        @else
            @php($selectedYear = $this->selectedAcademicYear)
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Order') }}</flux:table.column>
                    <flux:table.column>{{ __('Instalment') }}</flux:table.column>
                    <flux:table.column>{{ __('Due date') }}</flux:table.column>
                    <flux:table.column>{{ __('Period ends') }}</flux:table.column>
                    <flux:table.column>{{ __('Grace days') }}</flux:table.column>
                    <flux:table.column>{{ __('Late fee') }}</flux:table.column>
                    @if (! $this->isSelectedYearClosed)
                        <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                    @endif
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->installments as $installment)
                        <flux:table.row :key="'inst-'.$installment->id" data-test="installment-row-{{ $installment->id }}">
                            <flux:table.cell>{{ $installment->sort_order }}</flux:table.cell>
                            <flux:table.cell variant="strong">{{ $installment->name }}</flux:table.cell>
                            <flux:table.cell>
                                <flux:text class="inline-flex items-center gap-1.5">
                                    <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                    {{ $installment->due_date->format('d/m/Y') }}
                                </flux:text>
                            </flux:table.cell>
                            <flux:table.cell>
                                <flux:text class="inline-flex items-center gap-1.5">
                                    <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                    {{ $installment->periodEndDate($this->installments, $selectedYear)->format('d/m/Y') }}
                                </flux:text>
                            </flux:table.cell>
                            <flux:table.cell>{{ $installment->grace_days }}</flux:table.cell>
                            <flux:table.cell>
                                @if ($installment->chargesLateFee())
                                    {{ \App\Support\Money::format($installment->late_fee_paise) }}
                                    <flux:text size="sm" class="inline">
                                        {{ match ($installment->late_fee_mode) {
                                            \App\Enums\LateFeeMode::Flat => '',
                                            \App\Enums\LateFeeMode::PerDay => __('per day'),
                                            \App\Enums\LateFeeMode::PerMonth => __('per month'),
                                        } }}
                                        @if ($installment->late_fee_cap_paise !== null)
                                            · {{ __('max :amount', ['amount' => \App\Support\Money::format($installment->late_fee_cap_paise)]) }}
                                        @endif
                                    </flux:text>
                                @else
                                    {{ \App\Support\Money::format(0) }}
                                @endif
                            </flux:table.cell>

                            @if (! $this->isSelectedYearClosed)
                                <flux:table.cell align="end">
                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button
                                            size="sm"
                                            variant="ghost"
                                            icon="ellipsis-vertical"
                                            :aria-label="__('Actions for instalment :name', ['name' => $installment->name])"
                                            data-test="installment-actions-{{ $installment->id }}"
                                        />

                                        <flux:menu>
                                            <flux:menu.item
                                                icon="pencil-square"
                                                wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Fees\Setup\InstallmentFormModal::OPEN_EDIT_EVENT) }}, { installmentId: {{ \Illuminate\Support\Js::from($installment->id) }} })"
                                                data-test="edit-installment-{{ $installment->id }}"
                                            >
                                                {{ __('Edit') }}
                                            </flux:menu.item>

                                            @if (($installment->structure_lines_count + $installment->fee_charges_count) === 0)
                                                <flux:menu.separator />

                                                <flux:menu.item
                                                    variant="danger"
                                                    icon="trash"
                                                    wire:click="confirmDelete({{ \Illuminate\Support\Js::from($installment->id) }})"
                                                    data-test="delete-installment-{{ $installment->id }}"
                                                >
                                                    {{ __('Delete') }}
                                                </flux:menu.item>
                                            @endif
                                        </flux:menu>
                                    </flux:dropdown>
                                </flux:table.cell>
                            @endif
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </flux:card>

    <livewire:fees.setup.installment-form-modal :key="'installment-form-modal'" />

    @can('create', \App\Models\FeeCharge::class)
        <livewire:fees.setup.apply-late-fees-modal :key="'apply-late-fees-modal'" />
    @endcan

    <flux:modal name="delete-installment-modal" wire:model="showDeleteModal" class="w-full max-w-md">
        @if ($showDeleteModal)
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Delete :name?', ['name' => $deletingLabel ?? __('instalment')]) }}</flux:heading>
                    <flux:text class="mt-2">{{ __('This instalment has no fee amounts or charges yet. Deleting it cannot be undone.') }}</flux:text>
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="delete">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="danger" type="button" wire:click="delete" :loading="true" data-test="confirm-delete-installment-button">
                        {{ __('Delete instalment') }}
                    </flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>
