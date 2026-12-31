<div class="flex flex-col gap-5">
    @php
        $schoolId = $this->school->id;
        $currentUserId = auth()->id();
        $staffStats = $this->stats;
        $staffs = $this->staffs;
        $canActOnRows = $this->canActOnRows;
        $rowActions = $this->rowActions;
        $sortState = $this->sortState;
        $currentSortBy = $sortState['column'];
        $currentSortDirection = $sortState['direction'];
        $columnCount = $canActOnRows ? 7 : 6;
    @endphp

    <x-dashboard.school-header
        :school="$this->school"
        :academic-year="$this->currentAcademicYear"
        :title="__('Staff')"
        :text="__('Manage staff members, roles, access status, and invitations.')"
    />

    <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-5" data-test="staff-stats">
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
        <div class="flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
            <div class="w-full md:w-64">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search name, email, mobile, or ID...')"
                    :aria-label="__('Search staff')"
                    icon="magnifying-glass"
                    clearable
                    data-test="staff-search"
                />
            </div>

            <div class="w-full md:w-48">
                <flux:select wire:model.live="roleFilter" data-test="staff-role-filter" :aria-label="__('Filter by role')">
                    <flux:select.option value="">{{ __('All roles') }}</flux:select.option>
                    @foreach ($this->filterRoleOptions as $roleOption)
                        <flux:select.option :value="$roleOption['value']" wire:key="staff-filter-role-{{ $roleOption['value'] }}">
                            {{ $roleOption['label'] }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="w-full md:w-48">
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
                    <flux:button variant="primary" wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Staff\StaffFormModal::OPEN_INVITE_EVENT) }})" icon="plus" class="w-full md:w-auto" data-test="invite-staff-button">{{ __('Invite staff') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table class="mt-5">
            <flux:table.columns>
                <flux:table.column
                    sortable
                    :sorted="$currentSortBy === 'name'"
                    :direction="$currentSortDirection"
                    :aria-sort="$currentSortBy === 'name' ? ($currentSortDirection === 'asc' ? 'ascending' : 'descending') : 'none'"
                    wire:click="sort('name')"
                    class="cursor-pointer"
                    data-test="sort-staff-name"
                >
                    {{ __('Name') }}
                </flux:table.column>
                <flux:table.column>{{ __('Email') }}</flux:table.column>
                <flux:table.column>{{ __('Mobile') }}</flux:table.column>
                <flux:table.column>{{ __('Role') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column
                    sortable
                    :sorted="$currentSortBy === 'joined'"
                    :direction="$currentSortDirection"
                    :aria-sort="$currentSortBy === 'joined' ? ($currentSortDirection === 'asc' ? 'ascending' : 'descending') : 'none'"
                    wire:click="sort('joined')"
                    class="cursor-pointer"
                    data-test="sort-staff-joined"
                >
                    {{ __('Joined') }}
                </flux:table.column>
                @if ($canActOnRows)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($staffs as $staff)
                    <flux:table.row :key="$staff['key']" :data-test="$staff['row_test']">
                        <flux:table.cell>
                            @if ($staff['membership'] !== null)
                                <flux:link
                                    :href="route('staff.show', ['school' => $schoolId, 'membership' => $staff['membership']->id])"
                                    wire:navigate
                                    variant="subtle"
                                    class="inline-flex items-center gap-2"
                                    data-test="view-staff-{{ $staff['membership']->id }}"
                                >
                                    <flux:avatar
                                        size="sm"
                                        :src="$staff['membership']->user->avatarUrl()"
                                        :name="$staff['name']"
                                        :initials="$staff['membership']->user->initials()"
                                        color="auto"
                                    />
                                    <div class="flex min-w-0 flex-col">
                                        <div class="flex items-center gap-2">
                                            <span>{{ $staff['name'] }}</span>
                                            @if ($staff['membership']->user_id === $currentUserId)
                                                <flux:badge color="green" size="sm">{{ __('You') }}</flux:badge>
                                            @endif
                                        </div>
                                        @if ($staff['staff_code'] !== null)
                                            <flux:text class="text-xs" data-test="staff-code-{{ $staff['membership']->id }}">
                                                {{ $staff['staff_code'] }}
                                            </flux:text>
                                        @endif
                                    </div>
                                </flux:link>
                            @else
                                <div class="flex items-center gap-2">
                                    <flux:avatar size="sm" :name="$staff['name']" color="auto" />
                                    <flux:text class="font-medium">{{ $staff['name'] }}</flux:text>
                                </div>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['email'] !== null)
                                <flux:link :href="'mailto:' . $staff['email']" class="inline-flex items-center gap-1.5" variant="subtle" :title="$staff['email']" data-test="staff-email-link">
                                    <flux:icon.envelope variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                    <span class="truncate">{{ $staff['email'] }}</span>
                                </flux:link>
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['mobile'] !== null)
                                <flux:link :href="'tel:' . $staff['mobile']" variant="subtle" class="inline-flex items-center gap-1.5" data-test="staff-mobile-link">
                                    <flux:icon.phone variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                    {{ $staff['mobile'] }}
                                </flux:link>
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['role'] !== null)
                                <flux:badge :color="$staff['role']->badgeColor()" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ $staff['role']->label() }}</flux:badge>
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['invitation'] !== null)
                                @if ($staff['invitation']->isExpired())
                                    <flux:badge color="amber" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ __('Expired') }}</flux:badge>
                                @else
                                    <flux:badge color="sky" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ __('Pending') }}</flux:badge>
                                @endif
                            @elseif ($staff['membership']?->isEffectivelyActiveStaff())
                                <flux:badge color="green" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ __('Active') }}</flux:badge>
                            @else
                                <flux:badge color="zinc" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ __('Disabled') }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['joined_label'] !== '—')
                                <flux:text class="inline-flex items-center gap-1.5">
                                    <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                    {{ $staff['joined_label'] }}
                                </flux:text>
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>

                        @if ($canActOnRows)
                            @php($rowAction = $rowActions[$staff['key']] ?? ['resend' => false, 'revoke' => false, 'update' => false])
                            <flux:table.cell align="end">
                                @if ($staff['invitation'] !== null)
                                    @php($invitation = $staff['invitation'])
                                    @php($canResendInvitation = $rowAction['resend'])
                                    @php($canRevokeInvitation = $rowAction['revoke'])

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
                                                        wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Staff\InvitationActionModal::OPEN_RESEND_EVENT) }}, { invitationId: {{ \Illuminate\Support\Js::from($invitation->id) }} })"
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
                                                        wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Staff\InvitationActionModal::OPEN_REVOKE_EVENT) }}, { invitationId: {{ \Illuminate\Support\Js::from($invitation->id) }} })"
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
                                    @if ($rowAction['update'])
                                        <flux:button
                                            size="sm"
                                            variant="primary"
                                            wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Staff\StaffFormModal::OPEN_EDIT_EVENT) }}, { membershipId: {{ \Illuminate\Support\Js::from($membership->id) }} })"
                                            :aria-label="__('Edit staff member :name', ['name' => $staff['name']])"
                                            data-test="edit-staff-{{ $membership->id }}"
                                            icon="pencil-square"
                                        >
                                            {{ __('Edit') }}
                                        </flux:button>
                                    @endif
                                @endif
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-staff'" data-test="empty-staff-row">
                        <flux:table.cell :colspan="$columnCount" align="center">
                            {{ __('No staff member found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>

        @if ($staffs->hasPages())
            <div class="mt-5">
                {{ $staffs->links() }}
            </div>
        @endif
    </flux:card>

    @if ($this->canCreate || $this->canManageStaff)
        <livewire:staff.staff-form-modal :key="'staff-form-modal'" />
    @endif

    @if ($this->canManageInvitations)
        <livewire:staff.invitation-action-modal :key="'invitation-action-modal'" />
    @endif
</div>
