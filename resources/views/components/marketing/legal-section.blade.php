@props([
    'title',
])

<section {{ $attributes->class('space-y-3') }}>
    <h2 class="text-xl font-semibold tracking-tight text-zinc-900 dark:text-white">{{ $title }}</h2>

    <div class="space-y-3 text-base leading-7 text-zinc-600 dark:text-zinc-400 [&_li]:ml-5 [&_li]:list-disc [&_li]:pl-1 [&_ul]:space-y-2">
        {{ $slot }}
    </div>
</section>
