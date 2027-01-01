<div>
    <flux:modal name="fee-head-form-modal" wire:model="showFormModal" class="w-full max-w-lg" data-test="fee-head-form-modal">
        @if ($showFormModal)
            @php($isEditing = $editingId !== null)

            <form novalidate wire:key="fee-head-form-{{ $editingId ?? 'create' }}-{{ $editingVersion ?? 'new' }}" wire:submit="save" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ $isEditing ? __('Edit fee head') : __('Add fee head') }}</flux:heading>
                    <flux:subheading>{{ __('Define billing heads for the school fee structure.') }}</flux:subheading>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <flux:input wire:model="form.name" :label="__('Name')" type="text" maxlength="60" :placeholder="__('Tuition Fee')" required data-test="head-name-input" />
                    </div>

                    <flux:input wire:model="form.code" :label="__('Code')" type="text" maxlength="10" :placeholder="__('TUI')" required data-test="head-code-input" />

                    <flux:input wire:model="form.sort_order" :label="__('Sort order')" type="number" min="0" max="65535" required data-test="head-sort-input" />

                    <flux:select wire:model="form.category" :label="__('Kind of fee')" required data-test="head-category-select">
                        @foreach (\App\Enums\FeeHeadCategory::cases() as $option)
                            <flux:select.option :value="$option->value" wire:key="head-category-{{ $option->value }}">{{ $option->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model="form.applies_to" :label="__('Applies to')" required data-test="head-applies-to-select">
                        @foreach (\App\Enums\FeeHeadAppliesTo::cases() as $option)
                            <flux:select.option :value="$option->value" wire:key="head-applies-to-{{ $option->value }}">{{ $option->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:text size="sm" class="sm:col-span-2">
                        {{ __('Tuition fee heads count towards the tuition fee certificate parents use for income tax. The late fee head is used for late fees added at the fee counter. "New admissions only" heads are billed once, in a new student\'s first instalment.') }}
                    </flux:text>

                    <div class="sm:col-span-2 flex flex-wrap gap-6">
                        <flux:checkbox wire:model="form.is_optional" :label="__('Optional head (assigned per student)')" data-test="head-optional-checkbox" />
                        <flux:checkbox wire:model="form.is_refundable" :label="__('Refundable when the student leaves')" data-test="head-refundable-checkbox" />
                        <flux:checkbox wire:model="form.is_active" :label="__('Active')" data-test="head-active-checkbox" />
                    </div>
                </div>

                <flux:error name="form.fee_head" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" :loading="true" data-test="save-fee-head-button">
                        {{ $isEditing ? __('Update fee head') : __('Save fee head') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
