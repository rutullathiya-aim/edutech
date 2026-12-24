<div class="flex flex-col gap-6">
    <flux:heading class="!text-xl">{{ __('Classes') }}</flux:heading>

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-4">
            <div class="w-full md:w-72">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search class...')"
                    :aria-label="__('Search classes')"
                    icon="magnifying-glass"
                    clearable
                    data-test="classes-search"
                />
            </div>

            <div class="w-full md:w-72">
                <flux:select wire:model.live="statusFilter" data-test="classes-status-filter" :aria-label="__('Filter by status')">
                    <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                    @foreach (\App\Enums\SchoolClassStatus::cases() as $statusOption)
                        <flux:select.option :value="$statusOption->value" wire:key="classes-filter-status-{{ $statusOption->value }}">
                            {{ $statusOption->label() }}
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
                    <flux:button variant="primary" wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\ClassFormModal::OPEN_CREATE_EVENT) }})" icon="plus" class="w-full md:w-auto" data-test="add-class-button">{{ __('Add class') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table class="mt-5">
            <flux:table.columns>
                <flux:table.column>{{ __('Class') }}</flux:table.column>
                <flux:table.column>{{ __('Short name') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                @if ($this->canActOnRows)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->filteredClasses as $schoolClass)
                    <flux:table.row :key="$schoolClass->id">
                        <flux:table.cell variant="strong">{{ $schoolClass->name }}</flux:table.cell>
                        <flux:table.cell>{{ filled($schoolClass->short_name) ? $schoolClass->short_name : '—' }}</flux:table.cell>
                        <flux:table.cell>
                            @php($classStatus = $schoolClass->status)
                            <div class="flex items-center gap-2">
                                @if ($classStatus === \App\Enums\SchoolClassStatus::Inactive)
                                    <flux:badge color="zinc" size="sm"><span aria-hidden="true">&#9679;</span> {{ $classStatus->label() }}</flux:badge>
                                @else
                                    <flux:badge color="green" size="sm"><span aria-hidden="true">&#9679;</span> {{ $classStatus->label() }}</flux:badge>
                                @endif
                            </div>
                        </flux:table.cell>

                        @if ($this->canActOnRows)
                            <flux:table.cell align="end">
                                @if ($this->rowActions[$schoolClass->id]['update'] ?? false)
                                    <flux:button size="sm" variant="primary" wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\ClassFormModal::OPEN_EDIT_EVENT) }}, { classId: {{ \Illuminate\Support\Js::from($schoolClass->id) }} })" :aria-label="__('Edit class :name', ['name' => $schoolClass->name])" data-test="edit-class-{{ $schoolClass->id }}" icon="pencil-square">{{ __('Edit') }}</flux:button>
                                @endif
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-classes'" data-test="empty-classes-row">
                        <flux:table.cell :colspan="$this->canActOnRows ? 4 : 3" align="center">
                            {{ __('No class found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if ($this->canManage)
        <livewire:academics.class-form-modal :key="'class-form-modal'" />
    @endif
</div>
