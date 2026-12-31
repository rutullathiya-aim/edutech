<?php

use App\Actions\Invitations\AcceptInvitation;
use App\Actions\Staff\InviteStaff;
use App\Actions\Staff\ResendInvitation;
use App\Actions\Staff\UpdateStaff;
use App\Concerns\InteractsWithTenantActions;
use App\Enums\MembershipStatus;
use App\Enums\SchoolPermission;
use App\Enums\SchoolRole;
use App\Livewire\Staff\Index as StaffIndex;
use App\Livewire\Staff\Show\Index as StaffShow;
use App\Livewire\Staff\Show\Overview as StaffOverview;
use App\Livewire\Staff\StaffFormModal;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\User;
use App\Queries\StaffDirectoryQuery;
use App\Support\TenantPermissions;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

afterEach(function (): void {
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

/**
 * Create a seeded staff member inside a school for audit hardening regression tests.
 *
 * @param  array<string, mixed>  $staffProfileAttributes
 * @return array{user: User, membership: Membership, staffProfile: StaffProfile}
 */
function createHardeningStaffMember(
    School $school,
    SchoolRole $role,
    MembershipStatus $status = MembershipStatus::Active,
    array $staffProfileAttributes = [],
): array {
    $previousTeamId = getPermissionsTeamId();

    try {
        test()->seed(PermissionSeeder::class);
    } finally {
        setPermissionsTeamId($previousTeamId);
    }

    $user = User::factory()->create();
    $membership = ($status === MembershipStatus::Disabled ? Membership::factory()->disabled() : Membership::factory()->active())
        ->for($school)
        ->for($user)
        ->create();
    $staffProfile = ($status === MembershipStatus::Disabled ? StaffProfile::factory()->disabled([$role->value]) : StaffProfile::factory()->active())
        ->for($school)
        ->for($membership)
        ->create($staffProfileAttributes);

    if ($status === MembershipStatus::Active) {
        TenantPermissions::runForSchool(
            $school->id,
            [$user],
            static fn () => $user->assignRole($role->value),
            alwaysClearRelations: true,
        );
    }

    return [
        'user' => $user,
        'membership' => $membership->fresh('staffProfile'),
        'staffProfile' => $staffProfile->fresh(),
    ];
}

it('does not retry transactionWithBackoff inside an active outer transaction (B-1)', function () {
    $harness = new class
    {
        use InteractsWithTenantActions;

        public function run(Closure $callback): mixed
        {
            return $this->transactionWithBackoff($callback, 3);
        }
    };

    $attempts = 0;

    try {
        DB::transaction(function () use ($harness, &$attempts): void {
            $harness->run(function () use (&$attempts): void {
                $attempts++;

                throw new PDOException('Deadlock found when trying to get lock', 40001);
            });
        });

        test()->fail('Expected PDOException to bubble out of nested transactionWithBackoff.');
    } catch (PDOException) {
        expect($attempts)->toBe(1);
    }
});

it('ignores non-web guard and cross-school team-scoped Owner roles in scopeWithSchoolRole (B-2 / S-1)', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    ['membership' => $realOwnerA] = createHardeningStaffMember($schoolA, SchoolRole::Owner);

    $otherGuardUser = User::factory()->create();
    $otherGuardMembership = Membership::factory()->active()->for($schoolA)->for($otherGuardUser)->create();
    StaffProfile::factory()->active()->for($schoolA)->for($otherGuardMembership)->create();

    $apiOwnerRole = Role::create([
        'name' => SchoolRole::Owner->value,
        'guard_name' => 'api',
        'school_id' => null,
    ]);
    DB::table('model_has_roles')->insert([
        'role_id' => $apiOwnerRole->id,
        'model_type' => $otherGuardUser->getMorphClass(),
        'model_id' => $otherGuardUser->id,
        'school_id' => $schoolA->id,
    ]);

    $otherSchoolTeamUser = User::factory()->create();
    $otherSchoolTeamMembership = Membership::factory()->active()->for($schoolA)->for($otherSchoolTeamUser)->create();
    StaffProfile::factory()->active()->for($schoolA)->for($otherSchoolTeamMembership)->create();

    $foreignTeamOwnerRoleId = DB::table('roles')->insertGetId([
        'name' => SchoolRole::Owner->value,
        'guard_name' => 'web',
        'school_id' => $schoolB->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('model_has_roles')->insert([
        'role_id' => $foreignTeamOwnerRoleId,
        'model_type' => $otherSchoolTeamUser->getMorphClass(),
        'model_id' => $otherSchoolTeamUser->id,
        'school_id' => $schoolA->id,
    ]);

    $matchedIds = Membership::query()
        ->where('school_id', $schoolA->id)
        ->withSchoolRole(SchoolRole::Owner, $schoolA->id)
        ->pluck('id')
        ->all();

    expect($matchedIds)->toBe([$realOwnerA->id]);
});

it('rejects ResendInvitation when the target email now belongs to existing or disabled staff (B-3)', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    ['user' => $owner] = createHardeningStaffMember($school, SchoolRole::Owner);
    ['user' => $existingTeacher] = createHardeningStaffMember($school, SchoolRole::Teacher);

    [$invitation] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => $existingTeacher->name,
        'email' => $existingTeacher->email,
        'role' => SchoolRole::Accountant,
        'invited_by' => $owner->id,
        'last_sent_at' => now()->subMinutes(10),
    ]);
    $originalHash = $invitation->token_hash;

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    try {
        app(ResendInvitation::class)->handle($owner, $invitation);
        test()->fail('Expected ValidationException on ResendInvitation.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('invitation');
    }

    $fresh = $invitation->fresh();
    expect($fresh?->token_hash)->toBe($originalHash);

    Notification::assertNothingSent();
});

it('rejects guest staff invitation acceptance without accepted terms before logging consent (B-4 / S-8)', function () {
    $school = School::factory()->active()->create();
    $this->seed(PermissionSeeder::class);

    [$invitation, $rawToken] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => 'No Terms Staff',
        'email' => 'noterms@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    expect(fn () => app(AcceptInvitation::class)->handle($rawToken, null, [
        'name' => 'No Terms Staff',
        'password' => 'StrongPass#2026',
    ]))->toThrow(ValidationException::class);

    expect($invitation->fresh()?->isPending())->toBeTrue()
        ->and(User::where('email', 'noterms@school.in')->exists())->toBeFalse()
        ->and(Activity::where('event', 'invitation_accepted')->where('subject_id', $invitation->id)->exists())->toBeFalse();
});

