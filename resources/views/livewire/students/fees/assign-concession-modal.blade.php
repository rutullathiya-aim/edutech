<div>
    <flux:modal name="assign-concession-modal" wire:model="showModal" class="w-full max-w-md" data-test="assign-concession-modal">
        @if ($showModal)
            <form wire:submit="save" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Assign concession') }}</flux:heading>
                    <flux:subheading>{{ __('Apply a school concession rule to this enrollment year.') }}</flux:subheading>
                </div>

                <div class="space-y-4">
                    <flux:select wire:model="concessionTypeId" :label="__('Concession type')" required data-test="assign-concession-select">
                        <flux:select.option value="">{{ __('Select concession...') }}</flux:select.option>
                        @foreach ($this->availableConcessionTypes as $typeOption)
                            <flux:select.option :value="$typeOption->id" wire:key="concession-type-{{ $typeOption->id }}">
                                {{ $typeOption->name }} ({{ $typeOption->formattedValue() }})
                            </flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input
                        type="text"
                        wire:model="reason"
                        :label="__('Approval reason')"
                        maxlength="150"
                        required
                        :placeholder="__('Sibling enrolled in Class 5 / Principal approval #42')"
                        data-test="assign-concession-reason-input"
                    />
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="filled" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" :loading="true" data-test="save-assign-concession-button">
                        {{ __('Assign concession') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
