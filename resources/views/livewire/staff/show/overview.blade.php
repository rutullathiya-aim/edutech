@php
    $membership = $this->membership;
    $user = $membership->user;
    $role = $this->staffRole;
    $dateOfBirth = $user->date_of_birth;
    $ageYears = $dateOfBirth?->diffInYears(\App\Support\IndianDate::today());
    $fullAddress = $user->fullAddress();
    $permissionModules = $this->permissionModules;
@endphp

<div class="grid gap-6 lg:grid-cols-2" data-test="staff-tab-panel-overview">
    <flux:card class="space-y-4">
        <div class="flex items-center gap-2.5">
            <flux:icon.user variant="outline" class="size-5 text-[var(--color-accent)]" />
            <flux:heading size="lg">{{ __('Personal Information') }}</flux:heading>
        </div>

        <flux:separator />

        <dl class="grid grid-cols-1 gap-y-3 text-sm sm:grid-cols-3 sm:gap-x-4">
            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Full Name') }}</dt>
            <dd class="font-medium text-zinc-900 dark:text-white sm:col-span-2">{{ $user->name }}</dd>

            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Gender') }}</dt>
            <dd class="font-medium text-zinc-900 dark:text-white sm:col-span-2">{{ $user->gender?->label() ?? '—' }}</dd>

            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Date of Birth') }}</dt>
            <dd class="font-medium text-zinc-900 dark:text-white sm:col-span-2">
                @if ($dateOfBirth !== null)
                    {{ \App\Support\IndianDate::format($dateOfBirth) }}
                    @if ($ageYears !== null)
                        <span class="text-zinc-500 dark:text-zinc-400">({{ __(':years years', ['years' => (int) $ageYears]) }})</span>
                    @endif
                @else
                    —
                @endif
            </dd>

            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Blood Group') }}</dt>
            <dd class="font-medium text-zinc-900 dark:text-white sm:col-span-2">{{ $user->blood_group?->label() ?? '—' }}</dd>
        </dl>
    </flux:card>

    <flux:card class="space-y-4">
        <div class="flex items-center gap-2.5">
            <flux:icon.briefcase variant="outline" class="size-5 text-[var(--color-accent)]" />
            <flux:heading size="lg">{{ __('Employment Information') }}</flux:heading>
        </div>

        <flux:separator />

        <dl class="grid grid-cols-1 gap-y-3 text-sm sm:grid-cols-3 sm:gap-x-4">
            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Role') }}</dt>
            <dd class="sm:col-span-2">
                @if ($role === \App\Enums\SchoolRole::Owner)
                    <flux:badge color="purple" size="sm">&#9679; {{ $role->value }}</flux:badge>
                @elseif ($role === \App\Enums\SchoolRole::Admin)
                    <flux:badge color="blue" size="sm">&#9679; {{ $role->value }}</flux:badge>
                @elseif ($role === \App\Enums\SchoolRole::Accountant)
                    <flux:badge color="teal" size="sm">&#9679; {{ $role->value }}</flux:badge>
                @elseif ($role === \App\Enums\SchoolRole::Teacher)
                    <flux:badge color="orange" size="sm">&#9679; {{ $role->value }}</flux:badge>
                @elseif ($role !== null)
                    <flux:badge color="zinc" size="sm">&#9679; {{ $role->value }}</flux:badge>
                @else
                    —
                @endif
            </dd>

            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Date of Joining') }}</dt>
            <dd class="font-medium text-zinc-900 dark:text-white sm:col-span-2">{{ \App\Support\IndianDate::format($membership->joined_at) }}</dd>

            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Status') }}</dt>
            <dd class="sm:col-span-2">
                @if ($membership->isActive())
                    <flux:badge color="green" size="sm">&#9679; {{ __('Active') }}</flux:badge>
                @else
                    <flux:badge color="zinc" size="sm">&#9679; {{ __('Disabled') }}</flux:badge>
                @endif
            </dd>
        </dl>
    </flux:card>

    <flux:card class="space-y-4">
        <div class="flex items-center gap-2.5">
            <flux:icon.phone variant="outline" class="size-5 text-[var(--color-accent)]" />
            <flux:heading size="lg">{{ __('Contact & Address') }}</flux:heading>
        </div>

        <flux:separator />

        <dl class="grid grid-cols-1 gap-y-3 text-sm sm:grid-cols-3 sm:gap-x-4">
            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Email') }}</dt>
            <dd class="flex items-center gap-2 font-medium text-zinc-900 dark:text-white sm:col-span-2">
                <flux:icon.envelope variant="outline" class="size-4 shrink-0 text-[var(--color-accent)]" />
                <span>{{ $user->email ?? '—' }}</span>
            </dd>

            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Mobile') }}</dt>
            <dd class="flex items-center gap-2 font-medium text-zinc-900 dark:text-white sm:col-span-2">
                <flux:icon.phone variant="outline" class="size-4 shrink-0 text-[var(--color-accent)]" />
                <span>{{ $user->mobile ?? '—' }}</span>
            </dd>

            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Address') }}</dt>
            <dd class="flex items-start gap-2 font-medium text-zinc-900 dark:text-white sm:col-span-2">
                <flux:icon.map-pin variant="outline" class="mt-0.5 size-4 shrink-0 text-[var(--color-accent)]" />
                <span>{{ $fullAddress ?? '—' }}</span>
            </dd>
        </dl>
    </flux:card>

    <flux:card class="space-y-4">
        <div class="flex items-center gap-2.5">
            <flux:icon.key variant="outline" class="size-5 text-[var(--color-accent)]" />
            <flux:heading size="lg">{{ __('Access & Permissions') }}</flux:heading>
        </div>

        <flux:separator />

        <dl class="grid grid-cols-1 gap-y-3 text-sm sm:grid-cols-3 sm:gap-x-4">
            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('System Access') }}</dt>
            <dd class="flex items-center gap-2 font-medium text-zinc-900 dark:text-white sm:col-span-2">
                @if ($membership->isActive())
                    <flux:icon.check-circle variant="solid" class="size-4 text-green-600 dark:text-green-400" />
                    <span>{{ __('Enabled') }}</span>
                @else
                    <flux:icon.x-circle variant="solid" class="size-4 text-zinc-400" />
                    <span>{{ __('Disabled') }}</span>
                @endif
            </dd>

            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Last Login') }}</dt>
            <dd class="font-medium text-zinc-900 dark:text-white sm:col-span-2">
                {{ $user->last_login_at !== null ? \App\Support\IndianDate::formatDateTime($user->last_login_at) : __('Never') }}
            </dd>

            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Assigned Permissions') }}</dt>
            <dd class="flex flex-wrap gap-1.5 sm:col-span-2">
                @forelse ($permissionModules as $moduleLabel)
                    <flux:badge color="purple" size="sm">{{ $moduleLabel }}</flux:badge>
                @empty
                    <flux:text>—</flux:text>
                @endforelse
            </dd>
        </dl>
    </flux:card>
</div>