it('rejects disabling a staff profile without a valid staff role (B-5)', function () {
    $school = School::factory()->active()->create();
    ['staffProfile' => $staffProfile] = createHardeningStaffMember($school, SchoolRole::Teacher);

    expect(fn () => $staffProfile->disable([]))->toThrow(LogicException::class)
        ->and($staffProfile->fresh()?->isActive())->toBeTrue();
});

it('strips direct permissions and fails closed on unknown roles when disabling dual-role staff (S-2 / S-4)', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createHardeningStaffMember($school, SchoolRole::Owner);
    ['user' => $dualUser, 'membership' => $dualMembership] = createHardeningStaffMember($school, SchoolRole::Teacher);

    setPermissionsTeamId($school->id);
    $dualUser->unsetRelation('roles')->unsetRelation('permissions');
    $dualUser->assignRole(SchoolRole::Parent->value);
    $dualUser->givePermissionTo(SchoolPermission::FeesCollect->value);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    app(UpdateStaff::class)->handle($owner, $dualMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => $dualMembership->staffProfile->versionToken($dualUser, $dualMembership),
    ]);

    setPermissionsTeamId($school->id);
    $dualUser->unsetRelation('roles')->unsetRelation('permissions');
    expect($dualUser->getDirectPermissions())->toHaveCount(0)
        ->and($dualUser->rolesForSchool($school->id))->toBe([SchoolRole::Parent]);

    $audit = Activity::where('event', 'membership_disabled')
        ->where('subject_id', $dualMembership->id)
        ->firstOrFail();

    expect($audit->properties->get('revoked_direct_permissions'))->toBe([SchoolPermission::FeesCollect->value]);

    // Unknown custom role fails closed instead of leaving a live unrecognized role attached.
    ['user' => $customUser, 'membership' => $customMembership] = createHardeningStaffMember($school, SchoolRole::Teacher);
    $customRole = Role::create(['name' => 'CustomAuditor', 'guard_name' => 'web', 'school_id' => $school->id]);
    setPermissionsTeamId($school->id);
    $customUser->unsetRelation('roles')->unsetRelation('permissions');
    $customUser->assignRole($customRole);

    $owner->unsetRelation('roles')->unsetRelation('permissions');
    expect(fn () => app(UpdateStaff::class)->handle($owner, $customMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => $customMembership->staffProfile->versionToken($customUser, $customMembership),
    ]))->toThrow(ValidationException::class);

    expect($customMembership->fresh('staffProfile')->staffProfile?->isActive())->toBeTrue();
});

