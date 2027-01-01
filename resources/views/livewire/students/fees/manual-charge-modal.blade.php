<div>
    <flux:modal name="manual-charge-modal" wire:model="showModal" class="w-full max-w-md" data-test="manual-charge-modal">
        @if ($showModal)
            <form wire:submit="save" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Add manual charge') }}</flux:heading>
                    <flux:subheading>{{ __('Create an ad-hoc charge such as ID card, excursion, or library fine.') }}</flux:subheading>
                </div>

                <div class="space-y-4">
                    <flux:select wire:model="feeHeadId" :label="__('Fee head')" required data-test="manual-charge-head-select">
                        <flux:select.option value="">{{ __('Select fee head...') }}</flux:select.option>
                        @foreach ($this->activeFeeHeads as $feeHeadOption)
                            <flux:select.option :value="$feeHeadOption->id" wire:key="manual-head-{{ $feeHeadOption->id }}">
                                {{ $feeHeadOption->name }} ({{ $feeHeadOption->code }})
                            </flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input
                        type="text"
                        inputmode="decimal"
                        wire:model="amount"
                        :label="__('Amount (₹)')"
                        placeholder="500.00"
                        required
                        data-test="manual-charge-amount-input"
                    />

                    <x-date-picker wire:model="dueDate" :label="__('Due date')" required data-test="manual-charge-due-date-input" />

                    <flux:input
                        type="text"
                        wire:model="description"
                        :label="__('Description')"
                        maxlength="150"
                        required
                        :placeholder="__('Replacement school ID card')"
                        data-test="manual-charge-description-input"
                    />
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="filled" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" :loading="true" data-test="save-manual-charge-button">
                        {{ __('Add charge') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
