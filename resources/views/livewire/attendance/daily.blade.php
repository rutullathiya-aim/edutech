<div class="flex flex-col gap-5">
    @php
        $schoolId = $this->school->id;
        $todayStr = $this->todayStr;
        $selectedDate = $this->selectedDate;
        $selectedDay = $this->selectedDay;
        $dayContext = $this->dayContext;
        $academicYear = $dayContext['academic_year'];
        $isWorkingDay = $dayContext['non_working_label'] === null;
        $summary = $this->summary;
        $rows = $this->filteredRows;
        $canManage = $this->canManage;
        $canMarkOnDate = $this->canMarkOnDate;
        $expectedRegisters = $summary['total_sections'] - $summary['empty_sections'];
    @endphp

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-4 flex-wrap">
            <div class="flex w-full items-center gap-2 md:w-auto">
                <flux:button
                    icon="chevron-left"
                    wire:click="shiftDate(-1)"
                    :aria-label="__('Previous day')"
                    data-test="daily-previous-day"
                />
                <div class="flex-1 md:w-44 md:flex-none">
                    <x-date-picker
                        wire:model.live="date"
                        :max="$todayStr"
                        :clearable="false"
                        :aria-label="__('Register date')"
                        data-test="attendance-date-picker"
                    />
                </div>
                <flux:button
                    icon="chevron-right"
                    wire:click="shiftDate(1)"
                    :disabled="$selectedDate >= $todayStr"
                    :aria-label="__('Next day')"
                    data-test="daily-next-day"
                />
                @if ($selectedDate !== $todayStr)
                    <flux:button wire:click="showToday" class="text-zinc-700 dark:text-zinc-300 font-normal" data-test="daily-today">{{ __('Today') }}</flux:button>
                @endif
            </div>

            <div class="w-full md:w-64">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search class, section, or teacher...')"
                    :aria-label="__('Search sections')"
                    icon="magnifying-glass"
                    clearable
                    data-test="daily-search"
                />
            </div>

            <div class="w-full md:w-48">
                <flux:select wire:model.live="registerFilter" :aria-label="__('Filter by register')" data-test="daily-register-filter">
                    <flux:select.option value="">{{ __('All registers') }}</flux:select.option>
                    @foreach (\App\Enums\AttendanceRegisterFilter::cases() as $filterOption)
                        <flux:select.option :value="$filterOption->value" wire:key="daily-filter-{{ $filterOption->value }}">
                            {{ $filterOption->label() }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->hasActiveFilters)
                <div class="w-full md:w-auto">
                    <flux:button wire:click="resetFilters" icon="arrow-path" class="w-full md:w-auto text-zinc-700 dark:text-zinc-300 font-normal" data-test="reset-daily-filters">{{ __('Reset') }}</flux:button>
                </div>
            @endif
        </div>

        @if (! $isWorkingDay)
            <flux:callout
                class="mt-5"
                variant="warning"
                icon="calendar"
                :heading="$dayContext['holiday_name'] !== null
                    ? __(':holiday: no attendance', ['holiday' => $dayContext['holiday_name']])
                    : __(':day: no attendance', ['day' => $selectedDay->format('l')])"
                :text="$canManage ? __('No new register can be started on this date. Registers already taken stay editable.') : __('No register can be taken on this date.')"
                data-test="daily-non-working-banner"
            />
        @endif

        @if ($academicYear !== null && $summary['total_sections'] > 0)
            <div class="mt-5 flex flex-wrap items-center gap-x-4 gap-y-2" data-test="daily-summary">
                <flux:text class="font-medium !text-zinc-800 dark:!text-white">
                    {{ trans_choice('{1} :marked of :expected register marked|[0,*] :marked of :expected registers marked', $expectedRegisters, ['marked' => number_format($summary['marked_sections']), 'expected' => number_format($expectedRegisters)]) }}
                    @if ($summary['percentage'] !== null)
                        · {{ __(':percentage% attendance', ['percentage' => number_format($summary['percentage'], 1)]) }}
                    @endif
                </flux:text>

                <div class="flex flex-wrap items-center gap-2">
                    @foreach (\App\Enums\AttendanceStatus::cases() as $statusOption)
                        <flux:badge :color="$statusOption->badgeColor()" size="sm" wire:key="daily-summary-{{ $statusOption->value }}" data-test="daily-summary-{{ $statusOption->value }}">
                            <span aria-hidden="true">&#9679;</span> {{ $statusOption->label() }} {{ number_format($summary[$statusOption->value]) }}
                        </flux:badge>
                    @endforeach
                </div>
            </div>
        @endif

        <flux:table class="mt-5" data-test="daily-registers">
            <flux:table.columns>
                <flux:table.column>{{ __('Section') }}</flux:table.column>
                <flux:table.column>{{ __('Class teacher') }}</flux:table.column>
                <flux:table.column>{{ __('Students') }}</flux:table.column>
                <flux:table.column>{{ __('Register') }}</flux:table.column>
                <flux:table.column>{{ __('Attendance') }}</flux:table.column>
                <flux:table.column>{{ __('Last update') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($rows as $row)
                    @php
                        $section = $row['section'];
                        $session = $row['session'];
                        $sectionLabel = $section->schoolClass->name.' – '.$section->name;
                        $hasStudents = $row['student_count'] > 0;
                        $canMarkRow = $canMarkOnDate && ($isWorkingDay || ($session !== null && $canManage));
                        $markUrl = route('attendance.mark', ['school' => $schoolId, 'section' => $section->id, 'date' => $selectedDate]);
                        $registerUrl = route('attendance.index', ['school' => $schoolId, 'tab' => \App\Enums\AttendanceTab::Register->value, 'section' => $section->id, 'month' => substr($selectedDate, 0, 7)]);
                    @endphp
                    <flux:table.row :key="'daily-row-'.$section->id" data-test="daily-row-{{ $section->id }}">
                        <flux:table.cell>
                            <flux:link :href="$markUrl" wire:navigate variant="subtle" class="font-medium" data-test="daily-section-link-{{ $section->id }}">
                                {{ $sectionLabel }}
                            </flux:link>
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($section->classTeacher !== null)
                                <div class="flex items-center gap-2">
                                    <flux:avatar size="xs" :name="$section->classTeacher->name" :initials="$section->classTeacher->initials()" color="auto" />
                                    <span>{{ $section->classTeacher->name }}</span>
                                </div>
                            @else
                                <flux:text>{{ __('Not assigned') }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ number_format($row['student_count']) }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($session !== null)
                                <flux:badge color="emerald" size="sm" data-test="status-marked-{{ $section->id }}"><span aria-hidden="true">&#9679;</span> {{ __('Marked') }}</flux:badge>
                            @elseif (! $hasStudents)
                                <flux:badge color="zinc" size="sm" data-test="status-no-students-{{ $section->id }}"><span aria-hidden="true">&#9679;</span> {{ __('No students') }}</flux:badge>
                            @elseif (! $isWorkingDay)
                                <flux:badge color="zinc" size="sm" data-test="status-day-off-{{ $section->id }}"><span aria-hidden="true">&#9679;</span> {{ __('No attendance') }}</flux:badge>
                            @else
                                <flux:badge color="amber" size="sm" data-test="status-unmarked-{{ $section->id }}"><span aria-hidden="true">&#9679;</span> {{ __('Not marked') }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($session !== null)
                                <div class="flex flex-col gap-0.5">
                                    <span class="font-medium">{{ $row['percentage'] !== null ? number_format($row['percentage'], 1).'%' : '—' }}</span>
                                    <flux:text class="text-xs">
                                        {{ __(':present P · :absent A · :late L · :half_day H · :leave LV', [
                                            'present' => $session->present_count,
                                            'absent' => $session->absent_count,
                                            'late' => $session->late_count,
                                            'half_day' => $session->half_day_count,
                                            'leave' => $session->leave_count,
                                        ]) }}
                                    </flux:text>
                                </div>
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($session !== null)
                                <x-attendance.marked-by :session="$session" :today="$todayStr" class="text-sm" data-test="daily-marked-by-{{ $section->id }}" />
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <div class="flex items-center justify-end gap-1">
                                @if ($canMarkRow && $session === null && $hasStudents)
                                    <flux:button size="sm" variant="primary" icon="clipboard-document-check" :href="$markUrl" wire:navigate :aria-label="__('Take attendance for :section', ['section' => $sectionLabel])" data-test="take-attendance-{{ $section->id }}">
                                        {{ __('Take attendance') }}
                                    </flux:button>
                                @elseif ($canMarkRow && $session !== null)
                                    <flux:button size="sm" icon="pencil-square" :href="$markUrl" wire:navigate :aria-label="__('Edit attendance for :section', ['section' => $sectionLabel])" data-test="edit-attendance-{{ $section->id }}">
                                        {{ __('Edit') }}
                                    </flux:button>
                                @else
                                    <flux:button size="sm" variant="ghost" icon="eye" :href="$markUrl" wire:navigate :aria-label="__('View attendance for :section', ['section' => $sectionLabel])" data-test="view-attendance-{{ $section->id }}">
                                        {{ __('View') }}
                                    </flux:button>
                                @endif

                                <flux:tooltip :content="__('Monthly register')">
                                    <flux:button size="sm" variant="ghost" icon="table-cells" :href="$registerUrl" wire:navigate :aria-label="__('Monthly register for :section', ['section' => $sectionLabel])" data-test="monthly-register-link-{{ $section->id }}" />
                                </flux:tooltip>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-daily'" data-test="empty-daily-row">
                        <flux:table.cell colspan="7" align="center">
                            @if ($academicYear === null)
                                {{ __('No academic year covers :date.', ['date' => $selectedDay->format('d/m/Y')]) }}
                            @elseif ($this->sectionRows !== [])
                                {{ __('No section matches these filters.') }}
                            @elseif ($canManage)
                                {{ __('No sections in :year yet.', ['year' => $academicYear->name]) }}
                            @else
                                {{ __('You are not the class teacher of any section in :year.', ['year' => $academicYear->name]) }}
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>
</div>
