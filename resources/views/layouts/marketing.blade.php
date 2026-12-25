@props([
    'title' => null,
    'description' => null,
    'noindex' => false,
])

@php
    $siteName = config('app.name', 'Edutech');
    $pageTitle = filled($title) ? $title.' - '.$siteName : $siteName;
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="motion-safe:scroll-smooth">
    <head>
        @include('partials.head', ['title' => $title])

        @if (filled($description))
            <meta name="description" content="{{ $description }}" />
        @endif

        @if ($noindex)
            <meta name="robots" content="noindex" />
        @endif

        <link rel="canonical" href="{{ url()->current() }}" />
        <meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)" />
        <meta name="theme-color" content="#030712" media="(prefers-color-scheme: dark)" />

        <meta property="og:type" content="website" />
        <meta property="og:site_name" content="{{ $siteName }}" />
        <meta property="og:title" content="{{ $pageTitle }}" />
        @if (filled($description))
            <meta property="og:description" content="{{ $description }}" />
        @endif
        <meta property="og:url" content="{{ url()->current() }}" />
        <meta property="og:locale" content="en_IN" />
        <meta name="twitter:card" content="summary" />
    </head>
    <body class="min-h-screen bg-white text-zinc-900 antialiased dark:bg-zinc-950 dark:text-zinc-100">
        <a
            href="#main"
            class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-lg focus:bg-white focus:px-4 focus:py-2 focus:text-sm focus:font-medium focus:text-zinc-900 focus:shadow-lg"
        >
            {{ __('Skip to content') }}
        </a>

        <x-marketing.header />

        <main id="main">
            {{ $slot }}
        </main>

        <x-marketing.footer />

        <script>
            // Close the mobile menu after a link is chosen, on an outside click, or on Escape.
            document.addEventListener('click', (event) => {
                const menu = document.querySelector('[data-marketing-menu]');

                if (menu?.open && (event.target.closest('[data-marketing-menu] a') || ! menu.contains(event.target))) {
                    menu.open = false;
                }
            });

            document.addEventListener('keydown', (event) => {
                const menu = document.querySelector('[data-marketing-menu]');

                if (event.key === 'Escape' && menu?.open) {
                    menu.open = false;
                    menu.querySelector('summary')?.focus();
                }
            });
        </script>
    </body>
</html>
