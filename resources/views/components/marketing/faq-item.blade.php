@props([
    'question',
])

<details {{ $attributes->class('group border-b border-zinc-200 py-5 dark:border-white/10') }}>
    <summary class="flex cursor-pointer list-none items-center justify-between gap-6 rounded-md text-left text-base font-medium text-zinc-900 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-violet-500 dark:text-white [&::-webkit-details-marker]:hidden">
        <span>{{ $question }}</span>
        <flux:icon.chevron-down variant="mini" class="size-5 shrink-0 text-zinc-500 transition-transform group-open:rotate-180 dark:text-zinc-400" />
    </summary>

    <div class="mt-3 pr-10 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
        {{ $slot }}
    </div>
</details>