it('rejects disallowed keys in Invitation::createWithToken and avoids policy mutation (S-3 / S-5 / S-6)', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createHardeningStaffMember($school, SchoolRole::Owner);
    ['membership' => $teacher] = createHardeningStaffMember($school, SchoolRole::Teacher);
    $guardian = Guardian::factory()->for($school)->create();

    expect(fn () => Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => 'Sneaky Invite',
        'email' => 'sneaky@school.in',
        'role' => SchoolRole::Teacher,
        'accepted_at' => now(),
    ]))->toThrow(InvalidArgumentException::class);

    $guardianBound = Invitation::factory()->for($school)->create([
        'guardian_id' => $guardian->id,
        'role' => SchoolRole::Teacher,
    ]);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    expect($owner->can('resend', $guardianBound))->toBeFalse()
        ->and($owner->can('revoke', $guardianBound))->toBeFalse();

    $plainTeacher = Membership::query()->findOrFail($teacher->id);
    expect($plainTeacher->relationLoaded('staffProfile'))->toBeFalse()
        ->and($owner->can('update', $plainTeacher))->toBeTrue()
        ->and($plainTeacher->relationLoaded('staffProfile'))->toBeFalse();

    $noProfileUser = User::factory()->create();
    $noProfileMembership = Membership::factory()->active()->for($school)->for($noProfileUser)->create();
    $noProfileUser->assignRole(SchoolRole::Teacher->value);

    expect($owner->can('view', $noProfileMembership))->toBeFalse()
        ->and($owner->can('update', $noProfileMembership))->toBeFalse();
});

it('avoids lazy model_has_permissions queries on staff.show and counts the merged staff.index directory once (P-1 / P-2)', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createHardeningStaffMember($school, SchoolRole::Owner);
    ['membership' => $teacher] = createHardeningStaffMember($school, SchoolRole::Teacher, staffProfileAttributes: ['staff_code' => 'STF-0777']);

    $this->actingAs($owner);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(StaffShow::class, ['membership' => $teacher->id])->assertOk();
    $showQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $viewedDirectPermQueries = array_filter(
        $showQueries,
        static fn (array $entry): bool => str_contains($entry['query'], 'model_has_permissions')
            && in_array($teacher->user_id, $entry['bindings'], true),
    );
    expect($viewedDirectPermQueries)->toBeEmpty();

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(StaffIndex::class)
        ->assertOk()
        ->assertSee('STF-0777');
    $indexQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $directoryCounts = array_filter(
        $indexQueries,
        static fn (array $entry): bool => str_contains(strtolower($entry['query']), 'count(*)')
            && str_contains(strtolower($entry['query']), 'union all'),
    );

    expect($directoryCounts)->toHaveCount(1);
});

