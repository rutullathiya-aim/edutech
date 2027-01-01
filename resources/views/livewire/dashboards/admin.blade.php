<div class="flex w-full flex-1 flex-col gap-6" data-test="admin-dashboard">
    @php
        $school = $this->school;
        $canViewAttendanceTiles = $this->canViewAttendanceTiles;
        $attendanceOverview = $canViewAttendanceTiles ? $this->attendanceOverview : null;
        $canViewFeeTiles = $this->canViewFeeTiles;
        $headlineCounts = $this->headlineCounts;
    @endphp

    <x-dashboard.welcome
        :school="$school"
        :academic-year="$this->currentAcademicYear"
        :user-name="auth()->user()?->name"
        :text="__('Here is how your school is doing today.')"
    >
        <x-dashboard.quick-actions :school="$school" />
    </x-dashboard.welcome>

    @if ($this->trialDaysRemaining !== null)
        <flux:callout variant="warning" icon="clock" data-test="trial-banner">
            <flux:callout.heading>
                @if ($this->trialDaysRemaining === 0)
                    {{ __('Your trial ends today') }}
                @else
                    {{ trans_choice('Your trial ends in :count day|Your trial ends in :count days', $this->trialDaysRemaining, ['count' => $this->trialDaysRemaining]) }}
                @endif
            </flux:callout.heading>
        </flux:callout>
    @endif

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" data-test="dashboard-headline-counts">
        @if ($headlineCounts['students'] !== null)
            <x-dashboard.metric-card
                :label="__('Students')"
                :value="number_format($headlineCounts['students'])"
                icon="graduation-cap"
                tone="violet"
                :href="$headlineCounts['students_url']"
                value-test="stat-total-students"
                data-test="card-total-students"
            >
                {{ __('Enrolled this year') }}
            </x-dashboard.metric-card>
        @endif

        @if ($headlineCounts['teachers'] !== null)
            <x-dashboard.metric-card
                :label="__('Teachers')"
                :value="number_format($headlineCounts['teachers'])"
                icon="presentation"
                tone="sky"
                :href="$headlineCounts['teachers_url']"
                value-test="stat-total-teachers"
                data-test="card-total-teachers"
            >
                {{ __('Active teaching staff') }}
            </x-dashboard.metric-card>
        @endif

        @if ($headlineCounts['staff'] !== null)
            <x-dashboard.metric-card
                :label="__('Staff')"
                :value="number_format($headlineCounts['staff'])"
                icon="briefcase-business"
                tone="amber"
                :href="$headlineCounts['staff_url']"
                value-test="stat-total-staff"
                data-test="card-total-staff"
            >
                {{ __('All active staff') }}
            </x-dashboard.metric-card>
        @endif

        @if ($attendanceOverview !== null)
            <x-dashboard.metric-card
                :label="__('Today\'s attendance')"
                :value="$attendanceOverview['summary']['percentage'] !== null ? number_format($attendanceOverview['summary']['percentage'], 1).'%' : '—'"
                icon="clipboard-check"
                tone="emerald"
                :href="$attendanceOverview['all_url']"
                data-test="stat-today-attendance"
            >
                {{ __(':marked of :total registers marked', ['marked' => number_format($attendanceOverview['summary']['marked_sections']), 'total' => number_format($attendanceOverview['expected_sections'])]) }}
            </x-dashboard.metric-card>
        @endif
    </div>

    @if ($attendanceOverview !== null || $canViewFeeTiles)
        <div @class([
            'grid gap-6',
            '2xl:grid-cols-5' => $attendanceOverview !== null && $canViewFeeTiles,
        ])>
            @if ($attendanceOverview !== null)
                <x-dashboard.attendance-overview
                    :summary="$attendanceOverview['summary']"
                    :expected-sections="$attendanceOverview['expected_sections']"
                    :non-working-label="$attendanceOverview['non_working_label']"
                    :is-holiday="$attendanceOverview['holiday_name'] !== null"
                    :href="$attendanceOverview['all_url']"
                    :unmarked-href="$attendanceOverview['unmarked_url']"
                    :class="$canViewFeeTiles ? '2xl:col-span-3' : ''"
                    data-test="dashboard-attendance-tiles"
                />
            @endif

            @if ($canViewFeeTiles)
                <x-dashboard.fee-overview
                    :overview="$this->feeOverview"
                    :side-by-side="$attendanceOverview !== null"
                    :class="$attendanceOverview !== null ? '2xl:col-span-2' : ''"
                />
            @endif
        </div>
    @endif

    @if ($this->canViewSetupCounts)
        <x-dashboard.setup-stats :stats="$this->setupStats" />
    @endif
</div>
