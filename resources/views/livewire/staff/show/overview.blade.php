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

<div class="grid gap-5 lg:grid-cols-2" data-test="staff-tab-panel-overview">
    <flux:card body="separated" class="p-0!">
        <flux:card.header class="flex items-center gap-2.5">
            <flux:icon.user variant="outline" class="size-5 text-(--color-accent)" />
            <flux:heading size="lg">{{ __('Personal Information') }}</flux:heading>
        </flux:card.header>

        <flux:card.body class="px-6 py-3">
            <dl class="divide-y divide-zinc-800/10 dark:divide-white/10">
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Full Name') }}</flux:heading></dt>
                    <dd><flux:text>{{ $user->name }}</flux:text></dd>
                </div>

                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Gender') }}</flux:heading></dt>
                    <dd><flux:text>{{ $user->gender?->label() ?? '—' }}</flux:text></dd>
                </div>

                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Date of Birth') }}</flux:heading></dt>
                    <dd>
                        <flux:text>
                            @if ($dateOfBirth !== null)
                                {{ \App\Support\IndianDate::format($dateOfBirth) }}
                                @if ($ageYears !== null)
                                    ({{ __(':years years', ['years' => $ageYears]) }})
                                @endif
                            @else
                                —
                            @endif
                        </flux:text>
                    </dd>
                </div>

                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Blood Group') }}</flux:heading></dt>
                    <dd><flux:text>{{ $user->blood_group?->label() ?? '—' }}</flux:text></dd>
                </div>
            </dl>
        </flux:card.body>
    </flux:card>

    <flux:card body="separated" class="p-0!">
        <flux:card.header class="flex items-center gap-2.5">
            <flux:icon.briefcase variant="outline" class="size-5 text-(--color-accent)" />
            <flux:heading size="lg">{{ __('Employment Information') }}</flux:heading>
        </flux:card.header>

        <flux:card.body class="px-6 py-3">
            <dl class="divide-y divide-zinc-800/10 dark:divide-white/10">
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Role') }}</flux:heading></dt>
                    <dd>
                        @if ($role !== null)
                            <flux:badge :color="$role->badgeColor()" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ $role->label() }}</flux:badge>
                        @else
                            <flux:text>—</flux:text>
                        @endif
                    </dd>
                </div>

                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Date of Joining') }}</flux:heading></dt>
                    <dd>
                        @if ($staffProfile !== null)
                            <flux:text class="inline-flex items-center gap-2">
                                <flux:icon.calendar-days variant="outline" class="size-4.5 shrink-0 text-(--color-accent)" />
                                <span>{{ \App\Support\IndianDate::format($staffProfile->joined_at) }}</span>
                            </flux:text>
                        @else
                            <flux:text>—</flux:text>
                        @endif
                    </dd>
                </div>

                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Qualification') }}</flux:heading></dt>
                    <dd><flux:text data-test="staff-overview-qualification">{{ $staffProfile?->qualification ?? '—' }}</flux:text></dd>
                </div>

                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Status') }}</flux:heading></dt>
                    <dd>
                        @if ($isEffectivelyActive)
                            <flux:badge color="green" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ __('Active') }}</flux:badge>
                        @else
                            <flux:badge color="zinc" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ __('Disabled') }}</flux:badge>
                        @endif
                    </dd>
                </div>
            </dl>
        </flux:card.body>
    </flux:card>

    <flux:card body="separated" class="p-0!">
        <flux:card.header class="flex items-center gap-2.5">
            <flux:icon.phone variant="outline" class="size-5 text-(--color-accent)" />
            <flux:heading size="lg">{{ __('Contact & Address') }}</flux:heading>
        </flux:card.header>

        <flux:card.body class="px-6 py-3">
            <dl class="divide-y divide-zinc-800/10 dark:divide-white/10">
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Email') }}</flux:heading></dt>
                    <dd class="min-w-0">
                        @if ($user->email !== null)
                            <flux:text class="min-w-0">
                                <flux:link :href="'mailto:' . $user->email" variant="subtle" class="inline-flex max-w-full items-center gap-2">
                                    <flux:icon.envelope variant="outline" class="size-4.5 shrink-0 text-(--color-accent)" />
                                    <span class="min-w-0 break-all">{{ $user->email }}</span>
                                </flux:link>
                            </flux:text>
                        @else
                            <flux:text>—</flux:text>
                        @endif
                    </dd>
                </div>

                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Mobile') }}</flux:heading></dt>
                    <dd>
                        @if ($user->mobile !== null)
                            <flux:text>
                                <flux:link :href="'tel:' . $user->mobile" variant="subtle" class="inline-flex items-center gap-2">
                                    <flux:icon.phone variant="outline" class="size-4.5 shrink-0 text-(--color-accent)" />
                                    {{ $user->mobile }}
                                </flux:link>
                            </flux:text>
                        @else
                            <flux:text>—</flux:text>
                        @endif
                    </dd>
                </div>

                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Address') }}</flux:heading></dt>
                    <dd>
                        @if ($fullAddress !== null)
                            <flux:text class="flex items-start gap-2">
                                <flux:icon.map-pin variant="outline" class="mt-0.5 size-4.5 shrink-0 text-(--color-accent)" />
                                <span>{{ $fullAddress }}</span>
                            </flux:text>
                        @else
                            <flux:text>—</flux:text>
                        @endif
                    </dd>
                </div>
            </dl>
        </flux:card.body>
    </flux:card>

    <flux:card body="separated" class="p-0!">
        <flux:card.header class="flex items-center gap-2.5">
            <flux:icon.key variant="outline" class="size-5 text-(--color-accent)" />
            <flux:heading size="lg">{{ __('Access & Permissions') }}</flux:heading>
        </flux:card.header>

        <flux:card.body class="px-6 py-3">
            <dl class="divide-y divide-zinc-800/10 dark:divide-white/10">
                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Staff Access') }}</flux:heading></dt>
                    <dd class="flex flex-col gap-1">
                        <div class="flex items-center gap-2">
                            @if ($isEffectivelyActive)
                                <flux:icon.check-circle variant="solid" class="size-4 shrink-0 text-green-600 dark:text-green-400" />
                                <flux:text>{{ __('Enabled') }}</flux:text>
                            @else
                                <flux:icon.x-circle variant="solid" class="size-4 shrink-0 text-zinc-400" />
                                <flux:text>{{ __('Disabled') }}</flux:text>
                            @endif
                        </div>
                        @if (! $isEffectivelyActive && $isDualRoleParent)
                            <flux:text size="sm">{{ __('Parent portal access remains active in this school.') }}</flux:text>
                        @endif
                    </dd>
                </div>

                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Last Login') }}</flux:heading></dt>
                    <dd>
                        <flux:text>
                            {{ $user->last_login_at !== null ? \App\Support\IndianDate::formatDateTime($user->last_login_at) : __('Never') }}
                        </flux:text>
                    </dd>
                </div>

                <div class="grid grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10.5rem_1fr] sm:gap-4">
                    <dt><flux:heading>{{ __('Assigned Permissions') }}</flux:heading></dt>
                    <dd class="flex flex-wrap gap-1.5">
                        @forelse ($permissionModules as $moduleLabel)
                            <flux:badge color="purple" size="sm" wire:key="staff-perm-{{ \Illuminate\Support\Str::slug($moduleLabel) }}">{{ $moduleLabel }}</flux:badge>
                        @empty
                            <flux:text>—</flux:text>
                        @endforelse
                    </dd>
                </div>
            </dl>
        </flux:card.body>
    </flux:card>
</div>
