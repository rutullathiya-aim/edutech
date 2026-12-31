<div class="flex flex-col gap-5">
    @php
        $holidays = $this->filteredHolidays;
        $canManageRows = $this->canActOnRows && ! $this->isSelectedYearClosed;
        $rowActions = $this->rowActions;
        $columnCount = $canManageRows ? 5 : 4;
    @endphp

    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <flux:heading class="text-xl">{{ __('Holidays') }}</flux:heading>

        @if ($this->academicYears->isNotEmpty())
            <div class="min-w-48">
                <flux:select
                    wire:model.live="academic_year_id"
                    :aria-label="__('Academic year')"
                    data-test="holiday-year-selector"
                >
                    @foreach ($this->academicYears as $year)
                        <flux:select.option :value="$year->id" wire:key="holiday-year-{{ $year->id }}">
                            {{ $year->name }}@if ($year->is_current) ({{ __('Current') }})@elseif ($year->isClosed()) ({{ __('Closed') }})@endif
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        @endif
    </div>

    @if ($this->isSelectedYearClosed)
        <flux:callout
            variant="warning"
            icon="lock-closed"
            :heading="__('Closed academic year')"
            :text="__('Holidays in a closed academic year are read-only and cannot be added, edited, or removed.')"
            data-test="closed-year-notice"
        />
    @endif

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
            <div class="w-full md:w-64">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search holiday...')"
                    :aria-label="__('Search holidays')"
                    icon="magnifying-glass"
                    clearable
                    data-test="holidays-search"
                />
            </div>

            <div class="w-full md:w-48">
                <flux:select wire:model.live="typeFilter" data-test="holidays-type-filter" :aria-label="__('Filter by type')">
                    <flux:select.option value="">{{ __('All types') }}</flux:select.option>
                    @foreach ($this->filterTypeOptions as $typeOption)
                        <flux:select.option :value="$typeOption['value']" wire:key="holidays-filter-type-{{ $typeOption['value'] }}">
                            {{ $typeOption['label'] }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->hasActiveFilters)
                <div class="w-full md:w-auto">
                    <flux:button wire:click="resetFilters" icon="arrow-path" class="w-full md:w-auto text-zinc-700 dark:text-zinc-300 font-normal" data-test="reset-holidays-filters">{{ __('Reset') }}</flux:button>
                </div>
            @endif

            @if ($this->canCreate && $this->selectedAcademicYear && ! $this->isSelectedYearClosed)
                <div class="w-full md:w-auto md:ml-auto">
                    <flux:button variant="primary" wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\Holidays\HolidayFormModal::OPEN_CREATE_EVENT) }}, { academicYearId: {{ \Illuminate\Support\Js::from($this->selectedAcademicYear->id) }} })" icon="plus" class="w-full md:w-auto" data-test="add-holiday-button">{{ __('Add holiday') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table class="mt-5">
            <flux:table.columns>
                <flux:table.column>{{ __('Holiday') }}</flux:table.column>
                <flux:table.column>{{ __('Date(s)') }}</flux:table.column>
                <flux:table.column>{{ __('Duration') }}</flux:table.column>
                <flux:table.column>{{ __('Type') }}</flux:table.column>
                @if ($canManageRows)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($holidays as $holiday)
                    @php($formattedHolidayDate = $holiday->formattedDateRange())
                    <flux:table.row :key="$holiday->id" data-test="holiday-row-{{ $holiday->id }}">
                        <flux:table.cell variant="strong">{{ $holiday->name }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:text class="inline-flex items-center gap-1.5">
                                <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                {{ $formattedHolidayDate }}
                            </flux:text>
                        </flux:table.cell>
                        <flux:table.cell>{{ $holiday->formattedDuration() }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge :color="$holiday->type->badgeColor()" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ $holiday->type->label() }}</flux:badge>
                        </flux:table.cell>

                        @if ($canManageRows)
                            @php($rowActionFlags = $rowActions[$holiday->id] ?? ['update' => false, 'delete' => false])
                            @php($canUpdateHoliday = $rowActionFlags['update'])
                            @php($canDeleteHoliday = $rowActionFlags['delete'])
                            <flux:table.cell align="end">
                                @if ($canUpdateHoliday || $canDeleteHoliday)
                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button
                                            size="sm"
                                            variant="ghost"
                                            icon="ellipsis-vertical"
                                            :aria-label="__('Actions for holiday :name on :date', ['name' => $holiday->name, 'date' => $formattedHolidayDate])"
                                            data-test="holiday-actions-{{ $holiday->id }}"
                                        />

                                        <flux:menu>
                                            @if ($canUpdateHoliday)
                                                <flux:menu.item
                                                    icon="pencil-square"
                                                    wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\Holidays\HolidayFormModal::OPEN_EDIT_EVENT) }}, { holidayId: {{ \Illuminate\Support\Js::from($holiday->id) }} })"
                                                    data-test="edit-holiday-{{ $holiday->id }}"
                                                >
                                                    {{ __('Edit') }}
                                                </flux:menu.item>
                                            @endif

                                            @if ($canUpdateHoliday && $canDeleteHoliday)
                                                <flux:menu.separator />
                                            @endif

                                            @if ($canDeleteHoliday)
                                                <flux:menu.item
                                                    variant="danger"
                                                    icon="trash"
                                                    wire:click="confirmDelete({{ \Illuminate\Support\Js::from($holiday->id) }})"
                                                    data-test="delete-holiday-{{ $holiday->id }}"
                                                >
                                                    {{ __('Delete') }}
                                                </flux:menu.item>
                                            @endif
                                        </flux:menu>
                                    </flux:dropdown>
                                @endif
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-holidays'" data-test="empty-holidays-row">
                        <flux:table.cell :colspan="$columnCount" align="center">
                            {{ __('No holiday found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if ($this->canManage)
        <livewire:academics.holidays.holiday-form-modal :key="'holiday-form-modal'" />
    @endif

    @if ($this->canManage && $this->selectedAcademicYear && ! $this->isSelectedYearClosed)
        <flux:modal
            name="delete-holiday-modal"
            wire:model="showDeleteModal"
            class="w-full max-w-md"
        >
            @if ($showDeleteModal)
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">
                            {{ $deletingLabel !== null ? __('Delete :holiday?', ['holiday' => $deletingLabel]) : __('Delete holiday?') }}
                        </flux:heading>
                        <flux:text class="mt-2">
                            {{ __('This will remove the holiday from the selected academic year. This cannot be undone.') }}
                        </flux:text>
                    </div>

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="delete">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button
                            variant="danger"
                            type="button"
                            wire:click="delete"
                            wire:loading.attr="disabled"
                            wire:target="delete"
                            data-test="confirm-delete-holiday-button"
                        >
                            {{ __('Delete holiday') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>
    @endif
</div>
