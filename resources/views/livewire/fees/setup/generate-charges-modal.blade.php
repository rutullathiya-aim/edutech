<div>
    <flux:modal name="generate-charges-modal" wire:model="showModal" class="w-full max-w-lg" data-test="generate-charges-modal">
        @if ($showModal)
            @php($preview = $this->preview)
            @php($changeCount = $preview === null ? 0 : $preview->chargesCreated + $preview->chargesUpdated + $preview->chargesReinstated + $preview->chargesCancelled)

            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Generate & sync student fee charges') }}</flux:heading>
                    <flux:subheading>
                        {{ __('Academic year: :year. Creates missing charges and syncs unpaid charges; charges with payments recorded are never altered.', ['year' => $academicYearName ?? '—']) }}
                    </flux:subheading>
                </div>

                <flux:select wire:model.live="scope" :label="__('Scope')" data-test="generate-scope-select">
                    <flux:select.option value="all">{{ __('All classes in this academic year') }}</flux:select.option>
                    @if ($classId !== null)
                        <flux:select.option value="class">{{ __('Only :class', ['class' => $className]) }}</flux:select.option>
                    @endif
                </flux:select>

                <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700" data-test="generate-preview-summary">
                    @if ($preview === null || ($changeCount === 0 && $preview->chargesSkippedPaid === 0))
                        <flux:text>{{ __('Fee charges are already in sync for this selection.') }}</flux:text>
                    @else
                        <dl class="grid grid-cols-2 gap-2 text-sm">
                            <dt class="text-zinc-500">{{ __('New charges') }}</dt>
                            <dd class="text-right font-semibold" data-test="preview-created-count">{{ $preview->chargesCreated }}</dd>

                            <dt class="text-zinc-500">{{ __('Updated unpaid charges') }}</dt>
                            <dd class="text-right font-semibold" data-test="preview-updated-count">{{ $preview->chargesUpdated }}</dd>

                            <dt class="text-zinc-500">{{ __('Reinstated cancelled charges') }}</dt>
                            <dd class="text-right font-semibold" data-test="preview-reinstated-count">{{ $preview->chargesReinstated }}</dd>

                            <dt class="text-zinc-500">{{ __('Cancelled (no longer due)') }}</dt>
                            <dd class="text-right font-semibold" data-test="preview-cancelled-count">{{ $preview->chargesCancelled }}</dd>

                            @if ($preview->chargesSkippedPaid > 0)
                                <dt class="text-amber-700 dark:text-amber-400">{{ __('Skipped (paid charges untouched)') }}</dt>
                                <dd class="text-right font-semibold text-amber-700 dark:text-amber-400" data-test="preview-skipped-paid-count">{{ $preview->chargesSkippedPaid }}</dd>
                            @endif

                            <dt class="text-zinc-500">{{ __('Students affected') }}</dt>
                            <dd class="text-right font-semibold" data-test="preview-students-count">{{ $preview->studentsAffected }}</dd>

                            <dt class="text-zinc-500">{{ __('Gross amount (created/updated)') }}</dt>
                            <dd class="text-right">{{ \App\Support\Money::format($preview->grossAmountPaise) }}</dd>

                            <dt class="text-zinc-500">{{ __('Concessions') }}</dt>
                            <dd class="text-right">{{ \App\Support\Money::format($preview->concessionAmountPaise) }}</dd>

                            <dt class="border-t border-zinc-200 pt-2 font-semibold dark:border-zinc-700">{{ __('Net receivable (created/updated)') }}</dt>
                            <dd class="border-t border-zinc-200 pt-2 text-right font-semibold text-zinc-900 dark:border-zinc-700 dark:text-white" data-test="preview-net-total">
                                {{ \App\Support\Money::format($preview->netAmountPaise) }}
                            </dd>
                        </dl>
                    @endif
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="confirm">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button
                        type="button"
                        variant="primary"
                        wire:click="confirm"
                        :loading="true"
                        :disabled="$changeCount === 0"
                        data-test="confirm-generate-charges-button"
                    >
                        {{ __('Sync charges') }}
                    </flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>
