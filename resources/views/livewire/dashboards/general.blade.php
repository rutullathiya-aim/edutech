<div class="flex flex-col gap-6">
    <x-dashboard.school-header :school="$this->school" :academic-year="$this->currentAcademicYear" />

    @if ($this->canViewTeacherMarkToday && $this->teacherTodaySections->isNotEmpty())
    <flux:card class="space-y-4 p-6" data-test="teacher-mark-today-card">
        <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <flux:heading size="lg">{{ __('Mark today') }}</flux:heading>
                <flux:subheading>{{ __('Daily attendance for your assigned class teacher section(s).') }}</flux:subheading>
            </div>
        </div>

        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($this->teacherTodaySections as $teacherSection)
                <div
                    class="flex items-center justify-between gap-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700"
                    wire:key="dashboard-teacher-sec-{{ $teacherSection['section']->id }}"
                >
                    <div>
                        <div class="font-medium text-zinc-900 dark:text-white">
                            {{ $teacherSection['label'] }}
                        </div>
                        <div class="text-xs text-zinc-500 dark:text-zinc-400">
                            @if ($teacherSection['session'] instanceof \App\Models\AttendanceSession)
                                {{ __('Marked · :pct%', [
                                    'pct' => $teacherSection['percentage'] !== null ? number_format($teacherSection['percentage'], 1) : '—',
                                ]) }}
                            @else
                                {{ __('Not marked yet') }}
                            @endif
                        </div>
                    </div>

                    <flux:button
                        size="sm"
                        :variant="$teacherSection['session'] instanceof \App\Models\AttendanceSession ? 'outline' : 'primary'"
                        :href="$teacherSection['mark_url']"
                        wire:navigate
                        data-test="dashboard-mark-today-{{ $teacherSection['section']->id }}"
                    >
                        {{ $teacherSection['session'] instanceof \App\Models\AttendanceSession ? __('Update') : __('Mark today') }}
                    </flux:button>
                </div>
            @endforeach
        </div>
    </flux:card>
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

    @if (! $this->canViewSetupCounts)
    <flux:card class="space-y-2 p-6" data-test="welcome-card">
        <flux:heading size="lg">
            {{ __('Welcome to :school', ['school' => $this->school->name]) }}
        </flux:heading>
        <flux:text>
            {{ __('You are signed in to your school portal. Additional modules for classes, attendance, fees, and results will appear here as they are enabled.') }}
        </flux:text>
    </flux:card>
    @endif
</div>