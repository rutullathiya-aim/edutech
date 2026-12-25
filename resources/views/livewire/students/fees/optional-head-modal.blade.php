<div>
    <flux:modal name="optional-head-modal" wire:model="showModal" class="w-full max-w-md" data-test="optional-head-modal">
        @if ($showModal)
            @php
                $optionalPreview = $this->preview;
            @endphp

            <form wire:submit="save" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Optional fee head') }}</flux:heading>
                    <flux:subheading>{{ __('Opt student into an optional head or set a per-instalment override amount.') }}</flux:subheading>
                </div>

                <div class="space-y-4">
                    <flux:select wire:model.live="feeHeadId" :label="__('Fee head')" required data-test="optional-head-select">
                        <flux:select.option value="">{{ __('Select optional fee head...') }}</flux:select.option>
                        @foreach ($this->optionalFeeHeads as $optionalHeadOption)
                            <flux:select.option :value="$optionalHeadOption->id" wire:key="opt-head-{{ $optionalHeadOption->id }}">
                                {{ $optionalHeadOption->name }} ({{ $optionalHeadOption->code }})
                            </flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input
                        type="text"
                        inputmode="decimal"
                        wire:model.live.debounce.250ms="overrideAmount"
                        :label="__('Amount per instalment (₹)')"
                        :description:trailing="__('Charged once per applicable instalment. Leave blank to use the class structure rate.')"
                        :placeholder="__('Leave blank for class fee structure amount')"
                        data-test="optional-override-input"
                    />

                    @if ($optionalPreview['installment_count'] > 0 && ! $optionalPreview['parse_error'])
                        <div class="rounded-lg border border-zinc-200 bg-zinc-50 px-3 py-2 text-sm text-zinc-700 dark:border-zinc-700 dark:bg-zinc-900/40 dark:text-zinc-300" data-test="optional-override-yearly-preview">
                            @if ($optionalPreview['is_override'] && $optionalPreview['per_installment_paise'] !== null && $optionalPreview['yearly_total_paise'] !== null)
                                {{ __(':amount per instalment × :count :unit = :yearly yearly total', [
                                    'amount' => \App\Support\Money::format($optionalPreview['per_installment_paise']),
                                    'count' => $optionalPreview['installment_count'],
                                    'unit' => $optionalPreview['installment_count'] === 1 ? __('instalment') : __('instalments'),
                                    'yearly' => \App\Support\Money::format($optionalPreview['yearly_total_paise']),
                                ]) }}
                            @elseif ($optionalPreview['yearly_total_paise'] !== null)
                                {{ __('Class default: :yearly yearly total across :count :unit.', [
                                    'yearly' => \App\Support\Money::format($optionalPreview['yearly_total_paise']),
                                    'count' => $optionalPreview['installment_count'],
                                    'unit' => $optionalPreview['installment_count'] === 1 ? __('instalment') : __('instalments'),
                                ]) }}
                            @endif
                        </div>
                    @endif
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="filled" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" :loading="true" data-test="save-optional-head-button">
                        {{ __('Save optional head') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
