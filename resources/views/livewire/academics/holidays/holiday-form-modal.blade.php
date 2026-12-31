<div>
    <flux:modal name="holiday-form-modal" wire:model="showFormModal" class="w-full max-w-lg" data-test="holiday-form-modal">
        @if ($showFormModal)
            @php($isEditing = $editingId !== null)

            <form wire:key="holiday-form-{{ $editingId ?? 'create' }}-{{ $editingVersion ?? 'new' }}" wire:submit="save" novalidate class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ $isEditing ? __('Edit holiday') : __('Add holiday') }}</flux:heading>
                    <flux:subheading>{{ __('Configure the holiday under :year.', ['year' => $academicYearName ?? '']) }}</flux:subheading>
                </div>

                <div class="flex flex-col gap-4">
                    <flux:input
                        wire:model="form.name"
                        :label="__('Holiday name')"
                        type="text"
                        maxlength="100"
                        :placeholder="__('For example, Independence Day or Summer Vacation')"
                        required
                        data-test="holiday-name-input"
                    />

                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-date-picker
                            wire:model="form.starts_on"
                            :label="__('From date')"
                            :min="$academicYearStartsOn"
                            :max="$academicYearEndsOn"
                            required
                            data-test="holiday-starts-on-input"
                        />

                        <x-date-picker
                            wire:model="form.ends_on"
                            :label="__('To date (optional)')"
                            :min="$academicYearStartsOn"
                            :max="$academicYearEndsOn"
                            data-test="holiday-ends-on-input"
                        />
                    </div>

                    <flux:select wire:model="form.type" :label="__('Type')" required data-test="holiday-type-select">
                        @foreach ($this->typeOptions as $typeOption)
                            <flux:select.option :value="$typeOption->value" wire:key="holiday-form-type-{{ $typeOption->value }}">
                                {{ $typeOption->label() }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <flux:error name="form.academic_year_id" />
                <flux:error name="form.holiday" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" :loading="true" data-test="save-holiday-button">
                        {{ $isEditing ? __('Update holiday') : __('Save holiday') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
