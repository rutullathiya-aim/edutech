<div class="flex flex-col gap-6">
    @php($staffStats = $this->stats)

    <x-dashboard.school-header
        :school="$this->school"
        :academic-year="$this->currentAcademicYear"
        :title="__('Staff')"
        :text="__('Manage staff members, roles, access status, and invitations.')"
    />

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-test="staff-stats">
        <x-dashboard.stat-card
            :label="__('Total staff')"
            :value="number_format($staffStats['total_count'])"
            icon="users"
            tone="violet"
            data-test="stat-total-staff"
        />

        <x-dashboard.stat-card
            :label="__('Active staff')"
            :value="number_format($staffStats['active_count'])"
            icon="user-check"
            tone="emerald"
            data-test="stat-active-staff"
        />

        <x-dashboard.stat-card
            :label="__('Disabled staff')"
            :value="number_format($staffStats['disabled_count'])"
            icon="user-x"
            tone="amber"
            data-test="stat-disabled-staff"
        />

        <x-dashboard.stat-card
            :label="__('Pending invitations')"
            :value="number_format($staffStats['pending_invitations'])"
            icon="envelope-open"
            tone="sky"
            data-test="stat-pending-invitations"
        />
    </div>

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-4 flex-wrap">
            <div class="w-full md:w-64">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search name, email, or mobile...')"
                    icon="magnifying-glass"
                    clearable
                    data-test="staff-search"
                />
            </div>

            <div class="w-full md:w-48">
                <flux:select wire:model.live="roleFilter" data-test="staff-role-filter" :aria-label="__('Filter by role')">
                    <flux:select.option value="">{{ __('All roles') }}</flux:select.option>
                    @foreach ($this->filterRoleOptions as $roleOption)
                        <flux:select.option :value="$roleOption->value" wire:key="staff-filter-role-{{ $roleOption->value }}">
                            {{ __($roleOption->value) }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="w-full md:w-44">
                <flux:select wire:model.live="statusFilter" data-test="staff-status-filter" :aria-label="__('Filter by status')">
                    <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                    @foreach ($this->filterStatusOptions as $statusOption)
                        <flux:select.option :value="$statusOption['value']" wire:key="staff-filter-status-{{ $statusOption['value'] }}">
                            {{ $statusOption['label'] }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->hasActiveFilters)
                <div class="w-full md:w-auto">
                    <flux:button wire:click="resetFilters" icon="arrow-path" class="w-full md:w-auto text-zinc-700 dark:text-zinc-300 font-normal" data-test="reset-staff-filters">{{ __('Reset') }}</flux:button>
                </div>
            @endif

            @if ($this->canCreate)
                <div class="w-full md:w-auto md:ml-auto">
                    <flux:button variant="primary" wire:click="openCreateModal" icon="plus" class="w-full md:w-auto" data-test="invite-staff-button">{{ __('Invite staff') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Name') }}</flux:table.column>
                <flux:table.column>{{ __('Email') }}</flux:table.column>
                <flux:table.column>{{ __('Mobile') }}</flux:table.column>
                <flux:table.column>{{ __('Role') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column>{{ __('Joined') }}</flux:table.column>
                @if ($this->canActOnRows)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->staffs as $staff)
                    <flux:table.row :key="$staff['key']" :data-test="$staff['row_test']">
                        <flux:table.cell variant="strong">
                            <div class="flex items-center gap-3">
                                <flux:avatar
                                    size="sm"
                                    :src="$staff['membership']?->user->avatarUrl()"
                                    :name="$staff['name']"
                                    color="auto"
                                />
                                @if ($staff['membership'] !== null)
                                    <flux:link
                                        :href="route('staff.show', ['school' => $this->school->id, 'membership' => $staff['membership']->id])"
                                        wire:navigate
                                        variant="subtle"
                                        data-test="view-staff-{{ $staff['membership']->id }}"
                                    >
                                        {{ $staff['name'] }}
                                    </flux:link>
                                @else
                                    <span>{{ $staff['name'] }}</span>
                                @endif
                                @if ($staff['is_current_user'] ?? false)
                                    <flux:badge color="green" size="sm">{{ __('You') }}</flux:badge>
                                @endif
                            </div>
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['email'] !== null)
                                <div class="flex items-center gap-1.5">
                                    <flux:icon.envelope variant="mini" class="size-4 shrink-0 text-[var(--color-accent)]" />
                                    <flux:link :href="'mailto:' . $staff['email']" variant="subtle" data-test="staff-email-link">
                                        {{ $staff['email'] }}
                                    </flux:link>
                                </div>
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['mobile'] !== null)
                                <div class="flex items-center gap-1.5">
                                    <flux:icon.phone variant="mini" class="text-[var(--color-accent)]" />
                                    <flux:link :href="'tel:' . $staff['mobile']" variant="subtle" class="whitespace-nowrap" data-test="staff-mobile-link">
                                        {{ $staff['mobile'] }}
                                    </flux:link>
                                </div>
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['role'] === \App\Enums\SchoolRole::Owner)
                                <flux:badge color="purple" size="sm">&#9679; {{ $staff['role']->value }}</flux:badge>
                            @elseif ($staff['role'] === \App\Enums\SchoolRole::Admin)
                                <flux:badge color="blue" size="sm">&#9679; {{ $staff['role']->value }}</flux:badge>
                            @elseif ($staff['role'] === \App\Enums\SchoolRole::Accountant)
                                <flux:badge color="teal" size="sm">&#9679; {{ $staff['role']->value }}</flux:badge>
                            @elseif ($staff['role'] === \App\Enums\SchoolRole::Teacher)
                                <flux:badge color="orange" size="sm">&#9679; {{ $staff['role']->value }}</flux:badge>
                            @elseif ($staff['role'] !== null)
                                <flux:badge color="zinc" size="sm">&#9679; {{ $staff['role']->value }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['invitation'] !== null)
                                @if ($staff['invitation']->isExpired())
                                    <flux:badge color="amber" size="sm">&#9679; {{ __('Expired') }}</flux:badge>
                                @else
                                    <flux:badge color="sky" size="sm">&#9679; {{ __('Pending') }}</flux:badge>
                                @endif
                            @elseif ($staff['membership']?->isActive())
                                <flux:badge color="green" size="sm">&#9679; {{ __('Active') }}</flux:badge>
                            @else
                                <flux:badge color="zinc" size="sm">&#9679; {{ __('Disabled') }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['invitation'] !== null)
                                <flux:text>{{ $staff['joined_label'] }}</flux:text>
                            @else
                                {{ $staff['joined_label'] }}
                            @endif
                        </flux:table.cell>

                        @if ($this->canActOnRows)
                            <flux:table.cell align="end">
                                @if ($staff['invitation'] !== null)
                                    @php($invitation = $staff['invitation'])
                                    @php($canResendInvitation = auth()->user()?->can('resend', $invitation) ?? false)
                                    @php($canRevokeInvitation = auth()->user()?->can('revoke', $invitation) ?? false)

                                    @if ($canResendInvitation || $canRevokeInvitation)
                                        <flux:dropdown position="bottom" align="end">
                                            <flux:button
                                                size="sm"
                                                variant="ghost"
                                                icon="ellipsis-vertical"
                                                :aria-label="__('Actions for invitation :name', ['name' => $invitation->name])"
                                                data-test="invitation-actions-{{ $invitation->id }}"
                                            />

                                            <flux:menu>
                                                @if ($canResendInvitation)
                                                    <flux:menu.item
                                                        icon="paper-airplane"
                                                        wire:click="resendInvitation({{ \Illuminate\Support\Js::from($invitation->id) }})"
                                                        data-test="resend-invitation-{{ $invitation->id }}"
                                                    >
                                                        {{ __('Resend') }}
                                                    </flux:menu.item>
                                                @endif

                                                @if ($canResendInvitation && $canRevokeInvitation)
                                                    <flux:menu.separator />
                                                @endif

                                                @if ($canRevokeInvitation)
                                                    <flux:menu.item
                                                        variant="danger"
                                                        icon="trash"
                                                        wire:click="revokeInvitation({{ \Illuminate\Support\Js::from($invitation->id) }})"
                                                        wire:confirm="{{ __('Revoke the invitation for :name? They will no longer be able to accept it.', ['name' => $invitation->name]) }}"
                                                        data-test="revoke-invitation-{{ $invitation->id }}"
                                                    >
                                                        {{ __('Revoke') }}
                                                    </flux:menu.item>
                                                @endif
                                            </flux:menu>
                                        </flux:dropdown>
                                    @endif
                                @elseif ($staff['membership'] !== null)
                                    @php($membership = $staff['membership'])
                                    @can('update', $membership)
                                        <flux:button
                                            size="sm"
                                            variant="primary"
                                            wire:click="openEditModal({{ \Illuminate\Support\Js::from($membership->id) }})"
                                            :aria-label="__('Edit staff member :name', ['name' => $staff['name']])"
                                            data-test="edit-staff-{{ $membership->id }}"
                                            icon="pencil-square"
                                        >
                                            {{ __('Edit') }}
                                        </flux:button>
                                    @endcan
                                @endif
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-staff'" data-test="empty-staff-row">
                        <flux:table.cell :colspan="$this->canActOnRows ? 7 : 6" align="center">
                            {{ __('No staff member found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>

        @if ($this->staffs->hasPages())
            {{ $this->staffs->links() }}
        @endif
    </flux:card>

    @include('livewire.staff.partials.staff-form-modal')
</div>
