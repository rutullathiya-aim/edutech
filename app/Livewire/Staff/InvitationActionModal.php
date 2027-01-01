<?php

namespace App\Livewire\Staff;

use App\Actions\Staff\ResendInvitation;
use App\Actions\Staff\RevokeInvitation;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\User;
use App\Queries\StaffDirectoryQuery;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Resend and revoke confirmation for an open staff invitation, embedded by the staff directory.
 *
 * Runs as its own component so opening, cancelling and confirming render only the modal, never the
 * directory table. The directory opens it with the OPEN_RESEND_EVENT and OPEN_REVOKE_EVENT browser
 * events, and re-reads its rows on StaffFormModal::STAFF_CHANGED_EVENT.
 */
class InvitationActionModal extends Component
{
    /**
     * Browser event that opens the resend confirmation, with an `invitationId` parameter.
     */
    public const string OPEN_RESEND_EVENT = 'open-staff-invitation-resend';

    /**
     * Browser event that opens the revoke confirmation, with an `invitationId` parameter.
     */
    public const string OPEN_REVOKE_EVENT = 'open-staff-invitation-revoke';

    /** Invitation confirmation action: resend. */
    public const string ACTION_RESEND = 'resend';

    /** Invitation confirmation action: revoke. */
    public const string ACTION_REVOKE = 'revoke';

    /** Whether the confirmation is open. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showInvitationModal = false;

    /** The action being confirmed, ACTION_RESEND or ACTION_REVOKE; set by the server only. */
    #[Locked]
    public ?string $confirmingInvitationAction = null;

    /** Invitation the confirmation is about; set by the server only. */
    #[Locked]
    public ?string $confirmingInvitationId = null;

    /** Invitee name shown in the confirmation. */
    #[Locked]
    public string $confirmingInvitationName = '';

    /** Invitee email shown in the resend confirmation. */
    #[Locked]
    public string $confirmingInvitationEmail = '';

    /**
     * Re-authorize staff directory access on every Livewire request, like the host page.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Membership::class);
    }

    /**
     * Forget the confirmed invitation whenever the confirmation closes, however it was closed.
     */
    public function updatedShowInvitationModal(mixed $value): void
    {
        if ($value !== true || $this->confirmingInvitationId === null) {
            $this->closeInvitationModal();
        }
    }

    /**
     * Open the confirmation before resending an invitation, after the same checks the resend itself makes.
     */
    #[On(self::OPEN_RESEND_EVENT)]
    public function confirmResendInvitation(mixed $invitationId): void
    {
        $this->openInvitationConfirmation($invitationId, self::ACTION_RESEND);
    }

    /**
     * Open the confirmation before revoking an invitation, after the same checks the revoke itself makes.
     */
    #[On(self::OPEN_REVOKE_EVENT)]
    public function confirmRevokeInvitation(mixed $invitationId): void
    {
        $this->openInvitationConfirmation($invitationId, self::ACTION_REVOKE);
    }

    /**
     * Resend an open staff invitation (deliberately aborts 404 for cross-school or non-staff IDs).
     */
    public function resendInvitation(mixed $invitationId, ResendInvitation $resendInvitation): void
    {
        $this->closeInvitationModal();
        $authorized = $this->authorizeInvitationAction($invitationId, 'resend');

        if ($authorized === null) {
            $this->handleUnavailableInvitation();

            return;
        }

        [$invitation, $actor] = $authorized;

        try {
            $resendInvitation->handle($actor, $invitation);
        } catch (ValidationException $e) {
            $message = $e->validator->errors()->first();
            $this->dispatch(StaffFormModal::STAFF_CHANGED_EVENT);
            Flux::toast(variant: 'danger', text: $message !== '' ? $message : __('Unable to resend invitation.'));

            return;
        } catch (ModelNotFoundException) {
            $this->handleUnavailableInvitation();

            return;
        } catch (AuthorizationException $e) {
            $this->rethrowUnlessStaleInvitation($actor, $invitation, $e);

            return;
        }

        $this->dispatch(StaffFormModal::STAFF_CHANGED_EVENT);
        Flux::toast(variant: 'success', text: __('Invitation resent.'));
    }