it('clears open-year class teacher assignments while preserving closed years, warns in modal, and renders split-brain status as Disabled (B-11 / B-12 / C-3)', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createHardeningStaffMember($school, SchoolRole::Owner);
    ['user' => $admin] = createHardeningStaffMember($school, SchoolRole::Admin);
    ['user' => $teacher, 'membership' => $teacherMembership] = createHardeningStaffMember($school, SchoolRole::Teacher, staffProfileAttributes: ['staff_code' => 'STF-0888']);

    $openYear = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'is_current' => true,
        'closed_at' => null,
    ]);
    $nextOpenYear = AcademicYear::factory()->for($school)->create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
        'is_current' => false,
        'closed_at' => null,
    ]);
    $closedYear = AcademicYear::factory()->for($school)->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
        'is_current' => false,
        'closed_at' => null,
    ]);

    // A teacher is class teacher of one section per year, so the two open sections are in two open years.
    $openSection = Section::factory()->for($school)->create([
        'academic_year_id' => $openYear->id,
        'name' => 'A',
        'class_teacher_user_id' => $teacher->id,
    ]);
    $secondOpenSection = Section::factory()->for($school)->create([
        'academic_year_id' => $nextOpenYear->id,
        'name' => 'C',
        'class_teacher_user_id' => $teacher->id,
    ]);
    $closedSection = Section::factory()->for($school)->create([
        'academic_year_id' => $closedYear->id,
        'name' => 'B',
        'class_teacher_user_id' => $teacher->id,
    ]);
    $closedYear->closed_at = now();
    $closedYear->save();

    $this->actingAs($owner);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    $modal = Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherMembership->id)
        ->assertSeeHtml('data-test="class-teacher-disable-warning"')
        ->set('form.status', MembershipStatus::Disabled->value);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $modal->call('save')->assertHasNoErrors();
    $disableQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $sectionUpdates = array_filter(
        $disableQueries,
        static fn (array $entry): bool => str_starts_with(strtolower(ltrim($entry['query'])), 'update `sections`'),
    );
    expect(count($sectionUpdates))->toBe(1);

    expect($openSection->fresh()->class_teacher_user_id)->toBeNull()
        ->and($secondOpenSection->fresh()->class_teacher_user_id)->toBeNull()
        ->and($closedSection->fresh()->class_teacher_user_id)->toBe($teacher->id);

    $audit = Activity::where('event', 'membership_disabled')
        ->where('subject_id', $teacherMembership->id)
        ->firstOrFail();
    expect($audit->properties->get('cleared_section_ids'))
        ->toEqualCanonicalizing([$openSection->id, $secondOpenSection->id]);

    $sectionEvents = Activity::where('log_name', 'section')
        ->where('event', 'class_teacher_assigned')
        ->whereIn('subject_id', [$openSection->id, $secondOpenSection->id])
        ->get();
    expect($sectionEvents)->toHaveCount(2);
    foreach ($sectionEvents as $sectionEvent) {
        expect($sectionEvent->properties->get('old_class_teacher_user_id'))->toBe($teacher->id)
            ->and($sectionEvent->properties->get('new_class_teacher_user_id'))->toBeNull();
    }

    // Split-brain row (active staff_profile + disabled membership) renders as Disabled in directory.
    ['membership' => $splitBrain] = createHardeningStaffMember($school, SchoolRole::Teacher, staffProfileAttributes: ['staff_code' => 'STF-0999']);
    $splitBrain->disable();

    $splitBrainTest = Livewire::test(StaffIndex::class);
    $splitBrainHtml = $splitBrainTest
        ->set('search', 'STF-0999')
        ->assertSee('STF-0999')
        ->html();

    expect($splitBrainHtml)->toMatch('/data-test="staff-row-'.preg_quote($splitBrain->id, '/').'"[\s\S]*?Disabled[\s\S]*?<\/tr>/')
        ->and($splitBrainHtml)->not->toMatch('/data-test="staff-row-'.preg_quote($splitBrain->id, '/').'"[\s\S]*?Active[\s\S]*?<\/tr>/');

    // Concurrent promotion causing AuthorizationException closes modal with a toast instead of throwing 403.
    ['user' => $promotedTeacher, 'membership' => $promotedMembership] = createHardeningStaffMember($school, SchoolRole::Teacher);

    $this->actingAs($admin);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $admin->unsetRelation('roles')->unsetRelation('permissions');

    $adminModal = Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $promotedMembership->id)
        ->assertSet('showFormModal', true);

    setPermissionsTeamId($school->id);
    $promotedTeacher->unsetRelation('roles')->unsetRelation('permissions');
    $promotedTeacher->syncRoles([SchoolRole::Admin->value]);

    $adminModal
        ->set('form.staff_code', 'STF-1234')
        ->call('save')
        ->assertOk()
        ->assertSet('showFormModal', false)
        ->assertDispatched(StaffFormModal::STAFF_CHANGED_EVENT)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'You no longer have permission to edit this staff member.');
});

