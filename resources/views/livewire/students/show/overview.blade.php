@php
    $student = $this->student;
@endphp

<div class="grid gap-5 lg:grid-cols-2" data-test="student-tab-panel-overview">
    <flux:card body="separated" class="p-0!">
        <flux:card.header class="flex items-center gap-2.5">
            <flux:icon.user variant="outline" class="size-5 text-(--color-accent)" />
            <flux:heading size="lg">{{ __('Personal Information') }}</flux:heading>
        </flux:card.header>

        <flux:card.body class="px-6 py-3">
            <dl class="divide-y divide-zinc-800/10 dark:divide-white/10">
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Full Name') }}</flux:heading></dt>
                    <dd><flux:text>{{ $student->name }}</flux:text></dd>
                </div>
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Admission Number') }}</flux:heading></dt>
                    <dd><flux:text>{{ $student->admission_no }}</flux:text></dd>
                </div>
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Admission Date') }}</flux:heading></dt>
                    <dd><flux:text>{{ \App\Support\IndianDate::format($student->admission_date) }}</flux:text></dd>
                </div>
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Date of Birth') }}</flux:heading></dt>
                    <dd><flux:text>{{ \App\Support\IndianDate::format($student->date_of_birth) }}</flux:text></dd>
                </div>
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Gender') }}</flux:heading></dt>
                    <dd><flux:text>{{ $student->gender->label() }}</flux:text></dd>
                </div>
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Nationality') }}</flux:heading></dt>
                    <dd><flux:text>{{ $student->nationality }}</flux:text></dd>
                </div>
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Mother Tongue') }}</flux:heading></dt>
                    <dd><flux:text>{{ $student->mother_tongue ?? '—' }}</flux:text></dd>
                </div>
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Blood Group') }}</flux:heading></dt>
                    <dd><flux:text>{{ $student->blood_group?->label() ?? '—' }}</flux:text></dd>
                </div>
            </dl>
        </flux:card.body>
    </flux:card>

    <flux:card body="separated" class="p-0!">
        <flux:card.header class="flex items-center gap-2.5">
            <flux:icon.map-pin variant="outline" class="size-5 text-(--color-accent)" />
            <flux:heading size="lg">{{ __('Address and Schooling') }}</flux:heading>
        </flux:card.header>

        <flux:card.body class="px-6 py-3">
            <dl class="divide-y divide-zinc-800/10 dark:divide-white/10">
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Address') }}</flux:heading></dt>
                    <dd><flux:text>{{ $student->address_line ?? '—' }}</flux:text></dd>
                </div>
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('City / Village') }}</flux:heading></dt>
                    <dd><flux:text>{{ $student->city ?? '—' }}</flux:text></dd>
                </div>
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('State / UT') }}</flux:heading></dt>
                    <dd><flux:text>{{ $student->state?->value ?? '—' }}</flux:text></dd>
                </div>
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('PIN Code') }}</flux:heading></dt>
                    <dd><flux:text>{{ $student->pincode ?? '—' }}</flux:text></dd>
                </div>
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Previous School') }}</flux:heading></dt>
                    <dd><flux:text>{{ $student->previous_school ?? '—' }}</flux:text></dd>
                </div>
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Previous TC Number') }}</flux:heading></dt>
                    <dd><flux:text>{{ $student->previous_tc_no ?? '—' }}</flux:text></dd>
                </div>
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('DPDP Consent') }}</flux:heading></dt>
                    <dd>
                        <flux:text>
                            @if ($student->consent_recorded_at !== null)
                                {{ $student->consent_recorded_at->format('d/m/Y H:i') }}
                                @if ($student->consentRecordedBy !== null)
                                    ({{ $student->consentRecordedBy->name }})
                                @endif
                            @else
                                {{ __('Not recorded') }}
                            @endif
                        </flux:text>
                    </dd>
                </div>
            </dl>
        </flux:card.body>
    </flux:card>

    @if ($this->canViewSensitive)
        <flux:card body="separated" class="p-0!" data-test="sensitive-student-details">
            <flux:card.header class="flex items-center gap-2.5">
                <flux:icon.shield-check variant="outline" class="size-5 text-(--color-accent)" />
                <flux:heading size="lg">{{ __('Statutory and Sensitive Details') }}</flux:heading>
            </flux:card.header>

            <flux:card.body class="px-6 py-3">
                <dl class="divide-y divide-zinc-800/10 dark:divide-white/10">
                    <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                        <dt><flux:heading>{{ __('Social Category') }}</flux:heading></dt>
                        <dd><flux:text>{{ $student->social_category?->label() ?? '—' }}</flux:text></dd>
                    </div>
                    <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                        <dt><flux:heading>{{ __('Religion') }}</flux:heading></dt>
                        <dd><flux:text>{{ $student->religion?->label() ?? '—' }}</flux:text></dd>
                    </div>
                    <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                        <dt><flux:heading>{{ __('APAAR ID') }}</flux:heading></dt>
                        <dd><flux:text>{{ $student->apaar_id ?? '—' }}</flux:text></dd>
                    </div>
                    <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                        <dt><flux:heading>{{ __('UDISE+ PEN') }}</flux:heading></dt>
                        <dd><flux:text>{{ $student->pen ?? '—' }}</flux:text></dd>
                    </div>
                    <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                        <dt><flux:heading>{{ __('Aadhaar (last 4 digits)') }}</flux:heading></dt>
                        <dd><flux:text>{{ $student->aadhaar_last4 ?? '—' }}</flux:text></dd>
                    </div>
                </dl>
            </flux:card.body>
        </flux:card>
    @endif

    <flux:card body="separated" class="p-0!" data-test="profile-admission-documents">
        <flux:card.header class="flex items-center gap-2.5">
            <flux:icon.document-check variant="outline" class="size-5 text-(--color-accent)" />
            <flux:heading size="lg">{{ __('Admission Documents') }}</flux:heading>
        </flux:card.header>

        <flux:card.body class="px-6 py-3">
            <dl class="divide-y divide-zinc-800/10 dark:divide-white/10">
                @foreach ($student->expectedDocuments($this->canViewSensitive) as $document)
                    @php
                        $receivedOn = $student->documentReceivedOn($document);
                    @endphp
                    <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4" wire:key="profile-document-{{ $document->value }}" data-test="profile-document-{{ $document->value }}">
                        <dt><flux:heading>{{ $document->label() }}</flux:heading></dt>
                        <dd>
                            @if ($receivedOn !== null)
                                <flux:badge color="green" size="sm">
                                    {{ __('Received :date', ['date' => \App\Support\IndianDate::format($receivedOn)]) }}
                                </flux:badge>
                            @else
                                <flux:badge color="amber" size="sm">{{ __('Pending') }}</flux:badge>
                            @endif
                        </dd>
                    </div>
                @endforeach
            </dl>
        </flux:card.body>
    </flux:card>

    @if ($this->canViewAttendance)
        @php
            $attendance = $this->attendanceSummary;
        @endphp
        <flux:card body="separated" class="p-0! lg:col-span-2" data-test="student-attendance-section">
            <flux:card.header class="flex items-center gap-2.5">
                <flux:icon.calendar-days variant="outline" class="size-5 text-(--color-accent)" />
                <flux:heading size="lg">
                    {{ __('Attendance') }}@if ($attendance['academic_year_name'] !== null) · {{ $attendance['academic_year_name'] }}@endif
                </flux:heading>
            </flux:card.header>

            <flux:card.body class="space-y-4 p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <flux:text>
                        {{ trans_choice('{0} No attendance recorded yet|{1} 1 day marked|[2,*] :count days marked', $attendance['totals']['days_marked'], ['count' => $attendance['totals']['days_marked']]) }}
                    </flux:text>
                </div>

                <div class="flex flex-col items-start gap-1 sm:items-end">
                    <div class="text-2xl font-semibold text-zinc-900 dark:text-white" data-test="student-attendance-percentage">
                        {{ $attendance['percentage'] !== null ? number_format($attendance['percentage'], 1).'%' : '—' }}
                    </div>

                    @if ($attendance['below_threshold'])
                        <flux:badge color="amber" size="sm" data-test="below-75-attendance-badge">
                            <span aria-hidden="true">&#9679;</span> {{ __('Below :threshold%', ['threshold' => $this->school->attendanceMinimumPercentage()]) }}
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
            </flux:card.body>
        </flux:card>
    @endif
</div>
