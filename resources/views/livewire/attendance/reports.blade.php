<div class="flex flex-col gap-5">
    @php
        $schoolId = $this->school->id;
        $todayStr = $this->todayStr;
        $range = $this->range;
        $academicYear = $range['academic_year'];
        $workingDays = $this->workingDays;
        $sectionRows = $this->sectionRows;
        $students = $this->studentsBelowThreshold;
        $canViewStudents = $this->canViewStudents;
        $minimumPercentage = $this->school->attendanceMinimumPercentage();
        $formatDate = static fn (string $date): string => \Carbon\CarbonImmutable::parse($date)->format('d/m/Y');
    @endphp

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
            <div class="flex w-full items-center gap-2 md:w-auto">
                <div class="flex-1 md:w-44 md:flex-none">
                    <x-date-picker
                        wire:model.live="rangeStart"
                        :max="$todayStr"
                        :clearable="false"
                        :aria-label="__('From date')"
                        data-test="range-start-input"
                    />
                </div>
                <span class="text-zinc-500" aria-hidden="true">–</span>
                <div class="flex-1 md:w-44 md:flex-none">
                    <x-date-picker
                        wire:model.live="rangeEnd"
                        :max="$todayStr"
                        :clearable="false"
                        :aria-label="__('To date')"
                        data-test="range-end-input"
                    />
                </div>
            </div>

            <div class="flex flex-wrap gap-2">
                <flux:button size="sm" variant="outline" wire:click="applyPreset('{{ \App\Livewire\Attendance\Reports::PRESET_THIS_MONTH }}')" data-test="range-preset-this-month">{{ __('This month') }}</flux:button>
                <flux:button size="sm" variant="outline" wire:click="applyPreset('{{ \App\Livewire\Attendance\Reports::PRESET_LAST_MONTH }}')" data-test="range-preset-last-month">{{ __('Last month') }}</flux:button>
                <flux:button size="sm" variant="outline" wire:click="applyPreset('{{ \App\Livewire\Attendance\Reports::PRESET_YEAR_TO_DATE }}')" data-test="range-preset-year-to-date">{{ __('Year to date') }}</flux:button>
            </div>
        </div>

        @if ($academicYear === null)
            <flux:callout class="mt-5" variant="warning" icon="calendar" :heading="__('No academic year covers this range.')" data-test="range-no-year-notice" />
        @else
            @if ($range['was_clamped'])
                <flux:callout
                    class="mt-5"
                    variant="secondary"
                    icon="information-circle"
                    :heading="__('Showing :start – :end (:year)', ['start' => $formatDate($range['start']), 'end' => $formatDate($range['end']), 'year' => $academicYear->name])"
                    data-test="range-year-clamped-notice"
                />
            @endif

            <flux:text class="mt-5" data-test="range-working-days">
                {{ trans_choice('{1} :count working day from :start to :end|[0,*] :count working days from :start to :end', $workingDays, ['count' => number_format($workingDays), 'start' => $formatDate($range['start']), 'end' => $formatDate($range['end'])]) }}
            </flux:text>
        @endif
    </flux:card>

    @if ($academicYear !== null)
        <flux:card data-test="section-range-overview">
            <div class="space-y-1">
                <flux:heading size="lg">{{ __('Section attendance') }}</flux:heading>
                <flux:text>{{ __('Attendance % counts Present and Late as full days, Half day as 0.5, and both Absent and Leave (including medical leave) against total marked days.') }}</flux:text>
            </div>

            <flux:table class="mt-5">
                <flux:table.columns>
                    <flux:table.column>{{ __('Section') }}</flux:table.column>
                    <flux:table.column>{{ __('Class teacher') }}</flux:table.column>
                    <flux:table.column>{{ __('Registers taken') }}</flux:table.column>
                    @foreach (\App\Enums\AttendanceStatus::cases() as $statusOption)
                        <flux:table.column align="end">{{ $statusOption->label() }}</flux:table.column>
                    @endforeach
                    <flux:table.column align="end">{{ __('Attendance') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($sectionRows as $row)
                        @php($section = $row['section'])
                        <flux:table.row :key="'range-row-'.$section->id" data-test="range-row-{{ $section->id }}">
                            <flux:table.cell class="font-medium">{{ $section->schoolClass->name }} – {{ $section->name }}</flux:table.cell>
                            <flux:table.cell>{{ $section->classTeacher->name ?? __('Not assigned') }}</flux:table.cell>
                            <flux:table.cell>
                                <span @class(['text-amber-700 dark:text-amber-400' => $row['session_count'] < $workingDays])>
                                    {{ __(':taken of :working', ['taken' => number_format($row['session_count']), 'working' => number_format($workingDays)]) }}
                                </span>
                            </flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($row['present']) }}</flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($row['absent']) }}</flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($row['late']) }}</flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($row['half_day']) }}</flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($row['leave']) }}</flux:table.cell>
                            <flux:table.cell align="end">
                                @if ($row['percentage'] !== null)
                                    <span @class([
                                        'font-semibold',
                                        'text-rose-600 dark:text-rose-400' => $row['percentage'] < $minimumPercentage,
                                    ])>{{ number_format($row['percentage'], 1) }}%</span>
                                @else
                                    <flux:text>—</flux:text>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row :key="'empty-range'" data-test="empty-range-row">
                            <flux:table.cell colspan="9" align="center">
                                {{ $this->canManage ? __('No sections in :year yet.', ['year' => $academicYear->name]) : __('You are not the class teacher of any section in :year.', ['year' => $academicYear->name]) }}
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </flux:card>

        <flux:card data-test="students-below-threshold">
            <div class="space-y-1">
                <flux:heading size="lg">{{ __('Students below :percentage%', ['percentage' => $minimumPercentage]) }}</flux:heading>
                <flux:text>{{ __('Students whose attendance over this range is below the :percentage% minimum, lowest first.', ['percentage' => $minimumPercentage]) }}</flux:text>
            </div>

            <flux:table class="mt-5">
                <flux:table.columns>
                    <flux:table.column>{{ __('Student') }}</flux:table.column>
                    <flux:table.column>{{ __('Section') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Days marked') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Absent') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Leave') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Attendance') }}</flux:table.column>
                    @if ($canViewStudents)
                        <flux:table.column>{{ __('Primary guardian') }}</flux:table.column>
                    @endif
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($students as $student)
                        <flux:table.row :key="'below-'.$student['enrollment_id']" data-test="below-threshold-row-{{ $student['enrollment_id'] }}">
                            <flux:table.cell>
                                <div class="flex items-center gap-2">
                                    <flux:avatar size="sm" :src="\App\Models\Student::photoUrlFor($student['photo_path'])" :name="$student['student_name']" :initials="$student['initials']" color="auto" />
                                    <div class="flex min-w-0 flex-col">
                                        @if ($canViewStudents)
                                            <flux:link :href="route('students.show', ['school' => $schoolId, 'student' => $student['student_id']])" wire:navigate variant="subtle">
                                                {{ $student['student_name'] }}
                                            </flux:link>
                                        @else
                                            <span class="font-medium">{{ $student['student_name'] }}</span>
                                        @endif
                                        @if ($student['roll_number'] !== null)
                                            <flux:text class="text-xs">{{ __('Roll no. :number', ['number' => $student['roll_number']]) }}</flux:text>
                                        @endif
                                    </div>
                                </div>
                            </flux:table.cell>
                            <flux:table.cell>{{ $student['section_label'] }}</flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($student['days_marked']) }}</flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($student['absent']) }}</flux:table.cell>
                            <flux:table.cell align="end">{{ number_format($student['leave']) }}</flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:badge color="rose" size="sm">{{ number_format($student['percentage'], 1) }}%</flux:badge>
                            </flux:table.cell>
                            @if ($canViewStudents)
                                <flux:table.cell>
                                    @if ($student['guardian_name'] !== null)
                                        <div class="flex flex-col gap-0.5">
                                            <span>{{ $student['guardian_name'] }}</span>
                                            @if ($student['guardian_mobile'] !== null)
                                                <flux:link :href="'tel:'.$student['guardian_mobile']" variant="subtle" class="inline-flex items-center gap-1.5 text-sm">
                                                    <flux:icon.phone variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                                    {{ $student['guardian_mobile'] }}
                                                </flux:link>
                                            @endif
                                        </div>
                                    @else
                                        <flux:text>—</flux:text>
                                    @endif
                                </flux:table.cell>
                            @endif
                        </flux:table.row>
                    @empty
                        <flux:table.row :key="'empty-below-threshold'" data-test="empty-below-threshold-row">
                            <flux:table.cell :colspan="$canViewStudents ? 7 : 6" align="center">
                                {{ __('No student is below :percentage% in this range.', ['percentage' => $minimumPercentage]) }}
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </flux:card>
    @endif
</div>