it('preserves other-guard roles and avoids spurious Parent events during ChangeStaffRole (BUG-2)', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createHardeningStaffMember($school, SchoolRole::Owner);
    ['user' => $dualUser, 'membership' => $dualMembership, 'staffProfile' => $dualProfile] = createHardeningStaffMember($school, SchoolRole::Teacher);

    $apiRole = Role::create(['name' => 'ApiReader', 'guard_name' => 'api', 'school_id' => $school->id]);
    DB::table('model_has_roles')->insert([
        'role_id' => $apiRole->id,
        'model_type' => $dualUser->getMorphClass(),
        'model_id' => $dualUser->id,
        'school_id' => $school->id,
    ]);

    setPermissionsTeamId($school->id);
    $dualUser->unsetRelation('roles')->unsetRelation('permissions');
    $dualUser->assignRole(SchoolRole::Parent->value);
    $parentRoleId = Role::findByName(SchoolRole::Parent->value, 'web')->id;

    $parentEventCount = 0;
    Event::listen([RoleDetachedEvent::class, RoleAttachedEvent::class], static function (object $event) use ($parentRoleId, &$parentEventCount): void {
        $roleIds = is_array($event->rolesOrIds) ? $event->rolesOrIds : [$event->rolesOrIds];
        if (in_array($parentRoleId, $roleIds, true)) {
            $parentEventCount++;
        }
    });

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    app(UpdateStaff::class)->handle($owner, $dualMembership, [
        'role' => SchoolRole::Accountant->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $dualProfile->versionToken($dualUser, $dualMembership),
    ]);

    $attachedRoleIds = DB::table('model_has_roles')
        ->where('school_id', $school->id)
        ->where('model_id', $dualUser->id)
        ->pluck('role_id')
        ->all();

    expect($attachedRoleIds)->toContain($apiRole->id)
        ->and($attachedRoleIds)->toContain($parentRoleId)
        ->and($parentEventCount)->toBe(0);
});

it('rejects staff_code-only tampering when re-enabling a disabled staff member (BUG-10)', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createHardeningStaffMember($school, SchoolRole::Owner);
    ['user' => $disabledUser, 'membership' => $disabledMembership, 'staffProfile' => $disabledProfile] = createHardeningStaffMember(
        $school,
        SchoolRole::Teacher,
        MembershipStatus::Disabled,
        staffProfileAttributes: ['staff_code' => 'STF-4400', 'joined_at' => '2024-06-01'],
    );

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    try {
        app(UpdateStaff::class)->handle($owner, $disabledMembership, [
            'role' => SchoolRole::Teacher->value,
            'staff_code' => 'STF-9999',
            'joined_at' => '2024-06-01',
            'status' => MembershipStatus::Active->value,
            'expected_version' => $disabledProfile->versionToken($disabledUser, $disabledMembership),
        ]);
        test()->fail('Expected ValidationException when mutating only staff_code on a disabled member.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('membership');
    }

    expect($disabledMembership->fresh('staffProfile')?->staffProfile?->isDisabled())->toBeTrue()
        ->and($disabledMembership->fresh('staffProfile')?->staffProfile?->staff_code)->toBe('STF-4400');
});

it('filters non-default-guard role permissions on staff.show without querying model_has_permissions (BUG-6)', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createHardeningStaffMember($school, SchoolRole::Owner);
    ['user' => $teacher, 'membership' => $teacherMembership] = createHardeningStaffMember($school, SchoolRole::Teacher);

    $apiPermission = Permission::firstOrCreate([
        'name' => SchoolPermission::FeesCollect->value,
        'guard_name' => 'api',
    ]);
    $apiRole = Role::create([
        'name' => 'ApiFees',
        'guard_name' => 'api',
        'school_id' => $school->id,
    ]);
    $apiRole->givePermissionTo($apiPermission);
    DB::table('model_has_roles')->insert([
        'role_id' => $apiRole->id,
        'model_type' => $teacher->getMorphClass(),
        'model_id' => $teacher->id,
        'school_id' => $school->id,
    ]);

    $this->actingAs($owner);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    Livewire::test(StaffShow::class, ['membership' => $teacherMembership->id])->assertOk();

    $loadedMembership = app(StaffDirectoryQuery::class)->findStaffMembershipOrFail(
        schoolId: $school->id,
        membershipId: $teacherMembership->id,
        userColumns: StaffDirectoryQuery::OVERVIEW_USER_COLUMNS,
    );
    $component = Livewire::test(StaffOverview::class, ['membership' => $loadedMembership])->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $permissionModules = $component->get('permissionModules');
    $permissionQueries = array_filter(
        DB::getQueryLog(),
        static fn (array $entry): bool => preg_match('/`(permissions|role_has_permissions|model_has_permissions)`/', $entry['query']) === 1,
    );
    DB::disableQueryLog();

    expect($permissionModules)->not->toBeEmpty()
        ->not->toContain(SchoolPermission::FeesCollect->moduleLabel())
        ->and($permissionQueries)->toBeEmpty();
});

