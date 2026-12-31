<div>
    <flux:modal name="reopen-academic-year-modal" wire:model="showModal" class="w-full max-w-lg" data-test="reopen-academic-year-modal">
        @if ($showModal)
            <form
                wire:key="reopen-academic-year-form-{{ $academicYearId ?? 'none' }}-{{ $version ?? 'new' }}"
                wire:submit="reopen"
                novalidate
                class="space-y-6"
            >
                <div>
                    <flux:heading size="lg">{{ __('Reopen :name', ['name' => $academicYearName]) }}</flux:heading>
                    <flux:subheading>{{ __('Its records can be changed again, such as a fee receipt or attendance missed before closing. It comes back as an open year, not the current one. Close it again when the corrections are done.') }}</flux:subheading>
                </div>

                <flux:textarea
                    wire:model="reason"
                    :label="__('Reason for reopening')"
                    :description="__('Kept in the activity log with your name.')"
                    rows="3"
                    required
                    data-test="reopen-reason-input"
                />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="reopen">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" type="submit" :loading="true" data-test="confirm-reopen-academic-year-button">
                        {{ __('Reopen year') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
