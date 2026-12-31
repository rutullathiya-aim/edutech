<div>
    <flux:modal name="class-form-modal" wire:model="showFormModal" class="w-full max-w-lg" data-test="class-form-modal">
        @if ($showFormModal)
            @php($isEditing = $editingId !== null)

            <form
                wire:key="class-form-{{ $editingId ?? 'create' }}-{{ $editingVersion ?? 'new' }}"
                wire:submit="save"
                novalidate
                class="space-y-6"
                x-data="{
                    isEditing: @js($isEditing),
                    wasActive: @js($editingWasActive),
                    inactiveStatus: @js(\App\Enums\SchoolClassStatus::Inactive->value),
                    get willInactivate() {
                        return this.isEditing && this.wasActive && $wire.form.status === this.inactiveStatus;
                    },
                }"
            >
                <div>
                    <flux:heading size="lg">{{ $isEditing ? __('Edit class') : __('Add class') }}</flux:heading>
                    <flux:subheading>{{ __('Class names must be unique per school. Use a short name for display in timetables and reports.') }}</flux:subheading>
                </div>

                <div class="space-y-5">
                    <div>
                        <flux:input
                            wire:model="form.name"
                            :label="__('Class name')"
                            type="text"
                            placeholder="Class 5"
                            maxlength="30"
                            :disabled="$isNameLocked"
                            required
                            :label:required="! $isNameLocked"
                            data-test="class-name-input"
                        />

                        @if ($isNameLocked)
                            <flux:text class="mt-2 text-xs" data-test="name-locked-hint">{{ __('Name is locked because sections or fee structure lines already exist for this class.') }}</flux:text>
                        @endif
                    </div>

                    <flux:input wire:model="form.short_name" :label="__('Short name (optional)')" type="text" placeholder="5" maxlength="10" data-test="class-short-name-input" />

                    <div>
                        <flux:input
                            wire:model="form.sort_order"
                            :label="$isEditing ? __('Sort order') : __('Sort order (optional)')"
                            type="number"
                            :min="\App\Models\SchoolClass::MIN_SORT_ORDER"
                            :max="\App\Models\SchoolClass::MAX_SORT_ORDER"
                            step="1"
                            :placeholder="$isEditing ? '1' : __('Auto-assign next order')"
                            :required="$isEditing"
                            :label:required="$isEditing"
                            data-test="class-sort-order-input"
                        />

                        <flux:text class="mt-2 text-xs" data-test="sort-order-hint">
                            {{ $isEditing
                                ? __('Using an existing number automatically shifts other classes to keep the order unique.')
                                : __('Leave blank to add this class at the end, or enter a number to insert and shift existing classes.') }}
                        </flux:text>
                    </div>

                    @if ($isEditing)
                        <flux:select wire:model="form.status" :label="__('Status')" required label:required="true" data-test="class-status-select">
                            @foreach ($this->statusOptions as $statusOption)
                                <flux:select.option :value="$statusOption->value" wire:key="class-status-{{ $statusOption->value }}">{{ $statusOption->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        @if ($editingWasActive)
                            <div x-show="willInactivate" x-cloak data-test="inactivate-class-warning">
                                <flux:callout
                                    variant="warning"
                                    icon="exclamation-triangle"
                                    :heading="__('Marking :name as inactive prevents new assignments.', ['name' => $editingOriginalName])"
                                    :text="__('Existing sections and fee structure lines will remain intact, and you can mark this class active again anytime.')"
                                />
                            </div>
                        @endif
                    @endif
                </div>

                <flux:error name="form.school_class" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" :loading="true" data-test="save-class-button">
                        {{ $isEditing ? __('Update class') : __('Save class') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
