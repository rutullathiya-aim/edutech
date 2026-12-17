<div class="mx-auto flex w-full max-w-5xl flex-1 flex-col gap-6 py-4">
    @php
        $student = $this->student;
        $orderedEnrollments = $student->enrollments
            ->sortByDesc(static fn ($row): string => ($row->academicYear->is_current ? '1' : '0').$row->academicYear->starts_on->format('Y-m-d'));
        $currentEnrollment = $orderedEnrollments->first();
    @endphp

    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <flux:heading size="xl">{{ $student->name }}</flux:heading>
                <flux:badge
                    :color="$student->status === \App\Enums\StudentStatus::Active ? 'green' : ($student->status === \App\Enums\StudentStatus::PassedOut ? 'sky' : 'zinc')"
                    size="sm"
                >
                    {{ $student->status->label() }}
                </flux:badge>
            </div>

            <div class="flex flex-wrap items-center gap-3 text-sm text-zinc-600 dark:text-zinc-400">
                <span class="font-mono">{{ $student->admission_no }}</span>

                @if ($currentEnrollment !== null)
                    <span>· {{ $currentEnrollment->section->schoolClass->name }} - {{ $currentEnrollment->section->name }}</span>
                    @if ($currentEnrollment->roll_number !== null)
                        <span>· {{ __('Roll :roll', ['roll' => $currentEnrollment->roll_number]) }}</span>
                    @endif
                @endif
            </div>
        </div>

        <div class="flex items-center gap-2">
            <flux:button
                variant="ghost"
                :href="route('students.index', ['school' => $this->school->id])"
                wire:navigate
            >
                {{ __('Back to students') }}
            </flux:button>

            @if ($this->canManage)
                <flux:button
                    variant="primary"
                    icon="pencil-square"
                    :href="route('students.edit', ['school' => $this->school->id, 'student' => $student->id])"
                    wire:navigate
                    data-test="edit-student-profile-button"
                >
                    {{ __('Edit student') }}
                </flux:button>
            @endif
        </div>
    </div>

    <div class="flex flex-wrap items-center gap-2">
        <flux:button
            :variant="$activeTab === 'profile' ? 'primary' : 'outline'"
            wire:click="setTab('profile')"
            data-test="tab-profile"
        >
            {{ __('Profile') }}
        </flux:button>

        <flux:button
            :variant="$activeTab === 'guardians' ? 'primary' : 'outline'"
            wire:click="setTab('guardians')"
            data-test="tab-guardians"
        >
            {{ __('Guardians') }}
        </flux:button>

        <flux:button
            :variant="$activeTab === 'history' ? 'primary' : 'outline'"
            wire:click="setTab('history')"
            data-test="tab-history"
        >
            {{ __('Enrollment history') }}
        </flux:button>

        @if ($this->canViewFees)
            <flux:button
                :variant="$activeTab === 'fees' ? 'primary' : 'outline'"
                wire:click="setTab('fees')"
                data-test="tab-fees"
            >
                {{ __('Fees') }}
            </flux:button>
        @endif
    </div>

    @if ($activeTab === 'profile')
        <div class="grid gap-6 md:grid-cols-2">
            <flux:card class="space-y-4 p-6">
                <flux:heading size="lg">{{ __('Basic details') }}</flux:heading>

                <dl class="grid grid-cols-2 gap-3 text-sm">
                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Admission number') }}</dt>
                    <dd class="font-medium">{{ $student->admission_no }}</dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Admission date') }}</dt>
                    <dd class="font-medium">{{ \App\Support\IndianDate::format($student->admission_date) }}</dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Date of birth') }}</dt>
                    <dd class="font-medium">{{ \App\Support\IndianDate::format($student->date_of_birth) }}</dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Gender') }}</dt>
                    <dd class="font-medium">{{ $student->gender->label() }}</dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Nationality') }}</dt>
                    <dd class="font-medium">{{ $student->nationality }}</dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Mother tongue') }}</dt>
                    <dd class="font-medium">{{ $student->mother_tongue ?? '—' }}</dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Blood group') }}</dt>
                    <dd class="font-medium">{{ $student->blood_group?->label() ?? '—' }}</dd>
                </dl>
            </flux:card>

            <flux:card class="space-y-4 p-6">
                <flux:heading size="lg">{{ __('Address and schooling') }}</flux:heading>

                <dl class="grid grid-cols-2 gap-3 text-sm">
                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Address') }}</dt>
                    <dd class="font-medium">{{ $student->address_line ?? '—' }}</dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('City / Village') }}</dt>
                    <dd class="font-medium">{{ $student->city ?? '—' }}</dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('State / UT') }}</dt>
                    <dd class="font-medium">{{ $student->state?->value ?? '—' }}</dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('PIN code') }}</dt>
                    <dd class="font-medium">{{ $student->pincode ?? '—' }}</dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Previous school') }}</dt>
                    <dd class="font-medium">{{ $student->previous_school ?? '—' }}</dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Previous TC number') }}</dt>
                    <dd class="font-medium">{{ $student->previous_tc_no ?? '—' }}</dd>

                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('DPDP consent') }}</dt>
                    <dd class="font-medium">
                        @if ($student->consent_recorded_at !== null)
                            {{ $student->consent_recorded_at->timezone(\App\Support\IndianDate::TIMEZONE)->format('d/m/Y H:i') }}
                            @if ($student->consentRecordedBy !== null)
                                ({{ $student->consentRecordedBy->name }})
                            @endif
                        @else
                            {{ __('Not recorded') }}
                        @endif
                    </dd>
                </dl>
            </flux:card>

            @if ($this->canViewSensitive)
                <flux:card class="space-y-4 p-6 md:col-span-2" data-test="sensitive-student-details">
                    <flux:heading size="lg">{{ __('Statutory and sensitive details') }}</flux:heading>

                    <dl class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Social category') }}</dt>
                            <dd class="font-medium">{{ $student->social_category?->label() ?? '—' }}</dd>
                        </div>

                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Religion') }}</dt>
                            <dd class="font-medium">{{ $student->religion ?? '—' }}</dd>
                        </div>

                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('APAAR ID') }}</dt>
                            <dd class="font-medium font-mono">{{ $student->apaar_id ?? '—' }}</dd>
                        </div>

                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('UDISE+ PEN') }}</dt>
                            <dd class="font-medium font-mono">{{ $student->pen ?? '—' }}</dd>
                        </div>

                        <div>
                            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Aadhaar (last 4 digits)') }}</dt>
                            <dd class="font-medium font-mono">{{ $student->aadhaar_last4 ?? '—' }}</dd>
                        </div>
                    </dl>
                </flux:card>
            @endif

            @if ($this->canViewAttendance)
                @php
                    $attendance = $this->attendanceSummary;
                @endphp
                <flux:card class="space-y-4 p-6 md:col-span-2" data-test="student-attendance-section">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                        <div>
                            <flux:heading size="lg">
                                {{ __('Attendance') }}@if ($attendance['academic_year_name'] !== null) · {{ $attendance['academic_year_name'] }}@endif
                            </flux:heading>
                            <flux:text class="mt-0.5 text-sm text-zinc-500">
                                {{ trans_choice('{0} No attendance recorded yet|{1} 1 day marked|[2,*] :count days marked', $attendance['totals']['days_marked'], ['count' => $attendance['totals']['days_marked']]) }}
                            </flux:text>
                        </div>

                        <div class="flex flex-col items-start gap-1 sm:items-end">
                            <div class="text-2xl font-semibold text-zinc-900 dark:text-white" data-test="student-attendance-percentage">
                                {{ $attendance['percentage'] !== null ? number_format($attendance['percentage'], 1).'%' : '—' }}
                            </div>

                            @if ($attendance['below_threshold'])
                                <flux:badge color="amber" size="sm" data-test="below-75-attendance-badge">
                                    {{ __('Below :threshold%', ['threshold' => (int) \App\Enums\AttendanceStatus::MINIMUM_PERCENTAGE]) }}
                                </flux:badge>
                            @endif
                        </div>
                    </div>

                    <div class="grid grid-cols-5 gap-2 text-center" data-test="student-attendance-totals">
                        <div class="rounded-lg border border-zinc-200 p-2 dark:border-zinc-700">
                            <div class="text-xs text-zinc-500">{{ __('P') }}</div>
                            <div class="text-base font-semibold">{{ $attendance['totals']['present'] }}</div>
                        </div>
                        <div class="rounded-lg border border-zinc-200 p-2 dark:border-zinc-700">
                            <div class="text-xs text-zinc-500">{{ __('A') }}</div>
                            <div class="text-base font-semibold">{{ $attendance['totals']['absent'] }}</div>
                        </div>
                        <div class="rounded-lg border border-zinc-200 p-2 dark:border-zinc-700">
                            <div class="text-xs text-zinc-500">{{ __('L') }}</div>
                            <div class="text-base font-semibold">{{ $attendance['totals']['late'] }}</div>
                        </div>
                        <div class="rounded-lg border border-zinc-200 p-2 dark:border-zinc-700">
                            <div class="text-xs text-zinc-500">{{ __('H') }}</div>
                            <div class="text-base font-semibold">{{ $attendance['totals']['half_day'] }}</div>
                        </div>
                        <div class="rounded-lg border border-zinc-200 p-2 dark:border-zinc-700">
                            <div class="text-xs text-zinc-500">{{ __('LV') }}</div>
                            <div class="text-base font-semibold">{{ $attendance['totals']['leave'] }}</div>
                        </div>
                    </div>

                    @if ($attendance['months'] !== [])
                        <div class="space-y-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                            @foreach ($attendance['months'] as $month)
                                <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-700" wire:key="att-month-{{ $month['month_key'] }}" data-test="attendance-month-{{ $month['month_key'] }}">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <span class="font-medium text-zinc-900 dark:text-white">{{ $month['month_label'] }}</span>
                                        <div class="flex flex-wrap items-center gap-3 text-sm">
                                            <span class="text-zinc-500">
                                                {{ $month['present'] }} P · {{ $month['absent'] }} A · {{ $month['late'] }} L · {{ $month['half_day'] }} H · {{ $month['leave'] }} LV
                                            </span>
                                            <span class="font-semibold text-zinc-900 dark:text-white">
                                                {{ $month['percentage'] !== null ? number_format($month['percentage'], 1).'%' : '—' }}
                                            </span>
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
                                        <div class="mt-1 text-xs text-zinc-500">
                                            {{ __('No absences, half days, or leaves recorded.') }}
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif

                    <flux:text class="text-xs text-zinc-500" data-test="attendance-calculation-note">
                        {{ __('Present and Late count in full, Half day counts as half, and both Absent and Leave (including medical leave) count against total attendance days.') }}
                    </flux:text>
                </flux:card>
            @endif
        </div>
    @elseif ($activeTab === 'guardians')
        <div class="space-y-4" data-test="guardians-tab-content">
            @forelse ($student->studentGuardians as $link)
                @php
                    $guardian = $link->guardian;
                    $siblings = $guardian->studentGuardians->filter(static fn ($otherLink): bool => $otherLink->student_id !== $student->id);
                @endphp
                <flux:card class="space-y-3 p-6" wire:key="profile-guardian-{{ $link->id }}">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <flux:heading size="lg">{{ $guardian->name }}</flux:heading>
                            <flux:badge color="zinc" size="sm">{{ $link->relationship->label() }}</flux:badge>
                            @if ($link->isPrimary())
                                <flux:badge color="green" size="sm">{{ __('Primary contact') }}</flux:badge>
                            @endif
                        </div>

                        @if ($guardian->mobile !== null)
                            <span class="font-mono text-sm text-zinc-700 dark:text-zinc-300">{{ $guardian->mobile }}</span>
                        @endif
                    </div>

                    <div class="flex flex-wrap gap-4 text-sm text-zinc-600 dark:text-zinc-400">
                        <span>{{ __('Email') }}: {{ $guardian->email ?? '—' }}</span>
                        <span>{{ __('Occupation') }}: {{ $guardian->occupation ?? '—' }}</span>
                    </div>

                    @if ($siblings->isNotEmpty())
                        <div class="border-t border-zinc-200 pt-3 dark:border-zinc-700" data-test="guardian-siblings-{{ $guardian->id }}">
                            <div class="mb-1 text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">
                                {{ __('Siblings sharing this guardian') }}
                            </div>
                            <ul class="space-y-1 text-sm">
                                @foreach ($siblings as $siblingLink)
                                    @php
                                        $sibling = $siblingLink->student;
                                        $siblingEnrollment = $sibling->enrollments
                                            ->sortByDesc(static fn ($row): string => ($row->academicYear->is_current ? '1' : '0').$row->academicYear->starts_on->format('Y-m-d'))
                                            ->first();
                                    @endphp
                                    <li>
                                        <a
                                            href="{{ route('students.show', ['school' => $this->school->id, 'student' => $sibling->id]) }}"
                                            wire:navigate
                                            class="font-medium text-sky-700 hover:underline dark:text-sky-400"
                                        >
                                            {{ $sibling->name }}
                                        </a>
                                        <span class="text-zinc-500 dark:text-zinc-400">
                                            ({{ $sibling->admission_no }}@if ($siblingEnrollment !== null) · {{ $siblingEnrollment->section->schoolClass->name }} - {{ $siblingEnrollment->section->name }}@endif)
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </flux:card>
            @empty
                <flux:card class="p-6">
                    <flux:text>{{ __('No guardians linked to this student.') }}</flux:text>
                </flux:card>
            @endforelse
        </div>
    @elseif ($activeTab === 'history')
        <flux:card class="p-6" data-test="history-tab-content">
            @if ($orderedEnrollments->isEmpty())
                <flux:text>{{ __('No enrollment history recorded yet.') }}</flux:text>
            @else
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Academic year') }}</flux:table.column>
                        <flux:table.column>{{ __('Class – Section') }}</flux:table.column>
                        <flux:table.column>{{ __('Roll') }}</flux:table.column>
                        <flux:table.column>{{ __('Status') }}</flux:table.column>
                        <flux:table.column>{{ __('Enrolled on') }}</flux:table.column>
                        <flux:table.column>{{ __('Left on') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($orderedEnrollments as $enrollment)
                            <flux:table.row :key="$enrollment->id">
                                <flux:table.cell variant="strong">
                                    {{ $enrollment->academicYear->name }}
                                    @if ($enrollment->academicYear->is_current)
                                        <flux:badge color="green" size="sm">{{ __('Current') }}</flux:badge>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell>{{ $enrollment->section->schoolClass->name }} - {{ $enrollment->section->name }}</flux:table.cell>
                                <flux:table.cell>{{ $enrollment->roll_number ?? '—' }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge size="sm" color="zinc">{{ $enrollment->status->label() }}</flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>{{ \App\Support\IndianDate::format($enrollment->enrolled_on) }}</flux:table.cell>
                                <flux:table.cell>{{ $enrollment->left_on !== null ? \App\Support\IndianDate::format($enrollment->left_on) : '—' }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            @endif
        </flux:card>
    @elseif ($activeTab === 'fees' && $this->canViewFees)
        @php
            $ledger = $this->feeLedger;
            $feeEnrollment = $ledger['enrollment'];
            $isYearClosed = $ledger['is_year_closed'];
            $assignedConcessionIds = $ledger['concessions']->pluck('concession_type_id')->all();
        @endphp

        <div class="space-y-6" data-test="fees-tab-content">
            @if ($errors->has('academic_year_id'))
                <flux:callout
                    variant="danger"
                    icon="exclamation-triangle"
                    :heading="$errors->first('academic_year_id')"
                    data-test="fees-error-banner"
                />
            @endif

            @if ($feeEnrollment === null)
                <flux:card class="p-6">
                    <flux:text>{{ __('No academic year enrollment found for this student.') }}</flux:text>
                </flux:card>
            @else
                <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                    <div class="flex flex-wrap items-end gap-4">
                        @if ($orderedEnrollments->count() > 1)
                            <div class="min-w-56">
                                <flux:select
                                    wire:model.live="selectedFeeEnrollmentId"
                                    :label="__('Academic year')"
                                    data-test="fee-enrollment-select"
                                >
                                    @foreach ($orderedEnrollments as $enrollmentOption)
                                        <flux:select.option :value="$enrollmentOption->id" wire:key="fee-enr-{{ $enrollmentOption->id }}">
                                            {{ $enrollmentOption->academicYear->name }} · {{ $enrollmentOption->section->schoolClass->name }} - {{ $enrollmentOption->section->name }}
                                        </flux:select.option>
                                    @endforeach
                                </flux:select>
                            </div>
                        @else
                            <div>
                                <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Academic year') }}</flux:text>
                                <div class="text-sm font-semibold text-zinc-900 dark:text-white">
                                    {{ $feeEnrollment->academicYear->name }} · {{ $feeEnrollment->section->schoolClass->name }} - {{ $feeEnrollment->section->name }}
                                </div>
                            </div>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        @if ($isYearClosed)
                            <flux:badge color="amber" size="sm" data-test="fee-closed-year-badge">
                                {{ __('Closed academic year (read-only)') }}
                            </flux:badge>
                        @elseif ($this->canManageFees)
                            <flux:button
                                size="sm"
                                variant="outline"
                                icon="arrow-path"
                                wire:click="syncStudentCharges"
                                data-test="sync-student-charges-button"
                            >
                                {{ __("Sync this student's charges") }}
                            </flux:button>
                        @endif
                    </div>
                </div>

                @if ($skippedPaidChargesNotice !== [])
                    <flux:callout
                        variant="warning"
                        icon="exclamation-triangle"
                        :heading="__('Some paid charges were skipped')"
                        data-test="sync-skipped-paid-notice"
                    >
                        <x-slot name="text">
                            {{ __('Charges with payments recorded were left untouched (:count):', ['count' => count($skippedPaidChargesNotice)]) }}
                            {{ collect($skippedPaidChargesNotice)->map(static fn (array $item): string => $item['fee_head_name'].($item['installment_name'] !== null ? ' ('.$item['installment_name'].')' : ''))->implode(', ') }}.
                        </x-slot>
                    </flux:callout>
                @endif

                <div class="grid gap-4 sm:grid-cols-4" data-test="fee-ledger-totals">
                    <flux:card class="p-4">
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Total fees') }}</flux:text>
                        <div class="mt-1 text-lg font-semibold text-zinc-900 dark:text-white" data-test="fee-total-amount">
                            {{ \App\Support\Money::format($ledger['totals']['amount_paise']) }}
                        </div>
                    </flux:card>

                    <flux:card class="p-4">
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Concessions') }}</flux:text>
                        <div class="mt-1 text-lg font-semibold text-emerald-700 dark:text-emerald-400" data-test="fee-total-concession">
                            {{ \App\Support\Money::format($ledger['totals']['concession_paise']) }}
                        </div>
                    </flux:card>

                    <flux:card class="p-4">
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Paid') }}</flux:text>
                        <div class="mt-1 text-lg font-semibold text-zinc-900 dark:text-white" data-test="fee-total-paid">
                            {{ \App\Support\Money::format($ledger['totals']['paid_paise']) }}
                        </div>
                    </flux:card>

                    <flux:card class="p-4">
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Balance owed') }}</flux:text>
                        <div class="mt-1 text-lg font-semibold text-zinc-900 dark:text-white" data-test="fee-total-owed">
                            {{ \App\Support\Money::format($ledger['totals']['owed_paise']) }}
                        </div>
                    </flux:card>
                </div>

                <flux:card class="space-y-4 p-6" data-test="fee-ledger-groups">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <flux:heading size="lg">{{ __('Fee charges by instalment') }}</flux:heading>

                        @if ($this->canManageFees && ! $ledger['is_year_closed'])
                            <flux:button
                                size="sm"
                                variant="ghost"
                                icon="plus"
                                wire:click="openManualChargeModal"
                                data-test="add-manual-charge-button"
                            >
                                {{ __('Add manual charge') }}
                            </flux:button>
                        @endif
                    </div>

                    @if ($ledger['groups'] === [])
                        <flux:text>{{ __('No fee charges have been generated for this enrollment yet.') }}</flux:text>
                    @else
                        <div class="space-y-6">
                            @foreach ($ledger['groups'] as $group)
                                <div class="space-y-2 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700" wire:key="ledger-group-{{ $group['key'] }}" data-test="ledger-group-{{ $group['key'] }}">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <div class="font-semibold text-zinc-900 dark:text-white">
                                            {{ $group['installment_name'] }}
                                            @if ($group['due_date_label'] !== null)
                                                <span class="ms-2 text-xs font-normal text-zinc-500">{{ __('Due :date', ['date' => $group['due_date_label']]) }}</span>
                                            @endif
                                        </div>

                                        <div class="text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                            {{ __('Owed') }}: <span class="font-semibold text-zinc-900 dark:text-white">{{ \App\Support\Money::format($group['subtotal']['owed_paise']) }}</span>
                                        </div>
                                    </div>

                                    <flux:table>
                                        <flux:table.columns>
                                            <flux:table.column>{{ __('Fee head') }}</flux:table.column>
                                            <flux:table.column>{{ __('Due date') }}</flux:table.column>
                                            <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                                            <flux:table.column align="end">{{ __('Concession') }}</flux:table.column>
                                            <flux:table.column align="end">{{ __('Paid') }}</flux:table.column>
                                            <flux:table.column align="end">{{ __('Owed') }}</flux:table.column>
                                            @if ($this->canManageFees && ! $ledger['is_year_closed'])
                                                <flux:table.column align="end">{{ __('Action') }}</flux:table.column>
                                            @endif
                                        </flux:table.columns>

                                        <flux:table.rows>
                                            @foreach ($group['charges'] as $charge)
                                                <flux:table.row :key="'charge-'.$charge->id" data-test="fee-charge-row-{{ $charge->id }}">
                                                    <flux:table.cell variant="strong">
                                                        <div>
                                                            <span>{{ $charge->feeHead->name }}</span>
                                                            @if ($charge->kind !== \App\Enums\FeeChargeKind::Structure)
                                                                <flux:badge size="sm" color="sky">{{ $charge->kind->label() }}</flux:badge>
                                                            @endif
                                                            @if ($charge->isCancelled())
                                                                <flux:badge size="sm" color="zinc">{{ __('Cancelled') }}</flux:badge>
                                                            @endif
                                                        </div>
                                                        @if ($charge->description !== null && $charge->description !== '')
                                                            <div class="text-xs font-normal text-zinc-500">{{ $charge->description }}</div>
                                                        @endif
                                                        @if ($charge->isCancelled() && $charge->cancel_reason !== null)
                                                            <div class="text-xs font-normal text-rose-600 dark:text-rose-400">{{ __('Cancelled: :reason', ['reason' => $charge->cancel_reason]) }}</div>
                                                        @endif
                                                    </flux:table.cell>
                                                    <flux:table.cell>{{ \App\Support\IndianDate::format($charge->due_date) }}</flux:table.cell>
                                                    <flux:table.cell align="end">{{ \App\Support\Money::format($charge->amount_paise) }}</flux:table.cell>
                                                    <flux:table.cell align="end">{{ \App\Support\Money::format($charge->concession_paise) }}</flux:table.cell>
                                                    <flux:table.cell align="end">{{ \App\Support\Money::format($charge->paid_paise) }}</flux:table.cell>
                                                    <flux:table.cell align="end" class="font-semibold">{{ \App\Support\Money::format($charge->owedPaise()) }}</flux:table.cell>
                                                    @if ($this->canManageFees && ! $ledger['is_year_closed'])
                                                        <flux:table.cell align="end">
                                                            @if (! $charge->isCancelled() && $charge->paid_paise === 0)
                                                                <flux:button
                                                                    size="sm"
                                                                    variant="ghost"
                                                                    wire:click="openCancelChargeModal({{ \Illuminate\Support\Js::from($charge->id) }})"
                                                                    data-test="cancel-charge-{{ $charge->id }}"
                                                                >
                                                                    {{ __('Cancel') }}
                                                                </flux:button>
                                                            @endif
                                                        </flux:table.cell>
                                                    @endif
                                                </flux:table.row>
                                            @endforeach
                                        </flux:table.rows>
                                    </flux:table>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </flux:card>

                <div class="grid gap-6 md:grid-cols-2">
                    <flux:card class="space-y-4 p-6" data-test="student-concessions-card">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <flux:heading size="lg">{{ __('Concessions') }}</flux:heading>

                            @if ($this->canManageFees && ! $isYearClosed)
                                <flux:button
                                    size="sm"
                                    variant="primary"
                                    icon="plus"
                                    wire:click="openAssignConcessionModal"
                                    data-test="assign-concession-button"
                                >
                                    {{ __('Assign') }}
                                </flux:button>
                            @endif
                        </div>

                        @if ($ledger['concessions']->isEmpty())
                            <flux:text>{{ __('No concessions assigned for this academic year.') }}</flux:text>
                        @else
                            <div class="space-y-3">
                                @foreach ($ledger['concessions'] as $assignment)
                                    <div class="flex items-start justify-between gap-3 rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-700" wire:key="ec-{{ $assignment->id }}" data-test="enrollment-concession-{{ $assignment->id }}">
                                        <div class="space-y-1">
                                            <div class="font-medium text-zinc-900 dark:text-white">
                                                {{ $assignment->concessionType->name }}
                                                <flux:badge size="sm" color="green">{{ $this->formatConcessionValue($assignment->concessionType) }}</flux:badge>
                                            </div>
                                            <div class="text-xs text-zinc-500">
                                                {{ $assignment->reason }} · {{ __('Approved by :name', ['name' => $assignment->approvedBy->name]) }}
                                            </div>
                                        </div>

                                        @if ($this->canManageFees && ! $isYearClosed)
                                            <flux:button
                                                size="sm"
                                                variant="ghost"
                                                wire:click="removeEnrollmentConcession({{ \Illuminate\Support\Js::from($assignment->id) }})"
                                                wire:confirm="{{ __('Remove concession :name from this student?', ['name' => $assignment->concessionType->name]) }}"
                                                data-test="remove-concession-{{ $assignment->id }}"
                                            >
                                                {{ __('Remove') }}
                                            </flux:button>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </flux:card>

                    <flux:card class="space-y-4 p-6" data-test="student-optional-heads-card">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <flux:heading size="lg">{{ __('Optional fee heads') }}</flux:heading>

                            @if ($this->canManageFees && ! $isYearClosed)
                                <flux:button
                                    size="sm"
                                    variant="primary"
                                    icon="plus"
                                    wire:click="openOptionalHeadModal"
                                    data-test="assign-optional-head-button"
                                >
                                    {{ __('Add optional head') }}
                                </flux:button>
                            @endif
                        </div>

                        @if ($ledger['optional_heads']->isEmpty())
                            <flux:text>{{ __('No optional fee heads assigned for this academic year.') }}</flux:text>
                        @else
                            <div class="space-y-3">
                                @foreach ($ledger['optional_heads'] as $optionalAssignment)
                                    <div class="flex items-start justify-between gap-3 rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-700" wire:key="eoh-{{ $optionalAssignment->id }}" data-test="enrollment-optional-head-{{ $optionalAssignment->id }}">
                                        <div class="space-y-1">
                                            <div class="font-medium text-zinc-900 dark:text-white">
                                                {{ $optionalAssignment->feeHead->name }}
                                                <span class="font-mono text-xs text-zinc-500">({{ $optionalAssignment->feeHead->code }})</span>
                                            </div>
                                            <div class="text-xs text-zinc-500">
                                                {{ $optionalAssignment->amount_paise !== null
                                                    ? __('Override: :amount per instalment', ['amount' => \App\Support\Money::format($optionalAssignment->amount_paise)])
                                                    : __('Uses class fee structure amount') }}
                                            </div>
                                        </div>

                                        @if ($this->canManageFees && ! $isYearClosed)
                                            <flux:button
                                                size="sm"
                                                variant="ghost"
                                                wire:click="removeOptionalHead({{ \Illuminate\Support\Js::from($optionalAssignment->id) }})"
                                                wire:confirm="{{ __('Remove optional head :name from this student?', ['name' => $optionalAssignment->feeHead->name]) }}"
                                                data-test="remove-optional-head-{{ $optionalAssignment->id }}"
                                            >
                                                {{ __('Remove') }}
                                            </flux:button>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </flux:card>
                </div>

                <flux:card class="space-y-4 p-6" data-test="student-receipts-section">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <flux:heading size="lg">{{ __('Receipts') }}</flux:heading>

                        @if ($this->canCollectFees && $ledger['totals']['owed_paise'] > 0)
                            <flux:button
                                size="sm"
                                variant="primary"
                                icon="currency-rupee"
                                :href="route('fees.collect', ['school' => $this->school->id, 'enrollment' => $feeEnrollment->id])"
                                wire:navigate
                                data-test="ledger-collect-fee-button"
                            >
                                {{ __('Collect fee') }}
                            </flux:button>
                        @endif
                    </div>

                    @if ($ledger['receipts']->isEmpty())
                        <flux:text>{{ __('No fee receipts recorded yet.') }}</flux:text>
                    @else
                        <flux:table>
                            <flux:table.columns>
                                <flux:table.column>{{ __('Receipt No') }}</flux:table.column>
                                <flux:table.column>{{ __('Date') }}</flux:table.column>
                                <flux:table.column>{{ __('Mode') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                                <flux:table.column>{{ __('Collected by') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                            </flux:table.columns>

                            <flux:table.rows>
                                @foreach ($ledger['receipts'] as $receipt)
                                    <flux:table.row :key="'ledger-rec-'.$receipt->id" data-test="ledger-receipt-row-{{ $receipt->id }}">
                                        <flux:table.cell variant="strong">
                                            <div>
                                                {{ $receipt->receipt_number_formatted }}
                                                @if ($receipt->isCancelled())
                                                    <flux:badge size="sm" color="rose">{{ __('Cancelled') }}</flux:badge>
                                                @endif
                                            </div>
                                            @if ($receipt->isCancelled() && $receipt->cancel_reason !== null)
                                                <div class="text-xs font-normal text-rose-600 dark:text-rose-400">{{ $receipt->cancel_reason }}</div>
                                            @endif
                                        </flux:table.cell>
                                        <flux:table.cell>{{ \App\Support\IndianDate::format($receipt->paid_on) }}</flux:table.cell>
                                        <flux:table.cell>{{ $receipt->payment_mode->label() }}</flux:table.cell>
                                        <flux:table.cell align="end" class="font-semibold">{{ \App\Support\Money::format($receipt->amount_paise) }}</flux:table.cell>
                                        <flux:table.cell>{{ $receipt->collectedBy->name }}</flux:table.cell>
                                        <flux:table.cell align="end">
                                            <div class="inline-flex items-center gap-1">
                                                <flux:button
                                                    size="sm"
                                                    variant="ghost"
                                                    icon="printer"
                                                    :href="route('fees.receipts.print', ['school' => $this->school->id, 'receipt' => $receipt->id])"
                                                    target="_blank"
                                                    data-test="ledger-print-receipt-{{ $receipt->id }}"
                                                >
                                                    {{ __('Print A5') }}
                                                </flux:button>

                                                @if ($this->canCancelReceipts && ! $receipt->isCancelled() && ! $receipt->academicYear->isClosed())
                                                    @can('cancel', $receipt)
                                                        <flux:button
                                                            size="sm"
                                                            variant="ghost"
                                                            wire:click="openCancelReceiptModal({{ \Illuminate\Support\Js::from($receipt->id) }})"
                                                            data-test="cancel-receipt-{{ $receipt->id }}"
                                                        >
                                                            {{ __('Cancel') }}
                                                        </flux:button>
                                                    @endcan
                                                @endif
                                            </div>
                                        </flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    @endif
                </flux:card>
            @endif
        </div>
    @endif

    @if ($this->canManageFees && $activeTab === 'fees')
        <flux:modal wire:model.self="showAssignConcessionModal" class="w-full max-w-md">
            <form wire:submit="saveEnrollmentConcession" class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Assign concession') }}</flux:heading>
                    <flux:subheading>{{ __('Apply a school concession rule to this enrollment year.') }}</flux:subheading>
                </div>

                <div class="space-y-4">
                    <flux:field>
                        <flux:label>{{ __('Concession type') }}</flux:label>
                        <flux:select wire:model="assignConcessionTypeId" data-test="assign-concession-select">
                            <flux:select.option value="">{{ __('Select concession...') }}</flux:select.option>
                            @foreach ($this->activeConcessionTypes as $typeOption)
                                @if (! in_array($typeOption->id, $assignedConcessionIds ?? [], true))
                                    <flux:select.option :value="$typeOption->id">
                                        {{ $typeOption->name }} ({{ $this->formatConcessionValue($typeOption) }})
                                    </flux:select.option>
                                @endif
                            @endforeach
                        </flux:select>
                        <flux:error name="assignConcessionTypeId" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Approval reason') }}</flux:label>
                        <flux:input
                            type="text"
                            wire:model="assignConcessionReason"
                            maxlength="150"
                            :placeholder="__('Sibling enrolled in Class 5 / Principal approval #42')"
                            data-test="assign-concession-reason-input"
                        />
                        <flux:error name="assignConcessionReason" />
                    </flux:field>
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <flux:button type="button" variant="ghost" wire:click="$set('showAssignConcessionModal', false)">
                        {{ __('Cancel') }}
                    </flux:button>
                    <flux:button type="submit" variant="primary" data-test="save-assign-concession-button">
                        {{ __('Assign concession') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal wire:model.self="showOptionalHeadModal" class="w-full max-w-md">
            @php
                $optionalPreview = $this->optionalHeadPreviewSummary();
            @endphp

            <form wire:submit="saveOptionalHead" class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Optional fee head') }}</flux:heading>
                    <flux:subheading>{{ __('Opt student into an optional head or set a per-instalment override amount.') }}</flux:subheading>
                </div>

                <div class="space-y-4">
                    <flux:field>
                        <flux:label>{{ __('Fee head') }}</flux:label>
                        <flux:select wire:model.live="optionalFeeHeadId" data-test="optional-head-select">
                            <flux:select.option value="">{{ __('Select optional fee head...') }}</flux:select.option>
                            @foreach ($this->activeOptionalFeeHeads as $optionalHeadOption)
                                <flux:select.option :value="$optionalHeadOption->id">
                                    {{ $optionalHeadOption->name }} ({{ $optionalHeadOption->code }})
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="optionalFeeHeadId" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Amount per instalment (₹)') }}</flux:label>
                        <flux:input
                            type="text"
                            inputmode="decimal"
                            wire:model.live.debounce.250ms="optionalOverrideInput"
                            :placeholder="__('Leave blank for class fee structure amount')"
                            data-test="optional-override-input"
                        />
                        <flux:description>{{ __('Charged once per applicable instalment. Leave blank to use the class structure rate.') }}</flux:description>
                        <flux:error name="optionalOverrideInput" />
                    </flux:field>

                    @if ($optionalPreview['installment_count'] > 0 && ! $optionalPreview['parse_error'])
                        <div class="rounded-lg border border-zinc-200 bg-zinc-50 px-3 py-2 text-sm text-zinc-700 dark:border-zinc-700 dark:bg-zinc-900/40 dark:text-zinc-300" data-test="optional-override-yearly-preview">
                            @if ($optionalPreview['is_override'] && $optionalPreview['per_installment_paise'] !== null && $optionalPreview['yearly_total_paise'] !== null)
                                {{ __(':amount per instalment × :count :unit = :yearly yearly total', [
                                    'amount' => \App\Support\Money::format($optionalPreview['per_installment_paise']),
                                    'count' => $optionalPreview['installment_count'],
                                    'unit' => $optionalPreview['installment_count'] === 1 ? __('instalment') : __('instalments'),
                                    'yearly' => \App\Support\Money::format($optionalPreview['yearly_total_paise']),
                                ]) }}
                            @elseif ($optionalPreview['yearly_total_paise'] !== null)
                                {{ __('Class default: :yearly yearly total across :count :unit.', [
                                    'yearly' => \App\Support\Money::format($optionalPreview['yearly_total_paise']),
                                    'count' => $optionalPreview['installment_count'],
                                    'unit' => $optionalPreview['installment_count'] === 1 ? __('instalment') : __('instalments'),
                                ]) }}
                            @endif
                        </div>
                    @endif
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <flux:button type="button" variant="ghost" wire:click="$set('showOptionalHeadModal', false)">
                        {{ __('Cancel') }}
                    </flux:button>
                    <flux:button type="submit" variant="primary" data-test="save-optional-head-button">
                        {{ __('Save optional head') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal wire:model.self="showManualChargeModal" class="w-full max-w-md" data-test="manual-charge-modal">
            <form wire:submit="saveManualCharge" class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Add manual charge') }}</flux:heading>
                    <flux:subheading>{{ __('Create an ad-hoc charge such as ID card, excursion, or library fine.') }}</flux:subheading>
                </div>

                <div class="space-y-4">
                    <flux:field>
                        <flux:label>{{ __('Fee head') }}</flux:label>
                        <flux:select wire:model="manualFeeHeadId" data-test="manual-charge-head-select">
                            <flux:select.option value="">{{ __('Select fee head...') }}</flux:select.option>
                            @foreach ($this->activeFeeHeads as $feeHeadOption)
                                <flux:select.option :value="$feeHeadOption->id">
                                    {{ $feeHeadOption->name }} ({{ $feeHeadOption->code }})
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="manualFeeHeadId" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Amount (₹)') }}</flux:label>
                        <flux:input
                            type="text"
                            inputmode="decimal"
                            wire:model="manualAmountInput"
                            placeholder="500.00"
                            data-test="manual-charge-amount-input"
                        />
                        <flux:error name="manualAmountInput" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Due date') }}</flux:label>
                        <x-date-picker wire:model="manualDueDate" data-test="manual-charge-due-date-input" />
                        <flux:error name="manualDueDate" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Description') }}</flux:label>
                        <flux:input
                            type="text"
                            wire:model="manualDescription"
                            :placeholder="__('Replacement school ID card')"
                            data-test="manual-charge-description-input"
                        />
                        <flux:error name="manualDescription" />
                    </flux:field>
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <flux:button type="button" variant="ghost" wire:click="$set('showManualChargeModal', false)">
                        {{ __('Cancel') }}
                    </flux:button>
                    <flux:button type="submit" variant="primary" data-test="save-manual-charge-button">
                        {{ __('Add charge') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal wire:model.self="showCancelChargeModal" class="w-full max-w-md" data-test="cancel-charge-modal">
            <form wire:submit="confirmCancelCharge" class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Cancel fee charge') }}</flux:heading>
                    <flux:subheading>{{ __('Cancelled charges remain visible in the audit history and no longer count toward balance owed.') }}</flux:subheading>
                </div>

                <flux:field>
                    <flux:label>{{ __('Cancellation reason') }}</flux:label>
                    <flux:input
                        type="text"
                        wire:model="cancelChargeReason"
                        :placeholder="__('Student waived / billed under wrong head')"
                        data-test="cancel-charge-reason-input"
                    />
                    <flux:description>{{ __('Minimum 5 characters.') }}</flux:description>
                    <flux:error name="cancelChargeReason" />
                </flux:field>

                <div class="flex justify-end gap-2 pt-2">
                    <flux:button type="button" variant="ghost" wire:click="$set('showCancelChargeModal', false)">
                        {{ __('Keep charge') }}
                    </flux:button>
                    <flux:button type="submit" variant="danger" data-test="confirm-cancel-charge-button">
                        {{ __('Cancel charge') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    @if ($this->canCancelReceipts && $activeTab === 'fees')
        @include('livewire.fees.partials.cancel-receipt-modal')
    @endif
</div>
