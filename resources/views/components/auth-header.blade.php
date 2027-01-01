@props([
    'title',
    'description',
])

<div {{ $attributes->class('flex w-full flex-col gap-2') }}>
    <h1 class="text-2xl font-semibold tracking-tight text-balance text-zinc-900 sm:text-3xl dark:text-white">{{ $title }}</h1>
    <p class="text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ $description }}</p>
</div>
