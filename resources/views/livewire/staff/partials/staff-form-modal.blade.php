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
                    <flux:subheading>{{ $editingId !== null ? __('Update role, school employment details, status, or re-enable a disabled staff member.') : __('Send an invitation email to add a team member to this school.') }}</flux:subheading>
                </div>

                <div class="space-y-4">
                    <flux:input wire:model="form.name" :label="__('Full name')" type="text" :disabled="$editingId !== null" required label:required="true" :placeholder="__('e.g. Meera Joshi')" data-test="staff-name-input" />

                    @if ($editingId !== null)
                        <flux:input wire:model="form.email" :label="__('Email address')" type="email" disabled required label:required="true" :placeholder="__('e.g. meera@school.in')" data-test="staff-email-input" />

                        <flux:select wire:model="form.role" :label="__('Role')" :disabled="! $editingWasActive || $this->isDisablingSelected" required label:required="true" data-test="staff-role-select">
                            @if (is_string($form->role) && $form->role !== '' && ! collect($this->assignableRoles)->contains(static fn (\App\Enums\SchoolRole $assignableRole): bool => $assignableRole->value === $form->role))
                                <flux:select.option :value="$form->role" wire:key="staff-role-{{ $form->role }}">{{ $form->role }}</flux:select.option>
                            @endif
                            @foreach ($this->assignableRoles as $assignableRole)
                                <flux:select.option :value="$assignableRole->value" wire:key="staff-role-{{ $assignableRole->value }}">{{ $assignableRole->value }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <flux:input
                                wire:model="form.staff_code"
                                :label="__('Staff ID')"
                                type="text"
                                placeholder="STF-0001"
                                :disabled="! $editingWasActive || $this->isDisablingSelected"
                                required
                                label:required="true"
                                data-test="staff-code-input"
                            />

                            <x-date-picker
                                wire:model="form.joined_at"
                                :label="__('Date of joining')"
                                :disabled="! $editingWasActive || $this->isDisablingSelected"
                                required
                            />
                        </div>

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
