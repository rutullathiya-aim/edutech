<div class="flex flex-col gap-5">
    @php
        $membership = $this->membership;
        $staffProfile = $membership->staffProfile;
        $user = $membership->user;
        $role = $this->staffRole;
    @endphp

    <flux:breadcrumbs class="flex-wrap">
        <flux:breadcrumbs.item
            :href="route('staff.index', ['school' => $this->school->id])"
            wire:navigate
            data-test="back-to-staff-directory"
        >
            {{ __('Staff') }}
        </flux:breadcrumbs.item>
        <flux:breadcrumbs.item aria-current="page">{{ $user->name }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <flux:card class="relative">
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
                    <flux:heading level="1" class="truncate text-lg! lg:text-xl! xl:text-2xl!">{{ $user->name }}</flux:heading>

                    @if ($membership->isEffectivelyActiveStaff())
                        <flux:badge color="green" size="sm" class="flex gap-1" data-test="staff-status-badge"><span aria-hidden="true">&#9679;</span> {{ __('Active') }}</flux:badge>
                    @else
                        <flux:badge color="zinc" size="sm" class="flex gap-1" data-test="staff-status-badge"><span aria-hidden="true">&#9679;</span> {{ __('Disabled') }}</flux:badge>
                    @endif

                    @if ($role !== null && $this->isDualRoleParent)
                        <flux:badge color="amber" size="sm" data-test="staff-dual-role-badge">{{ __('Also a Parent') }}</flux:badge>
                    @endif
                </div>

                <flux:text class="xl:hidden">
                    {{ __('Staff ID:') }} {{ $staffProfile?->staff_code ?? '—' }}
                </flux:text>
            </div>

            <div class="col-span-2 flex flex-wrap md:flex-nowrap flex-col md:flex-row gap-3 md:gap-12 xl:gap-16 xl:col-span-1">
                <flux:text class="hidden xl:block" data-test="staff-code-value">
                    {{ __('Staff ID:') }} {{ $staffProfile?->staff_code ?? '—' }}
                </flux:text>
                <flux:separator vertical class="my-1 hidden xl:block" />
                <div class="flex gap-2.5 md:justify-center">
                    <flux:icon.shield-check variant="outline" class="size-5 text-(--color-accent)" />
                    <div>
                        <flux:heading>{{ __('Role') }}</flux:heading>
                        <flux:text>{{ $role !== null ? $role->label() : '—' }}</flux:text>
                    </div>
                </div>
                <flux:separator vertical class="my-1 hidden md:block" />
                <flux:separator class="md:hidden" />
                <div class="flex gap-2.5 md:justify-center min-w-0">
                    <flux:icon.envelope variant="outline" class="size-5 shrink-0 text-(--color-accent)" />
                    <div class="min-w-0">
                        <flux:heading>{{ __('Email') }}</flux:heading>
                        <flux:text class="min-w-0">
                            @if ($user->email !== null)
                                <flux:link :href="'mailto:' . $user->email" variant="subtle" class="block max-w-full truncate">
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
                    <flux:icon.phone variant="outline" class="size-5 text-(--color-accent)" />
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
                        icon="pencil-square"
                        wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Staff\StaffFormModal::OPEN_EDIT_EVENT) }}, { membershipId: {{ \Illuminate\Support\Js::from($membership->id) }} })"
                        variant="primary"
                        :aria-label="__('Edit staff member :name', ['name' => $user->name])"
                        data-test="edit-staff-button"
                    />
                </div>
            @endif
        </div>
    </flux:card>

    <div class="page-tabs" x-data="edutechDragScroll">
        <flux:navbar scrollable aria-label="{{ __('Staff profile sections') }}">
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

    <div wire:loading.class="opacity-60 transition-opacity" wire:target="setTab">
        @php($activeStaffTab = \App\Enums\StaffTab::resolve($activeTab))
        @if ($activeStaffTab === \App\Enums\StaffTab::Overview)
            <livewire:staff.show.overview :membership="$membership" :key="'staff-tab-panel-overview-'.$membership->id" />
        @else
            @include('livewire.staff.show.partials.coming-soon-tab', ['tab' => $activeStaffTab])
        @endif
    </div>

    @if ($this->canManage)
        <livewire:staff.staff-form-modal :key="'staff-form-modal'" />
    @endif
</div>
