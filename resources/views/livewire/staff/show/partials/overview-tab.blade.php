@php
    $membership = $this->membership;
    $staffProfile = $membership->staffProfile;
    $user = $membership->user;
    $role = $this->staffRole;
    $dateOfBirth = $user->date_of_birth;
    $ageYears = $this->ageYears;
    $fullAddress = $user->fullAddress();
    $permissionModules = $this->permissionModules;
    $isDualRoleParent = $this->isDualRoleParent;
    $isEffectivelyActive = $membership->isEffectivelyActiveStaff();
@endphp

<div class="grid gap-6 lg:grid-cols-2" data-test="staff-tab-panel-overview">
    <flux:card body="separated" class="p-0!">
        <flux:card.header class="flex items-center gap-2.5">
            <flux:icon.user variant="outline" class="size-5 text-(--color-accent)" />
            <flux:heading size="lg">{{ __('Personal Information') }}</flux:heading>
        </flux:card.header>

        <flux:card.body class="px-6 py-4">
            <dl class="grid grid-cols-1 gap-y-5 sm:grid-cols-[10.5rem_1fr] sm:gap-x-4">
                <dt><flux:text>{{ __('Full Name') }}</flux:text></dt>
                <dd><flux:heading>{{ $user->name }}</flux:heading></dd>

                <dt><flux:text>{{ __('Gender') }}</flux:text></dt>
                <dd><flux:heading>{{ $user->gender?->label() ?? '—' }}</flux:heading></dd>

                <dt><flux:text>{{ __('Date of Birth') }}</flux:text></dt>
                <dd>
                    <flux:heading>
                        @if ($dateOfBirth !== null)
                            {{ \App\Support\IndianDate::format($dateOfBirth) }}
                            @if ($ageYears !== null)
                                <flux:text inline>({{ __(':years years', ['years' => $ageYears]) }})</flux:text>
                            @endif
                        @else
                            —
                        @endif
                    </flux:heading>
                </dd>

                <dt><flux:text>{{ __('Blood Group') }}</flux:text></dt>
                <dd><flux:heading>{{ $user->blood_group?->label() ?? '—' }}</flux:heading></dd>
            </dl>
        </flux:card.body>
    </flux:card>

    <flux:card body="separated" class="p-0!">
        <flux:card.header class="flex items-center gap-2.5">
            <flux:icon.briefcase variant="outline" class="size-5 text-(--color-accent)" />
            <flux:heading size="lg">{{ __('Employment Information') }}</flux:heading>
        </flux:card.header>

        <flux:card.body class="px-6 py-4">
            <dl class="grid grid-cols-1 gap-y-5 sm:grid-cols-[10.5rem_1fr] sm:gap-x-4">
                <dt><flux:text>{{ __('Role') }}</flux:text></dt>
                <dd>
                    @if ($role !== null)
                        <flux:badge :color="$role->badgeColor()" size="sm"><span aria-hidden="true">&#9679;</span> {{ $role->label() }}</flux:badge>
                    @else
                        <flux:heading>—</flux:heading>
                    @endif
                </dd>

                <dt><flux:text>{{ __('Date of Joining') }}</flux:text></dt>
                <dd>
                    <flux:heading>
                        {{ $staffProfile !== null ? \App\Support\IndianDate::format($staffProfile->joined_at) : '—' }}
                    </flux:heading>
                </dd>

                <dt><flux:text>{{ __('Status') }}</flux:text></dt>
                <dd>
                    @if ($isEffectivelyActive)
                        <flux:badge color="green" size="sm"><span aria-hidden="true">&#9679;</span> {{ __('Active') }}</flux:badge>
                    @else
                        <flux:badge color="zinc" size="sm"><span aria-hidden="true">&#9679;</span> {{ __('Disabled') }}</flux:badge>
                    @endif
                </dd>
            </dl>
        </flux:card.body>
    </flux:card>

    <flux:card body="separated" class="p-0!">
        <flux:card.header class="flex items-center gap-2.5">
            <flux:icon.phone variant="outline" class="size-5 text-(--color-accent)" />
            <flux:heading size="lg">{{ __('Contact & Address') }}</flux:heading>
        </flux:card.header>

        <flux:card.body class="px-6 py-4">
            <dl class="grid grid-cols-1 gap-y-5 sm:grid-cols-[10.5rem_1fr] sm:gap-x-4">
                <dt><flux:text>{{ __('Email') }}</flux:text></dt>
                <dd class="flex items-center gap-2">
                    <flux:icon.envelope variant="outline" class="size-4.5 shrink-0 text-(--color-accent)" />
                    <flux:heading class="min-w-0 break-all">
                        @if ($user->email !== null)
                            <flux:link :href="'mailto:' . $user->email" target="_blank" rel="noopener noreferrer" variant="subtle">{{ $user->email }}</flux:link>
                        @else
                            —
                        @endif
                    </flux:heading>
                </dd>

                <dt><flux:text>{{ __('Mobile') }}</flux:text></dt>
                <dd class="flex items-center gap-2">
                    <flux:icon.phone variant="outline" class="size-4.5 shrink-0 text-(--color-accent)" />
                    <flux:heading>
                        @if ($user->mobile !== null)
                            <flux:link :href="'tel:' . $user->mobile" variant="subtle">{{ $user->mobile }}</flux:link>
                        @else
                            —
                        @endif
                    </flux:heading>
                </dd>

                <dt><flux:text>{{ __('Address') }}</flux:text></dt>
                <dd class="flex items-start gap-2">
                    <flux:icon.map-pin variant="outline" class="mt-0.5 size-4.5 shrink-0 text-(--color-accent)" />
                    <flux:heading>{{ $fullAddress ?? '—' }}</flux:heading>
                </dd>
            </dl>
        </flux:card.body>
    </flux:card>

    <flux:card body="separated" class="p-0!">
        <flux:card.header class="flex items-center gap-2.5">
            <flux:icon.key variant="outline" class="size-5 text-(--color-accent)" />
            <flux:heading size="lg">{{ __('Access & Permissions') }}</flux:heading>
        </flux:card.header>

        <flux:card.body class="px-6 py-4">
            <dl class="grid grid-cols-1 gap-y-5 sm:grid-cols-[10.5rem_1fr] sm:gap-x-4">
                <dt><flux:text>{{ __('Staff Access') }}</flux:text></dt>
                <dd class="flex flex-col gap-1">
                    <div class="flex items-center gap-2">
                        @if ($isEffectivelyActive)
                            <flux:icon.check-circle variant="solid" class="size-4 shrink-0 text-green-600 dark:text-green-400" />
                            <flux:heading>{{ __('Enabled') }}</flux:heading>
                        @else
                            <flux:icon.x-circle variant="solid" class="size-4 shrink-0 text-zinc-400" />
                            <flux:heading>{{ __('Disabled') }}</flux:heading>
                        @endif
                    </div>
                    @if (! $isEffectivelyActive && $isDualRoleParent)
                        <flux:text size="sm">{{ __('Parent portal access remains active in this school.') }}</flux:text>
                    @endif
                </dd>

                <dt><flux:text>{{ __('Last Login') }}</flux:text></dt>
                <dd>
                    <flux:heading>
                        {{ $user->last_login_at !== null ? \App\Support\IndianDate::formatDateTime($user->last_login_at) : __('Never') }}
                    </flux:heading>
                </dd>

                <dt><flux:text>{{ __('Assigned Permissions') }}</flux:text></dt>
                <dd class="flex flex-wrap gap-1.5">
                    @forelse ($permissionModules as $moduleLabel)
                        <flux:badge color="purple" size="sm" wire:key="staff-perm-{{ $loop->index }}">{{ $moduleLabel }}</flux:badge>
                    @empty
                        <flux:heading>—</flux:heading>
                    @endforelse
                </dd>
            </dl>
        </flux:card.body>
    </flux:card>
</div>
