<?php

namespace App\Actions\Staff\Concerns;

use App\Actions\Invitations\Concerns\LogsInvitationActivity;
use App\Models\Invitation;
use App\Models\School;
use App\Models\User;
use App\Notifications\StaffInvitationNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use SensitiveParameter;

trait InteractsWithInvitationAuditAndMail
{
    use LogsInvitationActivity;

    /**
     * Enforce school-wide daily staff invitation create and outbound email caps using a single IST timestamp.
     *
     * Backed by the authoritative transactional `invitation_send_counters` table rather than
     * `activity_log` or scanning `invitations`, so disabling logs or bulk parent days never weaken or slow the cap.
     * Must be invoked while holding the school row lock so concurrent creates and resends cannot exceed the cap.
     *
     * @throws ValidationException
     */
    protected function ensureDailyStaffSendLimitNotReached(
        string $schoolId,
        string $errorKey,
        CarbonImmutable $now,
        bool $checkCreateLimit = false,
    ): void {
        $today = $now->toDateString();

        /** @var object{created_count: mixed, sent_count: mixed}|null $counter */
        $counter = DB::table('invitation_send_counters')
            ->select(['created_count', 'sent_count'])
            ->where('school_id', $schoolId)
            ->where('send_date', $today)
            ->where('channel', 'staff')
            ->lockForUpdate()
            ->first();

        if ($checkCreateLimit) {
            $dailyCreateLimit = (int) config('invitations.staff_daily_limit', config('invitations.daily_limit', 50));
            $createdTodayCount = (int) ($counter->created_count ?? 0);

            if ($createdTodayCount >= $dailyCreateLimit) {
                throw ValidationException::withMessages([
                    $errorKey => __('Daily invitation limit of :limit reached for this school.', ['limit' => $dailyCreateLimit]),
                ]);
            }
        }

        $dailySendLimit = (int) config('invitations.staff_daily_send_limit', 150);
        $sentTodayCount = (int) ($counter->sent_count ?? 0);

        if ($sentTodayCount >= $dailySendLimit) {
            throw ValidationException::withMessages([
                $errorKey => __('Daily outbound staff invitation email limit of :limit reached for this school.', ['limit' => $dailySendLimit]),
            ]);
        }
    }

    /**
     * Increment the school's authoritative daily staff invitation counters using the captured IST timestamp.
     */
    protected function recordDailyStaffSend(string $schoolId, CarbonImmutable $now, bool $isCreate = false): void
    {
        $today = $now->toDateString();

        DB::table('invitation_send_counters')->insertOrIgnore([
            'school_id' => $schoolId,
            'send_date' => $today,
            'channel' => 'staff',
            'created_count' => 0,
            'sent_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $query = DB::table('invitation_send_counters')
            ->where('school_id', $schoolId)
            ->where('send_date', $today)
            ->where('channel', 'staff');

        if ($isCreate) {
            $query->incrementEach([
                'created_count' => 1,
                'sent_count' => 1,
            ], ['updated_at' => $now]);

            return;
        }

        $query->increment('sent_count', 1, ['updated_at' => $now]);
    }

    /**
     * Enforce per-(school, recipient) and platform-wide daily caps to prevent email bombing via revoke+reinvite or multi-school abuse.
     *
     * @throws ValidationException
     */
    protected function ensureRecipientDailySendLimitNotReached(
        string $schoolId,
        string $normalizedEmail,
        CarbonImmutable $now,
        string $errorKey,
    ): void {
        [$schoolKey, $globalKey] = $this->recipientRateLimitKeys($schoolId, $normalizedEmail, $now);
        $perRecipientLimit = (int) config('invitations.per_recipient_daily_limit', 5);
        $platformRecipientLimit = (int) config('invitations.platform_recipient_daily_limit', 10);

        if (RateLimiter::tooManyAttempts($schoolKey, $perRecipientLimit)) {
            throw ValidationException::withMessages([
                $errorKey => __('Daily email limit of :limit reached for this recipient in this school.', ['limit' => $perRecipientLimit]),
            ]);
        }

        if (RateLimiter::tooManyAttempts($globalKey, $platformRecipientLimit)) {
            throw ValidationException::withMessages([
                $errorKey => __('Daily email limit reached for this recipient. Please try again tomorrow.'),
            ]);
        }
    }

    /**
     * Record a successful outbound staff invitation send against the per-(school, recipient) and platform-wide daily rate limiters.
     */
    protected function recordRecipientDailySend(string $schoolId, string $normalizedEmail, CarbonImmutable $now): void
    {
        [$schoolKey, $globalKey] = $this->recipientRateLimitKeys($schoolId, $normalizedEmail, $now);
        $secondsUntilTomorrow = max(60, (int) $now->diffInSeconds($now->addDay()->startOfDay()));

        RateLimiter::hit($schoolKey, $secondsUntilTomorrow);
        RateLimiter::hit($globalKey, $secondsUntilTomorrow);
    }

    /**
     * Build hashed daily rate-limiter keys for a normalized recipient email.
     *
     * @return array{0: string, 1: string}
     */
    private function recipientRateLimitKeys(string $schoolId, string $normalizedEmail, CarbonImmutable $now): array
    {
        $emailHash = hash('sha256', Str::lower(trim($normalizedEmail)));
        $today = $now->toDateString();

        return [
            "staff-invite-recipient:{$schoolId}:{$emailHash}:{$today}",
            "staff-invite-recipient-global:{$emailHash}:{$today}",
        ];
    }

    /**
     * Queue the encrypted staff invitation email after the current DB transaction commits.
     *
     * @throws InvalidArgumentException
     */
    protected function dispatchInvitationMailAfterCommit(
        School $school,
        User $actor,
        Invitation $invitation,
        #[SensitiveParameter] string $rawToken,
    ): void {
        if ($invitation->email === null || trim($invitation->email) === '') {
            throw new InvalidArgumentException('Cannot dispatch a staff invitation email without a recipient email address.');
        }

        if ($invitation->expires_at === null) {
            throw new InvalidArgumentException('Cannot dispatch a staff invitation email without an expiry timestamp.');
        }

        $recipientEmail = trim($invitation->email);
        $notification = new StaffInvitationNotification(
            schoolName: $school->name,
            inviterName: $actor->name,
            roleLabel: $invitation->role->label(),
            rawToken: $rawToken,
            expiresAt: $invitation->expires_at,
            invitationId: $invitation->id,
            tokenHash: $invitation->token_hash,
        );

        // StaffInvitationNotification implements ShouldQueueAfterCommit, so dispatching directly
        // waits for the enclosing DB transaction to commit without an extra DB::afterCommit wrapper.
        Notification::route('mail', $recipientEmail)->notify($notification);
    }
}
