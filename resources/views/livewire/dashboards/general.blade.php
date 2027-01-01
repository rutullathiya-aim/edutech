<div class="flex flex-col gap-6">
    @php
        $school = $this->school;
        $teacherTodaySections = $this->canViewTeacherMarkToday ? $this->teacherTodaySections : collect();
    @endphp

    <x-dashboard.welcome
        :school="$school"
        :academic-year="$this->currentAcademicYear"
        :user-name="auth()->user()?->name"
    >
        <x-dashboard.quick-actions :school="$school" />
    </x-dashboard.welcome>

    @if ($teacherTodaySections->isNotEmpty())
        <flux:card class="flex flex-col gap-5 rounded-2xl p-6" data-test="teacher-mark-today-card">
            <div class="flex flex-col gap-1">
                <flux:heading size="lg">{{ __('Mark today') }}</flux:heading>
                <flux:text>{{ __('Daily attendance for your assigned class teacher section(s).') }}</flux:text>
            </div>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($teacherTodaySections as $teacherSection)
                    @php
                        $isMarked = $teacherSection['session'] instanceof \App\Models\AttendanceSession;
                    @endphp
                    <div
                        @class([
                            'flex items-center justify-between gap-3 rounded-xl border p-4 transition',
                            'border-emerald-200/80 bg-emerald-50/60 dark:border-emerald-400/20 dark:bg-emerald-400/5' => $isMarked,
                            'border-amber-200/80 bg-amber-50/60 dark:border-amber-400/20 dark:bg-amber-400/5' => ! $isMarked,
                        ])
                        wire:key="dashboard-teacher-sec-{{ $teacherSection['section']->id }}"
                    >
                        <div class="flex min-w-0 items-center gap-3">
                            <span @class([
                                'flex size-10 shrink-0 items-center justify-center rounded-lg ring-1',
                                'bg-white text-emerald-600 ring-emerald-200 dark:bg-white/10 dark:text-emerald-300 dark:ring-emerald-400/20' => $isMarked,
                                'bg-white text-amber-600 ring-amber-200 dark:bg-white/10 dark:text-amber-300 dark:ring-amber-400/20' => ! $isMarked,
                            ])>
                                <flux:icon :name="$isMarked ? 'check-circle' : 'clock'" class="size-5" />
                            </span>

                            <div class="min-w-0">
                                <div class="truncate font-medium text-zinc-900 dark:text-white">
                                    {{ $teacherSection['label'] }}
                                </div>
                                <div class="text-xs text-zinc-500 dark:text-zinc-400">
                                    @if ($isMarked)
                                        {{ __('Marked · :pct%', [
                                            'pct' => $teacherSection['percentage'] !== null ? number_format($teacherSection['percentage'], 1) : '—',
                                        ]) }}
                                    @else
                                        {{ __('Not marked yet') }}
                                    @endif
                                </div>
                            </div>
                        </div>

                        <flux:button
                            size="sm"
                            :variant="$isMarked ? 'outline' : 'primary'"
                            :href="$teacherSection['mark_url']"
                            wire:navigate
                            data-test="dashboard-mark-today-{{ $teacherSection['section']->id }}"
                        >
                            {{ $isMarked ? __('Update') : __('Mark today') }}
                        </flux:button>
                    </div>
                @endforeach
            </div>
        </flux:card>
    @endif

    @if ($this->canViewFeeTiles)
        <x-dashboard.fee-overview :overview="$this->feeOverview" />
    @endif

    @if ($this->canViewSetupCounts)
        <x-dashboard.setup-stats :stats="$this->setupStats" />
    @else
        <flux:card class="flex items-start gap-4 rounded-2xl p-6" data-test="welcome-card">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-violet-50 text-(--color-accent-content) ring-1 ring-violet-100 dark:bg-violet-400/10 dark:ring-violet-400/20">
                <flux:icon.sparkles class="size-5" />
            </span>

            <div class="space-y-1">
                <flux:heading size="lg">
                    {{ __('Welcome to :school', ['school' => $school->name]) }}
                </flux:heading>
                <flux:text>
                    {{ __('You are signed in to your school portal. Additional modules for classes, attendance, fees, and results will appear here as they are enabled.') }}
                </flux:text>
            </div>
        </flux:card>
    @endif
</div>
