<div class="flex flex-col gap-5">
    @php
        $classes = $this->filteredClasses;
        $canActOnRows = $this->canActOnRows;
        $rowActions = $this->rowActions;
        $columnCount = $canActOnRows ? 4 : 3;
    @endphp

    <flux:heading class="text-xl">{{ __('Classes') }}</flux:heading>

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
            <div class="w-full md:w-64">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search class...')"
                    :aria-label="__('Search classes')"
                    icon="magnifying-glass"
                    clearable
                    data-test="classes-search"
                />
            </div>

            <div class="w-full md:w-48">
                <flux:select wire:model.live="statusFilter" data-test="classes-status-filter" :aria-label="__('Filter by status')">
                    <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                    @foreach ($this->filterStatusOptions as $statusOption)
                        <flux:select.option :value="$statusOption['value']" wire:key="classes-filter-status-{{ $statusOption['value'] }}">
                            {{ $statusOption['label'] }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->hasActiveFilters)
                <div class="w-full md:w-auto">
                    <flux:button wire:click="resetFilters" icon="arrow-path" class="w-full md:w-auto text-zinc-700 dark:text-zinc-300 font-normal" data-test="reset-classes-filters">{{ __('Reset') }}</flux:button>
                </div>
            @endif

            @if ($this->canCreate)
                <div class="w-full md:w-auto md:ml-auto">
                    <flux:button variant="primary" wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\Classes\ClassFormModal::OPEN_CREATE_EVENT) }})" icon="plus" class="w-full md:w-auto" data-test="add-class-button">{{ __('Add class') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table class="mt-5">
            <flux:table.columns>
                <flux:table.column>{{ __('Class') }}</flux:table.column>
                <flux:table.column>{{ __('Short name') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                @if ($canActOnRows)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($classes as $schoolClass)
                    <flux:table.row :key="$schoolClass->id" data-test="class-row-{{ $schoolClass->id }}">
                        <flux:table.cell variant="strong">{{ $schoolClass->name }}</flux:table.cell>
                        <flux:table.cell>
                            @if (filled($schoolClass->short_name))
                                {{ $schoolClass->short_name }}
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            <flux:badge :color="$schoolClass->status->badgeColor()" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ $schoolClass->status->label() }}</flux:badge>
                        </flux:table.cell>

                        @if ($canActOnRows)
                            @php($rowAction = $rowActions[$schoolClass->id] ?? ['update' => false])
                            <flux:table.cell align="end">
                                @if ($rowAction['update'])
                                    <flux:button
                                        size="sm"
                                        variant="primary"
                                        wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\Classes\ClassFormModal::OPEN_EDIT_EVENT) }}, { classId: {{ \Illuminate\Support\Js::from($schoolClass->id) }} })"
                                        :aria-label="__('Edit class :name', ['name' => $schoolClass->name])"
                                        data-test="edit-class-{{ $schoolClass->id }}"
                                        icon="pencil-square"
                                    >
                                        {{ __('Edit') }}
                                    </flux:button>
                                @endif
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-classes'" data-test="empty-classes-row">
                        <flux:table.cell :colspan="$columnCount" align="center">
                            {{ __('No class found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if ($this->canCreate || $this->canManage)
        <livewire:academics.classes.class-form-modal :key="'class-form-modal'" />
    @endif
</div>
