<div>
    <flux:modal
        name="edit-guardian-modal"
        wire:model="showFormModal"
        class="w-full max-w-md"
        data-test="edit-guardian-modal"
    >
        @if ($showFormModal)
            <form
                wire:key="guardian-form-{{ $editingId ?? 'none' }}-{{ $editingVersion ?? 'new' }}"
                wire:submit="save"
                novalidate
                class="space-y-5"
            >
                <div>
                    <flux:heading size="lg">{{ __('Edit guardian') }}</flux:heading>
                    <flux:subheading>{{ __('Update directory contact details for this guardian across their linked students in this school.') }}</flux:subheading>
                </div>

                @if ($editingHasPortalAccount)
                    <flux:callout color="sky" icon="information-circle" data-test="edit-guardian-portal-notice">
                        <flux:callout.heading>{{ __('Linked parent portal account') }}</flux:callout.heading>
                        <flux:callout.text>
                            {{ __("Updates saved here only change the school directory record. They do not alter the parent's signed-in User login email or mobile.") }}
                        </flux:callout.text>
                    </flux:callout>
                @endif

                <div class="space-y-4">
                    <flux:input wire:model="name" maxlength="150" :label="__('Name')" required data-test="edit-guardian-name-input" />

                    <flux:input
                        wire:model="mobile"
                        :label="$editingIsPrimary ? __('Mobile number') : __('Mobile number (optional)')"
                        :required="$editingIsPrimary"
                        data-test="edit-guardian-mobile-input"
                    />

                    <flux:input wire:model="email" maxlength="255" type="email" :label="__('Email (optional)')" data-test="edit-guardian-email-input" />

                    <flux:input wire:model="occupation" maxlength="100" :label="__('Occupation (optional)')" data-test="edit-guardian-occupation-input" />
                </div>

                <flux:error name="guardian" />

                <div class="flex justify-end gap-2 pt-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost" wire:loading.attr="disabled" wire:target="save">
                            {{ __('Cancel') }}
                        </flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" :loading="true" data-test="save-guardian-button">
                        {{ __('Save guardian') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
