<div class="flex flex-col gap-6">
    <flux:heading class="!text-xl">{{ __('Academic years') }}</flux:heading>

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-4">
            <div class="w-full md:w-72">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search academic year...')"
                    :aria-label="__('Search academic years')"
                    icon="magnifying-glass"
                    clearable
                    data-test="academic-years-search"
                />
            </div>

            <div class="w-full md:w-72">
                <flux:select wire:model.live="statusFilter" data-test="academic-years-status-filter" :aria-label="__('Filter by status')">
                    <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                    @foreach (\App\Enums\AcademicYearStatus::cases() as $statusOption)
                        <flux:select.option :value="$statusOption->value" wire:key="academic-years-filter-status-{{ $statusOption->value }}">
                            {{ $statusOption->label() }}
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
                    <flux:button variant="primary" wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\AcademicYearFormModal::OPEN_CREATE_EVENT) }})" icon="plus" class="w-full md:w-auto" data-test="add-academic-year-button">{{ __('Add academic year') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table class="mt-5">
            <flux:table.columns>
                <flux:table.column>{{ __('Name') }}</flux:table.column>
                <flux:table.column>{{ __('Starts on') }}</flux:table.column>
                <flux:table.column>{{ __('Ends on') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                @if ($this->canActOnRows)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->filteredAcademicYears as $academicYear)
                    <flux:table.row :key="$academicYear->id">
                        <flux:table.cell variant="strong">{{ $academicYear->name }}</flux:table.cell>
                        <flux:table.cell>
                            <div class="flex items-center gap-1.5">
                                <flux:icon.calendar-days variant="mini" class="text-[var(--color-accent)]" />
                                <span>{{ \App\Support\IndianDate::format($academicYear->starts_on) }}</span>
                            </div>
                        </flux:table.cell>
                        <flux:table.cell>
                            <div class="flex items-center gap-1.5">
                                <flux:icon.calendar-days variant="mini" class="text-[var(--color-accent)]" />
                                <span>{{ \App\Support\IndianDate::format($academicYear->ends_on) }}</span>
                            </div>
                        </flux:table.cell>
                        <flux:table.cell>
                            @php($yearStatus = $academicYear->status())
                            <div class="flex items-center gap-2">
                                @if ($yearStatus === \App\Enums\AcademicYearStatus::Current)
                                    <flux:badge color="green" size="sm"><span aria-hidden="true">&#9679;</span> {{ $yearStatus->label() }}</flux:badge>
                                @elseif ($yearStatus === \App\Enums\AcademicYearStatus::Closed)
                                    <flux:badge color="zinc" size="sm"><span aria-hidden="true">&#9679;</span> {{ $yearStatus->label() }}</flux:badge>
                                @else
                                    <flux:badge color="sky" size="sm"><span aria-hidden="true">&#9679;</span> {{ $yearStatus->label() }}</flux:badge>
                                @endif
                            </div>
                        </flux:table.cell>

                        @if ($this->canActOnRows)
                            <flux:table.cell align="end">
                                @if ($this->rowActions[$academicYear->id]['update'] ?? false)
                                    <flux:button size="sm" variant="primary" wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\AcademicYearFormModal::OPEN_EDIT_EVENT) }}, { academicYearId: {{ \Illuminate\Support\Js::from($academicYear->id) }} })" :aria-label="__('Edit academic year :name', ['name' => $academicYear->name])" data-test="edit-academic-year-{{ $academicYear->id }}" icon="pencil-square">{{ __('Edit') }}</flux:button>
                                @endif
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-academic-years'" data-test="empty-academic-years-row">
                        <flux:table.cell :colspan="$this->canActOnRows ? 5 : 4" align="center">
                            {{ __('No academic year found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if ($this->canManage)
        <livewire:academics.academic-year-form-modal :key="'academic-year-form-modal'" />
    @endif
</div>
