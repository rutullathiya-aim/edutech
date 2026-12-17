<div class="flex w-full flex-1 flex-col gap-6">
    @php
        $membership = $this->membership;
        $user = $membership->user;
        $role = $this->staffRole;
    @endphp

    <flux:card>
        <div class="grid grid-cols-[auto_minmax(0,1fr)] gap-y-5 xl:gap-y-1 gap-x-3">
            <flux:avatar
                size="xl"
                :src="$user->avatarUrl()"
                :name="$user->name"
                :initials="$user->initials()"
                color="auto"
                class="size-14 lg:size-16 xl:size-20 shrink-0 xl:row-span-2"
                data-test="staff-avatar-image"
            />

            <div class="min-w-0 space-y-1 {{ $this->canManage ? 'pe-10' : '' }}">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <flux:heading class="truncate !text-lg lg:!text-xl xl:!text-2xl">{{ $user->name }}</flux:heading>

                    @if ($membership->isActive())
                        <flux:badge color="green" size="sm" data-test="staff-status-badge">&#9679; {{ __('Active') }}</flux:badge>
                    @else
                        <flux:badge color="zinc" size="sm" data-test="staff-status-badge">&#9679; {{ __('Disabled') }}</flux:badge>
                    @endif
                </div>

                <flux:text class="xl:hidden">
                    {{ __('Staff ID:') }} {{ $membership->staff_code ?? '—' }}
                </flux:text>
            </div>

            <div class="col-span-2 flex flex-wrap md:flex-nowrap flex-col md:flex-row gap-3 md:gap-12 xl:gap-16 xl:col-span-1">
                <flux:text class="hidden xl:block" data-test="staff-code-value">
                    {{ __('Staff ID:') }} {{ $membership->staff_code ?? '—' }}
                </flux:text>
                <flux:separator vertical class="my-1 hidden xl:block" />
                <div class="flex gap-2.5 md:justify-center">
                    <flux:icon.shield-check variant="outline" class="size-5 text-[var(--color-accent)]" />
                    <div>
                        <flux:heading>{{ __('Role') }}</flux:heading>
                        <flux:text>{{ $role?->value ?? '—' }}</flux:text>
                    </div>
                </div>
                <flux:separator vertical class="my-1 hidden md:block" />
                <flux:separator class="md:hidden" />
                <div class="flex gap-2.5 md:justify-center">
                    <flux:icon.envelope variant="outline" class="size-5 text-[var(--color-accent)]" />
                    <div class="min-w-0">
                        <flux:heading>{{ __('Email') }}</flux:heading>
                        <flux:text>
                            @if ($user->email !== null)
                                <flux:link :href="'mailto:' . $user->email" variant="subtle" class="truncate">
                                    {{ $user->email }}
                                </flux:link>
                            @else
                                —
                            @endif
                        </flux:text>
                    </div>
                </div>
                <flux:separator vertical class="my-1 hidden md:block" />
                <flux:separator class="md:hidden" />
                <div class="flex gap-2.5 md:justify-center">
                    <flux:icon.phone variant="outline" class="size-5 text-[var(--color-accent)]" />
                    <div>
                        <flux:heading>{{ __('Mobile') }}</flux:heading>
                        <flux:text>
                            @if ($user->mobile !== null)
                                <flux:link :href="'tel:' . $user->mobile" variant="subtle" class="whitespace-nowrap">
                                    {{ $user->mobile }}
                                </flux:link>
                            @else
                                —
                            @endif
                        </flux:text>
                    </div>
                </div>
            </div>

            @if ($this->canManage)
                <div class="absolute top-5 right-5">
                    <flux:button
                        size="sm"
                        icon="ellipsis-vertical"
                        wire:click="openEditModal({{ \Illuminate\Support\Js::from($membership->id) }})"
                        :aria-label="__('Edit staff member :name', ['name' => $user->name])"
                        data-test="edit-staff-button"
                    />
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
