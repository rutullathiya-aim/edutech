<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white text-zinc-900 antialiased dark:bg-zinc-950 dark:text-white">
        <div class="grid min-h-svh lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] xl:grid-cols-[minmax(0,5fr)_minmax(0,6fr)]">
            {{-- Form side --}}
            <div class="relative flex min-h-svh flex-col px-6 py-6 sm:px-10 lg:px-14">
                <div class="pointer-events-none absolute inset-x-0 top-0 -z-10 h-72 bg-linear-to-b from-violet-50 to-transparent lg:hidden dark:from-violet-500/10"></div>

                <header class="flex items-center justify-between gap-4">
                    <a href="{{ route('home') }}" class="flex items-center gap-2.5 rounded-lg font-semibold tracking-tight focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-violet-500">
                        <span class="flex size-9 items-center justify-center rounded-lg bg-violet-600 text-white shadow-sm shadow-violet-600/30">
                            <x-app-logo-icon class="size-5 fill-current" />
                        </span>
                        <span class="text-lg text-zinc-900 dark:text-white">{{ config('app.name', 'Edutech') }}</span>
                    </a>

                    <a href="{{ route('home') }}" class="inline-flex items-center gap-1.5 rounded-md text-sm font-medium text-zinc-500 transition hover:text-zinc-900 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-violet-500 dark:text-zinc-400 dark:hover:text-white">
                        <flux:icon.arrow-left variant="micro" class="size-4" />
                        {{ __('Back to website') }}
                    </a>
                </header>

                <main class="flex flex-1 items-center justify-center py-10 sm:py-14">
                    <div class="w-full max-w-md">
                        <div class="flex flex-col gap-6">
                            {{ $slot }}
                        </div>
                    </div>
                </main>

                <footer class="flex flex-wrap items-center justify-center gap-x-4 gap-y-2 text-xs text-zinc-500 sm:justify-between dark:text-zinc-400">
                    <p>&copy; {{ now()->year }} {{ config('app.name', 'Edutech') }}</p>
                    <nav class="flex items-center gap-4" aria-label="{{ __('Legal') }}">
                        <a href="{{ route('marketing.terms') }}" class="transition hover:text-zinc-900 dark:hover:text-white">{{ __('Terms') }}</a>
                        <a href="{{ route('marketing.privacy') }}" class="transition hover:text-zinc-900 dark:hover:text-white">{{ __('Privacy') }}</a>
                        <a href="mailto:{{ config('marketing.contact_email') }}" class="transition hover:text-zinc-900 dark:hover:text-white">{{ __('Help') }}</a>
                    </nav>
                </footer>
            </div>

            {{-- Brand side, large screens only. Sample figures, matching the homepage previews. --}}
            <aside class="relative hidden bg-zinc-950 lg:block">
                <div class="sticky top-0 flex h-svh flex-col justify-between overflow-hidden p-12 xl:p-16">
                    <div class="pointer-events-none absolute inset-0 bg-linear-to-br from-violet-600 via-violet-700 to-indigo-950"></div>
                    <div class="pointer-events-none absolute -top-32 -right-24 size-[28rem] rounded-full bg-fuchsia-400/30 blur-3xl"></div>
                    <div class="pointer-events-none absolute -bottom-40 -left-24 size-[30rem] rounded-full bg-sky-400/20 blur-3xl"></div>
                    <div class="pointer-events-none absolute inset-0 bg-[radial-gradient(rgba(255,255,255,0.12)_1px,transparent_1px)] [background-size:22px_22px] [mask-image:linear-gradient(to_bottom,black,transparent_85%)]"></div>

                    <div class="relative">
                        <span class="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-medium text-violet-100 ring-1 ring-white/20 backdrop-blur">
                            <span class="size-1.5 rounded-full bg-emerald-300"></span>
                            {{ __('Built for Indian schools') }}
                        </span>

                        <h2 class="mt-6 max-w-md text-4xl font-semibold tracking-tight text-balance text-white xl:text-5xl">
                            {{ __('Run your whole school from one place.') }}
                        </h2>

                        <p class="mt-4 max-w-md text-base leading-7 text-violet-100/90">
                            {{ __('Admissions, attendance, fees, staff, and a parent portal in one simple system.') }}
                        </p>
                    </div>

                    <div class="relative my-10 flex flex-col gap-4" aria-hidden="true">
                        <div class="w-full max-w-sm rounded-2xl bg-white/95 p-5 shadow-2xl shadow-indigo-950/40 ring-1 ring-white/40 dark:bg-zinc-900/95 dark:ring-white/10">
                            <div class="flex items-center justify-between gap-3">
                                <div>
                                    <p class="text-xs text-zinc-500 dark:text-zinc-400">Today's attendance</p>
                                    <p class="text-3xl font-semibold tracking-tight text-zinc-900 dark:text-white">95.4%</p>
                                </div>
                                <span class="rounded-md bg-violet-600 px-2.5 py-1 text-[11px] font-medium text-white">18 of 20 marked</span>
                            </div>
                            <div class="mt-4 flex h-2 overflow-hidden rounded-full bg-zinc-100 dark:bg-white/10">
                                <span class="h-full w-[92%] bg-emerald-500"></span>
                                <span class="ml-0.5 h-full w-[4%] bg-rose-500"></span>
                                <span class="ml-0.5 h-full w-[2%] bg-amber-400"></span>
                            </div>
                            <div class="mt-3 flex flex-wrap gap-1.5">
                                <flux:badge color="emerald" size="sm">Present 512</flux:badge>
                                <flux:badge color="rose" size="sm">Absent 21</flux:badge>
                                <flux:badge color="amber" size="sm">Late 6</flux:badge>
                            </div>
                        </div>

                        <div class="ml-auto flex w-full max-w-xs items-center gap-3 rounded-2xl bg-white/95 px-4 py-3.5 shadow-2xl shadow-indigo-950/40 ring-1 ring-white/40 xl:mr-8 dark:bg-zinc-900/95 dark:ring-white/10">
                            <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300">
                                <flux:icon.check variant="mini" class="size-4" />
                            </span>
                            <div class="min-w-0">
                                <p class="truncate text-sm font-semibold text-zinc-900 dark:text-white">Receipt 00128 · ₹16,700</p>
                                <p class="truncate text-xs text-zinc-500 dark:text-zinc-400">Paid by UPI · Aarav Sharma, 6 – B</p>
                            </div>
                        </div>
                    </div>

                    <ul class="relative grid max-w-lg grid-cols-2 gap-x-6 gap-y-3 text-sm text-violet-50">
                        @foreach ([
                            __('Attendance in a few taps'),
                            __('Numbered fee receipts'),
                            __('Parent portal on any phone'),
                            \Laravel\Fortify\Features::canManagePasskeys() ? __('Two-factor login and passkeys') : __('Two-factor login'),
                        ] as $highlight)
                            <li class="flex items-center gap-2">
                                <flux:icon.check-circle variant="mini" class="size-4 shrink-0 text-emerald-300" />
                                {{ $highlight }}
                            </li>
                        @endforeach
                    </ul>
                </div>
            </aside>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
