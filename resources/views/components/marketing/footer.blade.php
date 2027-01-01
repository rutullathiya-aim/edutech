@php
    $homeUrl = route('home');
    $contactEmail = (string) config('marketing.contact_email');
    $contactPhone = (string) config('marketing.contact_phone');
    $linkClasses = 'text-sm text-zinc-600 transition hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white';
@endphp

<footer class="border-t border-zinc-200 bg-zinc-50 dark:border-white/10 dark:bg-zinc-900/40">
    <div class="mx-auto max-w-7xl px-6 py-14 lg:px-8">
        <div class="grid gap-10 md:grid-cols-2 lg:grid-cols-5">
            <div class="space-y-4 lg:col-span-2">
                <a href="{{ $homeUrl }}" class="inline-flex items-center gap-2.5 font-semibold tracking-tight">
                    <span class="flex size-9 items-center justify-center rounded-lg bg-violet-600 text-white">
                        <x-app-logo-icon class="size-5 fill-current" />
                    </span>
                    <span class="text-lg text-zinc-900 dark:text-white">{{ config('app.name', 'Edutech') }}</span>
                </a>
                <p class="max-w-xs text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                    {{ __('School management for Indian schools: students, attendance, fees, staff, and parents in one place.') }}
                </p>
            </div>

            <div>
                <h2 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Product') }}</h2>
                <ul class="mt-4 space-y-3">
                    <li><a href="{{ $homeUrl }}#features" class="{{ $linkClasses }}">{{ __('Features') }}</a></li>
                    <li><a href="{{ $homeUrl }}#how-it-works" class="{{ $linkClasses }}">{{ __('How it works') }}</a></li>
                    <li><a href="{{ $homeUrl }}#security" class="{{ $linkClasses }}">{{ __('Security') }}</a></li>
                    <li><a href="{{ $homeUrl }}#faq" class="{{ $linkClasses }}">{{ __('FAQ') }}</a></li>
                </ul>
            </div>

            <div>
                <h2 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Get started') }}</h2>
                <ul class="mt-4 space-y-3">
                    <li><a href="{{ route('schools.register') }}" class="{{ $linkClasses }}">{{ __('Register your school') }}</a></li>
                    <li><a href="{{ route('login') }}" class="{{ $linkClasses }}">{{ __('Log in') }}</a></li>
                    <li><a href="{{ route('marketing.terms') }}" class="{{ $linkClasses }}">{{ __('Terms of Service') }}</a></li>
                    <li><a href="{{ route('marketing.privacy') }}" class="{{ $linkClasses }}">{{ __('Privacy Policy') }}</a></li>
                </ul>
            </div>

            <div>
                <h2 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Contact') }}</h2>
                <ul class="mt-4 space-y-3">
                    <li>
                        <a href="mailto:{{ $contactEmail }}" class="inline-flex items-center gap-2 {{ $linkClasses }}" data-test="footer-contact-email">
                            <flux:icon.envelope variant="mini" class="size-4 text-zinc-400" />
                            {{ $contactEmail }}
                        </a>
                    </li>
                    <li>
                        <a href="tel:{{ preg_replace('/[^\d+]/', '', $contactPhone) }}" class="inline-flex items-center gap-2 {{ $linkClasses }}" data-test="footer-contact-phone">
                            <flux:icon.phone variant="mini" class="size-4 text-zinc-400" />
                            {{ $contactPhone }}
                        </a>
                    </li>
                </ul>
            </div>
        </div>

        <div class="mt-12 flex flex-col gap-2 border-t border-zinc-200 pt-6 text-xs text-zinc-500 sm:flex-row sm:items-center sm:justify-between dark:border-white/10 dark:text-zinc-400">
            <p>&copy; {{ date('Y') }} {{ config('app.name', 'Edutech') }}. {{ __('All rights reserved.') }}</p>
            <p>{{ __('Made for CBSE, CISCE, and State Board schools.') }}</p>
        </div>
    </div>
</footer>
