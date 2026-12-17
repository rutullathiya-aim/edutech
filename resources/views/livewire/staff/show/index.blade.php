<div class="flex w-full flex-1 flex-col gap-6">
    @php
        $membership = $this->membership;
        $user = $membership->user;
        $role = $this->staffRole;
        $avatarUrl = $user->avatarUrl();
    @endphp

    <flux:card>
        <div class="flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">
            <div class="flex flex-col gap-5 sm:flex-row sm:items-center min-w-0">
                <div class="size-24 shrink-0 overflow-hidden rounded-xl border border-zinc-200 bg-zinc-100 dark:border-zinc-700 dark:bg-zinc-800">
                    @if ($avatarUrl !== null)
                        <img
                            src="{{ $avatarUrl }}"
                            alt="{{ $user->name }}"
                            class="h-full w-full object-cover"
                            data-test="staff-avatar-image"
                        />
                    @else
                        <div class="flex h-full w-full items-center justify-center bg-violet-50 text-2xl font-bold text-[var(--color-accent)] dark:bg-violet-950/50">
                            {{ $user->initials() }}
                        </div>
                    @endif
                </div>

                <div class="min-w-0 flex-1 space-y-3">
                    <div class="flex flex-wrap items-center gap-2.5">
                        <flux:heading size="xl" class="truncate">{{ $user->name }}</flux:heading>

                        @if ($membership->isActive())
                            <flux:badge color="green" size="sm" data-test="staff-status-badge">&#9679; {{ __('Active') }}</flux:badge>
                        @else
                            <flux:badge color="zinc" size="sm" data-test="staff-status-badge">&#9679; {{ __('Disabled') }}</flux:badge>
                        @endif

                        @if ($user->id === auth()->id())
                            <flux:badge color="sky" size="sm">{{ __('You') }}</flux:badge>
                        @endif
                    </div>

                    <div class="grid gap-4 text-sm sm:grid-cols-2 xl:flex xl:flex-wrap xl:items-center xl:gap-x-8 xl:gap-y-2">
                        <div class="text-zinc-600 dark:text-zinc-400">
                            <span>{{ __('Staff ID:') }}</span>
                            <span class="font-medium text-zinc-900 dark:text-white" data-test="staff-code-value">{{ $membership->staff_code ?? '—' }}</span>
                        </div>

                        <div class="flex items-start gap-2.5">
                            <flux:icon.shield-check variant="outline" class="mt-0.5 size-4 shrink-0 text-[var(--color-accent)]" />
                            <div>
                                <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Role') }}</div>
                                <div class="font-medium text-zinc-900 dark:text-white">{{ $role?->value ?? '—' }}</div>
                            </div>
                        </div>

                        <div class="flex items-start gap-2.5">
                            <flux:icon.envelope variant="outline" class="mt-0.5 size-4 shrink-0 text-[var(--color-accent)]" />
                            <div class="min-w-0">
                                <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Email') }}</div>
                                @if ($user->email !== null)
                                    <flux:link :href="'mailto:' . $user->email" variant="subtle" class="truncate font-medium">
                                        {{ $user->email }}
                                    </flux:link>
                                @else
                                    <div class="font-medium text-zinc-900 dark:text-white">—</div>
                                @endif
                            </div>
                        </div>

                        <div class="flex items-start gap-2.5">
                            <flux:icon.phone variant="outline" class="mt-0.5 size-4 shrink-0 text-[var(--color-accent)]" />
                            <div>
                                <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Mobile') }}</div>
                                @if ($user->mobile !== null)
                                    <flux:link :href="'tel:' . $user->mobile" variant="subtle" class="whitespace-nowrap font-medium">
                                        {{ $user->mobile }}
                                    </flux:link>
                                @else
                                    <div class="font-medium text-zinc-900 dark:text-white">—</div>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            @if ($this->canManage)
                <div class="flex shrink-0 items-center gap-2">
                    <flux:button
                        variant="primary"
                        icon="pencil-square"
                        wire:click="openEditModal({{ \Illuminate\Support\Js::from($membership->id) }})"
                        data-test="edit-staff-button"
                    >
                        {{ __('Edit') }}
                    </flux:button>

                    <flux:dropdown position="bottom" align="end">
                        <flux:button
                            variant="outline"
                            icon="ellipsis-vertical"
                            :aria-label="__('More actions for :name', ['name' => $user->name])"
                            data-test="staff-more-actions-button"
                        />

                        <flux:menu>
                            <flux:menu.item
                                icon="pencil-square"
                                wire:click="openEditModal({{ \Illuminate\Support\Js::from($membership->id) }})"
                                data-test="menu-edit-staff"
                            >
                                {{ __('Edit staff details') }}
                            </flux:menu.item>

                            <flux:menu.separator />

                            @if ($membership->isActive())
                                <flux:menu.item
                                    variant="danger"
                                    icon="no-symbol"
                                    wire:click="disableMember"
                                    wire:confirm="{{ __('Disable :name? They will immediately lose access to this school.', ['name' => $user->name]) }}"
                                    data-test="menu-disable-staff"
                                >
                                    {{ __('Disable staff member') }}
                                </flux:menu.item>
                            @else
                                <flux:menu.item
                                    icon="check-circle"
                                    wire:click="enableMember"
                                    data-test="menu-enable-staff"
                                >
                                    {{ __('Re-enable staff member') }}
                                </flux:menu.item>
                            @endif
                        </flux:menu>
                    </flux:dropdown>
                </div>
            @endif
        </div>
    </flux:card>

    <div class="border-b border-zinc-200 dark:border-zinc-700">
        <flux:navbar scrollable aria-label="{{ __('Staff profile sections') }}" class="page-tabs py-0!">
            @foreach ($this->tabs as $tabOption)
                <flux:navbar.item
                    wire:key="staff-tab-{{ $tabOption->value }}"
                    :icon="$tabOption->icon()"
                    :current="$activeTab === $tabOption->value"
                    :aria-current="$activeTab === $tabOption->value ? 'page' : null"
                    wire:click="setTab({{ \Illuminate\Support\Js::from($tabOption->value) }})"
                    wire:loading.attr="disabled"
                    wire:target="setTab"
                    data-test="staff-tab-{{ $tabOption->value }}"
                >
                    {{ $tabOption->label() }}
                </flux:navbar.item>
            @endforeach
        </flux:navbar>
    </div>

    @if ($activeTab === \App\Enums\StaffTab::Overview->value)
        <livewire:staff.show.overview
            :membership="$membership"
            :key="'staff-tab-panel-overview-'.$membership->versionToken()"
        />
    @elseif ($activeTab === \App\Enums\StaffTab::RoleAccess->value)
        <livewire:staff.show.role-access
            :membership-id="$membership->id"
            :key="'staff-tab-panel-role-access'"
        />
    @elseif ($activeTab === \App\Enums\StaffTab::AssignedClasses->value)
        <livewire:staff.show.assigned-classes
            :membership-id="$membership->id"
            :key="'staff-tab-panel-assigned-classes'"
        />
    @elseif ($activeTab === \App\Enums\StaffTab::Attendance->value)
        <livewire:staff.show.attendance
            :membership-id="$membership->id"
            :key="'staff-tab-panel-attendance'"
        />
    @elseif ($activeTab === \App\Enums\StaffTab::Documents->value)
        <livewire:staff.show.documents
            :membership-id="$membership->id"
            :key="'staff-tab-panel-documents'"
        />
    @elseif ($activeTab === \App\Enums\StaffTab::ActivityLog->value)
        <livewire:staff.show.activity-log
            :membership-id="$membership->id"
            :key="'staff-tab-panel-activity-log'"
        />
    @endif

    @include('livewire.staff.partials.staff-form-modal')
</div>
