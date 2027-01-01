<div>
    <flux:modal name="cancel-charge-modal" wire:model="showModal" class="w-full max-w-md" data-test="cancel-charge-modal">
        @if ($showModal)
            <form wire:submit="confirm" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Cancel :name charge', ['name' => $chargeLabel ?? '']) }}</flux:heading>
                    <flux:subheading>{{ __('Cancelled charges remain visible in the audit history and no longer count toward balance owed.') }}</flux:subheading>
                </div>

                <flux:input
                    type="text"
                    wire:model="reason"
                    :label="__('Cancellation reason')"
                    :description:trailing="__('Minimum 5 characters.')"
                    maxlength="255"
                    required
                    :placeholder="__('Student waived / billed under wrong head')"
                    data-test="cancel-charge-reason-input"
                />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="filled" wire:loading.attr="disabled" wire:target="confirm">{{ __('Keep charge') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger" :loading="true" data-test="confirm-cancel-charge-button">
                        {{ __('Cancel charge') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
