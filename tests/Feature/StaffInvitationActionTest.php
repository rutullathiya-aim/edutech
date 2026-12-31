<?php

use App\Actions\Staff\Concerns\InteractsWithInvitationAuditAndMail;
use App\Actions\Staff\Concerns\InteractsWithStaffActions;
use App\Actions\Staff\InviteStaff;
use App\Actions\Staff\ResendInvitation;
use App\Actions\Staff\RevokeInvitation;
use App\Enums\SchoolRole;
use App\Livewire\Staff\StaffFormModal;
use App\Models\Activity;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\StaffProfile;
use App\Models\User;
use App\Notifications\StaffInvitationNotification;
use App\Support\EmailMasker;
use App\Tenant\CurrentSchool;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * Create an active member with the given role inside the specified school.
 */
function setupStaffInviteActor(School $school, SchoolRole $role, ?User $user = null): User
{
    test()->seed(PermissionSeeder::class);

    $actor = $user ?? User::factory()->create();
    $membership = Membership::factory()->active()->for($school)->for($actor)->create();

    CurrentSchool::set($school);

    if ($role->isStaff()) {
        StaffProfile::factory()->active()->for($school)->for($membership)->create();
    }

    setPermissionsTeamId($school->id);
    $actor->unsetRelation('roles')->unsetRelation('permissions');
    $actor->assignRole($role->value);
    $actor->unsetRelation('roles')->unsetRelation('permissions');

    return $actor;
}

it('allows Admin to invite Teacher or Accountant and refuses Admin or Owner role escalation', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    $admin = setupStaffInviteActor($school, SchoolRole::Admin);
    $action = app(InviteStaff::class);

    $teacherInvite = $action->handle($admin, ['name' => '  Kavita Nair  ', 'email' => 'Kavita@School.IN ', 'role' => SchoolRole::Teacher]);
    $accountantInvite = $action->handle($admin, ['name' => 'Ramesh Verma', 'email' => 'ramesh@school.in', 'role' => SchoolRole::Accountant]);

    expect($teacherInvite->name)->toBe('Kavita Nair')
        ->and($teacherInvite->email)->toBe('kavita@school.in')
        ->and($teacherInvite->role)->toBe(SchoolRole::Teacher)
        ->and($teacherInvite->invited_by)->toBe($admin->id)
        ->and($teacherInvite->last_sent_at)->not->toBeNull()
        ->and($accountantInvite->role)->toBe(SchoolRole::Accountant);

    Notification::assertCount(2);

    expect(fn () => $action->handle($admin, ['name' => 'Another Admin', 'email' => 'admin2@school.in', 'role' => SchoolRole::Admin]))
        ->toThrow(ValidationException::class);

    expect(fn () => $action->handle($admin, ['name' => 'Fake Owner', 'email' => 'owner2@school.in', 'role' => SchoolRole::Owner]))
        ->toThrow(ValidationException::class);

    expect(Invitation::count())->toBe(2);
});

it('allows Owner to invite Admin and refuses inviting Owner', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    $owner = setupStaffInviteActor($school, SchoolRole::Owner);
    $action = app(InviteStaff::class);

    $adminInvite = $action->handle($owner, ['name' => 'Suresh Kulkarni', 'email' => 'suresh@school.in', 'role' => SchoolRole::Admin]);

    expect($adminInvite->role)->toBe(SchoolRole::Admin);

    expect(fn () => $action->handle($owner, ['name' => 'Second Owner', 'email' => 'owner2@school.in', 'role' => SchoolRole::Owner]))
        ->toThrow(ValidationException::class);
});

