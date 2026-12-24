<flux:modal wire:model.self="showCancelReceiptModal" class="w-full max-w-md" data-test="cancel-receipt-modal">
    <form wire:submit="confirmCancelReceipt" class="space-y-5">
        <div>
            <flux:heading size="lg">{{ __('Cancel receipt') }}</flux:heading>
            <flux:subheading>{{ __('The receipt number stays reserved, payments allocated from it are reversed, and charges become unpaid again.') }}</flux:subheading>
        </div>

        <div class="space-y-4">
            <flux:field>
                <flux:label>{{ __('Cancellation reason') }}</flux:label>
                <flux:input
                    type="text"
                    wire:model="cancelReceiptReason"
                    :placeholder="__('Cheque bounced / entered wrong payment mode')"
                    data-test="cancel-receipt-reason-input"
                />
                <flux:description>{{ __('Minimum 10 characters.') }}</flux:description>
                <flux:error name="cancelReceiptReason" />
            </flux:field>

            @if ($this->canAddBounceChargeOnCancel)
                <div class="space-y-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                    <flux:checkbox
                        wire:model.live="cancelReceiptAddBounce"
                        :label="__('Also add cheque bounce / penalty fee')"
                        data-test="cancel-receipt-add-bounce-checkbox"
                    />

                    @if ($cancelReceiptAddBounce)
                        <flux:field>
                            <flux:label>{{ __('Bounce fee head') }}</flux:label>
                            <flux:select wire:model="cancelReceiptBounceHeadId" data-test="cancel-receipt-bounce-head-select">
                                <flux:select.option value="">{{ __('Select fee head...') }}</flux:select.option>
                                @foreach ($this->activeFeeHeads as $feeHeadOption)
                                    <flux:select.option :value="$feeHeadOption->id">
                                        {{ $feeHeadOption->name }} ({{ $feeHeadOption->code }})
                                    </flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:error name="cancelReceiptBounceHeadId" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Bounce fee amount (₹)') }}</flux:label>
                            <flux:input
                                type="text"
                                inputmode="decimal"
                                wire:model="cancelReceiptBounceAmountInput"
                                placeholder="250.00"
                                data-test="cancel-receipt-bounce-amount-input"
                            />
                            <flux:error name="cancelReceiptBounceAmountInput" />
                        </flux:field>
                    @endif
                </div>
            @endif
        </div>

        <div class="flex justify-end gap-2 pt-2">
            <flux:button type="button" variant="ghost" wire:click="$set('showCancelReceiptModal', false)">
                {{ __('Keep receipt') }}
            </flux:button>
            <flux:button type="submit" variant="danger" data-test="confirm-cancel-receipt-button">
                {{ __('Confirm cancel') }}
            </flux:button>
        </div>
    </form>
</flux:modal>
