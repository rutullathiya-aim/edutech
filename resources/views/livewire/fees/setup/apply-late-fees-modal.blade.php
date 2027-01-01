<div>
    <flux:modal name="apply-late-fees-modal" wire:model="showModal" class="w-full max-w-lg" data-test="apply-late-fees-modal">
        @if ($showModal)
            @php($preview = $this->preview)
            @php($result = $preview['result'])

            <form novalidate wire:submit="confirm" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Apply overdue late fees') }}</flux:heading>
                    <flux:subheading>
                        {{ __('Adds one-time late fee charges to students with unpaid overdue instalments past their grace period. Safe to re-run without duplicating fines.') }}
                    </flux:subheading>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <flux:select wire:model.live="feeHeadId" :label="__('Late fee head')" required data-test="late-fee-head-select">
                            <flux:select.option value="">{{ __('Select fee head...') }}</flux:select.option>
                            @foreach ($this->activeFeeHeads as $headOption)
                                <flux:select.option :value="$headOption->id" wire:key="late-fee-head-{{ $headOption->id }}">{{ $headOption->name }} ({{ $headOption->code }})</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>

                    <flux:select wire:model.live="installmentId" :label="__('Instalment')" data-test="late-fee-installment-select">
                        <flux:select.option value="">{{ __('All overdue instalments') }}</flux:select.option>
                        @foreach ($this->lateFeeInstallments as $installmentOption)
                            <flux:select.option :value="$installmentOption->id" wire:key="late-fee-installment-{{ $installmentOption->id }}">
                                {{ $installmentOption->name }} ({{ \App\Support\Money::format($installmentOption->late_fee_paise) }})
                            </flux:select.option>
                        @endforeach
                    </flux:select>

                    <div>
                        <x-date-picker wire:model.live="asOfDate" :label="__('As of date')" required data-test="late-fee-as-of-input" />
                        <flux:error :message="$preview['errors']['asOfDate'] ?? null" data-test="late-fee-as-of-error" />
                    </div>
                </div>

                <div class="rounded-lg border border-zinc-200 p-4 text-sm dark:border-zinc-700" data-test="late-fee-preview-summary">
                    <dl class="grid grid-cols-2 gap-2">
                        <dt class="text-zinc-500">{{ __('Late fees to apply') }}</dt>
                        <dd class="text-right font-semibold" data-test="late-fee-preview-count">{{ $result?->chargesCreated ?? 0 }}</dd>

                        <dt class="text-zinc-500">{{ __('Unpaid late fees to raise') }}</dt>
                        <dd class="text-right font-semibold" data-test="late-fee-preview-raised">{{ $result?->chargesUpdated ?? 0 }}</dd>

                        <dt class="text-zinc-500">{{ __('Students affected') }}</dt>
                        <dd class="text-right font-semibold">{{ $result?->studentsAffected ?? 0 }}</dd>

                        <dt class="text-zinc-500">{{ __('Already fined, paid or waived (skipped)') }}</dt>
                        <dd class="text-right">{{ $result?->skippedExistingCount ?? 0 }}</dd>

                        <dt class="border-t border-zinc-200 pt-2 font-semibold dark:border-zinc-700">{{ __('Total late fee amount') }}</dt>
                        <dd class="border-t border-zinc-200 pt-2 text-right font-semibold text-zinc-900 dark:border-zinc-700 dark:text-white" data-test="late-fee-preview-total">
                            {{ \App\Support\Money::format($result?->totalAmountPaise ?? 0) }}
                        </dd>
                    </dl>
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="confirm">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button
                        type="submit"
                        variant="primary"
                        :loading="true"
                        :disabled="! ($result?->hasChanges() ?? false)"
                        data-test="confirm-apply-late-fees-button"
                    >
                        {{ __('Apply late fees') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
