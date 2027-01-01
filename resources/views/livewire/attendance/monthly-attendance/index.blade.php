<div class="flex flex-col gap-5">
    @php
        $section = $this->selectedSection;
        $register = $this->register;
        $academicYear = $this->academicYear;
        $currentMonthStr = $this->currentMonthStr;
        $selectedMonth = $this->selectedMonth;
        $monthLabel = $this->monthStart->format('F Y');
        $statusCases = \App\Enums\AttendanceStatus::cases();
        $gridColumnCount = $register !== null ? count($register['days']) + count($statusCases) + 2 : 0;
    @endphp

    <flux:heading class="text-xl">{{ __('Monthly attendance') }}</flux:heading>

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
            <div class="flex w-full items-center gap-2 md:w-auto">
                <flux:button
                    icon="chevron-left"
                    wire:click="shiftMonth(-1)"
                    :aria-label="__('Previous month')"
                    data-test="register-previous-month"
                />
                <div class="flex-1 md:w-44 md:flex-none">
                    <flux:input
                        type="month"
                        wire:model.live="month"
                        :max="$currentMonthStr"
                        :aria-label="__('Attendance month')"
                        data-test="register-month-input"
                    />
                </div>
                <flux:button
                    icon="chevron-right"
                    wire:click="shiftMonth(1)"
                    :disabled="$selectedMonth >= $currentMonthStr"
                    :aria-label="__('Next month')"
                    data-test="register-next-month"
                />
            </div>

            @if ($this->sectionOptions->isNotEmpty())
                <div class="w-full md:w-56">
                    <flux:select wire:model.live="sectionId" :aria-label="__('Section')" data-test="register-section-select">
                        @foreach ($this->sectionOptions as $sectionOption)
                            <flux:select.option :value="$sectionOption->id" wire:key="register-section-{{ $sectionOption->id }}">
                                {{ $sectionOption->schoolClass->name }} – {{ $sectionOption->name }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            @endif

            @if ($section !== null)
                <div class="w-full md:w-auto md:ml-auto">
                    <flux:button
                        icon="arrow-down-tray"
                        wire:click="export"
                        wire:loading.attr="disabled"
                        wire:target="export"
                        class="w-full md:w-auto"
                        data-test="export-monthly-register"
                    >
                        {{ __('Export XLSX') }}
                    </flux:button>
                </div>
            @endif
        </div>

        @if ($register === null || $section === null)
            <div class="mt-5 rounded-lg border border-dashed border-zinc-300 px-6 py-10 text-center dark:border-white/15" data-test="register-empty-state">
                <flux:heading>{{ __('No monthly attendance to show') }}</flux:heading>
                <flux:text class="mt-1">
                    @if ($academicYear === null)
                        {{ __('No academic year covers :month.', ['month' => $monthLabel]) }}
                    @elseif ($this->canManage)
                        {{ __('No sections in :year yet.', ['year' => $academicYear->name]) }}
                    @else
                        {{ __('You are not the class teacher of any section in :year.', ['year' => $academicYear->name]) }}
                    @endif
                </flux:text>
            </div>
        @else
            <div class="mt-5 flex flex-wrap items-center gap-x-4 gap-y-2" data-test="register-summary">
                <flux:heading>{{ $section->schoolClass->name }} – {{ $section->name }} · {{ $monthLabel }}</flux:heading>
                @if ($section->classTeacher !== null)
                    @php
                        $classTeacher = $section->classTeacher;
                        $classTeacherMembershipId = $this->classTeacherProfileMembershipId;
                    @endphp
                    <div class="flex items-center gap-2 text-sm">
                        <flux:text>{{ __('Class teacher:') }}</flux:text>
                        @if ($classTeacherMembershipId !== null)
                            <flux:link
                                :href="route('staff.show', ['school' => $this->school->id, 'membership' => $classTeacherMembershipId])"
                                wire:navigate
                                variant="subtle"
                                class="inline-flex items-center gap-2"
                                data-test="register-teacher-link"
                            >
                                <flux:avatar size="xs" :src="$classTeacher->avatarUrl()" :name="$classTeacher->name" :initials="$classTeacher->initials()" color="auto" />
                                <span>{{ $classTeacher->name }}</span>
                            </flux:link>
                        @else
                            <span class="inline-flex items-center gap-2 text-zinc-700 dark:text-zinc-300">
                                <flux:avatar size="xs" :src="$classTeacher->avatarUrl()" :name="$classTeacher->name" :initials="$classTeacher->initials()" color="auto" />
                                <span>{{ $classTeacher->name }}</span>
                            </span>
                        @endif
                    </div>
                @endif
                <flux:text>
                    {{ $register['percentage'] !== null ? __(':percentage% attendance', ['percentage' => number_format($register['percentage'], 1)]) : __('No attendance marked yet') }}
                </flux:text>
            </div>

            <div class="mt-4 overflow-x-auto rounded-lg border border-zinc-200 dark:border-white/10" data-drag-scroll data-test="monthly-register-grid">
                <table class="min-w-full border-collapse text-xs tabular-nums">
                    <thead class="bg-zinc-100 text-zinc-800 dark:bg-zinc-800 dark:text-white">
                        <tr>
                            <th scope="col" class="sticky left-0 z-10 min-w-44 bg-zinc-100 px-3 py-2 text-left font-semibold dark:bg-zinc-800">{{ __('Student') }}</th>
                            @foreach ($register['days'] as $day)
                                <th scope="col" class="min-w-7 px-1 py-2 text-center font-semibold {{ $day['is_non_working'] ? 'text-zinc-400 dark:text-zinc-500' : '' }}" wire:key="register-day-{{ $day['day'] }}">
                                    <span class="block">{{ $day['day'] }}</span>
                                    <span class="block font-normal text-zinc-500 dark:text-zinc-400">{{ $day['weekday_initial'] }}</span>
                                </th>
                            @endforeach
                            @foreach ($statusCases as $statusOption)
                                <th scope="col" class="min-w-8 border-l border-zinc-200 px-1.5 py-2 text-center font-semibold dark:border-white/10" title="{{ $statusOption->label() }}">{{ $statusOption->shortLabel() }}</th>
                            @endforeach
                            <th scope="col" class="min-w-12 border-l border-zinc-200 px-2 py-2 text-center font-semibold dark:border-white/10">%</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($register['rows'] as $row)
                            <tr class="border-t border-zinc-200 dark:border-white/10" wire:key="register-row-{{ $row['enrollment_id'] }}" data-test="register-row-{{ $row['enrollment_id'] }}">
                                <th scope="row" class="sticky left-0 z-10 whitespace-nowrap bg-white px-3 py-1.5 text-left font-medium text-zinc-800 dark:bg-zinc-900 dark:text-zinc-200">
                                    <span class="inline-flex items-center gap-2">
                                        <span class="inline-block w-6 text-zinc-500 dark:text-zinc-400">{{ $row['roll_number'] ?? '—' }}</span>
                                        <flux:avatar size="xs" :src="\App\Models\Student::photoUrlFor($row['photo_path'])" :name="$row['student_name']" :initials="\App\Models\Student::initialsFor($row['student_name'])" color="auto" />
                                        {{ $row['student_name'] }}
                                    </span>
                                </th>
                                @foreach ($register['days'] as $day)
                                    @php
                                        $cell = $row['cells'][$day['day']] ?? null;
                                        $cellStatus = is_string($cell) ? \App\Enums\AttendanceStatus::tryFrom($cell) : null;
                                        $cellClasses = match (true) {
                                            $cellStatus === \App\Enums\AttendanceStatus::Present => 'text-emerald-700 dark:text-emerald-400',
                                            $cellStatus === \App\Enums\AttendanceStatus::Absent => 'bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300',
                                            $cellStatus === \App\Enums\AttendanceStatus::Late => 'text-amber-700 dark:text-amber-400',
                                            $cellStatus === \App\Enums\AttendanceStatus::HalfDay => 'text-sky-700 dark:text-sky-400',
                                            $cellStatus === \App\Enums\AttendanceStatus::Leave => 'bg-violet-50 text-violet-700 dark:bg-violet-500/15 dark:text-violet-300',
                                            $cell === '-' => 'bg-zinc-50 text-zinc-400 dark:bg-white/5 dark:text-zinc-500',
                                            $cell === null => 'bg-zinc-100/70 dark:bg-white/5',
                                            default => '',
                                        };
                                    @endphp
                                    <td class="px-1 py-1.5 text-center font-semibold {{ $cellClasses }}">{{ $cellStatus?->shortLabel() ?? ($cell === '-' ? '–' : '') }}</td>
                                @endforeach
                                @foreach ($statusCases as $statusOption)
                                    <td class="border-l border-zinc-200 px-1.5 py-1.5 text-center text-zinc-700 dark:border-white/10 dark:text-zinc-300">{{ $row['counts'][$statusOption->value] ?? 0 }}</td>
                                @endforeach
                                <td class="border-l border-zinc-200 px-2 py-1.5 text-center font-semibold dark:border-white/10 {{ $row['percentage'] !== null && $row['percentage'] < $this->school->attendanceMinimumPercentage() ? 'text-rose-600 dark:text-rose-400' : 'text-zinc-800 dark:text-zinc-200' }}">
                                    {{ $row['percentage'] !== null ? number_format($row['percentage'], 1) : '—' }}
                                </td>
                            </tr>
                        @empty
                            <tr class="border-t border-zinc-200 dark:border-white/10" data-test="register-empty-row">
                                <td colspan="{{ $gridColumnCount }}" class="px-3 py-6 text-center text-sm text-zinc-600 dark:text-zinc-300">
                                    {{ __('No students were on this register in :month.', ['month' => $monthLabel]) }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                    @if ($register['rows'] !== [])
                        <tfoot class="bg-zinc-50 dark:bg-white/5">
                            <tr class="border-t border-zinc-200 dark:border-white/10" data-test="register-daily-present">
                                <th scope="row" class="sticky left-0 z-10 whitespace-nowrap bg-zinc-50 px-3 py-2 text-left font-semibold text-zinc-800 dark:bg-zinc-800 dark:text-white">{{ __('Present each day') }}</th>
                                @foreach ($register['days'] as $day)
                                    @php($dailyPresent = $register['daily_present'][$day['day']] ?? null)
                                    <td class="px-1 py-2 text-center font-semibold text-zinc-700 dark:text-zinc-300">{{ $dailyPresent ?? ($day['is_non_working'] ? '–' : '') }}</td>
                                @endforeach
                                @foreach ($statusCases as $statusOption)
                                    <td class="border-l border-zinc-200 px-1.5 py-2 text-center font-semibold text-zinc-700 dark:border-white/10 dark:text-zinc-300">{{ $register['totals'][$statusOption->value] ?? 0 }}</td>
                                @endforeach
                                <td class="border-l border-zinc-200 px-2 py-2 text-center font-semibold text-zinc-800 dark:border-white/10 dark:text-white">
                                    {{ $register['percentage'] !== null ? number_format($register['percentage'], 1) : '—' }}
                                </td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>

            <div class="mt-4 flex flex-wrap items-center gap-2" data-test="register-legend">
                @foreach ($statusCases as $statusOption)
                    <flux:badge :color="$statusOption->badgeColor()" size="sm" wire:key="register-legend-{{ $statusOption->value }}">
                        {{ $statusOption->shortLabel() }} · {{ $statusOption->label() }}
                    </flux:badge>
                @endforeach
                <flux:badge color="zinc" size="sm">– · {{ __('Holiday or weekly off') }}</flux:badge>
                <flux:text class="text-xs">{{ __('A blank cell is a working day not marked yet. A grey cell means the student was not on this register that day.') }}</flux:text>
            </div>
        @endif
    </flux:card>
</div>
