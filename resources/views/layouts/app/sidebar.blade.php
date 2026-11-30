<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">

<head>
    @include('partials.head')
</head>

<body class="min-h-screen bg-white dark:bg-zinc-800">
    <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
        <flux:sidebar.header>
            <x-app-logo :sidebar="true" :href="$dashboardUrl" wire:navigate />
            <flux:sidebar.collapse class="lg:hidden" />
        </flux:sidebar.header>

        @if ($switchableSchools->isNotEmpty())
        <x-school-switcher :schools="$switchableSchools" />
        @endif

        <flux:sidebar.nav>
            <flux:sidebar.group :heading="__('Platform')" class="grid">
                <flux:sidebar.item icon="home" :href="$dashboardUrl" :current="request()->routeIs('dashboard')" wire:navigate>
                    {{ __('Dashboard') }}
                </flux:sidebar.item>
            </flux:sidebar.group>

            @if (\App\Tenant\CurrentSchool::check())
            @can('viewAny', \App\Models\AttendanceSession::class)
            <flux:sidebar.group :heading="__('Attendance')" class="grid" data-test="attendance-sidebar-group">
                <flux:sidebar.item
                    icon="clipboard-document-check"
                    :href="route('attendance.index', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                    :current="request()->routeIs('attendance.*')"
                    wire:navigate>
                    {{ __('Attendance') }}
                </flux:sidebar.item>
            </flux:sidebar.group>
            @endcan

            @if (
                auth()->user()?->can('create', \App\Models\FeeReceipt::class)
                || auth()->user()?->can('viewAny', \App\Models\FeeReceipt::class)
                || auth()->user()?->can('create', \App\Models\FeeHead::class)
            )
            <flux:sidebar.group :heading="__('Fees')" class="grid" data-test="fees-sidebar-group">
                @can('create', \App\Models\FeeReceipt::class)
                <flux:sidebar.item
                    icon="currency-rupee"
                    :href="route('fees.collect', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                    :current="request()->routeIs('fees.collect')"
                    wire:navigate>
                    {{ __('Collect fees') }}
                </flux:sidebar.item>
                @endcan

                @can('viewAny', \App\Models\FeeReceipt::class)
                <flux:sidebar.item
                    icon="chart-bar"
                    :href="route('fees.reports', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                    :current="request()->routeIs('fees.reports')"
                    wire:navigate>
                    {{ __('Fee reports') }}
                </flux:sidebar.item>
                @endcan

                @can('create', \App\Models\FeeHead::class)
                <flux:sidebar.item
                    icon="banknotes"
                    :href="route('fees.setup', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                    :current="request()->routeIs('fees.setup')"
                    wire:navigate>
                    {{ __('Fee setup') }}
                </flux:sidebar.item>
                @endcan
            </flux:sidebar.group>
            @endif

            @if (
                auth()->user()?->can('viewAny', \App\Models\AcademicYear::class)
                || auth()->user()?->can('viewAny', \App\Models\Grade::class)
                || auth()->user()?->can('viewAny', \App\Models\Section::class)
                || auth()->user()?->can('viewAny', \App\Models\Subject::class)
                || auth()->user()?->can('viewAny', \App\Models\Holiday::class)
            )
            <flux:sidebar.group :heading="__('School setup')" class="grid" data-test="school-setup-sidebar-group">
                @can('viewAny', \App\Models\AcademicYear::class)
                <flux:sidebar.item
                    icon="calendar"
                    :href="route('setup.academic-years', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                    :current="request()->routeIs('setup.academic-years')"
                    wire:navigate>
                    {{ __('Academic years') }}
                </flux:sidebar.item>
                @endcan

                @can('viewAny', \App\Models\Grade::class)
                <flux:sidebar.item
                    icon="academic-cap"
                    :href="route('setup.grades', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                    :current="request()->routeIs('setup.grades')"
                    wire:navigate>
                    {{ __('Grades') }}
                </flux:sidebar.item>
                @endcan

                @can('viewAny', \App\Models\Section::class)
                <flux:sidebar.item
                    icon="squares-2x2"
                    :href="route('setup.sections', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                    :current="request()->routeIs('setup.sections')"
                    wire:navigate>
                    {{ __('Sections') }}
                </flux:sidebar.item>
                @endcan

                @can('viewAny', \App\Models\Subject::class)
                <flux:sidebar.item
                    icon="book-open"
                    :href="route('setup.subjects', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                    :current="request()->routeIs('setup.subjects')"
                    wire:navigate>
                    {{ __('Subjects') }}
                </flux:sidebar.item>
                @endcan

                @can('viewAny', \App\Models\Holiday::class)
                <flux:sidebar.item
                    icon="calendar"
                    :href="route('setup.holidays', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                    :current="request()->routeIs('setup.holidays')"
                    wire:navigate>
                    {{ __('Holidays') }}
                </flux:sidebar.item>
                @endcan
            </flux:sidebar.group>
            @endif

            @can('viewAny', \App\Models\Student::class)
            <flux:sidebar.group :heading="__('Students')" class="grid" data-test="students-sidebar-group">
                <flux:sidebar.item
                    icon="user-group"
                    :href="route('students.index', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                    :current="request()->routeIs('students.*')"
                    wire:navigate>
                    {{ __('Students') }}
                </flux:sidebar.item>
            </flux:sidebar.group>
            @endcan

            @if (
                auth()->user()?->can('viewAny', \App\Models\Membership::class)
                || auth()->user()?->can('manageSettings', \App\Tenant\CurrentSchool::get())
            )
            <flux:sidebar.group :heading="__('Administration')" class="grid" data-test="staff-sidebar-group">
                @can('viewAny', \App\Models\Membership::class)
                <flux:sidebar.item
                    icon="users"
                    :href="route('staff.index', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                    :current="request()->routeIs('staff.*')"
                    wire:navigate>
                    {{ __('Staff') }}
                </flux:sidebar.item>
                @endcan

                @can('manageSettings', \App\Tenant\CurrentSchool::get())
                <flux:sidebar.item
                    icon="cog-6-tooth"
                    :href="route('schools.settings', ['school' => \App\Tenant\CurrentSchool::idOrFail()])"
                    :current="request()->routeIs('schools.settings')"
                    wire:navigate>
                    {{ __('Attendance settings') }}
                </flux:sidebar.item>
                @endcan
            </flux:sidebar.group>
            @endif
            @endif
        </flux:sidebar.nav>

        <flux:spacer />

        <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
    </flux:sidebar>

    <!-- Mobile User Menu -->
    <flux:header class="lg:hidden">
        <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

        <flux:spacer />

        <flux:dropdown position="top" align="end">
            <flux:profile
                :initials="auth()->user()->initials()"
                icon-trailing="chevron-down" />

            <flux:menu>
                <flux:menu.radio.group>
                    <div class="p-0 text-sm font-normal">
                        <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                            <flux:avatar
                                :name="auth()->user()->name"
                                :initials="auth()->user()->initials()" />

                            <div class="grid flex-1 text-start text-sm leading-tight">
                                <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                            </div>
                        </div>
                    </div>
                </flux:menu.radio.group>

                <flux:menu.separator />

                <flux:menu.radio.group>
                    <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                        {{ __('Settings') }}
                    </flux:menu.item>
                </flux:menu.radio.group>

                <flux:menu.separator />

                <form method="POST" action="{{ route('logout') }}" class="w-full">
                    @csrf
                    <flux:menu.item
                        as="button"
                        type="submit"
                        icon="arrow-right-start-on-rectangle"
                        class="w-full cursor-pointer"
                        data-test="logout-button">
                        {{ __('Log out') }}
                    </flux:menu.item>
                </form>
            </flux:menu>
        </flux:dropdown>
    </flux:header>

    {{ $slot }}

    @persist('toast')
    <flux:toast.group>
        <flux:toast />
    </flux:toast.group>
    @endpersist

    @fluxScripts
</body>

</html>