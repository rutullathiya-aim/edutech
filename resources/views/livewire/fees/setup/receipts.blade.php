<div class="flex flex-col gap-5">
    <flux:heading class="text-xl">{{ __('Receipts') }}</flux:heading>

    <flux:card class="space-y-5" data-test="receipt-prefix-card">
        <div class="space-y-1">
            <flux:heading size="lg">{{ __('Receipt numbering prefix') }}</flux:heading>
            <flux:text>
                {{ __('Prefix shown before academic year and serial number on future receipts (e.g. SPS/2026-27/0001). Previously issued receipts keep their stored number.') }}
            </flux:text>
        </div>

        <form novalidate wire:submit="save" class="flex flex-wrap items-end gap-3">
            <div class="w-48">
                <flux:input
                    wire:model="receipt_prefix"
                    :label="__('Receipt prefix')"
                    type="text"
                    maxlength="10"
                    placeholder="REC"
                    required
                    data-test="receipt-prefix-input"
                />
            </div>

            <flux:button type="submit" variant="primary" :loading="true" data-test="save-receipt-prefix-button">
                {{ __('Save prefix') }}
            </flux:button>
        </form>
    </flux:card>
</div>
