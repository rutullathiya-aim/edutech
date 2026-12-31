<div>
    <flux:modal
        name="remove-primary-guardian-modal"
        wire:model="showModal"
        class="w-full max-w-md"
        data-test="remove-primary-guardian-modal"
    >
        @if ($showModal)
            <form wire:key="remove-primary-{{ $removingId ?? 'none' }}" wire:submit="confirm" novalidate class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Choose a new primary guardian') }}</flux:heading>
                    <flux:subheading>{{ __('Select which remaining guardian (with a mobile number) should become the primary contact before removing this link.') }}</flux:subheading>
                </div>

                @if ($removalWarning !== null)
                    <flux:callout variant="warning" icon="exclamation-triangle" data-test="detach-primary-portal-warning">
                        <flux:callout.text>{{ $removalWarning }}</flux:callout.text>
                    </flux:callout>
                @endif

                <flux:select
                    wire:model="replacementPrimaryGuardianId"
                    :label="__('New primary guardian')"
                    required
                    data-test="replacement-primary-guardian-select"
                >
                    <flux:select.option value="">{{ __('Select guardian') }}</flux:select.option>
                    @foreach ($this->links as $candidateLink)
                        @if ($candidateLink->guardian_id !== $removingId && $candidateLink->guardian->mobile !== null)
                            <flux:select.option :value="$candidateLink->guardian_id" wire:key="remove-primary-candidate-{{ $candidateLink->guardian_id }}">
                                {{ $candidateLink->guardian->name }} ({{ $candidateLink->guardian->mobile }})
                            </flux:select.option>
                        @endif
                    @endforeach
                </flux:select>

                <flux:error name="new_primary_guardian_id" />
                <flux:error name="guardian_id" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost" wire:loading.attr="disabled" wire:target="confirm">
                            {{ __('Cancel') }}
                        </flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger" :loading="true" data-test="confirm-remove-primary-button">
                        {{ __('Replace primary and remove') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
