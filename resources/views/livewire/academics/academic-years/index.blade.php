<div class="flex flex-col gap-5">
    @php
        $academicYears = $this->filteredAcademicYears;
        $canActOnRows = $this->canActOnRows;
        $rowActions = $this->rowActions;
        $sortState = $this->sortState;
        $currentSortBy = $sortState['column'];
        $currentSortDirection = $sortState['direction'];
        $columnCount = $canActOnRows ? 5 : 4;
    @endphp

    <flux:heading class="text-xl">{{ __('Academic years') }}</flux:heading>

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
            <div class="w-full md:w-64">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search academic year...')"
                    :aria-label="__('Search academic years')"
                    icon="magnifying-glass"
                    clearable
                    data-test="academic-years-search"
                />
            </div>

            <div class="w-full md:w-48">
                <flux:select wire:model.live="statusFilter" data-test="academic-years-status-filter" :aria-label="__('Filter by status')">
                    <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                    @foreach ($this->filterStatusOptions as $statusOption)
                        <flux:select.option :value="$statusOption['value']" wire:key="academic-years-filter-status-{{ $statusOption['value'] }}">
                            {{ $statusOption['label'] }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->hasActiveFilters)
                <div class="w-full md:w-auto">
                    <flux:button wire:click="resetFilters" icon="arrow-path" class="w-full md:w-auto text-zinc-700 dark:text-zinc-300 font-normal" data-test="reset-academic-years-filters">{{ __('Reset') }}</flux:button>
                </div>
            @endif

            @if ($this->canCreate)
                <div class="w-full md:w-auto md:ml-auto">
                    <flux:button variant="primary" wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\AcademicYears\AcademicYearFormModal::OPEN_CREATE_EVENT) }})" icon="plus" class="w-full md:w-auto" data-test="add-academic-year-button">{{ __('Add academic year') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table class="mt-5">
            <flux:table.columns>
                <flux:table.column
                    sortable
                    :sorted="$currentSortBy === 'name'"
                    :direction="$currentSortDirection"
                    :aria-sort="$currentSortBy === 'name' ? ($currentSortDirection === 'asc' ? 'ascending' : 'descending') : 'none'"
                    wire:click="sort('name')"
                    class="cursor-pointer"
                    data-test="sort-academic-years-name"
                >
                    {{ __('Name') }}
                </flux:table.column>
                <flux:table.column>{{ __('Starts on') }}</flux:table.column>
                <flux:table.column>{{ __('Ends on') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                @if ($canActOnRows)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($academicYears as $academicYear)
                    <flux:table.row :key="$academicYear->id" data-test="academic-year-row-{{ $academicYear->id }}">
                        <flux:table.cell variant="strong">{{ $academicYear->name }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:text class="inline-flex items-center gap-1.5">
                                <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                {{ \App\Support\IndianDate::format($academicYear->starts_on) }}
                            </flux:text>
                        </flux:table.cell>
                        <flux:table.cell>
                            <flux:text class="inline-flex items-center gap-1.5">
                                <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                {{ \App\Support\IndianDate::format($academicYear->ends_on) }}
                            </flux:text>
                        </flux:table.cell>
                        <flux:table.cell>
                            @php($yearStatus = $academicYear->status())
                            <flux:badge :color="$yearStatus->badgeColor()" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ $yearStatus->label() }}</flux:badge>
                        </flux:table.cell>

                        @if ($canActOnRows)
                            @php($rowAction = $rowActions[$academicYear->id] ?? ['update' => false, 'reopen' => false])
                            <flux:table.cell align="end">
                                @if ($rowAction['update'])
                                    <flux:button
                                        size="sm"
                                        variant="primary"
                                        wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\AcademicYears\AcademicYearFormModal::OPEN_EDIT_EVENT) }}, { academicYearId: {{ \Illuminate\Support\Js::from($academicYear->id) }} })"
                                        :aria-label="__('Edit academic year :name', ['name' => $academicYear->name])"
                                        data-test="edit-academic-year-{{ $academicYear->id }}"
                                        icon="pencil-square"
                                    >
                                        {{ __('Edit') }}
                                    </flux:button>
                                @endif
                                @if ($rowAction['reopen'])
                                    <flux:button
                                        size="sm"
                                        variant="outline"
                                        wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\AcademicYears\ReopenAcademicYearModal::OPEN_EVENT) }}, { academicYearId: {{ \Illuminate\Support\Js::from($academicYear->id) }} })"
                                        :aria-label="__('Reopen academic year :name', ['name' => $academicYear->name])"
                                        data-test="reopen-academic-year-{{ $academicYear->id }}"
                                        icon="lock-open"
                                    >
                                        {{ __('Reopen') }}
                                    </flux:button>
                                @endif
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-academic-years'" data-test="empty-academic-years-row">
                        <flux:table.cell :colspan="$columnCount" align="center">
                            {{ __('No academic year found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if ($this->canCreate || $this->canManage)
        <livewire:academics.academic-years.academic-year-form-modal :key="'academic-year-form-modal'" />
    @endif

    @if ($this->canReopen)
        <livewire:academics.academic-years.reopen-academic-year-modal :key="'reopen-academic-year-modal'" />
    @endif
</div>
