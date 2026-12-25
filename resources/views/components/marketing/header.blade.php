@php
    $homeUrl = route('home');
    $sectionLinks = [
        ['href' => $homeUrl.'#features', 'label' => __('Features')],
        ['href' => $homeUrl.'#how-it-works', 'label' => __('How it works')],
        ['href' => $homeUrl.'#parents', 'label' => __('For parents')],
        ['href' => $homeUrl.'#security', 'label' => __('Security')],
        ['href' => $homeUrl.'#faq', 'label' => __('FAQ')],
    ];
@endphp

{{-- The login cookie belongs only to the app domain, so these pages never know who is signed in. --}}
<header class="sticky top-0 z-40 border-b border-zinc-200/80 bg-white/85 backdrop-blur-md dark:border-white/10 dark:bg-zinc-950/85">
    <div class="mx-auto flex h-16 max-w-7xl items-center justify-between gap-6 px-6 lg:px-8">
        <a href="{{ $homeUrl }}" class="flex items-center gap-2.5 rounded-lg font-semibold tracking-tight focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-violet-500">
            <span class="flex size-9 items-center justify-center rounded-lg bg-violet-600 text-white shadow-sm shadow-violet-600/30">
                <x-app-logo-icon class="size-5 fill-current" />
            </span>
            <span class="text-lg text-zinc-900 dark:text-white">{{ config('app.name', 'Edutech') }}</span>
        </a>

        <nav class="hidden items-center gap-1 lg:flex" aria-label="{{ __('Main') }}">
            @foreach ($sectionLinks as $link)
                <a href="{{ $link['href'] }}" class="rounded-lg px-3 py-2 text-sm font-medium text-zinc-600 transition hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-300 dark:hover:bg-white/10 dark:hover:text-white">
                    {{ $link['label'] }}
                </a>
            @endforeach
        </nav>

        <div class="hidden items-center gap-2 lg:flex">
            <flux:button variant="ghost" :href="route('login')">{{ __('Log in') }}</flux:button>
            <flux:button variant="primary" :href="route('schools.register')">{{ __('Register your school') }}</flux:button>
        </div>

        <details class="group relative lg:hidden" data-marketing-menu>
            <summary class="flex size-10 cursor-pointer list-none items-center justify-center rounded-lg text-zinc-700 transition hover:bg-zinc-100 focus-visible:outline-2 focus-visible:outline-violet-500 dark:text-zinc-200 dark:hover:bg-white/10 [&::-webkit-details-marker]:hidden">
                <span class="sr-only">{{ __('Menu') }}</span>
                <flux:icon.bars-3 class="size-6 group-open:hidden" />
                <flux:icon.x-mark class="hidden size-6 group-open:block" />
            </summary>

            <div class="absolute top-12 right-0 w-72 rounded-2xl border border-zinc-200 bg-white p-3 shadow-xl shadow-zinc-900/10 dark:border-white/10 dark:bg-zinc-900">
                <nav class="flex flex-col" aria-label="{{ __('Main') }}">
                    @foreach ($sectionLinks as $link)
                        <a href="{{ $link['href'] }}" class="rounded-lg px-3 py-2.5 text-sm font-medium text-zinc-700 transition hover:bg-zinc-100 dark:text-zinc-200 dark:hover:bg-white/10">
                            {{ $link['label'] }}
                        </a>
                    @endforeach
                </nav>

                <div class="mt-3 grid gap-2 border-t border-zinc-200 pt-3 dark:border-white/10">
                    <flux:button variant="primary" :href="route('schools.register')" class="w-full">{{ __('Register your school') }}</flux:button>
                    <flux:button variant="outline" :href="route('login')" class="w-full">{{ __('Log in') }}</flux:button>
                </div>
            </div>
        </details>
    </div>
</header>
