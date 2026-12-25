@php
    $appName = config('app.name', 'Edutech');
    $trialDays = (int) config('schools.trial_days', 30);
    $contactEmail = (string) config('marketing.contact_email');
    $passkeysEnabled = \Laravel\Fortify\Features::canManagePasskeys();

    $indiaFacts = [
        ['icon' => 'academic-cap', 'label' => __('CBSE, CISCE & State Board')],
        ['icon' => 'calendar', 'label' => __('Academic years like 2026-27')],
        ['icon' => 'currency-rupee', 'label' => __('Amounts like ₹1,25,000')],
        ['icon' => 'calendar-days', 'label' => __('Dates as dd/mm/yyyy')],
        ['icon' => 'device-phone-mobile', 'label' => __('Parents sign in by mobile')],
    ];

    $roles = [
        ['icon' => 'building-office-2', 'title' => __('Owners and admins'), 'description' => __('Set up the year, follow today’s attendance and fee collection, and decide who can do what.')],
        ['icon' => 'calculator', 'title' => __('Accountants'), 'description' => __('Collect fees, print receipts, and follow up on dues and defaulters.')],
        ['icon' => 'clipboard-document-check', 'title' => __('Teachers'), 'description' => __('Take their class register each morning and follow their students’ attendance.')],
        ['icon' => 'home', 'title' => __('Parents'), 'description' => __('Check attendance, fees, and receipts for each of their children.')],
    ];

    $securityPoints = [
        ['icon' => 'lock-closed', 'title' => __('Each school kept separate'), 'description' => __('Every record belongs to one school, and staff only ever see their own school’s data.')],
        ['icon' => 'key', 'title' => __('Access by role'), 'description' => __('Owners, admins, accountants, and teachers each see only what their work needs.')],
        ['icon' => 'eye-slash', 'title' => __('Sensitive details protected'), 'description' => __('Social category, religion, APAAR ID, and UDISE+ PEN are shown only to staff you allow. Only the last 4 digits of Aadhaar are stored.')],
        $passkeysEnabled
            ? ['icon' => 'finger-print', 'title' => __('Two-factor login and passkeys'), 'description' => __('Add a second step at sign-in, or sign in with a passkey on your phone or laptop.')]
            : ['icon' => 'finger-print', 'title' => __('Two-factor login'), 'description' => __('Add a second step at sign-in with an authenticator app on your phone.')],
        ['icon' => 'clock', 'title' => __('A record of every change'), 'description' => __('Attendance edits, fee receipts, and staff role changes are logged with who made them and when.')],
        ['icon' => 'computer-desktop', 'title' => __('Safe on shared computers'), 'description' => __('Printed receipts and password reset pages are never kept in the browser’s cache.')],
    ];

    $steps = [
        ['title' => __('Register your school'), 'description' => __('Create your school and owner account in a few minutes. Your free :days-day trial starts straight away.', ['days' => $trialDays])],
        ['title' => __('Set up your year'), 'description' => __('Add classes, sections, subjects, and fees, or import your students from an Excel file.')],
        ['title' => __('Invite your team and parents'), 'description' => __('Invite staff with the right role, then give parents access to their children’s details.')],
    ];
@endphp

<x-layouts::marketing
    :title="__('School management software for Indian schools')"
    :description="__(':app brings admissions, attendance, fees, staff, and a parent portal together for CBSE, CISCE, and State Board schools. Start with a free :days-day trial.', ['app' => $appName, 'days' => $trialDays])"
