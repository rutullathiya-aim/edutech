<div class="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 py-4">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="space-y-1">
            <flux:heading size="xl">{{ __('Attendance') }}</flux:heading>
            <flux:subheading>
                @if ($this->viewMode === 'daily')
                    {{ \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $this->date, $this->timezone)?->format('d/m/Y · l') ?? $this->date }}
                    ({{ $this->timezone }})
                @else
                    @php
                        $rangeSummary = $this->rangeReport;
                        $usedStartFmt = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $rangeSummary['effective_start'], $this->timezone)?->format('d/m/Y') ?? $rangeSummary['effective_start'];
                        $usedEndFmt = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $rangeSummary['effective_end'], $this->timezone)?->format('d/m/Y') ?? $rangeSummary['effective_end'];
                    @endphp
                    @if ($rangeSummary['academic_year'] instanceof \App\Models\AcademicYear)
                        {{ __('Showing :start – :end (:year)', ['start' => $usedStartFmt, 'end' => $usedEndFmt, 'year' => $rangeSummary['academic_year']->name]) }}
                    @else
                        {{ $usedStartFmt.' – '.$usedEndFmt }}
                    @endif
                @endif
            </flux:subheading>
        </div>

        <div class="flex flex-wrap items-end gap-3">
            <div class="flex items-center gap-1 rounded-lg border border-zinc-200 p-1 dark:border-zinc-700">
                <flux:button
                    size="sm"
                    :variant="$this->viewMode === 'daily' ? 'primary' : 'ghost'"
                    wire:click="setViewMode('daily')"
                    data-test="mode-daily"
                >
                    {{ __('Daily register') }}
                </flux:button>
                <flux:button
                    size="sm"
                    :variant="$this->viewMode === 'range' ? 'primary' : 'ghost'"
                    wire:click="setViewMode('range')"
                    data-test="mode-range"
                >
                    {{ __('Section overview') }}
                </flux:button>
            </div>

            @if ($this->viewMode === 'daily' && $this->canManage)
                <div>
                    <flux:input
                        type="date"
                        wire:model.live="date"
                        :max="$this->todayStr"
                        :label="__('Date')"
                        data-test="attendance-date-picker"
                    />
                </div>

                <div class="pb-2">
                    <flux:checkbox
                        wire:model.live="onlyUnmarked"
                        :label="__('Not marked only')"
                        data-test="only-unmarked-filter"
                    />
                </div>
            @elseif ($this->viewMode === 'daily')
                <div>
                    <flux:input
                        type="month"
                        wire:model="exportMonth"
                        :max="$this->currentMonthStr"
                        :label="__('Export month')"
                        data-test="export-month-input"
                    />
                </div>
            @elseif ($this->viewMode === 'range')
                <div class="flex flex-wrap items-end gap-2">
                    <flux:input
                        type="date"
                        wire:model.live="rangeStart"
                        :max="$this->rangeEnd"
                        :label="__('From')"
                        data-test="range-start-input"
                    />
                    <flux:input
                        type="date"
                        wire:model.live="rangeEnd"
                        :min="$this->rangeStart"
                        :max="$this->todayStr"
                        :label="__('To')"
                        data-test="range-end-input"
                    />
                    <flux:input
                        type="month"
                        wire:model="exportMonth"
                        :max="$this->currentMonthStr"
                        :label="__('Export month')"
                        data-test="export-month-input"
                    />
                </div>
            @endif
        </div>
    </div>

    @if ($errors->has('export') || $errors->has('month'))
        <flux:callout
            variant="danger"
            icon="exclamation-triangle"
            :heading="$errors->first('export') ?: $errors->first('month')"
            data-test="export-error-banner"
        />
    @endif

    @if ($this->viewMode === 'range')
        @php
            $rangeSummary = $this->rangeReport;
            $clampedStartFmt = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $rangeSummary['effective_start'], $this->timezone)?->format('d/m/Y') ?? $rangeSummary['effective_start'];
            $clampedEndFmt = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $rangeSummary['effective_end'], $this->timezone)?->format('d/m/Y') ?? $rangeSummary['effective_end'];
        @endphp

        @if ($rangeSummary['was_clamped'] && $rangeSummary['academic_year'] instanceof \App\Models\AcademicYear)
            <flux:callout
                variant="warning"
                icon="information-circle"
                :heading="__('Range adjusted to one academic year')"
                :text="__('Selected dates cross an academic year boundary. Showing :start – :end (:year).', ['start' => $clampedStartFmt, 'end' => $clampedEndFmt, 'year' => $rangeSummary['academic_year']->name])"
                data-test="range-year-clamped-notice"
            />
        @endif

        <flux:card class="space-y-4 p-6" data-test="section-range-overview">
            @if ($this->rangeSectionRows->isEmpty())
                <div class="py-10 text-center">
                    <flux:heading>{{ __('No sections found for this date range') }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ __('Choose dates within an active academic year to view section attendance percentages.') }}
                    </flux:text>
                </div>
            @else
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Grade') }}</flux:table.column>
                        <flux:table.column>{{ __('Section') }}</flux:table.column>
                        <flux:table.column>{{ __('Class teacher') }}</flux:table.column>
                        <flux:table.column>{{ __('Sessions marked') }}</flux:table.column>
                        <flux:table.column>{{ __('Totals (P / A / L / H / LV)') }}</flux:table.column>
                        <flux:table.column>{{ __('Attendance %') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Export') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->rangeSectionRows as $rangeRow)
                            @php
                                $rangeSection = $rangeRow['section'];
                            @endphp
                            <flux:table.row :key="'range-'.$rangeSection->id" data-test="range-row-{{ $rangeSection->id }}">
                                <flux:table.cell variant="strong">{{ $rangeSection->grade->name }}</flux:table.cell>
                                <flux:table.cell>{{ $rangeSection->name }}</flux:table.cell>
                                <flux:table.cell>{{ $rangeSection->classTeacher?->name ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $rangeRow['session_count'] }}</flux:table.cell>
                                <flux:table.cell>
                                    @if ($rangeRow['session_count'] > 0)
                                        <span class="text-sm text-zinc-700 dark:text-zinc-300">
                                            {{ $rangeRow['present'] }} P · {{ $rangeRow['absent'] }} A · {{ $rangeRow['late'] }} L · {{ $rangeRow['half_day'] }} H · {{ $rangeRow['leave'] }} LV
                                        </span>
                                    @else
                                        <span class="text-sm text-zinc-500">—</span>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell variant="strong">
                                    {{ $rangeRow['percentage'] !== null ? number_format($rangeRow['percentage'], 1).'%' : '—' }}
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        wire:click="exportMonthlyRegister('{{ $rangeSection->id }}')"
                                        data-test="export-range-section-{{ $rangeSection->id }}"
                                    >
                                        {{ __('Monthly XLSX') }}
                                    </flux:button>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>

                <flux:text class="text-xs text-zinc-500" data-test="range-percentage-note">
                    {{ __('Attendance % counts Present and Late as full days, Half day as 0.5, and both Absent and Leave (including medical leave) against total marked days.') }}
                </flux:text>
            @endif
        </flux:card>
    @else
        @if ($this->nonWorkingLabel !== null && $this->schoolSummary['marked_sections'] === 0)
            <flux:callout
                variant="warning"
                icon="calendar"
                :heading="__(':day: no attendance', ['day' => $this->nonWorkingLabel])"
                :text="__('This date is configured as a non-working day, so new attendance sessions cannot be started.')"
                data-test="non-working-day-banner"
            />
        @elseif ($this->nonWorkingLabel !== null && $this->schoolSummary['marked_sections'] > 0)
            <flux:callout
                variant="warning"
                icon="calendar"
                :heading="__(':day (non-working day)', ['day' => $this->nonWorkingLabel])"
                :text="__('Sessions recorded earlier remain viewable and editable by Admins/Owners, while new sessions are blocked on this date.')"
                data-test="non-working-existing-banner"
            />
        @endif

        @if (! $this->academicYear instanceof \App\Models\AcademicYear)
            <flux:card class="p-6">
                <div class="py-10 text-center">
                    <flux:heading>{{ __('No academic year covers :date', ['date' => \Carbon\CarbonImmutable::parse($this->date)->format('d/m/Y')]) }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ __('Configure an active academic year covering this date to mark attendance.') }}
                    </flux:text>
                </div>
            </flux:card>
        @elseif ($this->canManage)
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4" data-test="attendance-school-totals">
                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('School attendance') }}</flux:text>
                    <div class="mt-1 text-2xl font-semibold text-zinc-900 dark:text-white">
                        {{ $this->schoolSummary['percentage'] !== null ? number_format($this->schoolSummary['percentage'], 1).'%' : '—' }}
                    </div>
                </flux:card>

                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Sections marked') }}</flux:text>
                    <div class="mt-1 text-2xl font-semibold text-zinc-900 dark:text-white">
                        {{ $this->schoolSummary['marked_sections'] }} / {{ $this->schoolSummary['total_sections'] }}
                    </div>
                </flux:card>

                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Not marked') }}</flux:text>
                    <div class="mt-1 text-2xl font-semibold text-zinc-900 dark:text-white">
                        {{ $this->schoolSummary['unmarked_sections'] }}
                    </div>
                </flux:card>

                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Present / Absent') }}</flux:text>
                    <div class="mt-1 text-2xl font-semibold text-zinc-900 dark:text-white">
                        {{ $this->schoolSummary['present'] + $this->schoolSummary['late'] }} / {{ $this->schoolSummary['absent'] }}
                    </div>
                </flux:card>
            </div>

            <flux:card class="p-6">
                @if ($this->sectionRows->isEmpty())
                    <div class="py-10 text-center">
                        <flux:heading>{{ $this->onlyUnmarked ? __('Every section has been marked') : __('No sections found for :year', ['year' => $this->academicYear->name]) }}</flux:heading>
                        <flux:text class="mt-1">
                            {{ $this->onlyUnmarked ? __('All sections in this academic year already have saved attendance for this date.') : __('Add sections under School setup before taking attendance.') }}
                        </flux:text>
                    </div>
                @else
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Grade') }}</flux:table.column>
                            <flux:table.column>{{ __('Section') }}</flux:table.column>
                            <flux:table.column>{{ __('Class teacher') }}</flux:table.column>
                            <flux:table.column>{{ __('Status') }}</flux:table.column>
                            <flux:table.column>{{ __('Counts') }}</flux:table.column>
                            <flux:table.column>{{ __('%') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Action') }}</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($this->sectionRows as $row)
                                @php
                                    $section = $row['section'];
                                    $session = $row['session'];
                                    $markUrl = route('attendance.mark', ['school' => $this->school->id, 'section' => $section->id, 'date' => $this->date]);
                                @endphp
                                <flux:table.row :key="$section->id">
                                    <flux:table.cell variant="strong">{{ $section->grade->name }}</flux:table.cell>
                                    <flux:table.cell>{{ $section->name }}</flux:table.cell>
                                    <flux:table.cell>{{ $section->classTeacher?->name ?? '—' }}</flux:table.cell>
                                    <flux:table.cell>
                                        @if ($session instanceof \App\Models\AttendanceSession)
                                            <flux:badge color="green" size="sm" data-test="status-marked-{{ $section->id }}">
                                                {{ __('Marked :time', ['time' => ($session->updated_at ?? $session->taken_at)->timezone($this->timezone)->format('g:i A')]) }}
                                            </flux:badge>
                                        @else
                                            <flux:badge color="amber" size="sm" data-test="status-unmarked-{{ $section->id }}">
                                                {{ __('Not marked') }}
                                            </flux:badge>
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        @if ($session instanceof \App\Models\AttendanceSession)
                                            <span class="text-sm text-zinc-700 dark:text-zinc-300">
                                                {{ $session->present_count }} P · {{ $session->absent_count }} A · {{ $session->late_count }} L
                                                @if ($session->half_day_count > 0) · {{ $session->half_day_count }} H @endif
                                                @if ($session->leave_count > 0) · {{ $session->leave_count }} LV @endif
                                            </span>
                                        @else
                                            <span class="text-sm text-zinc-500">
                                                {{ trans_choice('{1} :count student|[2,*] :count students', $row['student_count'], ['count' => $row['student_count']]) }}
                                            </span>
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        {{ $row['percentage'] !== null ? number_format($row['percentage'], 1).'%' : '—' }}
                                    </flux:table.cell>
                                    <flux:table.cell align="end">
                                        @if ($session instanceof \App\Models\AttendanceSession)
                                            <flux:button
                                                size="sm"
                                                variant="ghost"
                                                :href="$markUrl"
                                                wire:navigate
                                                data-test="open-mark-{{ $section->id }}"
                                            >
                                                {{ __('Edit') }}
                                            </flux:button>
                                        @elseif ($this->nonWorkingLabel === null && ! $this->academicYear->isClosed())
                                            <flux:button
                                                size="sm"
                                                variant="primary"
                                                :href="$markUrl"
                                                wire:navigate
                                                data-test="open-mark-{{ $section->id }}"
                                            >
                                                {{ __('Take attendance') }}
                                            </flux:button>
                                        @else
                                            <flux:button
                                                size="sm"
                                                variant="ghost"
                                                :href="$markUrl"
                                                wire:navigate
                                                data-test="open-mark-{{ $section->id }}"
                                            >
                                                {{ __('View') }}
                                            </flux:button>
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                @endif
            </flux:card>
        @else
            @if ($this->sectionRows->isEmpty())
                <flux:card class="p-6">
                    <div class="py-10 text-center">
                        <flux:heading>{{ __('No sections assigned to you') }}</flux:heading>
                        <flux:text class="mt-1">
                            {{ __('Ask a school admin to assign you as class teacher on a section before marking daily attendance.') }}
                        </flux:text>
                    </div>
                </flux:card>
            @else
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($this->sectionRows as $row)
                        @php
                            $section = $row['section'];
                            $session = $row['session'];
                            $markUrl = route('attendance.mark', ['school' => $this->school->id, 'section' => $section->id, 'date' => $this->date]);
                        @endphp
                        <flux:card class="flex flex-col justify-between gap-4 p-5" wire:key="teacher-card-{{ $section->id }}">
                            <div class="space-y-2">
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <flux:heading size="lg">{{ $section->grade->name }} – {{ $section->name }}</flux:heading>
                                        <flux:text class="text-xs text-zinc-500">
                                            {{ trans_choice('{1} :count student|[2,*] :count students', $row['student_count'], ['count' => $row['student_count']]) }}
                                        </flux:text>
                                    </div>

                                    @if ($session instanceof \App\Models\AttendanceSession)
                                        <flux:badge color="green" size="sm">{{ __('Marked') }}</flux:badge>
                                    @else
                                        <flux:badge color="amber" size="sm">{{ __('Not marked') }}</flux:badge>
                                    @endif
                                </div>

                                @if ($session instanceof \App\Models\AttendanceSession)
                                    <flux:text class="text-sm font-medium text-zinc-800 dark:text-zinc-200">
                                        {{ __('Marked :time · :present/:total present', [
                                            'time' => ($session->updated_at ?? $session->taken_at)->timezone($this->timezone)->format('g:i A'),
                                            'present' => $row['present_like_count'],
                                            'total' => $row['marked_count'],
                                        ]) }}
                                    </flux:text>
                                @else
                                    <flux:text class="text-sm text-zinc-500">
                                        {{ __('Not marked yet for today.') }}
                                    </flux:text>
                                @endif
                            </div>

                            <div class="flex flex-col gap-2">
                                <flux:button
                                    :variant="$session instanceof \App\Models\AttendanceSession ? 'outline' : 'primary'"
                                    :href="$markUrl"
                                    wire:navigate
                                    class="min-h-11 w-full"
                                    data-test="teacher-mark-button-{{ $section->id }}"
                                >
                                    @if ($this->nonWorkingLabel !== null || $this->academicYear->isClosed())
                                        {{ __('View attendance') }}
                                    @elseif ($session instanceof \App\Models\AttendanceSession)
                                        {{ __('Update attendance') }}
                                    @else
                                        {{ __('Take attendance') }}
                                    @endif
                                </flux:button>

                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    wire:click="exportMonthlyRegister('{{ $section->id }}')"
                                    data-test="export-teacher-section-{{ $section->id }}"
                                >
                                    {{ __('Export monthly XLSX') }}
                                </flux:button>
                            </div>
                        </flux:card>
                    @endforeach
                </div>
            @endif
        @endif
    @endif
</div>
