<div>
    <flux:modal name="concession-form-modal" wire:model="showFormModal" class="w-full max-w-lg" data-test="concession-form-modal">
        @if ($showFormModal)
            @php($isEditing = $editingId !== null)
            @php($isPercent = $form->isPercent())

            <form novalidate wire:key="concession-form-{{ $editingId ?? 'create' }}-{{ $editingVersion ?? 'new' }}" wire:submit="save" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ $isEditing ? __('Edit concession') : __('Add concession') }}</flux:heading>
                    <flux:subheading>{{ __('Define percentage discounts or fixed per-instalment waivers for specific fee heads.') }}</flux:subheading>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <flux:input wire:model="form.name" :label="__('Name')" type="text" maxlength="60" :placeholder="__('RTE Exemption')" required data-test="concession-name-input" />
                    </div>

                    <flux:select wire:model.live="form.kind" :label="__('Discount type')" required data-test="concession-kind-select">
                        @foreach (\App\Enums\ConcessionKind::cases() as $option)
                            <flux:select.option :value="$option->value" wire:key="concession-kind-{{ $option->value }}">{{ $option->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input
                        wire:model="form.value"
                        :label="$isPercent ? __('Percentage (%)') : __('Amount per instalment (₹)')"
                        type="text"
                        inputmode="decimal"
                        :placeholder="$isPercent ? '10' : '1500'"
                        required
                        data-test="concession-value-input"
                    />

                    <div class="sm:col-span-2">
                        <flux:checkbox.group wire:model="form.fee_head_ids" :label="__('Applies to fee heads')" required>
                            <div class="mt-1 grid gap-2 sm:grid-cols-2">
                                @foreach ($this->feeHeads as $headOption)
                                    <flux:checkbox
                                        :value="$headOption->id"
                                        :label="$headOption->name.' ('.$headOption->code.')'"
                                        wire:key="concession-head-{{ $headOption->id }}"
                                        :data-test="'concession-head-checkbox-'.$headOption->id"
                                    />
                                @endforeach
                            </div>
                        </flux:checkbox.group>
                    </div>

                    <div class="space-y-3 sm:col-span-2">
                        <flux:checkbox wire:model="form.is_active" :label="__('Active')" data-test="concession-active-checkbox" />
                    </div>
                </div>

                <flux:error name="form.concession_type" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" :loading="true" data-test="save-concession-button">
                        {{ $isEditing ? __('Update concession') : __('Save concession') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
