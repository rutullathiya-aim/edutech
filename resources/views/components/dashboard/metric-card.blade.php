{{-- A dashboard headline number: label, gradient icon chip, large value, and a caption in the slot. Becomes a link when href is given. --}}
@props([
    'label',
    'value',
    'icon',
    'tone' => 'violet',
    'href' => null,
    'linkLabel' => null,
    'valueTest' => null,
])

@php
    $toneClasses = match ($tone) {
        'sky' => ['chip' => 'from-sky-500 to-cyan-500 shadow-sky-500/25', 'glow' => 'bg-sky-400/20'],
        'amber' => ['chip' => 'from-amber-400 to-orange-500 shadow-amber-500/25', 'glow' => 'bg-amber-400/20'],
        'emerald' => ['chip' => 'from-emerald-500 to-teal-500 shadow-emerald-500/25', 'glow' => 'bg-emerald-400/20'],
        'rose' => ['chip' => 'from-rose-500 to-pink-500 shadow-rose-500/25', 'glow' => 'bg-rose-400/20'],
        'indigo' => ['chip' => 'from-indigo-500 to-blue-500 shadow-indigo-500/25', 'glow' => 'bg-indigo-400/20'],
        default => ['chip' => 'from-violet-500 to-indigo-500 shadow-violet-500/25', 'glow' => 'bg-violet-400/20'],
    };

    $cardClasses = 'group relative flex h-full flex-col gap-4 overflow-hidden rounded-2xl border border-zinc-200/80 bg-white p-5 shadow-xs transition duration-200 dark:border-white/10 dark:bg-white/5';
    $linkClasses = 'hover:-translate-y-0.5 hover:border-violet-200 hover:shadow-lg hover:shadow-violet-500/5 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--color-accent) dark:hover:border-violet-400/30';
@endphp

@if ($href !== null)
    <a href="{{ $href }}" wire:navigate {{ $attributes->class([$cardClasses, $linkClasses]) }}>
@else
    <div {{ $attributes->class($cardClasses) }}>
@endif
    <div aria-hidden="true" class="pointer-events-none absolute -right-10 -top-10 size-32 rounded-full blur-2xl {{ $toneClasses['glow'] }}"></div>

    <div class="relative flex items-start justify-between gap-3">
        <flux:text class="font-medium">{{ $label }}</flux:text>

        <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-linear-to-br text-white shadow-lg ring-1 ring-white/20 {{ $toneClasses['chip'] }}">
            <flux:icon :name="$icon" class="size-5" />
        </span>
    </div>

    <div class="relative text-3xl font-semibold tracking-tight tabular-nums text-zinc-900 dark:text-white"{!! $valueTest !== null ? ' data-test="'.e($valueTest).'"' : '' !!}>{{ $value }}</div>

    @if ($slot->hasActualContent() || $href !== null)
        <div class="relative mt-auto flex items-center justify-between gap-3 text-xs text-zinc-500 dark:text-zinc-400">
            <span class="min-w-0">{{ $slot }}</span>

            @if ($href !== null)
                <span class="inline-flex shrink-0 items-center gap-1 font-medium text-zinc-400 transition group-hover:text-(--color-accent-content) dark:text-zinc-500">
                    {{ $linkLabel ?? __('View') }}
                    <flux:icon.arrow-up-right variant="micro" class="size-3.5 transition group-hover:translate-x-0.5 group-hover:-translate-y-0.5" />
                </span>
            @endif
        </div>
    @endif
@if ($href !== null)
    </a>
@else
    </div>
@endif
