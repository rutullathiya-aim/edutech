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
            @endphp

            <form
                wire:key="staff-form-{{ $editingId ?? 'create' }}-{{ $editingVersion ?? 'new' }}"
                wire:submit="save"
                novalidate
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
                    @if ($editingSelf)
                        <flux:heading size="lg">{{ __('Edit my employment details') }}</flux:heading>
                        <flux:subheading>{{ __('Update your staff ID, date of joining, and qualification.') }}</flux:subheading>
                    @else
                        <flux:heading size="lg">{{ $isEditing ? __('Edit staff member') : __('Invite staff') }}</flux:heading>
                        <flux:subheading>{{ $isEditing ? __('Update role, school employment details, status, or re-enable a disabled staff member.') : __('Send an invitation email to add a team member to this school.') }}</flux:subheading>
                    @endif
                </div>

                <div class="space-y-5">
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

                    @if ($editingSelf)
                        {{-- Your own role is not one you can assign, so show it as text rather than a select missing that option. --}}
                        <flux:input
                            :label="__('Role')"
                            :value="\App\Enums\SchoolRole::tryFrom((string) $form->role)?->label() ?? '—'"
                            type="text"
                            disabled
                            :description:trailing="__('Your own role and status can only be changed by someone above you.')"
                            data-test="staff-role-readonly"
                        />
                    @else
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
                    @endif

                    @if (! $isEditing)
                        <x-date-picker
                            wire:model="form.joined_at"
                            :label="__('Date of joining')"
                            :max="\App\Support\IndianDate::today()->toDateString()"
                            :description:trailing="__('Optional. Leave blank to use the day they accept the invitation.')"
                            data-test="staff-invite-joined-at-input"
                        />
                    @endif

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

                        <flux:input
                            wire:model="form.qualification"
                            :label="__('Qualification')"
                            :placeholder="__('For example: M.Sc. (Physics), B.Ed.')"
                            type="text"
                            maxlength="150"
                            :disabled="$isEditLocked"
                            x-bind:disabled="isLocked"
                            data-test="staff-qualification-input"
                        />

                        @if (! $editingSelf)
                            <flux:select wire:model="form.status" :label="__('Status')" data-test="staff-status-select">
                                @foreach ($this->statusOptions as $statusOption)
                                    <flux:select.option :value="$statusOption->value" wire:key="staff-status-{{ $statusOption->value }}">{{ $statusOption->label() }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endif

                        @if ($editingWasActive && ! $editingSelf)
                            <div
                                x-show="isDisabling"
                                x-cloak
                                data-test="disable-staff-warning"
                            >
                                <flux:callout variant="danger" icon="exclamation-triangle">
                                    <flux:callout.heading>{{ __('Disable :name?', ['name' => $form->name]) }}</flux:callout.heading>
                                    <flux:callout.text>
                                        {{ __('They will lose staff access to this school. You can re-enable them later.') }}
                                    </flux:callout.text>

                                    @if ($assignedOpenSections !== [])
                                        <flux:callout.text data-test="class-teacher-disable-warning">
                                            {{ __('They will also be removed as class teacher for these open sections:') }}
                                        </flux:callout.text>
                                        <ul class="list-disc ps-5 text-sm" data-test="class-teacher-disable-sections">
                                            @foreach ($assignedOpenSections as $assignedSection)
                                                <li wire:key="disable-section-{{ \Illuminate\Support\Str::slug($assignedSection) }}">{{ $assignedSection }}</li>
                                            @endforeach
                                        </ul>
                                    @endif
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

                    @if ($isEditing && $editingWasActive && ! $editingSelf)
                        <flux:button
                            x-show="isDisabling"
                            x-cloak
                            variant="danger"
                            type="submit"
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