it('forbids non-managing roles from creating, resending, or revoking invitations', function (SchoolRole $role) {
    Notification::fake();

    $school = School::factory()->active()->create();
    $owner = setupStaffInviteActor($school, SchoolRole::Owner);
    $invitation = app(InviteStaff::class)->handle($owner, [
        'name' => 'Pending Teacher',
        'email' => 'pending@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    $nonManager = setupStaffInviteActor($school, $role);

    expect(fn () => app(InviteStaff::class)->handle($nonManager, [
        'name' => 'Blocked',
        'email' => 'blocked@school.in',
        'role' => SchoolRole::Teacher,
    ]))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(ResendInvitation::class)->handle($nonManager, $invitation))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(RevokeInvitation::class)->handle($nonManager, $invitation))
        ->toThrow(AuthorizationException::class);
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
    'Parent' => [SchoolRole::Parent],
]);

it('rejects active members, disabled members, and duplicate open invites with clear messages, while revoking stale expired invites', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    $owner = setupStaffInviteActor($school, SchoolRole::Owner);
    $action = app(InviteStaff::class);

    $activeUser = User::factory()->create(['email' => 'active@school.in']);
    $activeMembership = Membership::factory()->active()->for($school)->for($activeUser)->create();
    StaffProfile::factory()->active()->for($school)->for($activeMembership)->create();
    $activeUser->assignRole(SchoolRole::Teacher->value);

    $disabledUser = User::factory()->create(['email' => 'disabled@school.in']);
    $disabledMembership = Membership::factory()->disabled()->for($school)->for($disabledUser)->create();
    StaffProfile::factory()->disabled([SchoolRole::Teacher->value])->for($school)->for($disabledMembership)->create();

    try {
        $action->handle($owner, ['name' => 'Active Member', 'email' => 'active@school.in', 'role' => SchoolRole::Teacher]);
        test()->fail('Expected ValidationException for active member.');
    } catch (ValidationException $e) {
        expect($e->errors()['email'])->toContain('Already on your staff.');
    }

    try {
        $action->handle($owner, ['name' => 'Disabled Member', 'email' => 'disabled@school.in', 'role' => SchoolRole::Teacher]);
        test()->fail('Expected ValidationException for disabled member.');
    } catch (ValidationException $e) {
        expect($e->errors()['email'])->toContain('This person was disabled. Re-enable them instead.');
    }

    $action->handle($owner, ['name' => 'Open Invite', 'email' => 'open@school.in', 'role' => SchoolRole::Teacher]);

    try {
        $action->handle($owner, ['name' => 'Open Invite Again', 'email' => 'open@school.in', 'role' => SchoolRole::Teacher]);
        test()->fail('Expected ValidationException for existing open invite.');
    } catch (ValidationException $e) {
        expect($e->errors()['email'])->toContain('Already invited. Resend?');
    }

    // Expired open invite is automatically revoked inside transaction so re-inviting succeeds.
    $expired = Invitation::factory()->for($school)->expired()->create([
        'name' => 'Expired Person',
        'email' => 'expired@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    $fresh = $action->handle($owner, ['name' => 'Expired Person', 'email' => 'expired@school.in', 'role' => SchoolRole::Teacher]);

    expect($expired->fresh()->revoked_at)->not->toBeNull()
        ->and($fresh->id)->not->toBe($expired->id)
        ->and($fresh->isPending())->toBeTrue();

    $revokedAudit = Activity::query()
        ->where('log_name', 'staff')
        ->where('event', 'invitation_revoked')
        ->where('subject_id', $expired->id)
        ->first();

    expect($revokedAudit)->not->toBeNull()
        ->and($revokedAudit?->properties->get('reason'))->toBe('replaced_expired_invitation');
});

it('restores prior Spatie team context when InviteStaff runs outside the current school team', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();
    $owner = setupStaffInviteActor($school, SchoolRole::Owner);

    setPermissionsTeamId($otherSchool->id);

    $invitation = app(InviteStaff::class)->handle($owner, [
        'name' => 'Team Context Teacher',
        'email' => 'team@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    expect(getPermissionsTeamId())->toBe($otherSchool->id)
        ->and($invitation->school_id)->toBe($school->id)
        ->and($invitation->isPending())->toBeTrue();
});

it('hashes tokens, never leaks tokens in activity_log, and omits recipient email from notification body', function () {
    Notification::fake();

    $school = School::factory()->active()->create(['name' => 'Nalanda Public School']);
    $owner = setupStaffInviteActor($school, SchoolRole::Owner, User::factory()->create(['name' => 'Aarav Mehta']));

    $invitation = app(InviteStaff::class)->handle($owner, [
        'name' => 'Meera Joshi',
        'email' => 'meera.secret@gmail.com',
        'role' => SchoolRole::Teacher,
    ]);

    $sentRawToken = null;
    Notification::assertSentOnDemand(
        StaffInvitationNotification::class,
        function (StaffInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$sentRawToken): bool {
            expect($notification)->toBeInstanceOf(ShouldQueue::class)
                ->and($notification)->toBeInstanceOf(ShouldBeEncrypted::class)
                ->and($channels)->toBe(['mail'])
                ->and($notifiable->routes['mail'] ?? null)->toBe('meera.secret@gmail.com');

            $sentRawToken = $notification->rawToken;
            $mail = $notification->toMail($notifiable);
            $rendered = implode(' ', [...$mail->introLines, (string) $mail->actionUrl, (string) $mail->subject]);

            expect($mail->subject)->toContain('Nalanda Public School')
                ->and($rendered)->toContain('Aarav Mehta')
                ->and($rendered)->toContain('Nalanda Public School')
                ->and($rendered)->toContain('Teacher')
                ->and($mail->actionUrl)->toContain('/invitations/'.$sentRawToken)
                ->and($rendered)->not->toContain('meera.secret@gmail.com');

            return true;
        },
    );

    expect($sentRawToken)->toBeString()
        ->and(strlen($sentRawToken))->toBe(40)
        ->and($invitation->token_hash)->toBe(hash('sha256', $sentRawToken))
        ->and($invitation->token_hash)->not->toBe($sentRawToken);

    $audit = Activity::where('event', 'invitation_created')
        ->where('subject_id', $invitation->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->school_id)->toBe($school->id)
        ->and($audit->causer_id)->toBe($owner->id)
        ->and($audit->properties->get('email'))->toBe('me***@gmail.com')
        ->and($audit->properties->get('role'))->toBe('Teacher');

    $serializedAudits = json_encode(Activity::all()->toArray());
    expect($serializedAudits)->not->toContain($sentRawToken)
        ->and($serializedAudits)->not->toContain($invitation->token_hash)
        ->and($serializedAudits)->not->toContain('meera.secret@gmail.com');
});

it('sends no invitation email if the database transaction rolls back', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    $owner = setupStaffInviteActor($school, SchoolRole::Owner);

    $shouldFailAudit = true;

    Activity::creating(function () use (&$shouldFailAudit): bool {
        if ($shouldFailAudit) {
            throw new RuntimeException('Simulated audit write failure');
        }

        return true;
    });

    try {
        expect(fn () => app(InviteStaff::class)->handle($owner, [
            'name' => 'Rollback Test',
            'email' => 'rollback@school.in',
            'role' => SchoolRole::Teacher,
        ]))
            ->toThrow(RuntimeException::class);

        expect(Invitation::count())->toBe(0);
        Notification::assertNothingSent();
    } finally {
        $shouldFailAudit = false;
    }
});

it('queues invitation emails encrypted onto the database queue without leaking tokens or emails', function () {
    config(['queue.default' => 'database']);

    $school = School::factory()->active()->create();
    $owner = setupStaffInviteActor($school, SchoolRole::Owner);

    $invitation = app(InviteStaff::class)->handle($owner, [
        'name' => 'Encrypted Recipient',
        'email' => 'secret_invitee@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    $job = DB::table('jobs')->latest('id')->first();
    expect($job)->not->toBeNull()
        ->and((string) $job->payload)->not->toContain('secret_invitee@school.in')
        ->and((string) $job->payload)->not->toContain('Encrypted Recipient')
        ->and((string) $job->payload)->not->toContain($invitation->token_hash);
});

it('enforces the 50/day school limit, resend cooldown, max 5 sends, token rotation, and revoke audit', function () {
    Notification::fake();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-26 12:00:00', 'Asia/Kolkata'));

    try {
        $school = School::factory()->active()->create();
        $otherSchool = School::factory()->active()->create();
        $owner = setupStaffInviteActor($school, SchoolRole::Owner);
        $inviteAction = app(InviteStaff::class);
        $resendAction = app(ResendInvitation::class);
        $revokeAction = app(RevokeInvitation::class);

        DB::table('invitation_send_counters')->insert([
            'school_id' => $school->id,
            'send_date' => now()->toDateString(),
            'channel' => 'staff',
            'created_count' => 49,
            'sent_count' => 49,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 50th invite succeeds.
        $target = $inviteAction->handle($owner, ['name' => 'Fiftieth Invite', 'email' => 'fifty@school.in', 'role' => SchoolRole::Admin]);
        $firstHash = $target->token_hash;

        // 51st invite on the same day for this school is refused.
        try {
            $inviteAction->handle($owner, ['name' => 'Fifty First', 'email' => 'fiftyone@school.in', 'role' => SchoolRole::Teacher]);
            test()->fail('Expected daily limit ValidationException.');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey('email');
        }

        // Another school still has its own daily allowance.
        $otherOwner = setupStaffInviteActor($otherSchool, SchoolRole::Owner);
        $otherInvite = $inviteAction->handle($otherOwner, ['name' => 'Other School Staff', 'email' => 'other@school.in', 'role' => SchoolRole::Teacher]);
        expect($otherInvite->school_id)->toBe($otherSchool->id);

        // Switch back to first school.
        CurrentSchool::set($school);
        setPermissionsTeamId($school->id);
        $owner->unsetRelation('roles')->unsetRelation('permissions');

        // Resending within the 1-minute cooldown is refused.
        CarbonImmutable::setTestNow(now()->addSeconds(30));
        expect(fn () => $resendAction->handle($owner, $target))
            ->toThrow(ValidationException::class);

        // After cooldown, resend succeeds, rotates token hash, kills previous token, and extends expiry.
        CarbonImmutable::setTestNow(now()->addSeconds(61));
        $previousExpiry = $target->expires_at;
        $resent = $resendAction->handle($owner, $target);

        expect($resent->token_hash)->not->toBe($firstHash)
            ->and($resent->expires_at->gt($previousExpiry))->toBeTrue();

        $resentRawToken = null;
        Notification::assertSentOnDemand(
            StaffInvitationNotification::class,
            function (StaffInvitationNotification $notification) use (&$resentRawToken, $resent): bool {
                if (Invitation::hashToken($notification->rawToken) === $resent->token_hash) {
                    $resentRawToken = $notification->rawToken;

                    return true;
                }

                return false;
            },
        );

        expect($resentRawToken)->not->toBeNull()
            ->and(Invitation::findPendingByTokenHash(Invitation::hashToken($resentRawToken))?->id)->toBe($target->id);

        // Admin cannot resend or revoke an Admin invite or another school's invite.
        $admin = setupStaffInviteActor($school, SchoolRole::Admin);
        expect(fn () => $resendAction->handle($admin, $resent))
            ->toThrow(AuthorizationException::class);
        expect(fn () => $revokeAction->handle($admin, $resent))
            ->toThrow(AuthorizationException::class);
        expect(fn () => $resendAction->handle($admin, $otherInvite))
            ->toThrow(ModelNotFoundException::class);
        expect(fn () => $revokeAction->handle($admin, $otherInvite))
            ->toThrow(ModelNotFoundException::class);
        expect($otherInvite->fresh()->revoked_at)->toBeNull();

        // Owner revokes successfully and logs audit entry without any token.
        $revoked = $revokeAction->handle($owner, $resent);
        expect($revoked->isRevoked())->toBeTrue()
            ->and($revoked->fresh()?->open_flag)->toBeNull()
            ->and(Invitation::findPendingByTokenHash(Invitation::hashToken($resentRawToken)))->toBeNull();

        // Calling revoke a second time as an authorized manager is idempotent and does not duplicate the audit log.
        $revokedAgain = $revokeAction->handle($owner, $revoked);
        expect($revokedAgain->id)->toBe($revoked->id)
            ->and(Activity::where('event', 'invitation_revoked')->where('subject_id', $revoked->id)->count())->toBe(1);

        $revokeAudit = Activity::where('event', 'invitation_revoked')
            ->where('subject_id', $revoked->id)
            ->first();
        expect($revokeAudit)->not->toBeNull()
            ->and($revokeAudit->properties->get('email'))->toBe('fi***@school.in');

        $allAuditsJson = json_encode(Activity::all()->toArray());
        expect($allAuditsJson)->not->toContain($resentRawToken)
            ->and($allAuditsJson)->not->toContain($firstHash)
            ->and($allAuditsJson)->not->toContain($resent->token_hash);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('rejects guardian and guardian-linked invitations on ResendInvitation and RevokeInvitation without leaking ID type to non-managers', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    $owner = setupStaffInviteActor($school, SchoolRole::Owner);
    $teacher = setupStaffInviteActor($school, SchoolRole::Teacher);
    $guardian = Guardian::factory()->for($school)->create();
    $secondGuardian = Guardian::factory()->for($school)->create();

    $guardianInvitation = Invitation::factory()->for($school)->create([
        'guardian_id' => $guardian->id,
        'role' => SchoolRole::Parent,
        'last_sent_at' => now()->subMinutes(5),
    ]);
    $malformedStaffRoleInvite = Invitation::factory()->for($school)->create([
        'guardian_id' => $secondGuardian->id,
        'role' => SchoolRole::Teacher,
        'last_sent_at' => now()->subMinutes(5),
    ]);

    $forgedCopy = (clone $malformedStaffRoleInvite);
    $forgedCopy->guardian_id = null;

    $resendAction = app(ResendInvitation::class);
    $revokeAction = app(RevokeInvitation::class);

    expect(fn () => $resendAction->handle($teacher, $guardianInvitation))
        ->toThrow(AuthorizationException::class);

    expect(fn () => $revokeAction->handle($teacher, $guardianInvitation))
        ->toThrow(AuthorizationException::class);

    expect(fn () => $resendAction->handle($owner, $guardianInvitation))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => $revokeAction->handle($owner, $guardianInvitation))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => $resendAction->handle($owner, $malformedStaffRoleInvite))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => $revokeAction->handle($owner, $malformedStaffRoleInvite))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => $resendAction->handle($owner, $forgedCopy))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => $revokeAction->handle($owner, $forgedCopy))
        ->toThrow(ModelNotFoundException::class);

    expect($guardianInvitation->fresh()->revoked_at)->toBeNull()
        ->and($malformedStaffRoleInvite->fresh()->revoked_at)->toBeNull();

    Notification::assertNothingSent();
});

it('refuses to resend a staff invitation that has no email address', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    $owner = setupStaffInviteActor($school, SchoolRole::Owner);

    $invitation = Invitation::factory()->for($school)->forMobile()->create([
        'role' => SchoolRole::Teacher,
        'last_sent_at' => now()->subMinutes(5),
    ]);
    $originalHash = $invitation->token_hash;

    try {
        app(ResendInvitation::class)->handle($owner, $invitation);
        test()->fail('Expected ValidationException for invitation without email.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('invitation');
    }

    $fresh = $invitation->fresh();
    expect($fresh->token_hash)->toBe($originalHash);

    Notification::assertNothingSent();
});

it('uses the configured cooldown seconds in the ResendInvitation error message', function () {
    Notification::fake();
    config(['invitations.resend_cooldown_seconds' => 120]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-26 12:00:00', 'Asia/Kolkata'));

    try {
        $school = School::factory()->active()->create();
        $owner = setupStaffInviteActor($school, SchoolRole::Owner);
        $invitation = app(InviteStaff::class)->handle($owner, [
            'name' => 'Cooldown Teacher',
            'email' => 'cooldown@school.in',
            'role' => SchoolRole::Teacher,
        ]);

        CarbonImmutable::setTestNow(now()->addSeconds(90));

        try {
            app(ResendInvitation::class)->handle($owner, $invitation);
            test()->fail('Expected cooldown ValidationException.');
        } catch (ValidationException $e) {
            expect($e->errors()['invitation'][0])
                ->toContain('120 seconds')
                ->not->toContain('a minute');
        }
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('guards canonical audit properties and rejects missing email or expiry in invitation mail dispatch', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    $owner = setupStaffInviteActor($school, SchoolRole::Owner);
    $invitation = Invitation::factory()->for($school)->create([
        'email' => 'teacher@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    $harness = new class
    {
        use InteractsWithInvitationAuditAndMail;

        public function log(Invitation $invitation, User $actor, array $extra): void
        {
            $this->logInvitationActivity($invitation, $actor, 'invitation_created', 'Test event', $extra);
        }

        public function dispatch(School $school, User $actor, Invitation $invitation, string $rawToken): void
        {
            $this->dispatchInvitationMailAfterCommit($school, $actor, $invitation, $rawToken);
        }
    };

    $harness->log($invitation, $owner, [
        'role' => 'Owner',
        'email' => 'teacher@school.in',
        'actor_id' => 'spoofed-actor-id',
        'reason' => 'audit_test',
    ]);

    $audit = Activity::query()
        ->where('log_name', 'staff')
        ->where('event', 'invitation_created')
        ->where('subject_id', $invitation->id)
        ->firstOrFail();

    expect($audit->properties->get('role'))->toBe(SchoolRole::Teacher->value)
        ->and($audit->properties->get('email'))->toBe('te***@school.in')
        ->and($audit->properties->get('actor_id'))->toBe($owner->id)
        ->and($audit->properties->get('reason'))->toBe('audit_test');

    $blankEmailInvite = clone $invitation;
    $blankEmailInvite->email = '   ';
    expect(fn () => $harness->dispatch($school, $owner, $blankEmailInvite, Invitation::generateToken()))
        ->toThrow(InvalidArgumentException::class);

    $nullExpiryInvite = clone $invitation;
    $nullExpiryInvite->expires_at = null;
    expect(fn () => $harness->dispatch($school, $owner, $nullExpiryInvite, Invitation::generateToken()))
        ->toThrow(InvalidArgumentException::class);

    Notification::assertNothingSent();
});

it('rejects cross-tenant membership locks, normalizes email lookups, and blocks staff-role users missing a staff profile', function () {
    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();
    $owner = setupStaffInviteActor($school, SchoolRole::Owner);

    $otherUser = User::factory()->create(['email' => 'other-tenant@school.in']);
    $otherMembership = Membership::factory()->active()->for($otherSchool)->for($otherUser)->create();

    $orphanStaffUser = User::factory()->create(['email' => 'orphan-staff@school.in']);
    Membership::factory()->active()->for($school)->for($orphanStaffUser)->create();
    setPermissionsTeamId($school->id);
    $orphanStaffUser->assignRole(SchoolRole::Teacher->value);

    $harness = new class
    {
        use InteractsWithStaffActions;

        public function lockForUpdate(User $actor, Membership $membership, School $school): array
        {
            return $this->lockUserAndMembershipForUpdate($actor, $membership, $school);
        }

        public function findUser(string $email): ?User
        {
            return $this->lockExistingUserForStaffInvite($email);
        }

        public function ensureEligible(string $schoolId, ?User $existingUser): void
        {
            $existingMembership = $existingUser instanceof User
                ? Membership::query()->where('school_id', $schoolId)->where('user_id', $existingUser->id)->first()
                : null;

            $this->ensureTargetUserEligibleForStaffInvite($schoolId, $existingUser, $existingMembership);
        }
    };

    try {
        $harness->lockForUpdate($owner, $otherMembership, $school);
        test()->fail('Expected ModelNotFoundException for cross-tenant membership.');
    } catch (ModelNotFoundException $e) {
        expect($e->getModel())->toBe(Membership::class);
    }

    $foundUser = $harness->findUser('  Orphan-Staff@School.IN ');
    expect($foundUser?->id)->toBe($orphanStaffUser->id);

    try {
        $harness->ensureEligible($school->id, $foundUser);
        test()->fail('Expected ValidationException for live staff role without staff profile.');
    } catch (ValidationException $e) {
        expect($e->errors()['email'])->toContain('Already on your staff.');
    }
});

it('escapes Markdown links, images, and HTML in rendered staff invitation emails', function () {
    $rawToken = 'safe-token-12345678901234567890123456789';
    $notification = new StaffInvitationNotification(
        schoolName: "O'Reilly [Verify account](https://evil.example)",
        inviterName: "Admin <script>alert('xss')</script> ![pixel](https://tracker.example/p.png)",
        roleLabel: SchoolRole::Teacher->value,
        rawToken: $rawToken,
        expiresAt: CarbonImmutable::parse('2026-11-26 12:00:00', 'UTC'),
    );

    $html = (string) $notification->toMail(new AnonymousNotifiable)->render();

    expect($html)
        ->toContain('&lt;script&gt;')
        ->toContain('[Verify account](https://evil.example)')
        ->toContain('![pixel](https://tracker.example/p.png)')
        ->toContain(route('invitations.show', ['token' => $rawToken]))
        ->not->toContain("<script>alert('xss')</script>")
        ->not->toContain('<a href="https://evil.example"')
        ->not->toContain('<img src="https://tracker.example/p.png"');
});

it('formats the expiration date in IST when building the mail message', function () {
    $expiresAt = Carbon::parse('2026-11-26 17:30:00');
    $notification = new StaffInvitationNotification(
        schoolName: 'Nalanda Public School',
        inviterName: 'Aarav Mehta',
        roleLabel: SchoolRole::Teacher->value,
        rawToken: 'mutable-date-token-12345678901234567890',
        expiresAt: $expiresAt,
    );

    $mail = $notification->toMail(new AnonymousNotifiable);

    expect($expiresAt->timezoneName)->toBe('Asia/Kolkata')
        ->and($mail->outroLines[0])->toContain('26 Nov 2026, 5:30 PM IST');
});

it('configures after-commit queueing, encryption, and retries for direct staff invitation dispatches', function () {
    config(['queue.default' => 'database']);

    $notification = new StaffInvitationNotification(
        schoolName: 'Nalanda Public School',
        inviterName: 'Aarav Mehta',
        roleLabel: SchoolRole::Teacher->value,
        rawToken: 'after-commit-token-12345678901234567890',
        expiresAt: CarbonImmutable::parse('2026-11-26 12:00:00', 'UTC'),
    );

    $queued = new SendQueuedNotifications(new AnonymousNotifiable, $notification, ['mail']);

    expect($queued->shouldBeEncrypted)->toBeTrue()
        ->and($queued->afterCommit)->toBeTrue()
        ->and($queued->tries)->toBe(3)
        ->and($queued->timeout)->toBe(30)
        ->and($queued->backoff())->toBe([10, 60, 300]);

    try {
        DB::transaction(function () use ($notification): void {
            Notification::route('mail', 'rolledback@school.in')->notify($notification);
            throw new RuntimeException('Force rollback');
        });
    } catch (RuntimeException) {
        // Expected rollback trigger.
    }

    expect(DB::table('jobs')->count())->toBe(0);
});

it('enforces per-invitation resend cap, per-school recipient cap, and platform recipient cap (SEC-1)', function () {
    Notification::fake();
    config([
        'invitations.max_resends_per_invitation' => 4,
        'invitations.per_recipient_daily_limit' => 5,
        'invitations.platform_recipient_daily_limit' => 6,
        'invitations.resend_cooldown_seconds' => 60,
    ]);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-26 10:00:00', 'Asia/Kolkata'));

    try {
        $schoolA = School::factory()->active()->create();
        $schoolB = School::factory()->active()->create();
        $ownerA = setupStaffInviteActor($schoolA, SchoolRole::Owner);
        $inviteAction = app(InviteStaff::class);
        $resendAction = app(ResendInvitation::class);
        $revokeAction = app(RevokeInvitation::class);

        $invitation = $inviteAction->handle($ownerA, [
            'name' => 'Capped Teacher',
            'email' => 'capped@school.in',
            'role' => SchoolRole::Teacher,
        ]);

        for ($i = 1; $i <= 4; $i++) {
            CarbonImmutable::setTestNow(now()->addSeconds(61));
            $invitation = $resendAction->handle($ownerA, $invitation);
        }

        expect($invitation->fresh()?->resend_count)->toBe(4);

        // 5th resend on the same invitation is refused.
        CarbonImmutable::setTestNow(now()->addSeconds(61));
        try {
            $resendAction->handle($ownerA, $invitation);
            test()->fail('Expected per-invitation resend cap ValidationException.');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey('invitation');
        }

        // Revoke + reinvite in the same school still hits per-school per-recipient daily cap (5).
        $revokeAction->handle($ownerA, $invitation);
        try {
            $inviteAction->handle($ownerA, [
                'name' => 'Capped Teacher',
                'email' => 'capped@school.in',
                'role' => SchoolRole::Teacher,
            ]);
            test()->fail('Expected per-school recipient daily cap ValidationException.');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey('email');
        }

        // Another school can still send the 6th global email today, then the 7th hits the platform cap.
        $ownerB = setupStaffInviteActor($schoolB, SchoolRole::Owner);
        $schoolBInvite = $inviteAction->handle($ownerB, [
            'name' => 'Capped Teacher',
            'email' => 'capped@school.in',
            'role' => SchoolRole::Teacher,
        ]);

        CarbonImmutable::setTestNow(now()->addSeconds(61));
        try {
            $resendAction->handle($ownerB, $schoolBInvite);
            test()->fail('Expected platform recipient daily cap ValidationException.');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey('invitation');
        }

        expect(EmailMasker::mask('a@school.in'))->toBe('***@school.in');
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('returns AuthorizationException before ModelNotFoundException for non-managers on cross-school invitations (SEC-4)', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $foreignInvite = Invitation::factory()->for($schoolB)->pending()->create(['role' => SchoolRole::Teacher]);
    $teacherA = setupStaffInviteActor($schoolA, SchoolRole::Teacher);

    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);
    $teacherA->unsetRelation('roles')->unsetRelation('permissions');

    expect(fn () => app(ResendInvitation::class)->handle($teacherA, $foreignInvite))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(RevokeInvitation::class)->handle($teacherA, $foreignInvite))
        ->toThrow(AuthorizationException::class);
});

it('records the optional joining date entered on the invite form and refuses a future one', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-30 11:00:00'));
    Notification::fake();

    $school = School::factory()->active()->create();
    $owner = setupStaffInviteActor($school, SchoolRole::Owner);

    Livewire::actingAs($owner)->test(StaffFormModal::class)
        ->call('openCreateModal')
        ->assertSeeHtml('data-test="staff-invite-joined-at-input"')
        ->set('form.name', 'Kavita Rao')
        ->set('form.email', 'kavita.rao@school.in')
        ->set('form.role', SchoolRole::Teacher->value)
        ->set('form.joined_at', '2026-12-31')
        ->call('save')
        ->assertHasErrors(['form.joined_at' => 'The date of joining field must be a date before or equal to 2026-12-30.'])
        ->set('form.joined_at', '2025-06-02')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false);

    $invitation = Invitation::query()->where('email', 'kavita.rao@school.in')->sole();

    expect($invitation->staff_joined_at?->toDateString())->toBe('2025-06-02');
});
