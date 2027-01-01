{{-- Fees at a glance: today's and this month's collection, the outstanding total, and overdue instalments, each linking to its report. --}}
@props([
    'overview',
    'sideBySide' => false,
])

@php
    $tiles = [
        [
            'test' => 'tile-today-collection',
            'label' => __("Today's collection"),
            'value' => \App\Support\Money::format($overview['today_paise']),
            'caption' => trans_choice(':count receipt today|:count receipts today', $overview['today_count'], ['count' => $overview['today_count']]),
            'icon' => 'currency-rupee',
            'chip' => 'bg-emerald-50 text-emerald-600 ring-emerald-100 dark:bg-emerald-400/10 dark:text-emerald-300 dark:ring-emerald-400/20',
            'href' => $overview['day_book_url'],
        ],
        [
            'test' => 'tile-month-collection',
            'label' => __("This month's collection"),
            'value' => \App\Support\Money::format($overview['month_paise']),
            'caption' => trans_choice(':count receipt this month|:count receipts this month', $overview['month_count'], ['count' => $overview['month_count']]),
            'icon' => 'banknotes',
            'chip' => 'bg-sky-50 text-sky-600 ring-sky-100 dark:bg-sky-400/10 dark:text-sky-300 dark:ring-sky-400/20',
            'href' => $overview['month_book_url'],
        ],
        [
            'test' => 'tile-total-outstanding',
            'label' => __('Total outstanding'),
            'value' => \App\Support\Money::format($overview['outstanding_paise']),
            'caption' => __('Open defaulters report'),
            'icon' => 'scale',
            'chip' => 'bg-amber-50 text-amber-600 ring-amber-100 dark:bg-amber-400/10 dark:text-amber-300 dark:ring-amber-400/20',
            'href' => $overview['defaulters_url'],
        ],
        [
            'test' => 'tile-overdue-installments',
            'label' => __('Overdue instalments'),
            'value' => number_format($overview['overdue_installments_count']),
            'caption' => __('Past due date with balance due'),
            'icon' => 'clock',
            'chip' => 'bg-rose-50 text-rose-600 ring-rose-100 dark:bg-rose-400/10 dark:text-rose-300 dark:ring-rose-400/20',
            'href' => $overview['defaulters_url'],
        ],
    ];
@endphp

<flux:card {{ $attributes->class('flex flex-col gap-5 rounded-2xl p-6') }} data-test="dashboard-fee-tiles">
    <div class="flex flex-col gap-1">
        <flux:heading size="lg">{{ __('Fees') }}</flux:heading>
        <flux:text>{{ __('Collections and dues as of today') }}</flux:text>
    </div>

    <div @class(['grid gap-3 sm:grid-cols-2 xl:grid-cols-4', '2xl:grid-cols-2' => $sideBySide])>
        @foreach ($tiles as $tile)
            <a
                href="{{ $tile['href'] }}"
                wire:navigate
                wire:key="dashboard-fee-{{ $tile['test'] }}"
                class="group flex items-start gap-3 rounded-xl border border-zinc-200/80 p-4 transition hover:border-violet-200 hover:bg-violet-50/40 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--color-accent) dark:border-white/10 dark:hover:border-violet-400/30 dark:hover:bg-violet-500/5"
                data-test="{{ $tile['test'] }}"
            >
                <span class="flex size-10 shrink-0 items-center justify-center rounded-lg ring-1 {{ $tile['chip'] }}">
                    <flux:icon :name="$tile['icon']" class="size-5" />
                </span>

                <span class="flex min-w-0 flex-1 flex-col">
                    <span class="text-sm text-zinc-500 dark:text-zinc-400">{{ $tile['label'] }}</span>
                    <span class="truncate text-xl font-semibold tabular-nums text-zinc-900 dark:text-white">{{ $tile['value'] }}</span>
                    <span class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">{{ $tile['caption'] }}</span>
                </span>

                <flux:icon.arrow-up-right variant="micro" class="mt-1 size-3.5 shrink-0 text-zinc-300 transition group-hover:text-(--color-accent-content) dark:text-zinc-600" />
            </a>
        @endforeach
    </div>
</flux:card>
