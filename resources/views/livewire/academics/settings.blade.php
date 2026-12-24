<div class="flex flex-col gap-6">
    <flux:heading class="!text-xl">{{ __('Settings') }}</flux:heading>

    <flux:card class="space-y-5">
        <div class="space-y-1">
            <flux:heading size="lg">{{ __('Attendance settings') }}</flux:heading>
            <flux:text>
                {{ __('Configure weekly off days and calendar settings for :school.', ['school' => $this->school->name]) }}
            </flux:text>
        </div>

        <form
            wire:submit="save"
            x-data="{
                saving: false,
                _unsub: null,
                init() {
                    this._unsub = $wire.intercept('save', ({ action, onFinish }) => {
                        if (this.saving) {
                            action.cancel();
                            return;
                        }
                        this.saving = true;
                        onFinish(() => {
                            this.saving = false;
                        });
                    });
                },
                destroy() {
                    this._unsub?.();
                },
            }"
            class="flex flex-col gap-6"
        >
            <flux:field>
                <flux:checkbox.group variant="cards" class="flex-wrap [&>ui-checkbox]:flex-none [&>ui-checkbox]:min-w-full sm:[&>ui-checkbox]:min-w-0">
                    @foreach ($this->weekdayOptions as $dayNumber => $label)
                        <flux:checkbox
                            wire:key="weekday-{{ $dayNumber }}"
                            wire:model="weeklyOffMap.{{ $dayNumber }}"
                            :label="$label"
                            data-test="weekly-off-day-{{ $dayNumber }}"
                        />
                    @endforeach
                </flux:checkbox.group>

                <flux:error name="weekly_off_days" />
            </flux:field>

            <div class="flex items-center justify-end gap-3">
                <flux:button
                    type="submit"
                    variant="primary"
                    wire:loading.attr="disabled"
                    wire:target="save"
                    x-bind:disabled="saving"
                    data-test="save-weekly-off-days"
                >
                    {{ __('Save settings') }}
                </flux:button>
            </div>
        </form>
    </flux:card>
</div>
