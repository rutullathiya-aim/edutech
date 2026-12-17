@php
    $student = $this->student;
@endphp

<div class="grid gap-6 lg:grid-cols-2" data-test="student-tab-panel-profile">
    <flux:card class="space-y-2.5">
        <div class="flex items-center gap-2.5">
            <flux:icon.user variant="outline" class="size-5 text-[var(--color-accent)]" />
            <flux:heading size="lg">{{ __('Basic details') }}</flux:heading>
        </div>

        <flux:separator />

        <dl class="grid grid-cols-1 gap-y-3 sm:grid-cols-[10.5rem_1fr] sm:gap-x-4">
            <dt><flux:text>{{ __('Admission number') }}</flux:text></dt>
            <dd><flux:heading class="font-mono">{{ $student->admission_no }}</flux:heading></dd>

            <dt><flux:text>{{ __('Admission date') }}</flux:text></dt>
            <dd><flux:heading>{{ \App\Support\IndianDate::format($student->admission_date) }}</flux:heading></dd>

            <dt><flux:text>{{ __('Date of birth') }}</flux:text></dt>
            <dd><flux:heading>{{ \App\Support\IndianDate::format($student->date_of_birth) }}</flux:heading></dd>

            <dt><flux:text>{{ __('Gender') }}</flux:text></dt>
            <dd><flux:heading>{{ $student->gender->label() }}</flux:heading></dd>

            <dt><flux:text>{{ __('Nationality') }}</flux:text></dt>
            <dd><flux:heading>{{ $student->nationality }}</flux:heading></dd>

            <dt><flux:text>{{ __('Mother tongue') }}</flux:text></dt>
            <dd><flux:heading>{{ $student->mother_tongue ?? '—' }}</flux:heading></dd>

            <dt><flux:text>{{ __('Blood group') }}</flux:text></dt>
            <dd><flux:heading>{{ $student->blood_group?->label() ?? '—' }}</flux:heading></dd>
        </dl>
    </flux:card>

    <flux:card class="space-y-2.5">
        <div class="flex items-center gap-2.5">
            <flux:icon.map-pin variant="outline" class="size-5 text-[var(--color-accent)]" />
            <flux:heading size="lg">{{ __('Address and schooling') }}</flux:heading>
        </div>

        <flux:separator />

        <dl class="grid grid-cols-1 gap-y-3 sm:grid-cols-[10.5rem_1fr] sm:gap-x-4">
            <dt><flux:text>{{ __('Address') }}</flux:text></dt>
            <dd><flux:heading>{{ $student->address_line ?? '—' }}</flux:heading></dd>

            <dt><flux:text>{{ __('City / Village') }}</flux:text></dt>
            <dd><flux:heading>{{ $student->city ?? '—' }}</flux:heading></dd>

            <dt><flux:text>{{ __('State / UT') }}</flux:text></dt>
            <dd><flux:heading>{{ $student->state?->value ?? '—' }}</flux:heading></dd>

            <dt><flux:text>{{ __('PIN code') }}</flux:text></dt>
            <dd><flux:heading>{{ $student->pincode ?? '—' }}</flux:heading></dd>

            <dt><flux:text>{{ __('Previous school') }}</flux:text></dt>
            <dd><flux:heading>{{ $student->previous_school ?? '—' }}</flux:heading></dd>

            <dt><flux:text>{{ __('Previous TC number') }}</flux:text></dt>
            <dd><flux:heading>{{ $student->previous_tc_no ?? '—' }}</flux:heading></dd>

            <dt><flux:text>{{ __('DPDP consent') }}</flux:text></dt>
            <dd>
                <flux:heading>
                    @if ($student->consent_recorded_at !== null)
                        {{ $student->consent_recorded_at->timezone(\App\Support\IndianDate::TIMEZONE)->format('d/m/Y H:i') }}
                        @if ($student->consentRecordedBy !== null)
                            <flux:text inline>({{ $student->consentRecordedBy->name }})</flux:text>
                        @endif
                    @else
                        {{ __('Not recorded') }}
                    @endif
                </flux:heading>
            </dd>
        </dl>
    </flux:card>

    @if ($this->canViewSensitive)
        <flux:card class="space-y-2.5 lg:col-span-2" data-test="sensitive-student-details">
            <div class="flex items-center gap-2.5">
                <flux:icon.shield-check variant="outline" class="size-5 text-[var(--color-accent)]" />
                <flux:heading size="lg">{{ __('Statutory and sensitive details') }}</flux:heading>
            </div>

            <flux:separator />

            <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div class="space-y-1">
                    <dt><flux:text>{{ __('Social category') }}</flux:text></dt>
                    <dd><flux:heading>{{ $student->social_category?->label() ?? '—' }}</flux:heading></dd>
                </div>

                <div class="space-y-1">
                    <dt><flux:text>{{ __('Religion') }}</flux:text></dt>
                    <dd><flux:heading>{{ $student->religion ?? '—' }}</flux:heading></dd>
                </div>

                <div class="space-y-1">
                    <dt><flux:text>{{ __('APAAR ID') }}</flux:text></dt>
                    <dd><flux:heading class="font-mono">{{ $student->apaar_id ?? '—' }}</flux:heading></dd>
                </div>

                <div class="space-y-1">
                    <dt><flux:text>{{ __('UDISE+ PEN') }}</flux:text></dt>
                    <dd><flux:heading class="font-mono">{{ $student->pen ?? '—' }}</flux:heading></dd>
                </div>

                <div class="space-y-1">
                    <dt><flux:text>{{ __('Aadhaar (last 4 digits)') }}</flux:text></dt>
                    <dd><flux:heading class="font-mono">{{ $student->aadhaar_last4 ?? '—' }}</flux:heading></dd>
                </div>
            </dl>
        </flux:card>
    @endif

    @if ($this->canViewAttendance)
        @php
            $attendance = $this->attendanceSummary;
        @endphp
        <flux:card class="space-y-4 lg:col-span-2" data-test="student-attendance-section">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <div class="flex items-center gap-2.5">
                        <flux:icon.calendar-days variant="outline" class="size-5 text-[var(--color-accent)]" />
                        <flux:heading size="lg">
                            {{ __('Attendance') }}@if ($attendance['academic_year_name'] !== null) · {{ $attendance['academic_year_name'] }}@endif
                        </flux:heading>
                    </div>
                    <flux:text class="mt-0.5">
                        {{ trans_choice('{0} No attendance recorded yet|{1} 1 day marked|[2,*] :count days marked', $attendance['totals']['days_marked'], ['count' => $attendance['totals']['days_marked']]) }}
                    </flux:text>
                </div>

                <div class="flex flex-col items-start gap-1 sm:items-end">
                    <div class="text-2xl font-semibold text-zinc-900 dark:text-white" data-test="student-attendance-percentage">
                        {{ $attendance['percentage'] !== null ? number_format($attendance['percentage'], 1).'%' : '—' }}
                    </div>

                    @if ($attendance['below_threshold'])
                        <flux:badge color="amber" size="sm" data-test="below-75-attendance-badge">
                            &#9679; {{ __('Below :threshold%', ['threshold' => (int) \App\Enums\AttendanceStatus::MINIMUM_PERCENTAGE]) }}
                        </flux:badge>
                    @endif
                </div>
            </div>

            <div class="grid grid-cols-5 gap-2 text-center" data-test="student-attendance-totals">
                <div class="rounded-lg border border-zinc-200 p-2 dark:border-zinc-700">
                    <flux:text size="sm">{{ __('P') }}</flux:text>
                    <flux:heading class="text-base font-semibold">{{ $attendance['totals']['present'] }}</flux:heading>
                </div>
                <div class="rounded-lg border border-zinc-200 p-2 dark:border-zinc-700">
                    <flux:text size="sm">{{ __('A') }}</flux:text>
                    <flux:heading class="text-base font-semibold">{{ $attendance['totals']['absent'] }}</flux:heading>
                </div>
                <div class="rounded-lg border border-zinc-200 p-2 dark:border-zinc-700">
                    <flux:text size="sm">{{ __('L') }}</flux:text>
                    <flux:heading class="text-base font-semibold">{{ $attendance['totals']['late'] }}</flux:heading>
                </div>
                <div class="rounded-lg border border-zinc-200 p-2 dark:border-zinc-700">
                    <flux:text size="sm">{{ __('H') }}</flux:text>
                    <flux:heading class="text-base font-semibold">{{ $attendance['totals']['half_day'] }}</flux:heading>
                </div>
                <div class="rounded-lg border border-zinc-200 p-2 dark:border-zinc-700">
                    <flux:text size="sm">{{ __('LV') }}</flux:text>
                    <flux:heading class="text-base font-semibold">{{ $attendance['totals']['leave'] }}</flux:heading>
                </div>
            </div>

            @if ($attendance['months'] !== [])
                <div class="space-y-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                    @foreach ($attendance['months'] as $month)
                        <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-700" wire:key="att-month-{{ $month['month_key'] }}" data-test="attendance-month-{{ $month['month_key'] }}">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <flux:heading>{{ $month['month_label'] }}</flux:heading>
                                <div class="flex flex-wrap items-center gap-3 text-sm">
                                    <flux:text>
                                        {{ $month['present'] }} P · {{ $month['absent'] }} A · {{ $month['late'] }} L · {{ $month['half_day'] }} H · {{ $month['leave'] }} LV
                                    </flux:text>
                                    <flux:heading class="font-semibold">
                                        {{ $month['percentage'] !== null ? number_format($month['percentage'], 1).'%' : '—' }}
                                    </flux:heading>
                                </div>
                            </div>

                            @if ($month['missed_dates'] !== [])
                                <div class="mt-2 flex flex-wrap gap-2">
                                    @foreach ($month['missed_dates'] as $missed)
                                        <flux:badge
                                            :color="$missed['status_value'] === 'absent' ? 'rose' : ($missed['status_value'] === 'half_day' ? 'sky' : 'violet')"
                                            size="sm"
                                        >
                                            {{ $missed['date'].' · '.$missed['short_label'].($missed['remark'] !== null ? ' ('.$missed['remark'].')' : '') }}
                                        </flux:badge>
                                    @endforeach
                                </div>
                            @else
                                <flux:text size="sm" class="mt-1">
                                    {{ __('No absences, half days, or leaves recorded.') }}
                                </flux:text>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            <flux:text size="sm" data-test="attendance-calculation-note">
                {{ __('Present and Late count in full, Half day counts as half, and both Absent and Leave (including medical leave) count against total attendance days.') }}
            </flux:text>
        </flux:card>
    @endif
</div>