it('enforces 403 before 404 on UpdateStaff and openEditModal for unauthorized actors (SEC-4)', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    ['user' => $viewer] = createHardeningStaffMember($schoolA, SchoolRole::Teacher);
    ['membership' => $foreignMembership] = createHardeningStaffMember($schoolB, SchoolRole::Teacher);

    $viewOnlyRole = Role::create(['name' => 'ViewerOnly', 'guard_name' => 'web', 'school_id' => $schoolA->id]);
    $viewOnlyRole->givePermissionTo(Permission::findByName(SchoolPermission::StaffView->value, 'web'));
    setPermissionsTeamId($schoolA->id);
    $viewer->unsetRelation('roles')->unsetRelation('permissions');
    $viewer->assignRole($viewOnlyRole);

    $this->actingAs($viewer);
    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);
    $viewer->unsetRelation('roles')->unsetRelation('permissions');

    expect(fn () => app(UpdateStaff::class)->handle($viewer, $foreignMembership, [
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => 'dummy',
    ]))->toThrow(AuthorizationException::class);

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', 'not-a-ulid')
        ->assertForbidden();
});

it('blocks replacing unmanageable expired or pending invitations via InviteStaff', function (SchoolRole $existingRole, bool $expired) {
    Notification::fake();

    $school = School::factory()->active()->create();
    ['user' => $admin] = createHardeningStaffMember($school, SchoolRole::Admin);

    $invitationFactory = Invitation::factory()->for($school);
    $existingInvitation = ($expired ? $invitationFactory->expired() : $invitationFactory)->create([
        'name' => 'Existing Privileged',
        'email' => 'privileged@school.in',
        'role' => $existingRole,
    ]);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $admin->unsetRelation('roles')->unsetRelation('permissions');

    try {
        app(InviteStaff::class)->handle($admin, [
            'name' => 'Downgrade Attempt',
            'email' => 'privileged@school.in',
            'role' => SchoolRole::Teacher,
        ]);
        test()->fail('Expected ValidationException when inviting over an unmanageable open invitation.');
    } catch (ValidationException $e) {
        expect($e->errors()['email'])
            ->toContain('An open invitation for a higher or equal role already exists for this email.');
    }

    expect($existingInvitation->fresh()?->revoked_at)->toBeNull()
        ->and(Invitation::query()->where('school_id', $school->id)->where('email', 'privileged@school.in')->count())->toBe(1)
        ->and(DB::table('invitation_send_counters')->where('school_id', $school->id)->count())->toBe(0);

    Notification::assertNothingSent();
})->with([
    'expired Admin' => [SchoolRole::Admin, true],
    'pending Admin' => [SchoolRole::Admin, false],
]);

it('ignores non-default-guard roles in User::staffRoleForSchool and rolesForSchool for current and other schools', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $this->seed(PermissionSeeder::class);

    $user = User::factory()->create();
    $apiOwnerRole = Role::create([
        'name' => SchoolRole::Owner->value,
        'guard_name' => 'api',
        'school_id' => null,
    ]);

    DB::table('model_has_roles')->insert([
        'role_id' => $apiOwnerRole->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'school_id' => $schoolA->id,
    ]);

    TenantPermissions::runForSchool(
        $schoolA->id,
        [$user],
        static fn () => $user->assignRole(SchoolRole::Teacher->value),
        alwaysClearRelations: true,
    );

    // Current-team path (cached roles relation).
    TenantPermissions::runForTeamId($schoolA->id, function () use ($user, $schoolA): void {
        $user->unsetRelation('roles');

        expect($user->staffRoleForSchool($schoolA->id))->toBe(SchoolRole::Teacher)
            ->and($user->rolesForSchool($schoolA->id))->toBe([SchoolRole::Teacher]);
    });

    // Cross-team path (one-off roles() query).
    TenantPermissions::runForTeamId($schoolB->id, function () use ($user, $schoolA): void {
        $user->unsetRelation('roles');

        expect($user->staffRoleForSchool($schoolA->id))->toBe(SchoolRole::Teacher)
            ->and($user->rolesForSchool($schoolA->id))->toBe([SchoolRole::Teacher]);
    });
});

