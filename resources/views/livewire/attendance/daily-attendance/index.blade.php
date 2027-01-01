<div class="flex flex-col gap-5">
    @php
        $schoolId = $this->school->id;
        $todayStr = $this->todayStr;
        $selectedDate = $this->selectedDate;
        $selectedDay = $this->selectedDay;
        $dayContext = $this->dayContext;
        $academicYear = $dayContext['academic_year'];
        $isWorkingDay = $dayContext['non_working_label'] === null;
        $rows = $this->filteredRows;
        $canManage = $this->canManage;
        $canMarkOnDate = $this->canMarkOnDate;
        $staffProfileMembershipIds = $this->staffProfileMembershipIds;
    @endphp

    <flux:heading class="text-xl">{{ __('Daily attendance') }}</flux:heading>

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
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
                        :aria-label="__('Attendance date')"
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

            @if ($isWorkingDay)
                @if ($this->showsClassSectionFilters)
                    <div class="w-full md:w-48">
                        <flux:select wire:model.live="classFilter" :aria-label="__('Filter by class')" data-test="daily-class-filter">
                            <flux:select.option value="">{{ __('All classes') }}</flux:select.option>
                            @foreach ($this->classOptions as $classOption)
                                <flux:select.option :value="$classOption->id" wire:key="daily-class-{{ $classOption->id }}">
                                    {{ $classOption->name }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>

                    <div class="w-full md:w-48">
                        <flux:select
                            wire:model.live="sectionFilter"
                            wire:key="daily-section-filter-{{ $this->classFilter }}"
                            :disabled="$this->classSectionOptions->isEmpty()"
                            :aria-label="__('Filter by section')"
                            data-test="daily-section-filter"
                        >
                            <flux:select.option value="">{{ __('All sections') }}</flux:select.option>
                            @foreach ($this->classSectionOptions as $sectionOption)
                                <flux:select.option :value="$sectionOption->id" wire:key="daily-section-{{ $sectionOption->id }}">
                                    {{ $sectionOption->name }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                @endif

                <div class="w-full md:w-48">
                    <flux:select wire:model.live="registerFilter" :aria-label="__('Filter by register')" data-test="daily-register-filter">
                        <flux:select.option value="">{{ __('All registers') }}</flux:select.option>
                        @foreach ($this->filterRegisterOptions as $filterOption)
                            <flux:select.option :value="$filterOption['value']" wire:key="daily-filter-{{ $filterOption['value'] }}">
                                {{ $filterOption['label'] }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                @if ($this->hasActiveFilters)
                    <div class="w-full md:w-auto">
                        <flux:button wire:click="resetFilters" icon="arrow-path" class="w-full md:w-auto text-zinc-700 dark:text-zinc-300 font-normal" data-test="reset-daily-filters">{{ __('Reset') }}</flux:button>
                    </div>
                @endif
            @endif
        </div>

        @if ($isWorkingDay)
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
                            $canMarkRow = $canMarkOnDate;
                            $markUrl = route('attendance.mark', ['school' => $schoolId, 'section' => $section->id, 'date' => $selectedDate]);
                        @endphp
                        <flux:table.row :key="'daily-row-'.$section->id" data-test="daily-row-{{ $section->id }}">
                            <flux:table.cell>
                                <flux:link :href="$markUrl" wire:navigate variant="subtle" class="font-medium" data-test="daily-section-link-{{ $section->id }}">
                                    {{ $sectionLabel }}
                                </flux:link>
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($section->classTeacher !== null)
                                    @php
                                        $teacherMembershipId = $staffProfileMembershipIds[$section->classTeacher->id] ?? null;
                                    @endphp
                                    @if ($teacherMembershipId !== null)
                                        <flux:link
                                            :href="route('staff.show', ['school' => $schoolId, 'membership' => $teacherMembershipId])"
                                            wire:navigate
                                            variant="subtle"
                                            class="inline-flex items-center gap-2"
                                            data-test="daily-teacher-link-{{ $section->id }}"
                                        >
                                            <flux:avatar size="sm" :src="$section->classTeacher->avatarUrl()" :name="$section->classTeacher->name" :initials="$section->classTeacher->initials()" color="auto" />
                                            <span>{{ $section->classTeacher->name }}</span>
                                        </flux:link>
                                    @else
                                        <div class="flex items-center gap-2">
                                            <flux:avatar size="sm" :src="$section->classTeacher->avatarUrl()" :name="$section->classTeacher->name" :initials="$section->classTeacher->initials()" color="auto" />
                                            <span>{{ $section->classTeacher->name }}</span>
                                        </div>
                                    @endif
                                @else
                                    <flux:text>{{ __('Not assigned') }}</flux:text>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>{{ number_format($row['student_count']) }}</flux:table.cell>
                            <flux:table.cell>
                                @if ($session !== null)
                                    <flux:badge color="emerald" size="sm" class="flex gap-1" data-test="status-marked-{{ $section->id }}"><span aria-hidden="true">&#9679;</span> {{ __('Marked') }}</flux:badge>
                                @elseif (! $hasStudents)
                                    <flux:badge color="zinc" size="sm" class="flex gap-1" data-test="status-no-students-{{ $section->id }}"><span aria-hidden="true">&#9679;</span> {{ __('No students') }}</flux:badge>
                                @else
                                    <flux:badge color="amber" size="sm" class="flex gap-1" data-test="status-unmarked-{{ $section->id }}"><span aria-hidden="true">&#9679;</span> {{ __('Not marked') }}</flux:badge>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($session !== null)
                                    <div class="flex flex-col gap-1">
                                        <span class="font-medium">{{ $row['percentage'] !== null ? number_format($row['percentage'], 1).'%' : '—' }}</span>
                                        @php
                                            $statusCounts = [
                                                [\App\Enums\AttendanceStatus::Present, $session->present_count],
                                                [\App\Enums\AttendanceStatus::Absent, $session->absent_count],
                                                [\App\Enums\AttendanceStatus::Late, $session->late_count],
                                                [\App\Enums\AttendanceStatus::HalfDay, $session->half_day_count],
                                                [\App\Enums\AttendanceStatus::Leave, $session->leave_count],
                                            ];
                                        @endphp
                                        <div class="flex flex-wrap gap-1" data-test="daily-status-counts-{{ $section->id }}">
                                            @foreach ($statusCounts as [$statusOption, $statusCount])
                                                <flux:badge
                                                    size="sm"
                                                    :color="$statusOption->badgeColor()"
                                                    :title="$statusOption->label()"
                                                    wire:key="daily-status-count-{{ $section->id }}-{{ $statusOption->value }}"
                                                >{{ $statusCount }} {{ $statusOption->shortLabel() }}</flux:badge>
                                            @endforeach
                                        </div>
                                    </div>
                                @else
                                    <flux:text>—</flux:text>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($session !== null)
                                    <x-attendance.marked-by :session="$session" :today="$todayStr" stacked :profile-membership-ids="$staffProfileMembershipIds" class="text-sm" data-test="daily-marked-by-{{ $section->id }}" />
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
        @else
            <flux:callout
                class="mt-5"
                variant="warning"
                icon="calendar"
                :heading="__(':reason: no attendance', ['reason' => $dayContext['non_working_label']])"
                :text="__('No register can be taken on this date.')"
                data-test="daily-non-working-banner"
            />
        @endif
    </flux:card>
</div>
