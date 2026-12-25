<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">

<head>
    @include('partials.head')
</head>

<body class="min-h-screen bg-[#fdfcff] dark:bg-zinc-800">
    <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark !px-0">
        <flux:sidebar.header class="px-4">
            <x-app-logo :sidebar="true" :href="$dashboardUrl" class="[&>div+div]:text-2xl sm:[&>div+div]:text-3xl gap-4 p-0!" wire:navigate />
            <flux:sidebar.collapse class="lg:hidden" />
        </flux:sidebar.header>

        <flux:separator class="shrink-0" />

        <flux:sidebar.nav class="px-4">
            <flux:sidebar.item icon="home" :href="$dashboardUrl" :current="request()->routeIs('dashboard')" wire:navigate data-test="sidebar-dashboard">
                {{ __('Dashboard') }}
            </flux:sidebar.item>

            @if (\App\Tenant\CurrentSchool::check())
                @can(\App\Enums\AcademicsTab::ABILITY)
                    <flux:sidebar.item
                        icon="academic-cap"
                        :href="route('academics.index', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                        :current="request()->routeIs('academics.index')"
                        wire:navigate
                        data-test="sidebar-academics">
                        {{ __('Academics') }}
                    </flux:sidebar.item>
                @endcan

                @can('viewAny', \App\Models\Student::class)
                    <flux:sidebar.item
                        icon="user-group"
                        :href="route('students.index', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                        :current="request()->routeIs('students.*')"
                        wire:navigate
                        data-test="sidebar-students">
                        {{ __('Students') }}
                    </flux:sidebar.item>
                @endcan

                @can('viewAny', \App\Models\Membership::class)
                    <flux:sidebar.item
                        icon="users"
                        :href="route('staff.index', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                        :current="request()->routeIs('staff.*')"
                        wire:navigate
                        data-test="sidebar-staff">
                        {{ __('Staff') }}
                    </flux:sidebar.item>
                @endcan

                @can('viewAny', \App\Models\AttendanceSession::class)
                    <flux:sidebar.item
                        icon="clipboard-document-check"
                        :href="route('attendance.index', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                        :current="request()->routeIs('attendance.*')"
                        wire:navigate
                        data-test="sidebar-attendance">
                        {{ __('Attendance') }}
                    </flux:sidebar.item>
                @endcan

                @can('viewAny', \App\Models\Exam::class)
                    <flux:sidebar.item
                        icon="document-text"
                        :href="route('exams.index', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                        :current="request()->routeIs('exams.*')"
                        wire:navigate
                        data-test="sidebar-exams">
                        {{ __('Exams') }}
                    </flux:sidebar.item>
                @endcan

                @can('create', \App\Models\FeeReceipt::class)
                    <flux:sidebar.item
                        icon="currency-rupee"
                        :href="route('fees.collect', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                        :current="request()->routeIs('fees.collect')"
                        wire:navigate
                        data-test="sidebar-collect-fees">
                        {{ __('Collect fees') }}
                    </flux:sidebar.item>
                @endcan

                @can('viewAny', \App\Models\FeeReceipt::class)
                    <flux:sidebar.item
                        icon="chart-bar"
                        :href="route('fees.reports', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                        :current="request()->routeIs('fees.reports')"
                        wire:navigate
                        data-test="sidebar-fee-reports">
                        {{ __('Fee reports') }}
                    </flux:sidebar.item>
                @endcan

                @can('create', \App\Models\FeeHead::class)
                    <flux:sidebar.item
                        icon="banknotes"
                        :href="route('fees.setup', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                        :current="request()->routeIs('fees.setup')"
                        wire:navigate
                        data-test="sidebar-fee-setup">
                        {{ __('Fee setup') }}
                    </flux:sidebar.item>
                @endcan

                @if (auth()->user()?->hasRole(\App\Enums\SchoolRole::Parent->value))
                    <flux:sidebar.item
                        icon="identification"
                        :href="route('parent.portal', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                        :current="request()->routeIs('parent.portal')"
                        wire:navigate
                        data-test="sidebar-family-portal">
                        {{ __('Family portal') }}
                    </flux:sidebar.item>
                @endif
            @endif
        </flux:sidebar.nav>
        <flux:spacer />
        @if ($switchableSchools->isNotEmpty())
        <x-school-switcher :schools="$switchableSchools"/>
        @endif
    </flux:sidebar>

    <!-- App Header -->
    <flux:header sticky class="border-b border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-800 !px-5 min-h-18">
        <x-app-logo :sidebar="true" :href="$dashboardUrl" class="[&>div+div]:text-2xl sm:[&>div+div]:text-3xl gap-4 p-0! lg:hidden" wire:navigate />

        <div class="hidden w-full max-w-lg lg:block">
            <flux:input icon="magnifying-glass" placeholder="Search here" />
        </div>

        <flux:spacer />

        <flux:tooltip :content="__('Toggle dark mode')" position="bottom">
            <flux:button
                x-data
                x-on:click="$flux.dark = ! $flux.dark"
                variant="subtle"
                square
                icon="moon"
                icon:variant="mini"
                class="text-zinc-300! hover:text-zinc-800! dark:hover:text-white! me-2"
                :aria-label="__('Toggle dark mode')"
                data-test="theme-toggle"
            />
        </flux:tooltip>

        <x-user-menu />
        <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />
    </flux:header>

    {{ $slot }}

    @persist('toast')
    <flux:toast.group>
        <flux:toast invert/>
    </flux:toast.group>
    @endpersist

    @fluxScripts
</body>

</html>