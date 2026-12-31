<div>
    <flux:modal name="subject-form-modal" wire:model="showFormModal" class="w-full max-w-lg" data-test="subject-form-modal">
        @if ($showFormModal)
            @php($isEditing = $editingId !== null)

            <form
                wire:key="subject-form-{{ $editingId ?? 'create' }}-{{ $editingVersion ?? 'new' }}"
                wire:submit="save"
                novalidate
                class="space-y-6"
                x-data="{
                    isEditing: @js($isEditing),
                    wasActive: @js($editingWasActive),
                    inactiveStatus: @js(\App\Enums\SubjectStatus::Inactive->value),
                    get willInactivate() {
                        return this.isEditing && this.wasActive && $wire.form.status === this.inactiveStatus;
                    },
                }"
            >
                <div>
                    <flux:heading size="lg">{{ $isEditing ? __('Edit subject') : __('Add subject') }}</flux:heading>
                    <flux:subheading>{{ __('Subject names and optional codes must be unique per school.') }}</flux:subheading>
                </div>

                <div class="flex flex-col gap-4">
                    <flux:input
                        wire:model="form.name"
                        :label="__('Subject name')"
                        type="text"
                        maxlength="60"
                        placeholder="Mathematics"
                        required
                        data-test="subject-name-input"
                    />

                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:input
                            wire:model="form.code"
                            :label="__('Subject code (optional)')"
                            type="text"
                            maxlength="20"
                            placeholder="041"
                            data-test="subject-code-input"
                        />

                        <flux:select wire:model="form.kind" :label="__('Category')" required data-test="subject-kind-select">
                            @foreach ($this->subjectKinds as $subjectKind)
                                <flux:select.option :value="$subjectKind->value" wire:key="subject-kind-{{ $subjectKind->value }}">
                                    {{ $subjectKind->label() }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>

                    @if ($isEditing)
                        <flux:select wire:model="form.status" :label="__('Status')" required data-test="subject-status-select">
                            @foreach ($this->statusOptions as $statusOption)
                                <flux:select.option :value="$statusOption->value" wire:key="subject-status-{{ $statusOption->value }}">
                                    {{ $statusOption->label() }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>

                        @if ($editingWasActive)
                            <div x-show="willInactivate" x-cloak data-test="inactivate-subject-warning">
                                <flux:callout
                                    variant="warning"
                                    icon="exclamation-triangle"
                                    :heading="__('Marking :name as inactive prevents using it in active setup.', ['name' => $editingOriginalName])"
                                    :text="__('Existing records will remain intact, and you can mark this subject active again anytime.')"
                                />
                            </div>
                        @endif
                    @endif
                </div>

                <flux:error name="form.subject" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" :loading="true" data-test="save-subject-button">
                        {{ $isEditing ? __('Update subject') : __('Save subject') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