it('logs only actually missing roles in restored_roles during EnableStaff', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createHardeningStaffMember($school, SchoolRole::Owner);
    ['user' => $disabledUser, 'membership' => $disabledMembership, 'staffProfile' => $disabledProfile] = createHardeningStaffMember(
        $school,
        SchoolRole::Accountant,
        MembershipStatus::Disabled,
        staffProfileAttributes: ['disabled_roles' => [SchoolRole::Accountant->value, SchoolRole::Teacher->value]],
    );

    TenantPermissions::runForSchool(
        $school->id,
        [$disabledUser],
        static fn () => $disabledUser->assignRole(SchoolRole::Teacher->value),
        alwaysClearRelations: true,
    );

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    app(UpdateStaff::class)->handle($owner, $disabledMembership, [
        'status' => MembershipStatus::Active->value,
        'expected_version' => $disabledProfile->versionToken($disabledUser, $disabledMembership),
    ]);

    $audit = Activity::where('event', 'membership_enabled')
        ->where('subject_id', $disabledMembership->id)
        ->latest('id')
        ->firstOrFail();

    expect($audit->properties->get('restored_roles'))->toBe([SchoolRole::Accountant->value]);
});

it('ignores empty string role, staff_code, and joined_at when re-enabling a disabled staff member', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createHardeningStaffMember($school, SchoolRole::Owner);
    ['user' => $disabledUser, 'membership' => $disabledMembership, 'staffProfile' => $disabledProfile] = createHardeningStaffMember(
        $school,
        SchoolRole::Teacher,
        MembershipStatus::Disabled,
        staffProfileAttributes: ['staff_code' => 'STF-5500', 'joined_at' => '2024-06-01'],
    );

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    app(UpdateStaff::class)->handle($owner, $disabledMembership, [
        'role' => '',
        'staff_code' => '',
        'joined_at' => '',
        'status' => MembershipStatus::Active->value,
        'expected_version' => $disabledProfile->versionToken($disabledUser, $disabledMembership),
    ]);

    $freshProfile = $disabledMembership->fresh('staffProfile')?->staffProfile;
    expect($freshProfile?->isActive())->toBeTrue()
        ->and($freshProfile?->staff_code)->toBe('STF-5500')
        ->and($freshProfile?->joined_at->toDateString())->toBe('2024-06-01');
});

it('sorts assigned open sections naturally in the disable warning and confirmation', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createHardeningStaffMember($school, SchoolRole::Owner);
    ['user' => $teacher, 'membership' => $teacherMembership] = createHardeningStaffMember($school, SchoolRole::Teacher);

    $openYear = AcademicYear::factory()->for($school)->current()->create(['closed_at' => null]);
    $nextOpenYear = AcademicYear::factory()->for($school)->create(['closed_at' => null]);
    $class10 = SchoolClass::factory()->for($school)->create(['name' => 'Class 10']);
    $class1 = SchoolClass::factory()->for($school)->create(['name' => 'Class 1']);

    // A teacher is class teacher of one section per year, so the two open sections are in two open years.
    Section::factory()->for($school)->for($openYear)->for($class10)->create([
        'name' => 'A',
        'class_teacher_user_id' => $teacher->id,
    ]);
    Section::factory()->for($school)->for($nextOpenYear)->for($class1)->create([
        'name' => 'B',
        'class_teacher_user_id' => $teacher->id,
    ]);

    $this->actingAs($owner);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    $component = Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherMembership->id);

    expect($component->get('assignedOpenSections'))->toBe([
        'Class 1 - B',
        'Class 10 - A',
    ]);

    $component->assertDontSeeHtml('wire:confirm')
        ->assertSeeHtml('data-test="class-teacher-disable-sections"')
        ->assertSeeInOrder(["Disable {$teacher->name}?", 'removed as class teacher for these open sections', 'Class 1 - B', 'Class 10 - A']);
});
