<?php

namespace App\Notifications;

use App\Models\Invitation;
use App\Models\Scopes\SchoolScope;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

class StaffInvitationNotification extends Notification implements ShouldBeEncrypted, ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60, 300];

    public int $timeout = 30;

    /**
     * Create a new staff invitation notification instance.
     */
    public function __construct(
        public readonly string $schoolName,
        public readonly string $inviterName,
        public readonly string $roleLabel,
        #[SensitiveParameter] public readonly string $rawToken,
        public readonly CarbonInterface $expiresAt,
        public readonly ?string $invitationId = null,
        public readonly ?string $tokenHash = null,
    ) {}

    /**
     * Skip delivery if, by the time the queued mail runs, the invitation was rotated, revoked, accepted,
     * or expired, or its school was suspended, lapsed out of trial, or deleted.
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
            ->whereHas('school', static function (Builder $query): void {
                $query->active();
            })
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
        $acceptUrl = route('invitations.show', ['token' => $this->rawToken]);

        return (new MailMessage)
            ->subject(__('You are invited to join :school', ['school' => $this->schoolName]))
            ->line(__(':inviter has invited you to join :school as :role.', [
                'inviter' => $this->inviterName,
                'school' => $this->schoolName,
                'role' => $this->roleLabel,
            ]))
            ->action(__('Accept invitation'), $acceptUrl)
            ->line(__('This invitation expires on :date.', [
                'date' => $this->expiresAt->toImmutable()->format('d M Y, g:i A T'),
            ]));
    }
}
