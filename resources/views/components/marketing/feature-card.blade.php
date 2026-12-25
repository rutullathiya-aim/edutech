@props([
    'icon',
    'title',
    'description',
])

<div {{ $attributes->class('flex flex-col gap-5 rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs transition hover:-translate-y-0.5 hover:shadow-lg hover:shadow-zinc-900/5 dark:border-white/10 dark:bg-zinc-900 dark:hover:shadow-black/20') }}>
    <span class="flex size-11 items-center justify-center rounded-xl bg-violet-50 text-violet-600 ring-1 ring-violet-100 dark:bg-violet-500/10 dark:text-violet-300 dark:ring-violet-500/20">
        <flux:icon :name="$icon" class="size-6" />
    </span>

    <div class="space-y-2">
        <h3 class="text-lg font-semibold text-zinc-900 dark:text-white">{{ $title }}</h3>
        <p class="text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ $description }}</p>
    </div>

    <ul class="space-y-2.5 border-t border-zinc-100 pt-5 dark:border-white/5">
        {{ $slot }}
    </ul>
</div>
