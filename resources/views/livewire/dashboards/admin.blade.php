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

    {{-- Placeholder figures until this overview is connected to real data. --}}
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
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

        <x-dashboard.stat-card
            :label="__('Today\'s attendance')"
            value="95.8%"
            icon="clipboard-check"
            tone="emerald"
        />
    </div>

    <x-dashboard.attendance-overview
        :present="1108"
        :late="22"
        :on-leave="12"
        :absent="38"
        :rate="95.8"
        :marked-sections="34"
        :total-sections="36"
        :href="route('attendance.index', ['school' => $this->school->id])"
    />

    @if ($this->canViewAttendanceTiles && $this->currentAcademicYear !== null)
    @php
        $attendanceOverview = $this->attendanceOverview;
        $isNonWorkingUnmarked = $attendanceOverview['non_working_label'] !== null && $attendanceOverview['marked_sections'] === 0;
    @endphp
    <div class="grid gap-4 sm:grid-cols-2" data-test="dashboard-attendance-tiles">
        <a href="{{ $attendanceOverview['all_url'] }}" wire:navigate class="block" data-test="tile-today-attendance">
            <flux:card class="flex items-center justify-between gap-4 p-5 transition hover:border-zinc-300 dark:hover:border-zinc-600">
                <div>
                    <flux:text class="text-sm">{{ __("Today's attendance") }}</flux:text>
                    <div class="mt-1 text-2xl font-semibold text-zinc-900 dark:text-zinc-100">
                        {{ $attendanceOverview['percentage'] !== null ? number_format($attendanceOverview['percentage'], 1).'%' : '—' }}
                    </div>
                    @if ($attendanceOverview['marked_sections'] > 0)
                        <flux:text class="mt-0.5 text-xs text-zinc-500">
                            {{ __(':marked of :total sections marked', [
                                'marked' => $attendanceOverview['marked_sections'],
                                'total' => $attendanceOverview['total_sections'],
                            ]) }}
                        </flux:text>
                    @elseif ($attendanceOverview['non_working_label'] !== null)
                        <flux:text class="mt-0.5 text-xs text-zinc-500">
                            {{ $attendanceOverview['holiday_name'] !== null ? __('School holiday') : __('Weekly off day') }}
                        </flux:text>
                    @endif
                </div>

                <flux:icon name="clipboard-document-check" class="size-6 text-zinc-400" />
            </flux:card>
        </a>

        <a href="{{ $isNonWorkingUnmarked ? $attendanceOverview['all_url'] : $attendanceOverview['unmarked_url'] }}" wire:navigate class="block" data-test="tile-unmarked-sections">
            <flux:card class="flex items-center justify-between gap-4 p-5 transition hover:border-zinc-300 dark:hover:border-zinc-600">
                <div>
                    <flux:text class="text-sm">{{ __('Pending registers today') }}</flux:text>
                    @if ($isNonWorkingUnmarked)
                        <div class="mt-1 text-xl font-semibold text-zinc-900 dark:text-zinc-100" data-test="tile-no-attendance-today">
                            {{ __('No attendance today · :reason', ['reason' => $attendanceOverview['non_working_label']]) }}
                        </div>
                        <flux:text class="mt-0.5 text-xs text-zinc-500">
                            {{ __("View today's overview →") }}
                        </flux:text>
                    @else
                        <div class="mt-1 text-2xl font-semibold text-zinc-900 dark:text-zinc-100">
                            {{ trans_choice('{0} All sections marked|{1} 1 section not marked|[2,*] :count sections not marked', $attendanceOverview['unmarked_sections'], ['count' => $attendanceOverview['unmarked_sections']]) }}
                        </div>
                        <flux:text class="mt-0.5 text-xs text-zinc-500">
                            {{ __('Open filtered overview →') }}
                        </flux:text>
                    @endif
                </div>

                <flux:icon :name="$isNonWorkingUnmarked ? 'calendar' : 'exclamation-circle'" class="size-6 text-zinc-400" />
            </flux:card>
        </a>
    </div>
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