>
    {{-- Hero --}}
    <section class="relative isolate overflow-hidden" data-test="marketing-hero">
        <div class="absolute inset-0 -z-10 bg-[radial-gradient(var(--color-zinc-200)_1px,transparent_1px)] [mask-image:radial-gradient(ellipse_70%_60%_at_50%_0%,black,transparent)] [background-size:22px_22px] dark:bg-[radial-gradient(rgb(255_255_255/0.07)_1px,transparent_1px)]"></div>
        <div class="absolute -top-40 left-1/2 -z-10 h-[32rem] w-[64rem] -translate-x-1/2 rounded-full bg-violet-400/20 blur-3xl dark:bg-violet-600/20"></div>

        <div class="mx-auto grid max-w-7xl items-center gap-16 px-6 pt-16 pb-24 sm:pt-20 lg:grid-cols-2 lg:gap-12 lg:px-8 lg:pt-24 lg:pb-32">
            <div class="max-w-xl">
                <span class="inline-flex items-center gap-2 rounded-full border border-violet-200 bg-violet-50 px-3 py-1 text-xs font-medium text-violet-700 dark:border-violet-500/30 dark:bg-violet-500/10 dark:text-violet-300">
                    <span class="size-1.5 rounded-full bg-violet-500"></span>
                    {{ __('Built for Indian schools') }}
                </span>

                <h1 class="mt-6 text-4xl font-semibold tracking-tight text-balance text-zinc-900 sm:text-5xl lg:text-6xl dark:text-white">
                    {{ __('Run your whole school from') }}
                    <span class="bg-linear-to-r from-violet-600 to-fuchsia-500 bg-clip-text text-transparent dark:from-violet-400 dark:to-fuchsia-400">{{ __('one place') }}</span>.
                </h1>

                <p class="mt-6 text-lg leading-8 text-pretty text-zinc-600 dark:text-zinc-400">
                    {{ __('Admissions, attendance, fees, staff, and a parent portal in one simple system, built around the way Indian schools work.') }}
                </p>

                <div class="mt-8 flex flex-wrap items-center gap-3">
                    <flux:button variant="primary" :href="route('schools.register')" icon:trailing="arrow-right" data-test="hero-register-link">
                        {{ __('Register your school') }}
                    </flux:button>
                    <flux:button variant="outline" :href="route('login')">
                        {{ __('Log in') }}
                    </flux:button>
                </div>

                <ul class="mt-6 flex flex-wrap gap-x-5 gap-y-2 text-sm text-zinc-600 dark:text-zinc-400">
                    <li class="flex items-center gap-1.5" data-test="hero-trial-note">
                        <flux:icon.check variant="mini" class="size-4 text-emerald-600 dark:text-emerald-400" />
                        {{ __('Free :days-day trial', ['days' => $trialDays]) }}
                    </li>
                    <li class="flex items-center gap-1.5">
                        <flux:icon.check variant="mini" class="size-4 text-emerald-600 dark:text-emerald-400" />
                        {{ __('No card needed') }}
                    </li>
                    <li class="flex items-center gap-1.5">
                        <flux:icon.check variant="mini" class="size-4 text-emerald-600 dark:text-emerald-400" />
                        {{ __('Works on phones and computers') }}
                    </li>
                </ul>
            </div>

            <x-marketing.preview-dashboard class="lg:ml-4" />
        </div>
    </section>

    {{-- Made for India --}}
    <section class="border-y border-zinc-200 bg-zinc-50/80 dark:border-white/10 dark:bg-white/[0.03]">
        <div class="mx-auto max-w-7xl px-6 py-8 lg:px-8">
            <p class="text-center text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ __('Made for the way Indian schools work') }}</p>
            <ul class="mt-6 grid grid-cols-2 gap-x-6 gap-y-4 sm:grid-cols-3 lg:grid-cols-5">
                @foreach ($indiaFacts as $fact)
                    <li class="flex items-center gap-2 text-sm font-medium text-zinc-700 lg:justify-center dark:text-zinc-300">
                        <flux:icon :name="$fact['icon']" variant="outline" class="size-5 shrink-0 text-violet-600 dark:text-violet-400" />
                        {{ $fact['label'] }}
                    </li>
                @endforeach
            </ul>
        </div>
    </section>

    {{-- Features --}}
    <section id="features" class="scroll-mt-20 py-24 sm:py-28" data-test="marketing-features">
        <div class="mx-auto max-w-7xl px-6 lg:px-8">
            <x-marketing.section-heading
                :eyebrow="__('Everything in one place')"
                :title="__('Six parts that work together')"
                :description="__('Students, classes, and the academic year are shared across every part, so you enter information once and use it everywhere.')"
            />

            <div class="mt-16 grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                <x-marketing.feature-card icon="user-group" :title="__('Students and admissions')" :description="__('Admit students, keep guardian details up to date, and see each student’s full history.')">
                    <x-marketing.check-item>{{ __('Import up to 1,000 students from an Excel template') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Guardians, roll numbers, and previous-school details') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Sensitive details visible only to staff you allow') }}</x-marketing.check-item>
                </x-marketing.feature-card>

                <x-marketing.feature-card icon="clipboard-document-check" :title="__('Attendance')" :description="__('Teachers take their class register in a few taps, and the office sees the whole school at a glance.')">
                    <x-marketing.check-item>{{ __('Everyone starts as Present, so teachers mark only who is away') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Today’s absentees with a guardian’s phone number') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Monthly registers in Excel and below-75% lists') }}</x-marketing.check-item>
                </x-marketing.feature-card>

                <x-marketing.feature-card icon="banknotes" :title="__('Fees')" :description="__('Set up your fees once a year, then collect at the counter with clean, numbered receipts.')">
                    <x-marketing.check-item>{{ __('Fee heads, instalments, concessions, and late fees') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Cash, UPI, cheque, bank transfer, card, and demand draft') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Dues, defaulter lists, and daily collection totals') }}</x-marketing.check-item>
                </x-marketing.feature-card>

                <x-marketing.feature-card icon="identification" :title="__('Staff and roles')" :description="__('Invite your team and give each person exactly the access their work needs.')">
                    <x-marketing.check-item>{{ __('Owner, Admin, Accountant, and Teacher roles') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Class teachers see only their own sections') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Turn off access the day someone leaves') }}</x-marketing.check-item>
                </x-marketing.feature-card>

                <x-marketing.feature-card icon="academic-cap" :title="__('Academics')" :description="__('Set up each academic year with its classes, sections, subjects, and holidays.')">
                    <x-marketing.check-item>{{ __('Subjects for CBSE, CISCE, and State Board schools') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Holidays and weekly offs in one calendar') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('A class teacher for every section') }}</x-marketing.check-item>
                </x-marketing.feature-card>

                <x-marketing.feature-card icon="device-phone-mobile" :title="__('Parent portal')" :description="__('Parents see their children’s attendance and fees on their phone, without calling the office.')">
                    <x-marketing.check-item>{{ __('Attendance percentage and recent days') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Fees billed, paid, and due, with receipts to print') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('One login for parents with more than one child') }}</x-marketing.check-item>
                </x-marketing.feature-card>
            </div>
        </div>
    </section>

    {{-- Close-ups --}}
    <section class="space-y-24 border-y border-zinc-200 bg-zinc-50 py-24 sm:space-y-32 sm:py-28 dark:border-white/10 dark:bg-white/[0.02]">
        <div id="attendance" class="mx-auto grid max-w-7xl scroll-mt-24 items-center gap-12 px-6 lg:grid-cols-2 lg:gap-16 lg:px-8">
            <div class="max-w-xl">
                <x-marketing.section-heading
                    :centered="false"
                    :eyebrow="__('Attendance')"
                    :title="__('Take attendance in a few taps')"
                    :description="__('Every student starts as Present, so teachers only tap the few who are absent, late, or on leave. The office sees which registers are still pending and who is away today, with a guardian’s phone number one tap away.')"
                />
                <ul class="mt-8 space-y-3">
                    <x-marketing.check-item>{{ __('A full history of who changed a register and when') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Holidays and weekly offs are never counted against students') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Monthly registers you can download as an Excel file') }}</x-marketing.check-item>
                </ul>
            </div>

            <x-marketing.preview-register />
        </div>

        <div id="fees" class="mx-auto grid max-w-7xl scroll-mt-24 items-center gap-12 px-6 lg:grid-cols-2 lg:gap-16 lg:px-8">
            <div class="max-w-xl lg:order-2">
                <x-marketing.section-heading
                    :centered="false"
                    :eyebrow="__('Fees')"
                    :title="__('Collect fees and print receipts without the paperwork')"
                    :description="__('Build your fee structure once, with instalments, concessions, and late fees. At the counter, record the payment and print a numbered receipt for the parent.')"
                />
                <ul class="mt-8 space-y-3">
                    <x-marketing.check-item>{{ __('See any student’s dues before you collect') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Cancel a wrong receipt with a reason, never delete it') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Today’s and this month’s collection at a glance') }}</x-marketing.check-item>
                </ul>
            </div>

            <x-marketing.preview-receipt class="lg:order-1" />
        </div>

        <div id="parents" class="mx-auto grid max-w-7xl scroll-mt-24 items-center gap-12 px-6 lg:grid-cols-2 lg:gap-16 lg:px-8">
            <div class="max-w-xl">
                <x-marketing.section-heading
                    :centered="false"
                    :eyebrow="__('For parents')"
                    :title="__('Keep parents in the loop')"
                    :description="__('Parents sign in with their mobile number or email to check attendance, fees, and receipts for each of their children. There is no app to install: it works in any phone browser.')"
                />
                <ul class="mt-8 space-y-3">
                    <x-marketing.check-item>{{ __('Switch between children in one tap') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Print fee receipts from home') }}</x-marketing.check-item>
                    <x-marketing.check-item>{{ __('Parents see only their own children’s details') }}</x-marketing.check-item>
                </ul>
            </div>

            <x-marketing.preview-parent />
        </div>
    </section>

    {{-- Roles --}}
    <section class="py-24 sm:py-28">
        <div class="mx-auto max-w-7xl px-6 lg:px-8">
            <x-marketing.section-heading
                :eyebrow="__('For everyone at school')"
                :title="__('The right view for every role')"
                :description="__('Each person signs in to a home page made for their work, and sees nothing they do not need.')"
            />

            <div class="mt-16 grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ($roles as $role)
                    <div class="rounded-2xl border border-zinc-200 bg-white p-6 dark:border-white/10 dark:bg-zinc-900">
                        <span class="flex size-10 items-center justify-center rounded-full bg-zinc-100 text-zinc-700 dark:bg-white/10 dark:text-zinc-200">
                            <flux:icon :name="$role['icon']" class="size-5" />
                        </span>
                        <h3 class="mt-4 font-semibold text-zinc-900 dark:text-white">{{ $role['title'] }}</h3>
                        <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ $role['description'] }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- Security: always dark, so it reads as its own band in both themes. --}}
    <section id="security" class="dark relative isolate scroll-mt-20 overflow-hidden bg-zinc-950 py-24 sm:py-28" data-test="marketing-security">
        <div class="absolute top-0 left-1/2 -z-10 h-80 w-[56rem] -translate-x-1/2 rounded-full bg-violet-600/25 blur-3xl"></div>

        <div class="mx-auto max-w-7xl px-6 lg:px-8">
            <x-marketing.section-heading
                :eyebrow="__('Security and privacy')"
                :title="__('Your school’s data stays your school’s')"
                :description="__('Schools look after children’s personal data, so protecting it is built into every screen.')"
            />

            <div class="mt-16 grid gap-px overflow-hidden rounded-2xl bg-white/10 ring-1 ring-white/10 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($securityPoints as $point)
                    <div class="bg-zinc-950 p-6 sm:p-8">
                        <flux:icon :name="$point['icon']" class="size-6 text-violet-400" />
                        <h3 class="mt-4 font-semibold text-white">{{ $point['title'] }}</h3>
                        <p class="mt-2 text-sm leading-6 text-zinc-400">{{ $point['description'] }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- How it works --}}
    <section id="how-it-works" class="scroll-mt-20 py-24 sm:py-28" data-test="marketing-how-it-works">
        <div class="mx-auto max-w-7xl px-6 lg:px-8">
            <x-marketing.section-heading
                :eyebrow="__('How it works')"
                :title="__('Up and running in three steps')"
            />

            <ol class="mt-16 grid gap-6 lg:grid-cols-3">
                @foreach ($steps as $step)
                    <li class="relative rounded-2xl border border-zinc-200 bg-white p-6 dark:border-white/10 dark:bg-zinc-900">
                        <span class="flex size-10 items-center justify-center rounded-full bg-violet-600 text-sm font-semibold text-white shadow-sm shadow-violet-600/30">{{ $loop->iteration }}</span>
                        <h3 class="mt-5 text-lg font-semibold text-zinc-900 dark:text-white">{{ $step['title'] }}</h3>
                        <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ $step['description'] }}</p>
                    </li>
                @endforeach
            </ol>

            <div class="mt-12 flex justify-center">
                <flux:button variant="primary" :href="route('schools.register')" icon:trailing="arrow-right">
                    {{ __('Register your school') }}
                </flux:button>
            </div>
        </div>
    </section>

    {{-- FAQ --}}
    <section id="faq" class="scroll-mt-20 border-t border-zinc-200 bg-zinc-50 py-24 sm:py-28 dark:border-white/10 dark:bg-white/[0.02]" data-test="marketing-faq">
        <div class="mx-auto grid max-w-7xl gap-12 px-6 lg:grid-cols-3 lg:px-8">
            <div>
                <p class="text-sm font-semibold text-violet-600 dark:text-violet-400">{{ __('FAQ') }}</p>
                <h2 class="mt-2 text-3xl font-semibold tracking-tight text-balance text-zinc-900 sm:text-4xl dark:text-white">{{ __('Questions schools ask us') }}</h2>
                <p class="mt-4 text-base leading-7 text-zinc-600 dark:text-zinc-400">
                    {{ __('Can’t find your answer? Write to us at') }}
                    <a href="mailto:{{ $contactEmail }}" class="font-medium text-violet-600 underline-offset-4 hover:underline dark:text-violet-400">{{ $contactEmail }}</a>.
                </p>
            </div>

            <div class="border-t border-zinc-200 lg:col-span-2 dark:border-white/10">
                <x-marketing.faq-item :question="__('Which boards does :app support?', ['app' => $appName])">
                    {{ __('CBSE, CISCE, and State Board schools. If your board is different, choose Other when you register.') }}
                </x-marketing.faq-item>

                <x-marketing.faq-item :question="__('Can we bring in our existing student records?')">
                    {{ __('Yes. Download the Excel template, add your students, and upload it. Each file can hold up to 1,000 students, and every row is checked before anything is saved.') }}
                </x-marketing.faq-item>

                <x-marketing.faq-item :question="__('Do parents need to install an app?')">
                    {{ __('No. Parents sign in from any phone or computer browser with their mobile number or email.') }}
                </x-marketing.faq-item>

                <x-marketing.faq-item :question="__('Can one person work in more than one school?')">
                    {{ __('Yes. One login can belong to several schools, and you can switch between them at any time.') }}
                </x-marketing.faq-item>

                <x-marketing.faq-item :question="__('Is our data safe?')">
                    {{ $passkeysEnabled
                        ? __('Each school’s records are kept separate, staff see only what their role allows, and everyone can turn on two-factor login or passkeys.')
                        : __('Each school’s records are kept separate, staff see only what their role allows, and everyone can turn on two-factor login.') }}
                </x-marketing.faq-item>

                <x-marketing.faq-item :question="__('Can parents pay fees online?')">
                    {{ __('Not yet. Today your office records payments made by cash, UPI, cheque, bank transfer, card, or demand draft, and prints a receipt for each one.') }}
                </x-marketing.faq-item>

                <x-marketing.faq-item :question="__('What happens when the trial ends?')" data-test="faq-after-trial">
                    {{ __('Your school is paused and all your data stays saved. Contact us to choose a plan and carry on where you left off.') }}
                </x-marketing.faq-item>
            </div>
        </div>
    </section>

    {{-- Closing call to action --}}
    <section class="px-6 py-24 sm:py-28 lg:px-8">
        <div class="relative isolate mx-auto max-w-5xl overflow-hidden rounded-3xl bg-linear-to-br from-violet-600 via-violet-600 to-fuchsia-600 px-6 py-16 text-center shadow-2xl shadow-violet-600/20 sm:px-16">
            <div class="absolute inset-0 -z-10 bg-[radial-gradient(rgb(255_255_255/0.12)_1px,transparent_1px)] [mask-image:radial-gradient(ellipse_at_center,black,transparent_75%)] [background-size:20px_20px]"></div>

            <h2 class="text-3xl font-semibold tracking-tight text-balance text-white sm:text-4xl">
                {{ __('Ready to run your school on :app?', ['app' => $appName]) }}
            </h2>
            <p class="mx-auto mt-4 max-w-xl text-lg text-violet-100">
                {{ __('Start your free :days-day trial today. No card needed.', ['days' => $trialDays]) }}
            </p>

            <div class="mt-8 flex flex-wrap justify-center gap-3">
                <a href="{{ route('schools.register') }}" class="inline-flex h-10 items-center gap-2 rounded-lg bg-white px-5 text-sm font-semibold text-violet-700 shadow-sm transition hover:bg-violet-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white">
                    {{ __('Register your school') }}
                    <flux:icon.arrow-right variant="mini" class="size-4" />
                </a>
                <a href="mailto:{{ $contactEmail }}" class="inline-flex h-10 items-center gap-2 rounded-lg px-5 text-sm font-semibold text-white ring-1 ring-white/40 transition hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white">
                    <flux:icon.envelope variant="mini" class="size-4" />
                    {{ __('Talk to us') }}
                </a>
            </div>
        </div>
    </section>
</x-layouts::marketing>
