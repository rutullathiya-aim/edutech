@props([
    'eyebrow' => null,
    'title',
    'description' => null,
    'centered' => true,
])

<div {{ $attributes->class(['max-w-2xl', 'mx-auto text-center' => $centered]) }}>
    @if (filled($eyebrow))
        <p class="text-sm font-semibold text-violet-600 dark:text-violet-400">{{ $eyebrow }}</p>
    @endif

    <h2 class="mt-2 text-3xl font-semibold tracking-tight text-balance text-zinc-900 sm:text-4xl dark:text-white">{{ $title }}</h2>

    @if (filled($description))
        <p class="mt-4 text-base leading-7 text-pretty text-zinc-600 sm:text-lg dark:text-zinc-400">{{ $description }}</p>
    @endif
</div>
