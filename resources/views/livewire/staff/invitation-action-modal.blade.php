<div>
    <flux:modal name="invitation-action-modal" wire:model="showInvitationModal" class="w-full max-w-md" data-test="invitation-action-modal">
        @if ($showInvitationModal && $confirmingInvitationId !== null)
            @php($isResendConfirmation = $confirmingInvitationAction === \App\Livewire\Staff\InvitationActionModal::ACTION_RESEND)
            <div class="space-y-6">
                <div>
                    @if ($isResendConfirmation)
                        <flux:heading size="lg">{{ __('Resend the invitation to :name?', ['name' => $confirmingInvitationName]) }}</flux:heading>
                        <flux:subheading>{{ __('A new invitation email goes to :email with a fresh link, valid for :days days. The link in any earlier email will stop working.', ['email' => $confirmingInvitationEmail, 'days' => (int) config('invitations.expiry_days', 7)]) }}</flux:subheading>
                    @else
                        <flux:heading size="lg">{{ __('Revoke the invitation for :name?', ['name' => $confirmingInvitationName]) }}</flux:heading>
                        <flux:subheading>{{ __('The invitation link will stop working, so they can no longer join this school with it. You can invite them again later.') }}</flux:subheading>
                    @endif
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="filled" wire:loading.attr="disabled" wire:target="resendInvitation,revokeInvitation">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    @if ($isResendConfirmation)
                        <flux:button
                            type="button"
                            variant="primary"
                            icon="paper-airplane"
                            wire:click="resendInvitation({{ \Illuminate\Support\Js::from($confirmingInvitationId) }})"
                            :loading="true"
                            data-test="confirm-resend-invitation-button"
                        >
                            {{ __('Resend invitation') }}
                        </flux:button>
                    @else
                        <flux:button
                            type="button"
                            variant="danger"
                            wire:click="revokeInvitation({{ \Illuminate\Support\Js::from($confirmingInvitationId) }})"
                            :loading="true"
                            data-test="confirm-revoke-invitation-button"
                        >
                            {{ __('Revoke invitation') }}
                        </flux:button>
                    @endif
                </div>
            </div>
        @endif
    </flux:modal>
</div>
