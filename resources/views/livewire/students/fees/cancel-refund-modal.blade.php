<div>
    <flux:modal name="cancel-refund-modal" wire:model="showModal" class="w-full max-w-md" data-test="cancel-refund-modal">
        @if ($showModal)
            <form wire:submit="confirm" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Cancel refund :voucher', ['voucher' => $voucherNumber ?? '']) }}</flux:heading>
                    <flux:subheading>{{ __('Cancel a refund only if it was recorded by mistake and the money was not paid back. The refunded amounts count as held by the school again.') }}</flux:subheading>
                </div>

                <flux:input
                    type="text"
                    wire:model="reason"
                    :label="__('Cancellation reason')"
                    :description:trailing="__('Minimum 10 characters.')"
                    maxlength="255"
                    required
                    data-test="cancel-refund-reason-input"
                />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="filled" wire:loading.attr="disabled" wire:target="confirm">{{ __('Keep refund') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger" :loading="true" data-test="confirm-cancel-refund-button">
                        {{ __('Cancel refund') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
