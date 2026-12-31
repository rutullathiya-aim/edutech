<div class="flex w-full flex-1 flex-col gap-6" data-test="admin-dashboard">
    <x-dashboard.school-header :school="$this->school" :academic-year="$this->currentAcademicYear" />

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

    @php
        $canViewAttendanceTiles = $this->canViewAttendanceTiles;
        $attendanceOverview = $canViewAttendanceTiles ? $this->attendanceOverview : null;
    @endphp

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {{-- Placeholder figures until these three cards are connected to real data. --}}
        <x-dashboard.stat-card
            :label="__('Total students')"
            value="1,248"
            icon="graduation-cap"
            tone="violet"
        />

        <x-dashboard.stat-card
            :label="__('Total teachers')"
            value="64"
            icon="presentation"
            tone="sky"
        />

        <x-dashboard.stat-card
            :label="__('Total staff')"
            value="92"
            icon="briefcase-business"
            tone="amber"
        />

        @if ($attendanceOverview !== null)
            <x-dashboard.stat-card
                :label="__('Today\'s attendance')"
                :value="$attendanceOverview['summary']['percentage'] !== null ? number_format($attendanceOverview['summary']['percentage'], 1).'%' : '—'"
                icon="clipboard-check"
                tone="emerald"
                data-test="stat-today-attendance"
            />
        @endif
    </div>

    @if ($attendanceOverview !== null)
        <x-dashboard.attendance-overview
            :summary="$attendanceOverview['summary']"
            :expected-sections="$attendanceOverview['expected_sections']"
            :non-working-label="$attendanceOverview['non_working_label']"
            :is-holiday="$attendanceOverview['holiday_name'] !== null"
            :href="$attendanceOverview['all_url']"
            :unmarked-href="$attendanceOverview['unmarked_url']"
            data-test="dashboard-attendance-tiles"
        />
    @endif

    @if ($this->canViewFeeTiles)
    @php
        $feeOverview = $this->feeOverview;
    @endphp
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-test="dashboard-fee-tiles">
        <a href="{{ $feeOverview['day_book_url'] }}" wire:navigate class="block" data-test="tile-today-collection">
            <flux:card class="flex items-center justify-between gap-4 p-5 transition hover:border-zinc-300 dark:hover:border-zinc-600">
                <div>
                    <flux:text class="text-sm">{{ __("Today's collection") }}</flux:text>
                    <div class="mt-1 text-2xl font-semibold text-zinc-900 dark:text-zinc-100">
                        {{ \App\Support\Money::format($feeOverview['today_paise']) }}
                    </div>
                    <flux:text class="mt-0.5 text-xs text-zinc-500">
                        {{ trans_choice(':count receipt today|:count receipts today', $feeOverview['today_count'], ['count' => $feeOverview['today_count']]) }}
                    </flux:text>
                </div>

                <flux:icon name="currency-rupee" class="size-6 text-zinc-400" />
            </flux:card>
        </a>

        <a href="{{ $feeOverview['month_book_url'] }}" wire:navigate class="block" data-test="tile-month-collection">
            <flux:card class="flex items-center justify-between gap-4 p-5 transition hover:border-zinc-300 dark:hover:border-zinc-600">
                <div>
                    <flux:text class="text-sm">{{ __("This month's collection") }}</flux:text>
                    <div class="mt-1 text-2xl font-semibold text-zinc-900 dark:text-zinc-100">
                        {{ \App\Support\Money::format($feeOverview['month_paise']) }}
                    </div>
                    <flux:text class="mt-0.5 text-xs text-zinc-500">
                        {{ trans_choice(':count receipt this month|:count receipts this month', $feeOverview['month_count'], ['count' => $feeOverview['month_count']]) }}
                    </flux:text>
                </div>

                <flux:icon name="banknotes" class="size-6 text-zinc-400" />
            </flux:card>
        </a>

        <a href="{{ $feeOverview['defaulters_url'] }}" wire:navigate class="block" data-test="tile-total-outstanding">
            <flux:card class="flex items-center justify-between gap-4 p-5 transition hover:border-zinc-300 dark:hover:border-zinc-600">
                <div>
                    <flux:text class="text-sm">{{ __('Total outstanding') }}</flux:text>
                    <div class="mt-1 text-2xl font-semibold text-zinc-900 dark:text-zinc-100">
                        {{ \App\Support\Money::format($feeOverview['outstanding_paise']) }}
                    </div>
                    <flux:text class="mt-0.5 text-xs text-zinc-500">
                        {{ __('Open defaulters report →') }}
                    </flux:text>
                </div>

                <flux:icon name="scale" class="size-6 text-zinc-400" />
            </flux:card>
        </a>

        <a href="{{ $feeOverview['defaulters_url'] }}" wire:navigate class="block" data-test="tile-overdue-installments">
            <flux:card class="flex items-center justify-between gap-4 p-5 transition hover:border-zinc-300 dark:hover:border-zinc-600">
                <div>
                    <flux:text class="text-sm">{{ __('Overdue instalments') }}</flux:text>
                    <div class="mt-1 text-2xl font-semibold text-zinc-900 dark:text-zinc-100">
                        {{ $feeOverview['overdue_installments_count'] }}
                    </div>
                    <flux:text class="mt-0.5 text-xs text-zinc-500">
                        {{ __('Past due date with balance due') }}
                    </flux:text>
                </div>

                <flux:icon name="clock" class="size-6 text-zinc-400" />
            </flux:card>
        </a>
    </div>
    @endif

    @if ($this->canViewSetupCounts)
    @php
        $setupStats = $this->setupStats;
    @endphp
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-test="setup-stats">
        @can('viewAny', \App\Models\SchoolClass::class)
        <flux:card class="space-y-1 p-5" data-test="stat-classes">
            <flux:text class="text-sm">{{ __('Active classes') }}</flux:text>
            <div class="text-2xl font-semibold text-zinc-900 dark:text-zinc-100">
                {{ $setupStats['active_classes'] }}
            </div>
        </flux:card>
        @endcan

        @can('viewAny', \App\Models\Section::class)
        <flux:card class="space-y-1 p-5" data-test="stat-sections">
            <flux:text class="text-sm">{{ __('Current-year sections') }}</flux:text>
            <div class="text-2xl font-semibold text-zinc-900 dark:text-zinc-100">
                {{ $setupStats['current_year_sections'] }}
            </div>
        </flux:card>
        @endcan

        @can('viewAny', \App\Models\Subject::class)
        <flux:card class="space-y-1 p-5" data-test="stat-subjects">
            <flux:text class="text-sm">{{ __('Active subjects') }}</flux:text>
            <div class="text-2xl font-semibold text-zinc-900 dark:text-zinc-100">
                {{ $setupStats['active_subjects'] }}
            </div>
        </flux:card>
        @endcan

        @can('viewAny', \App\Models\Student::class)
        <flux:card class="space-y-1 p-5" data-test="stat-students">
            <flux:text class="text-sm">{{ __('Active students') }}</flux:text>
            <div class="text-2xl font-semibold text-zinc-900 dark:text-zinc-100">
                {{ $setupStats['current_year_students'] }}
            </div>
        </flux:card>
        @endcan
    </div>
    @endif
</div>
