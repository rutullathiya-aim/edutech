<div>
    <flux:modal name="installment-form-modal" wire:model="showFormModal" class="w-full max-w-lg" data-test="installment-form-modal">
        @if ($showFormModal)
            @php($isEditing = $editingId !== null)

            <form novalidate wire:key="installment-form-{{ $editingId ?? 'create' }}-{{ $editingVersion ?? 'new' }}" wire:submit="save" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ $isEditing ? __('Edit instalment') : __('Add instalment') }}</flux:heading>
                    <flux:subheading>{{ __('Due dates in :year must increase strictly in sort order.', ['year' => $academicYearName ?? '']) }}</flux:subheading>
                </div>

                @if ($scheduleLocked)
                    <flux:callout
                        variant="warning"
                        icon="lock-closed"
                        :heading="__('Schedule locked')"
                        :text="__('Due date and sort order cannot be edited after student fee charges have been generated.')"
                        data-test="installment-schedule-locked-notice"
                    />
                @endif

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <flux:input wire:model="form.name" :label="__('Name')" type="text" maxlength="60" :placeholder="__('Q1 Apr–Jun')" required data-test="installment-name-input" />
                    </div>

                    <x-date-picker
                        wire:model="form.due_date"
                        :label="__('Due date')"
                        :min="$academicYearStartsOn"
                        :max="$academicYearEndsOn"
                        :disabled="$scheduleLocked"
                        required
                        data-test="installment-due-date-input"
                    />

                    <flux:input wire:model="form.sort_order" :label="__('Sort order')" type="number" min="1" max="65535" :disabled="$scheduleLocked" required data-test="installment-sort-input" />

                    <flux:input wire:model="form.grace_days" :label="__('Grace days')" type="number" min="0" max="365" data-test="installment-grace-input" />

                    <flux:input wire:model="form.late_fee" :label="__('Late fee (₹)')" type="text" inputmode="decimal" data-test="installment-late-fee-input" />

                    <flux:select wire:model.live="form.late_fee_mode" :label="__('Late fee is charged')" data-test="installment-late-fee-mode-select">
                        @foreach (\App\Enums\LateFeeMode::cases() as $lateFeeModeOption)
                            <flux:select.option :value="$lateFeeModeOption->value" wire:key="late-fee-mode-{{ $lateFeeModeOption->value }}">{{ $lateFeeModeOption->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    @if ($form->late_fee_mode !== \App\Enums\LateFeeMode::Flat->value)
                        <flux:input
                            wire:model="form.late_fee_cap"
                            :label="__('Most late fee per instalment (₹)')"
                            :description="__('Leave empty for no limit.')"
                            type="text"
                            inputmode="decimal"
                            data-test="installment-late-fee-cap-input"
                        />
                    @endif

                    <flux:text size="sm" class="sm:col-span-2">
                        {{ __('No late fee is charged during the grace days after the due date. Per-day and per-month late fees count from the end of the grace days.') }}
                    </flux:text>
                </div>

                <flux:error name="form.fee_installment" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" :loading="true" data-test="save-installment-button">
                        {{ $isEditing ? __('Update instalment') : __('Save instalment') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
