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

    <flux:card class="space-y-5 p-5">
        <div class="flex flex-col md:flex-row md:items-center gap-4 mb-6">
            <div class="w-full md:w-72">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search name, email, or mobile...')"
                    icon="magnifying-glass"
                    clearable
                    data-test="staff-search"
                />
            </div>

            <div class="w-full md:w-72">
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
                                <flux:avatar size="sm" :name="$staff['name']" circle />
                                <span>{{ $staff['name'] }}</span>
                                @if ($staff['is_current_user'] ?? false)
                                    <flux:badge color="green" size="sm">{{ __('You') }}</flux:badge>
                                @endif
                            </div>
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['email'] !== null)
                                <flux:link :href="'mailto:' . $staff['email']" variant="ghost" data-test="staff-email-link">
                                    {{ $staff['email'] }}
                                </flux:link>
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['mobile'] !== null)
                                <flux:link :href="'tel:' . $staff['mobile']" variant="ghost" class="whitespace-nowrap" data-test="staff-mobile-link">
                                    {{ $staff['mobile'] }}
                                </flux:link>
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['role'] === \App\Enums\SchoolRole::Owner)
                                <flux:badge color="purple" size="sm">{{ $staff['role']->value }}</flux:badge>
                            @elseif ($staff['role'] === \App\Enums\SchoolRole::Admin)
                                <flux:badge color="blue" size="sm">{{ $staff['role']->value }}</flux:badge>
                            @elseif ($staff['role'] === \App\Enums\SchoolRole::Accountant)
                                <flux:badge color="teal" size="sm">{{ $staff['role']->value }}</flux:badge>
                            @elseif ($staff['role'] === \App\Enums\SchoolRole::Teacher)
                                <flux:badge color="orange" size="sm">{{ $staff['role']->value }}</flux:badge>
                            @elseif ($staff['role'] !== null)
                                <flux:badge color="zinc" size="sm">{{ $staff['role']->value }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($staff['invitation'] !== null)
                                @if ($staff['invitation']->isExpired())
                                    <flux:badge color="amber" size="sm">{{ __('Expired') }}</flux:badge>
                                @else
                                    <flux:badge color="sky" size="sm">{{ __('Pending') }}</flux:badge>
                                @endif
                            @elseif ($staff['membership']?->isActive())
                                <flux:badge color="green" size="sm">{{ __('Active') }}</flux:badge>
                            @else
                                <flux:badge color="zinc" size="sm">{{ __('Disabled') }}</flux:badge>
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
                                                        wire:click="resendInvitation(@js($invitation->id))"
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
                                                        wire:click="revokeInvitation(@js($invitation->id))"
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
                                            wire:click="openEditModal(@js($membership->id))"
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
    </flux:card>

    @if ($this->canManage)
        <flux:modal
            name="staff-form-modal"
            wire:model="showFormModal"
            class="w-full max-w-lg"
        >
            @if ($showFormModal)
                <form wire:submit="save" class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ $editingId !== null ? __('Edit staff member') : __('Invite staff') }}</flux:heading>
                        <flux:subheading>{{ $editingId !== null ? __('Update role, status, or re-enable a disabled staff member.') : __('Send an invitation email to add a team member to this school.') }}</flux:subheading>
                    </div>

                    <div class="space-y-4">
                        <flux:input wire:model="form.name" :label="__('Full name')" type="text" :readonly="$editingId !== null" required label:required="true" :placeholder="__('e.g. Meera Joshi')" data-test="staff-name-input" />

                        @if ($editingId !== null)
                            <flux:input wire:model="form.email" :label="__('Email address')" type="email" readonly required label:required="true" :placeholder="__('e.g. meera@school.in')" data-test="staff-email-input" />

                            <flux:select wire:model="form.role" :label="__('Role')" :disabled="! $editingWasActive || $this->isDisablingSelected" required label:required="true" data-test="staff-role-select">
                                @if (is_string($form->role) && $form->role !== '' && ! collect($this->assignableRoles)->contains(static fn (\App\Enums\SchoolRole $assignableRole): bool => $assignableRole->value === $form->role))
                                    <flux:select.option :value="$form->role" wire:key="staff-role-{{ $form->role }}">{{ $form->role }}</flux:select.option>
                                @endif
                                @foreach ($this->assignableRoles as $assignableRole)
                                    <flux:select.option :value="$assignableRole->value" wire:key="staff-role-{{ $assignableRole->value }}">{{ $assignableRole->value }}</flux:select.option>
                                @endforeach
                            </flux:select>

                            <flux:select wire:model.live="form.status" :label="__('Status')" data-test="staff-status-select">
                                @foreach ($this->statusOptions as $statusOption)
                                    <flux:select.option :value="$statusOption->value" wire:key="staff-status-{{ $statusOption->value }}">{{ $statusOption->label() }}</flux:select.option>
                                @endforeach
                            </flux:select>

                            @if ($this->isDisablingSelected)
                                <flux:callout variant="danger" icon="exclamation-triangle" data-test="disable-staff-warning" :heading="__('Disabling :name will immediately revoke their access to this school.', ['name' => $editingOriginalName])" :text="__('They can be re-enabled at any time by filtering for Disabled staff.')"/>
                            @endif
                        @else
                            <flux:input wire:model="form.email" :label="__('Email address')" type="email" required label:required="true" :placeholder="__('e.g. meera@school.in')" data-test="staff-email-input" />

                            <flux:select wire:model="form.role" :label="__('Role')" required label:required="true" data-test="staff-role-select">
                                @foreach ($this->assignableRoles as $assignableRole)
                                    <flux:select.option :value="$assignableRole->value" wire:key="staff-role-{{ $assignableRole->value }}">{{ $assignableRole->value }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endif
                    </div>

                    <flux:error name="form.membership" />

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button
                            :variant="$this->isDisablingSelected ? 'danger' : 'primary'"
                            type="submit"
                            :loading="! $this->isDisablingSelected"
                            data-test="save-staff-button"
                        >
                            @if ($this->isDisablingSelected)
                                {{ __('Disable staff member') }}
                            @elseif ($editingId !== null)
                                {{ __('Update staff member') }}
                            @else
                                {{ __('Send invitation') }}
                            @endif
                        </flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    @endif
</div>
