<div>
    <flux:modal name="refund-modal" wire:model="showModal" class="w-full max-w-2xl" data-test="refund-modal">
        @if ($showModal)
            <form wire:submit="save" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Record a refund') }}</flux:heading>
                    <flux:subheading>{{ __('Pay money back against charges this student paid, such as a caution deposit at TC time. The charges stay paid; the refund is shown beside them.') }}</flux:subheading>
                </div>

                @error('amounts')
                    <flux:callout variant="danger" icon="exclamation-triangle" :heading="$message" data-test="refund-error-banner" />
                @enderror

                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Fee head') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Can refund') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Refund (₹)') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->refundableCharges as $charge)
                            <flux:table.row :key="'refund-charge-'.$charge->id" data-test="refund-charge-row-{{ $charge->id }}">
                                <flux:table.cell variant="strong">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span>{{ $charge->feeHead->name }}</span>
                                        @if ($charge->feeHead->is_refundable)
                                            <flux:badge size="sm" color="green">{{ __('Refundable deposit') }}</flux:badge>
                                        @endif
                                    </div>
                                    <div class="text-xs font-normal text-zinc-500">
                                        {{ $charge->installment?->name ?? $charge->kind->label() }}
                                        @if ($charge->refunded_paise > 0)
                                            · {{ __(':amount refunded earlier', ['amount' => \App\Support\Money::format($charge->refunded_paise)]) }}
                                        @endif
                                    </div>
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <flux:button size="xs" variant="ghost" wire:click="refundInFull({{ \Illuminate\Support\Js::from($charge->id) }})" data-test="refund-in-full-{{ $charge->id }}">
                                        {{ \App\Support\Money::format($charge->refundablePaise()) }}
                                    </flux:button>
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <div class="ms-auto w-36">
                                        <flux:input
                                            type="text"
                                            inputmode="decimal"
                                            wire:model="amounts.{{ $charge->id }}"
                                            :aria-label="__('Refund against :head', ['head' => $charge->feeHead->name])"
                                            class="text-right"
                                            data-test="refund-amount-input-{{ $charge->id }}"
                                        />
                                        <flux:error name="amounts.{{ $charge->id }}" />
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>

                <div class="grid gap-4 sm:grid-cols-2">
                    <x-date-picker wire:model="refundedOn" :label="__('Refund date')" required data-test="refund-date-input" />

                    <flux:select wire:model.live="paymentMode" :label="__('Paid back by')" required data-test="refund-mode-select">
                        @foreach (\App\Enums\PaymentMode::cases() as $modeOption)
                            <flux:select.option :value="$modeOption->value" wire:key="refund-mode-{{ $modeOption->value }}">{{ $modeOption->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    @if ($this->selectedPaymentMode->requiresReference())
                        <flux:input type="text" wire:model="reference" :label="$this->selectedPaymentMode->referenceLabel()" maxlength="100" data-test="refund-reference-input" />
                    @endif

                    <div class="sm:col-span-2">
                        <flux:input type="text" wire:model="reason" :label="__('Reason')" maxlength="255" required :placeholder="__('Caution deposit returned on leaving')" data-test="refund-reason-input" />
                    </div>
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="filled" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" :loading="true" data-test="save-refund-button">
                        {{ __('Record refund') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
