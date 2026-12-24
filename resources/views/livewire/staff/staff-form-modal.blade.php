<div>
    <flux:modal
        name="staff-form-modal"
        wire:model="showFormModal"
        class="w-full max-w-lg"
        data-test="staff-form-modal"
    >
        @if ($showFormModal)
            @php
                $isEditing = $editingId !== null;
                $isEditLocked = $isEditing && (! $editingWasActive || $this->isDisablingSelected);
                $assignedOpenSections = $this->assignedOpenSections;
                $disabledStatusValue = \App\Enums\MembershipStatus::Disabled->value;
                $disableConfirmation = $assignedOpenSections === []
                    ? __('Disable :name? They will lose staff access to this school.', ['name' => $form->name])
                    : __('Disable :name? They will lose staff access to this school and be removed as class teacher for: :sections.', ['name' => $form->name, 'sections' => implode(', ', $assignedOpenSections)]);
            @endphp

            <form
                wire:key="staff-form-{{ $editingId ?? 'create' }}-{{ $editingVersion ?? 'new' }}"
                wire:submit="save"
                class="space-y-6"
                x-data="{
                    isEditing: @js($isEditing),
                    wasActive: @js($editingWasActive),
                    disabledStatus: @js($disabledStatusValue),
                    get isDisabling() {
                        return this.isEditing && this.wasActive && $wire.form.status === this.disabledStatus;
                    },
                    get isLocked() {
                        return this.isEditing && (! this.wasActive || this.isDisabling);
                    },
                }"
            >
                <div>
                    <flux:heading size="lg">{{ $isEditing ? __('Edit staff member') : __('Invite staff') }}</flux:heading>
                    <flux:subheading>{{ $isEditing ? __('Update role, school employment details, status, or re-enable a disabled staff member.') : __('Send an invitation email to add a team member to this school.') }}</flux:subheading>
                </div>

                <div class="space-y-4">
                    <flux:input
                        wire:model="form.name"
                        :label="__('Full name')"
                        type="text"
                        :disabled="$isEditing"
                        :required="! $isEditing"
                        :label:required="! $isEditing"
                        :placeholder="__('e.g. Meera Joshi')"
                        data-test="staff-name-input"
                    />

                    <flux:input
                        wire:model="form.email"
                        :label="__('Email address')"
                        type="email"
                        :disabled="$isEditing"
                        :required="! $isEditing"
                        :label:required="! $isEditing"
                        :placeholder="__('e.g. meera@school.in')"
                        data-test="staff-email-input"
                    />

                    <flux:select
                        wire:model="form.role"
                        :label="__('Role')"
                        :disabled="$isEditLocked"
                        x-bind:disabled="isLocked"
                        required
                        label:required="true"
                        data-test="staff-role-select"
                    >
                        @if (! $isEditing)
                            <flux:select.option value="">{{ __('Select role') }}</flux:select.option>
                        @endif
                        @foreach ($this->assignableRoles as $assignableRole)
                            <flux:select.option :value="$assignableRole->value" wire:key="staff-role-{{ $assignableRole->value }}">{{ $assignableRole->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    @if ($isEditing)
                        <div class="grid gap-4 sm:grid-cols-2">
                            <flux:input
                                wire:model="form.staff_code"
                                :label="__('Staff ID')"
                                type="text"
                                placeholder="STF-0001"
                                :disabled="$isEditLocked"
                                x-bind:disabled="isLocked"
                                required
                                label:required="true"
                                data-test="staff-code-input"
                            />

                            <x-date-picker
                                wire:model="form.joined_at"
                                :label="__('Date of joining')"
                                :max="\App\Support\IndianDate::today()->toDateString()"
                                :disabled="$isEditLocked"
                                :disabled-expr="$isEditing ? 'isLocked' : null"
                                required
                                data-test="staff-joined-at-input"
                            />
                        </div>

                        <flux:select wire:model="form.status" :label="__('Status')" data-test="staff-status-select">
                            @foreach ($this->statusOptions as $statusOption)
                                <flux:select.option :value="$statusOption->value" wire:key="staff-status-{{ $statusOption->value }}">{{ $statusOption->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        @if ($assignedOpenSections !== [])
                            <div
                                x-show="isDisabling"
                                x-cloak
                                data-test="class-teacher-disable-warning"
                            >
                                <flux:callout variant="warning" icon="exclamation-triangle">
                                    <flux:callout.heading>{{ __('Class teacher assignment will be cleared') }}</flux:callout.heading>
                                    <flux:callout.text>
                                        {{ __('This staff member is currently assigned as class teacher for: :sections. Disabling them will unassign them from these open sections.', ['sections' => implode(', ', $assignedOpenSections)]) }}
                                    </flux:callout.text>
                                </flux:callout>
                            </div>
                        @endif
                    @endif
                </div>

                <flux:error name="form.membership" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button
                        x-show="! isDisabling"
                        variant="primary"
                        type="submit"
                        :loading="true"
                        data-test="save-staff-button"
                    >
                        {{ $isEditing ? __('Update staff member') : __('Send invitation') }}
                    </flux:button>

                    @if ($isEditing && $editingWasActive)
                        {{-- wire:confirm only guards the element that carries the action, so this button calls save itself instead of submitting the form. --}}
                        <flux:button
                            x-show="isDisabling"
                            x-cloak
                            variant="danger"
                            type="button"
                            wire:click="save"
                            wire:confirm="{{ $disableConfirmation }}"
                            :loading="true"
                            data-test="disable-staff-button"
                        >
                            {{ __('Disable staff member') }}
                        </flux:button>
                    @endif
                </div>
            </form>
        @endif
    </flux:modal>
</div>
