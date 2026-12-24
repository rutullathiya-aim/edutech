<div>
    <flux:modal name="academic-year-form-modal" wire:model="showFormModal" class="w-full max-w-lg" data-test="academic-year-form-modal">
        @if ($showFormModal)
            @php($isEditing = $editingId !== null)

            {{-- Status warnings, the close confirmation, and undoing unsaved edits on close all switch client-side, without a request. --}}
            <form
                wire:key="academic-year-form-{{ $editingId ?? 'create' }}-{{ $editingVersion ?? 'new' }}"
                wire:submit="save"
                class="space-y-6"
                x-data="{
                    isEditing: @js($isEditing),
                    wasCurrent: @js($editingWasCurrent),
                    originalName: @js($editingOriginalName),
                    originalStartsOn: @js($editingOriginalStartsOn),
                    originalEndsOn: @js($editingOriginalEndsOn),
                    currentStatus: @js(\App\Enums\AcademicYearStatus::Current->value),
                    closedStatus: @js(\App\Enums\AcademicYearStatus::Closed->value),
                    today: @js($this->schoolTodayDate),
                    endedWarningTemplate: @js(__('This academic year ended on :date. Confirm only if you intentionally want a past year selected by default.', ['date' => '__DATE__'])),
                    discardedEdits: false,
                    init() {
                        $wire.$watch('form.status', (status) => this.statusChanged(status));
                    },
                    get isClosing() {
                        return this.isEditing && $wire.form.status === this.closedStatus;
                    },
                    get willSwitchCurrent() {
                        return $wire.form.status === this.currentStatus && (! this.isEditing || ! this.wasCurrent);
                    },
                    get confirmationMatches() {
                        return String($wire.form.close_confirmation ?? '').trim() === this.originalName;
                    },
                    get endedOn() {
                        const endsOn = String($wire.form.ends_on ?? '');

                        if ($wire.form.status !== this.currentStatus || ! /^\d{4}-\d{2}-\d{2}$/.test(endsOn) || endsOn >= this.today) {
                            return null;
                        }

                        const [year, month, day] = endsOn.split('-');

                        return `${day}/${month}/${year}`;
                    },
                    statusChanged(status) {
                        if (status !== this.closedStatus) {
                            $wire.form.close_confirmation = '';
                            this.discardedEdits = false;

                            return;
                        }

                        if (! this.isEditing) {
                            return;
                        }

                        this.discardedEdits = $wire.form.name !== this.originalName
                            || $wire.form.starts_on !== this.originalStartsOn
                            || $wire.form.ends_on !== this.originalEndsOn;

                        $wire.form.name = this.originalName;
                        $wire.form.starts_on = this.originalStartsOn;
                        $wire.form.ends_on = this.originalEndsOn;
                    },
                }"
            >
                <div>
                    <flux:heading size="lg">{{ $isEditing ? __('Edit academic year') : __('Add academic year') }}</flux:heading>
                    <flux:subheading>{{ __('Use the YYYY-YY format (for example, 2027-28). Dates cannot overlap an existing year.') }}</flux:subheading>
                </div>

                <div class="flex flex-col gap-4">
                    <div>
                        <flux:input
                            wire:model="form.name"
                            :label="__('Academic year name')"
                            type="text"
                            placeholder="2027-28"
                            :disabled="$isNameLocked"
                            x-bind:disabled="$wire.isNameLocked || isClosing"
                            required
                            data-test="academic-year-name-input"
                        />

                        @if ($isNameLocked)
                            <flux:text class="mt-2 text-xs" data-test="name-locked-hint">{{ __('Name is locked because records already exist in this academic year.') }}</flux:text>
                        @endif
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-date-picker wire:model="form.starts_on" :label="__('Start date')" disabled-expr="isClosing" required data-test="academic-year-starts-on-input" />
                        <x-date-picker wire:model="form.ends_on" :label="__('End date')" disabled-expr="isClosing" required data-test="academic-year-ends-on-input" />
                    </div>

                    <flux:select wire:model="form.status" :label="__('Status')" required data-test="academic-year-status-select">
                        @foreach ($this->statusOptions as $statusOption)
                            <flux:select.option :value="$statusOption->value" wire:key="academic-year-status-{{ $statusOption->value }}">{{ $statusOption->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <div x-show="willSwitchCurrent" x-cloak data-test="current-year-warning">
                        <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('This changes the default academic year across the dashboard, students, attendance, fee setup, and reports.')" />
                    </div>

                    <div x-show="endedOn !== null" x-cloak data-test="ended-year-warning">
                        <flux:callout variant="warning" icon="exclamation-triangle">
                            <flux:callout.heading>
                                <span x-text="endedWarningTemplate.replace('__DATE__', endedOn ?? '')"></span>
                            </flux:callout.heading>
                        </flux:callout>
                    </div>

                    @if ($isEditing)
                        <div x-show="isClosing" x-cloak class="flex flex-col gap-4" data-test="close-year-section">
                            <div x-show="discardedEdits" data-test="close-discarded-edits-hint">
                                <flux:callout variant="info" icon="information-circle" :heading="__('Unsaved name or date edits were reset so closing only changes the year status.')" />
                            </div>

                            <flux:callout
                                variant="danger"
                                icon="exclamation-triangle"
                                data-test="close-year-warning"
                                :heading="__('Closing :name is permanent and makes this academic year read-only.', ['name' => $editingOriginalName])"
                                :text="$editingWasCurrent
                                    ? __('Because this is the current academic year, closing it will leave the school with no current academic year until another one is marked current.')
                                    : __('Once closed, this academic year cannot be reopened or edited.')"
                            />

                            <flux:input
                                wire:model="form.close_confirmation"
                                :label="__('Type :name to confirm closing', ['name' => $editingOriginalName])"
                                :placeholder="$editingOriginalName"
                                type="text"
                                autocomplete="off"
                                x-bind:required="isClosing"
                                data-test="close-confirmation-input"
                            />
                        </div>
                    @endif
                </div>

                <flux:error name="form.academic_year" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button x-show="! isClosing" variant="primary" type="submit" :loading="true" data-test="save-academic-year-button">
                        {{ $isEditing ? __('Update academic year') : __('Save academic year') }}
                    </flux:button>

                    @if ($isEditing)
                        <flux:button
                            x-show="isClosing"
                            x-cloak
                            variant="danger"
                            type="submit"
                            x-bind:disabled="! confirmationMatches"
                            :loading="true"
                            data-test="close-academic-year-button"
                        >
                            {{ __('Close academic year') }}
                        </flux:button>
                    @endif
                </div>
            </form>
        @endif
    </flux:modal>
</div>