    /**
     * Revoke an open staff invitation (deliberately aborts 404 for cross-school or non-staff IDs).
     */
    public function revokeInvitation(mixed $invitationId, RevokeInvitation $revokeInvitation): void
    {
        $this->closeInvitationModal();
        $authorized = $this->authorizeInvitationAction($invitationId, 'revoke');

        if ($authorized === null) {
            $this->handleUnavailableInvitation();

            return;
        }

        [$invitation, $actor] = $authorized;

        try {
            $revokeInvitation->handle($actor, $invitation);
        } catch (ModelNotFoundException) {
            $this->handleUnavailableInvitation();

            return;
        } catch (AuthorizationException $e) {
            $this->rethrowUnlessStaleInvitation($actor, $invitation, $e);

            return;
        }

        $this->dispatch(StaffFormModal::STAFF_CHANGED_EVENT);
        Flux::toast(variant: 'success', text: __('Invitation revoked.'));
    }

    /**
     * Render the resend and revoke confirmation.
     */
    public function render(): View
    {
        return view('livewire.staff.invitation-action-modal');
    }

    /**
     * Resolve and authorize a staff invitation, returning null when an authorized actor targets an already-closed invitation.
     *
     * @return array{0: Invitation, 1: User}|null
     *
     * @throws ModelNotFoundException<Invitation>
     * @throws AuthorizationException
     */
    private function authorizeInvitationAction(mixed $invitationId, string $ability): ?array
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        // Enforce StaffManage (403) before validating the ID format or running the scoped lookup (404).
        $this->authorize('manageAny', Invitation::class);

        $trimmedId = is_string($invitationId) ? trim($invitationId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        $invitation = app(StaffDirectoryQuery::class)->findInvitationOrFail(CurrentSchool::idOrFail(), $trimmedId);

        if ($this->isStaleAuthorizedInvitation($actor, $invitation)) {
            return null;
        }

        $this->authorize($ability, $invitation);

        return [$invitation, $actor];
    }

    /**
     * Determine whether an actor authorized to manage the invitation's role hit an already-accepted or revoked invitation.
     */
    private function isStaleAuthorizedInvitation(User $actor, Invitation $invitation): bool
    {
        if (! $invitation->isAccepted() && ! $invitation->isRevoked()) {
            return false;
        }

        $actorRole = $actor->staffRoleForSchool($invitation->school_id);

        return $actor->can('manageAny', Invitation::class)
            && $actorRole !== null
            && $actorRole->canManage($invitation->role);
    }

    /**
     * Convert a concurrent-race AuthorizationException into a toast when the invitation closed mid-request.
     *
     * @throws AuthorizationException
     */
    private function rethrowUnlessStaleInvitation(User $actor, Invitation $invitation, AuthorizationException $exception): void
    {
        $freshInvitation = $invitation->fresh();

        if (! $freshInvitation instanceof Invitation || $this->isStaleAuthorizedInvitation($actor, $freshInvitation)) {
            $this->handleUnavailableInvitation();

            return;
        }

        throw $exception;
    }

    /**
     * Authorize the invitation action, then open its confirmation with the invitee's details.
     */
    private function openInvitationConfirmation(mixed $invitationId, string $action): void
    {
        $authorized = $this->authorizeInvitationAction($invitationId, $action);

        if ($authorized === null) {
            $this->handleUnavailableInvitation();

            return;
        }

        [$invitation] = $authorized;

        $this->confirmingInvitationAction = $action;
        $this->confirmingInvitationId = $invitation->id;
        $this->confirmingInvitationName = $invitation->name;
        $this->confirmingInvitationEmail = $invitation->email ?? '';
        $this->showInvitationModal = true;
    }

    /**
     * Close the confirmation and forget which invitation it was about.
     */
    private function closeInvitationModal(): void
    {
        $this->showInvitationModal = false;
        $this->confirmingInvitationAction = null;
        $this->confirmingInvitationId = null;
        $this->confirmingInvitationName = '';
        $this->confirmingInvitationEmail = '';
    }

    /**
     * Ask the directory to re-read its rows and tell the user the invitation is no longer open or was deleted.
     */
    private function handleUnavailableInvitation(): void
    {
        $this->dispatch(StaffFormModal::STAFF_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: __('This invitation is no longer available.'));
    }
}
