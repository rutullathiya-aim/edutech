{{-- A headline number with its icon, and optional supporting text in the slot. --}}
@props([
    'label',
    'value',
    'icon',
    'tone' => 'zinc',
])

@php
    $toneClasses = match ($tone) {
        'violet' => [
            'card' => 'bg-violet-50 border-violet-200/70 dark:bg-violet-500/10 dark:border-violet-400/20',
            'icon' => 'bg-violet-200 text-violet-600 dark:bg-violet-400/20 dark:text-violet-300',
        ],
        'sky' => [
            'card' => 'bg-sky-50 border-sky-200/70 dark:bg-sky-500/10 dark:border-sky-400/20',
            'icon' => 'bg-sky-200 text-sky-600 dark:bg-sky-400/20 dark:text-sky-300',
        ],
        'amber' => [
            'card' => 'bg-amber-50 border-amber-200/70 dark:bg-amber-500/10 dark:border-amber-400/20',
            'icon' => 'bg-amber-200 text-amber-600 dark:bg-amber-400/20 dark:text-amber-300',
        ],
        'emerald' => [
            'card' => 'bg-emerald-50 border-emerald-200/70 dark:bg-emerald-500/10 dark:border-emerald-400/20',
            'icon' => 'bg-emerald-200 text-emerald-600 dark:bg-emerald-400/20 dark:text-emerald-300',
        ],
        default => [
            'card' => 'bg-zinc-50 border-zinc-200/70 dark:bg-white/5 dark:border-white/10',
            'icon' => 'bg-zinc-200 text-zinc-600 dark:bg-white/15 dark:text-zinc-300',
        ],
    };
@endphp

<flux:card {{ $attributes->class(['p-5', $toneClasses['card']]) }}>
    <div class="flex items-start gap-5">
        <span class="flex size-12 shrink-0 items-center justify-center rounded-xl {{ $toneClasses['icon'] }}">
            <flux:icon :name="$icon" class="size-7" />
        </span>

        <div class="flex min-w-0 flex-col gap-1">
            <flux:text class="font-medium">{{ $label }}</flux:text>
            <flux:heading class="!text-2xl">{{ $value }}</flux:heading>

            @if ($slot->isNotEmpty())
                <div class="flex flex-col gap-0.5 text-xs text-zinc-500 dark:text-zinc-400">{{ $slot }}</div>
            @endif
        </div>
    </div>
</flux:card>
