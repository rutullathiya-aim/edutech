<div>
    <flux:modal name="cancel-receipt-modal" wire:model="showModal" class="w-full max-w-md" data-test="cancel-receipt-modal">
        @if ($showModal)
            <form novalidate wire:submit="confirm" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Cancel receipt :number', ['number' => $receiptNumber ?? '']) }}</flux:heading>
                    <flux:subheading>{{ __('The receipt number stays reserved, payments allocated from it are reversed, and charges become unpaid again.') }}</flux:subheading>
                </div>

                <div class="space-y-4">
                    <flux:input
                        wire:model="reason"
                        :label="__('Cancellation reason')"
                        :description:trailing="__('Minimum 10 characters.')"
                        type="text"
                        :placeholder="__('Cheque bounced / entered wrong payment mode')"
                        required
                        data-test="cancel-receipt-reason-input"
                    />

                    @if ($this->canAddBounceCharge)
                        <div class="space-y-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                            <flux:checkbox
                                wire:model.live="addBounceCharge"
                                :label="__('Also add cheque bounce / penalty fee')"
                                data-test="cancel-receipt-add-bounce-checkbox"
                            />

                            @if ($addBounceCharge === true)
                                <flux:select wire:model="bounceFeeHeadId" :label="__('Bounce fee head')" required data-test="cancel-receipt-bounce-head-select">
                                    <flux:select.option value="">{{ __('Select fee head...') }}</flux:select.option>
                                    @foreach ($this->activeFeeHeads as $feeHeadOption)
                                        <flux:select.option :value="$feeHeadOption->id" wire:key="bounce-head-{{ $feeHeadOption->id }}">
                                            {{ $feeHeadOption->name }} ({{ $feeHeadOption->code }})
                                        </flux:select.option>
                                    @endforeach
                                </flux:select>

                                <flux:input
                                    wire:model="bounceAmount"
                                    :label="__('Bounce fee amount (₹)')"
                                    type="text"
                                    inputmode="decimal"
                                    placeholder="250.00"
                                    required
                                    data-test="cancel-receipt-bounce-amount-input"
                                />
                            @endif
                        </div>
                    @endif
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="confirm">{{ __('Keep receipt') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="danger" :loading="true" data-test="confirm-cancel-receipt-button">
                        {{ __('Confirm cancel') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
