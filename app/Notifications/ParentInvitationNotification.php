<?php

namespace App\Notifications;

use App\Models\Invitation;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;
use SensitiveParameter;

class ParentInvitationNotification extends Notification implements ShouldBeEncrypted, ShouldQueueAfterCommit
{
    use Queueable;

    public string $schoolName;

    public CarbonInterface $expiresAt;

    /**
     * Create a new parent portal invitation notification instance.
     */
    public function __construct(
        School $school,
        Invitation $invitation,
        #[SensitiveParameter] public string $rawToken,
        public readonly ?string $invitationId = null,
        public readonly ?string $tokenHash = null,
    ) {
        $this->schoolName = $school->name;
        $this->expiresAt = $invitation->expires_at ?? now()->addDays((int) config('invitations.expiry_days', 7));
    }

    /**
     * Skip delivery on queued retries if the invitation was rotated, revoked, accepted, or expired.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($this->invitationId === null || $this->tokenHash === null) {
            return true;
        }

        return Invitation::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->whereKey($this->invitationId)
            ->where('token_hash', $this->tokenHash)
            ->pending()
            ->exists();
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Build the mail representation containing only minimal invitation details.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $acceptUrl = Route::has('invitations.show')
            ? route('invitations.show', ['token' => $this->rawToken])
            : url('/invitations/'.$this->rawToken);

        return (new MailMessage)
            ->subject(__('Parent portal invitation for :school', ['school' => $this->schoolName]))
            ->line(__(':school has invited you to activate your parent portal account.', [
                'school' => $this->schoolName,
            ]))
            ->action(__('Accept invitation'), $acceptUrl)
            ->line(__('This invitation expires on :date.', [
                'date' => $this->expiresAt->format('d M Y, g:i A T'),
            ]));
    }
}
