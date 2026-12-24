{{-- Today's attendance: the overall rate, plus how the marked students split by status. --}}
@props([
    'present',
    'late',
    'onLeave',
    'absent',
    'rate',
    'markedSections',
    'totalSections',
    'href' => null,
])

@php
    $markedStudents = $present + $late + $onLeave + $absent;

    $statuses = collect([
        ['key' => 'present', 'label' => __('Present'), 'count' => $present, 'icon' => 'user-check', 'swatch' => 'bg-emerald-600', 'tile' => 'bg-emerald-50 text-emerald-600 dark:bg-emerald-400/10 dark:text-emerald-300'],
        ['key' => 'late', 'label' => __('Late'), 'count' => $late, 'icon' => 'alarm-clock', 'swatch' => 'bg-amber-500 dark:bg-amber-600', 'tile' => 'bg-amber-50 text-amber-600 dark:bg-amber-400/10 dark:text-amber-300'],
        ['key' => 'on-leave', 'label' => __('On leave'), 'count' => $onLeave, 'icon' => 'calendar-off', 'swatch' => 'bg-sky-600 dark:bg-sky-500', 'tile' => 'bg-sky-50 text-sky-600 dark:bg-sky-400/10 dark:text-sky-300'],
        ['key' => 'absent', 'label' => __('Absent'), 'count' => $absent, 'icon' => 'user-x', 'swatch' => 'bg-rose-600 dark:bg-rose-500', 'tile' => 'bg-rose-50 text-rose-600 dark:bg-rose-400/10 dark:text-rose-300'],
    ])->map(fn (array $status): array => $status + [
        'share' => $markedStudents > 0 ? $status['count'] / $markedStudents * 100 : 0,
    ]);

    $breakdownDescription = $statuses
        ->map(fn (array $status): string => $status['label'].' '.number_format($status['count']))
        ->implode(', ');
@endphp

<flux:card {{ $attributes->class('flex flex-col gap-6 p-6') }}>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="flex flex-col gap-1">
            <flux:heading size="lg">{{ __('Attendance overview') }}</flux:heading>
            <flux:text>
                {{ __('Today · :marked of :total registers marked', ['marked' => $markedSections, 'total' => $totalSections]) }}
            </flux:text>
        </div>

        @if ($href !== null)
            <flux:button :href="$href" size="sm" variant="ghost" icon:trailing="arrow-right" wire:navigate>
                {{ __('View attendance') }}
            </flux:button>
        @endif
    </div>

    <div class="grid gap-8 lg:grid-cols-5">
        <div class="flex flex-col gap-3 lg:col-span-2">
            <flux:text class="font-medium">{{ __('Attendance rate') }}</flux:text>
            <span class="text-5xl font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">{{ number_format($rate, 1) }}%</span>
            <flux:progress :value="$rate" color="emerald" class="h-2 bg-emerald-100 dark:bg-emerald-400/15" :aria-label="__('Attendance rate')" />
            <flux:text>
                {{ __(':count of :total students are in school', ['count' => number_format($present + $late), 'total' => number_format($markedStudents)]) }}
            </flux:text>
        </div>

        <div class="flex flex-col gap-4 lg:col-span-3">
            <div class="flex h-2 w-full gap-0.5 overflow-hidden rounded-full" role="img" aria-label="{{ __('Attendance split: :breakdown', ['breakdown' => $breakdownDescription]) }}">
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
                    <li wire:key="attendance-status-{{ $status['key'] }}" class="flex items-center gap-3 rounded-xl border border-zinc-200/80 p-3 dark:border-white/10">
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
