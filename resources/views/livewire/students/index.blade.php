<div class="flex flex-col gap-6">
    @php
        $schoolId = $this->school->id;
        $studentStats = $this->stats;
        $students = $this->students;
    @endphp

    <x-dashboard.school-header
        :school="$this->school"
        :academic-year="$this->currentAcademicYear"
        :title="__('Students')"
        :text="__('Browse enrolled students, search by admission number or guardian mobile, and open student profiles.')"
    />

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-test="student-stats">
        <x-dashboard.stat-card
            :label="__('Total students')"
            :value="number_format($studentStats['total_count'])"
            icon="users"
            tone="violet"
            data-test="stat-total-students"
        />

        <x-dashboard.stat-card
            :label="__('Active students')"
            :value="number_format($studentStats['active_count'])"
            icon="user-check"
            tone="emerald"
            data-test="stat-active-students"
        />

        <x-dashboard.stat-card
            :label="__('Passed out')"
            :value="number_format($studentStats['passed_out_count'])"
            icon="graduation-cap"
            tone="sky"
            data-test="stat-passed-out-students"
        />

        <x-dashboard.stat-card
            :label="__('Left students')"
            :value="number_format($studentStats['left_count'])"
            icon="user-x"
            tone="amber"
            data-test="stat-left-students"
        />
    </div>

    <flux:card>
        <div class="flex flex-col gap-4 md:flex-row md:flex-wrap md:items-center">
            <div class="w-full md:w-64">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    icon="magnifying-glass"
                    :placeholder="__('Name, admission no, or guardian mobile...')"
                    :aria-label="__('Search students')"
                    clearable
                    data-test="students-search"
                />
            </div>

            <div class="w-full md:w-44">
                <flux:select wire:model.live="academic_year_id" :aria-label="__('Filter by academic year')" data-test="students-year-filter">
                    <flux:select.option :value="\App\Livewire\Students\Index::ALL_YEARS">{{ __('All years') }}</flux:select.option>
                    @foreach ($this->academicYears as $year)
                        <flux:select.option :value="$year->id" wire:key="student-filter-year-{{ $year->id }}">
                            {{ $year->name }}@if ($year->is_current) ({{ __('Current') }})@endif
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="w-full md:w-40">
                <flux:select wire:model.live="class_id" :aria-label="__('Filter by class')" data-test="students-class-filter">
                    <flux:select.option value="">{{ __('All classes') }}</flux:select.option>
                    @foreach ($this->classes as $schoolClass)
                        <flux:select.option :value="$schoolClass->id" wire:key="student-filter-class-{{ $schoolClass->id }}">
                            {{ $schoolClass->name }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="w-full md:w-36">
                <flux:select wire:model.live="section_id" :aria-label="__('Filter by section')" data-test="students-section-filter">
                    <flux:select.option value="">{{ __('All sections') }}</flux:select.option>
                    @foreach ($this->sections as $section)
                        <flux:select.option :value="$section->id" wire:key="student-filter-section-{{ $section->id }}">
                            {{ $this->class_id === '' ? "{$section->schoolClass->name} - {$section->name}" : $section->name }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="w-full md:w-36">
                <flux:select wire:model.live="status" :aria-label="__('Filter by status')" data-test="students-status-filter">
                    <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                    @foreach ($this->filterStatusOptions as $studentStatus)
                        <flux:select.option :value="$studentStatus->value" wire:key="student-filter-status-{{ $studentStatus->value }}">
                            {{ $studentStatus->label() }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->hasActiveFilters)
                <div class="w-full md:w-auto">
                    <flux:button
                        wire:click="resetFilters"
                        icon="arrow-path"
                        class="w-full font-normal text-zinc-700 md:w-auto dark:text-zinc-300"
                        data-test="reset-student-filters"
                    >
                        {{ __('Reset') }}
                    </flux:button>
                </div>
            @endif

            @if ($this->canImport || $this->canCreate)
                <div class="flex w-full flex-wrap items-center gap-2 md:ml-auto md:w-auto">
                    @if ($this->canImport)
                        <flux:button
                            variant="outline"
                            icon="arrow-up-tray"
                            :href="route('students.import', ['school' => $schoolId])"
                            wire:navigate
                            data-test="import-students-button"
                        >
                            {{ __('Import students') }}
                        </flux:button>
                    @endif

                    @if ($this->canCreate)
                        <flux:button
                            variant="primary"
                            icon="plus"
                            :href="route('students.create', ['school' => $schoolId])"
                            wire:navigate
                            data-test="admit-student-button"
                        >
                            {{ __('Admit student') }}
                        </flux:button>
                    @endif
                </div>
            @endif
        </div>

        <flux:table class="mt-5">
            <flux:table.columns>
                <flux:table.column>{{ __('Name') }}</flux:table.column>
                <flux:table.column>{{ __('Admission no') }}</flux:table.column>
                <flux:table.column>{{ __('Class – Section') }}</flux:table.column>
                <flux:table.column>{{ __('Roll') }}</flux:table.column>
                <flux:table.column>{{ __('Primary guardian') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($students as $student)
                    @php
                        $enrollment = \Illuminate\Support\Str::isUlid((string) $this->academic_year_id)
                            ? $student->enrollments->firstWhere('academic_year_id', $this->academic_year_id)
                            : $student->enrollments->sortByDesc(static fn (\App\Models\Enrollment $row): string => $row->recencySortKey())->first();
                        $primaryGuardian = $student->studentGuardians->first()?->guardian;
                    @endphp
                    <flux:table.row :key="$student->id" data-test="student-row-{{ $student->id }}">
                        <flux:table.cell variant="strong">
                            <div class="flex items-center gap-3">
                                <flux:avatar
                                    size="sm"
                                    :name="$student->name"
                                    :initials="$student->initials()"
                                    color="auto"
                                />
                                <flux:link
                                    :href="route('students.show', ['school' => $schoolId, 'student' => $student->id])"
                                    wire:navigate
                                    variant="subtle"
                                >
                                    {{ $student->name }}
                                </flux:link>
                            </div>
                        </flux:table.cell>
                        <flux:table.cell class="font-mono text-xs">{{ $student->admission_no }}</flux:table.cell>
                        <flux:table.cell>
                            {{ $enrollment !== null ? "{$enrollment->section->schoolClass->name} - {$enrollment->section->name}" : '—' }}
                        </flux:table.cell>
                        <flux:table.cell>{{ $enrollment?->roll_number ?? '—' }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($primaryGuardian !== null)
                                <flux:heading>{{ $primaryGuardian->name }}</flux:heading>
                                @if ($primaryGuardian->mobile !== null)
                                    <div class="flex items-center gap-1.5">
                                        <flux:icon.phone variant="mini" class="size-3.5 shrink-0 text-[var(--color-accent)]" />
                                        <flux:link :href="'tel:' . $primaryGuardian->mobile" variant="subtle" class="text-xs whitespace-nowrap">
                                            {{ $primaryGuardian->mobile }}
                                        </flux:link>
                                    </div>
                                @endif
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            <flux:badge :color="$student->status->badgeColor()" size="sm">
                                <span aria-hidden="true">&#9679;</span> {{ $student->status->label() }}
                            </flux:badge>
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <div class="flex items-center justify-end gap-2">
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    icon="eye"
                                    :href="route('students.show', ['school' => $schoolId, 'student' => $student->id])"
                                    wire:navigate
                                    data-test="view-student-{{ $student->id }}"
                                >
                                    {{ __('View') }}
                                </flux:button>

                                @can('update', $student)
                                    <flux:button
                                        size="sm"
                                        variant="primary"
                                        icon="pencil-square"
                                        :href="route('students.edit', ['school' => $schoolId, 'student' => $student->id])"
                                        wire:navigate
                                        data-test="edit-student-{{ $student->id }}"
                                    >
                                        {{ __('Edit') }}
                                    </flux:button>
                                @endcan
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-students'" data-test="empty-students-row">
                        <flux:table.cell colspan="7" align="center">
                            {{ __('No students found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>

        @if ($students->hasPages())
            {{ $students->links() }}
        @endif
    </flux:card>
</div>
