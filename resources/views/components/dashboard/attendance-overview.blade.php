{{-- Today's attendance: the overall rate, how the marked students split by status, and the registers still to take. --}}
@props([
    'summary',
    'expectedSections',
    'nonWorkingLabel' => null,
    'isHoliday' => false,
    'href' => null,
    'unmarkedHref' => null,
])

@php
    $rate = $summary['percentage'];
    $markedStudents = $summary['marked_students'];
    $inSchool = $summary['present'] + $summary['late'] + $summary['half_day'];
    $isDayOff = $nonWorkingLabel !== null && $summary['marked_sections'] === 0;

    $statuses = collect([
        \App\Enums\AttendanceStatus::Present,
        \App\Enums\AttendanceStatus::Late,
        \App\Enums\AttendanceStatus::HalfDay,
        \App\Enums\AttendanceStatus::Leave,
        \App\Enums\AttendanceStatus::Absent,
    ])->map(fn (\App\Enums\AttendanceStatus $status): array => [
        'key' => $status->value,
        'label' => $status->label(),
        'count' => $summary[$status->value],
        'icon' => $status->icon(),
        'share' => $markedStudents > 0 ? $summary[$status->value] / $markedStudents * 100 : 0,
        'swatch' => match ($status) {
            \App\Enums\AttendanceStatus::Present => 'bg-emerald-600',
            \App\Enums\AttendanceStatus::Late => 'bg-amber-500 dark:bg-amber-600',
            \App\Enums\AttendanceStatus::HalfDay => 'bg-sky-600 dark:bg-sky-500',
            \App\Enums\AttendanceStatus::Leave => 'bg-violet-600 dark:bg-violet-500',
            \App\Enums\AttendanceStatus::Absent => 'bg-rose-600 dark:bg-rose-500',
        },
        'tile' => match ($status) {
            \App\Enums\AttendanceStatus::Present => 'bg-emerald-50 text-emerald-600 dark:bg-emerald-400/10 dark:text-emerald-300',
            \App\Enums\AttendanceStatus::Late => 'bg-amber-50 text-amber-600 dark:bg-amber-400/10 dark:text-amber-300',
            \App\Enums\AttendanceStatus::HalfDay => 'bg-sky-50 text-sky-600 dark:bg-sky-400/10 dark:text-sky-300',
            \App\Enums\AttendanceStatus::Leave => 'bg-violet-50 text-violet-600 dark:bg-violet-400/10 dark:text-violet-300',
            \App\Enums\AttendanceStatus::Absent => 'bg-rose-50 text-rose-600 dark:bg-rose-400/10 dark:text-rose-300',
        },
    ]);

    $breakdownDescription = $statuses
        ->map(fn (array $status): string => $status['label'].' '.number_format($status['count']))
        ->implode(', ');
@endphp

<flux:card {{ $attributes->class('flex flex-col gap-6 p-6') }}>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="flex flex-col gap-1">
            <flux:heading size="lg">{{ __('Attendance overview') }}</flux:heading>
            @if ($isDayOff)
                <flux:text data-test="tile-no-attendance-today">
                    {{ __('No attendance today · :reason', ['reason' => $nonWorkingLabel]) }}
                    · {{ $isHoliday ? __('School holiday') : __('Weekly off day') }}
                </flux:text>
            @else
                <flux:text>
                    {{ __('Today · :marked of :total registers marked', ['marked' => number_format($summary['marked_sections']), 'total' => number_format($expectedSections)]) }}
                </flux:text>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if (! $isDayOff && $unmarkedHref !== null)
                @if ($summary['unmarked_sections'] > 0)
                    <flux:button :href="$unmarkedHref" size="sm" variant="filled" icon="exclamation-circle" wire:navigate data-test="tile-unmarked-sections">
                        {{ trans_choice('{1} 1 section not marked|[2,*] :count sections not marked', $summary['unmarked_sections'], ['count' => number_format($summary['unmarked_sections'])]) }}
                    </flux:button>
                @elseif ($expectedSections > 0)
                    <flux:badge color="emerald" size="sm" data-test="tile-all-sections-marked"><span aria-hidden="true">&#9679;</span> {{ __('All sections marked') }}</flux:badge>
                @endif
            @endif

            @if ($href !== null)
                <flux:button :href="$href" size="sm" variant="ghost" icon:trailing="arrow-right" wire:navigate data-test="tile-today-attendance">
                    {{ __('View attendance') }}
                </flux:button>
            @endif
        </div>
    </div>

    <div class="grid gap-8 lg:grid-cols-5">
        <div class="flex flex-col gap-3 lg:col-span-2">
            <flux:text class="font-medium">{{ __('Attendance rate') }}</flux:text>
            <span class="text-5xl font-semibold tracking-tight text-zinc-900 dark:text-zinc-100" data-test="dashboard-attendance-rate">{{ $rate !== null ? number_format($rate, 1).'%' : '—' }}</span>
            <flux:progress :value="$rate ?? 0" color="emerald" class="h-2 bg-emerald-100 dark:bg-emerald-400/15" :aria-label="__('Attendance rate')" />
            <flux:text>
                @if ($markedStudents > 0)
                    {{ __(':count of :total students are in school', ['count' => number_format($inSchool), 'total' => number_format($markedStudents)]) }}
                @else
                    {{ __('No registers taken yet today.') }}
                @endif
            </flux:text>
        </div>

        <div class="flex flex-col gap-4 lg:col-span-3">
            <div class="flex h-2 w-full gap-0.5 overflow-hidden rounded-full bg-zinc-100 dark:bg-white/10" role="img" aria-label="{{ __('Attendance split: :breakdown', ['breakdown' => $breakdownDescription]) }}">
                @foreach ($statuses as $status)
                    @if ($status['count'] > 0)
                        <div
                            wire:key="attendance-split-{{ $status['key'] }}"
                            class="h-full {{ $status['swatch'] }}"
                            style="flex: {{ $status['count'] }} 1 0%"
                            title="{{ $status['label'] }}: {{ number_format($status['count']) }} ({{ number_format($status['share'], 1) }}%)"
                        ></div>
                    @endif
                @endforeach
            </div>

            <ul class="grid gap-3 sm:grid-cols-2">
                @foreach ($statuses as $status)
                    <li wire:key="attendance-status-{{ $status['key'] }}" class="flex items-center gap-3 rounded-xl border border-zinc-200/80 p-3 dark:border-white/10" data-test="dashboard-attendance-{{ $status['key'] }}">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-lg {{ $status['tile'] }}">
                            <flux:icon :name="$status['icon']" class="size-5" />
                        </span>

                        <div class="flex min-w-0 flex-1 flex-col">
                            <flux:text class="flex items-center gap-1.5">
                                <span class="size-2 shrink-0 rounded-full {{ $status['swatch'] }}" aria-hidden="true"></span>
                                {{ $status['label'] }}
                            </flux:text>
                            <span class="text-lg font-semibold text-zinc-900 dark:text-zinc-100">{{ number_format($status['count']) }}</span>
                        </div>

                        <span class="text-sm font-medium tabular-nums text-zinc-500 dark:text-zinc-400">{{ number_format($status['share'], 1) }}%</span>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
</flux:card>
