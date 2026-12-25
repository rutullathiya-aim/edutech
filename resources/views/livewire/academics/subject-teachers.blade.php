<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading class="!text-xl">{{ __('Subject teachers') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Choose who teaches each subject in every section. Subject teachers can enter exam marks for their subject.') }}</flux:text>
        </div>

        @if ($this->academicYears->isNotEmpty())
            <div class="min-w-48">
                <flux:select
                    wire:model.live="academic_year_id"
                    :aria-label="__('Academic year')"
                    data-test="subject-teachers-year-selector"
                >
                    @foreach ($this->academicYears as $year)
                        <flux:select.option :value="$year->id" wire:key="year-option-{{ $year->id }}">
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
            :text="__('Subject teachers in a closed academic year are read-only.')"
            data-test="closed-year-notice"
        />
    @endif

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-4">
            <div class="w-full md:w-72">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search class, section, or teacher...')"
                    :aria-label="__('Search subject teachers')"
                    icon="magnifying-glass"
                    clearable
                    data-test="subject-teachers-search"
                />
            </div>

            <div class="w-full md:w-72">
                <flux:select
                    wire:model.live="classFilter"
                    :aria-label="__('Filter by class')"
                    data-test="subject-teachers-class-filter"
                >
                    <flux:select.option value="">{{ __('All classes') }}</flux:select.option>
                    @foreach ($this->filterClasses as $classFilterOption)
                        <flux:select.option :value="$classFilterOption->id" wire:key="subject-teachers-filter-class-{{ $classFilterOption->id }}">
                            {{ $classFilterOption->name }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->hasActiveFilters)
                <div class="w-full md:w-auto">
                    <flux:button wire:click="resetFilters" icon="arrow-path" class="w-full md:w-auto text-zinc-700 dark:text-zinc-300 font-normal" data-test="reset-subject-teachers-filters">{{ __('Reset') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table class="mt-5">
            <flux:table.columns>
                <flux:table.column>{{ __('Class') }}</flux:table.column>
                <flux:table.column>{{ __('Section') }}</flux:table.column>
                <flux:table.column>{{ __('Class teacher') }}</flux:table.column>
                <flux:table.column>{{ __('Subject teachers') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->filteredSections as $section)
                    @php($assignedCount = $section->teachingAssignments->filter(fn ($assignment) => $assignment->subject?->isActive() ?? false)->count())
                    @php($teacherNames = $section->teachingAssignments->map(fn ($assignment) => $assignment->teacher?->name)->filter()->unique()->sort()->values())
                    @php($canEditRow = $this->canManage && ! $this->isSelectedYearClosed)
                    <flux:table.row :key="$section->id" data-test="subject-teachers-row-{{ $section->id }}">
                        <flux:table.cell variant="strong">{{ $section->schoolClass->name }}</flux:table.cell>
                        <flux:table.cell variant="strong">{{ $section->name }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($section->classTeacher !== null)
                                {{ $section->classTeacher->name }}
                            @else
                                <flux:text variant="subtle" inline>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            <div class="flex flex-col gap-1">
                                <div>
                                    <flux:badge
                                        size="sm"
                                        :color="$this->activeSubjectCount > 0 && $assignedCount >= $this->activeSubjectCount ? 'green' : ($assignedCount > 0 ? 'amber' : 'zinc')"
                                        data-test="subject-teachers-count-{{ $section->id }}"
                                    >
                                        {{ __(':assigned of :total subjects', ['assigned' => $assignedCount, 'total' => $this->activeSubjectCount]) }}
                                    </flux:badge>
                                </div>
                                @if ($teacherNames->isNotEmpty())
                                    <flux:text class="max-w-md truncate text-xs" :title="$teacherNames->join(', ')">{{ $teacherNames->join(', ') }}</flux:text>
                                @endif
                            </div>
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:button
                                size="sm"
                                :variant="$canEditRow ? 'primary' : 'ghost'"
                                :icon="$canEditRow ? 'pencil-square' : 'eye'"
                                wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\SubjectTeachersModal::OPEN_EVENT) }}, { sectionId: {{ \Illuminate\Support\Js::from($section->id) }} })"
                                :aria-label="($canEditRow ? __('Assign subject teachers for :section', ['section' => $section->schoolClass->name.' - '.$section->name]) : __('View subject teachers for :section', ['section' => $section->schoolClass->name.' - '.$section->name]))"
                                data-test="open-subject-teachers-{{ $section->id }}"
                            >
                                {{ $canEditRow ? __('Assign') : __('View') }}
                            </flux:button>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-subject-teachers'" data-test="empty-subject-teachers-row">
                        <flux:table.cell colspan="5" align="center">
                            {{ __('No section found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    <livewire:academics.subject-teachers-modal :key="'subject-teachers-modal'" />
</div>
