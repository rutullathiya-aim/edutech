<?php

use App\Enums\SchoolRole;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\StaffProfile;
use App\Models\User;
use App\Support\MobileMasker;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;

afterEach(function (): void {
    CurrentSchool::forget();
});

test('guardians table supports nullable user_id, enforces unique school user link, and allows cross-school user links', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $user = User::factory()->create();

    $unlinkedOne = Guardian::factory()->for($schoolA)->create();
    $unlinkedTwo = Guardian::factory()->for($schoolA)->create();

    expect($unlinkedOne->user_id)->toBeNull()
        ->and($unlinkedTwo->user_id)->toBeNull();

    $guardianInA = Guardian::factory()->for($schoolA)->create(['user_id' => $user->id]);
    $guardianInB = Guardian::factory()->for($schoolB)->create(['user_id' => $user->id]);

    expect($guardianInA->user_id)->toBe($user->id)
        ->and($guardianInB->user_id)->toBe($user->id);

    expect(fn () => Guardian::factory()->for($schoolA)->create(['user_id' => $user->id]))
        ->toThrow(UniqueConstraintViolationException::class);

    expect($guardianInA->user?->id)->toBe($user->id)
        ->and($user->guardians()->withoutGlobalScope(SchoolScope::class)->pluck('id')->all())
        ->toEqualCanonicalizing([$guardianInA->id, $guardianInB->id]);

    CurrentSchool::set($schoolA);
    expect($user->guardians()->pluck('id')->all())->toBe([$guardianInA->id]);

    CurrentSchool::set($schoolB);
    expect($user->guardians()->pluck('id')->all())->toBe([$guardianInB->id]);
});

test('deleting a linked user sets guardian user_id to null and user_id is protected against mass assignment', function () {
    $school = School::factory()->create();
    $user = User::factory()->create();

    expect(fn () => new Guardian([
        'user_id' => $user->id,
        'name' => 'Mass Assigned Guardian',
    ]))->toThrow(MassAssignmentException::class);

    $guardian = Guardian::factory()->for($school)->create(['user_id' => $user->id]);

    $user->delete();

    $refreshed = $guardian->fresh();

    expect($refreshed)->not->toBeNull()
        ->and($refreshed?->user_id)->toBeNull();
});

test('invitations enforce at most one open invitation per guardian per school while allowing nulls and closed history', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $guardianA = Guardian::factory()->for($schoolA)->create(['mobile' => '9876543210']);
    $guardianB = Guardian::factory()->for($schoolB)->create(['mobile' => '9876543210']);

    [$staffInviteOne] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'name' => 'Staff One',
        'email' => 'staff1@example.com',
        'role' => SchoolRole::Teacher,
    ]);
    [$staffInviteTwo] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'name' => 'Staff Two',
        'email' => 'staff2@example.com',
        'role' => SchoolRole::Teacher,
    ]);

    expect($staffInviteOne->guardian_id)->toBeNull()
        ->and($staffInviteTwo->guardian_id)->toBeNull();

    [$openA] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $guardianA->id,
        'name' => $guardianA->name,
        'mobile' => $guardianA->mobile,
        'role' => SchoolRole::Parent,
    ]);

    expect($openA->fresh()?->open_flag)->toBe(1)
        ->and($openA->guardian_id)->toBe($guardianA->id);

    CurrentSchool::set($schoolA);
    expect($openA->guardian?->id)->toBe($guardianA->id);
    CurrentSchool::forget();

    // A second open invitation for the same guardian in the same school is rejected.
    expect(fn () => Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $guardianA->id,
        'name' => $guardianA->name,
        'mobile' => '9876543299',
        'role' => SchoolRole::Parent,
    ]))->toThrow(UniqueConstraintViolationException::class);

    // Another guardian in another school can have an open invitation simultaneously.
    [$openB] = Invitation::createWithToken([
        'school_id' => $schoolB->id,
        'guardian_id' => $guardianB->id,
        'name' => $guardianB->name,
        'mobile' => $guardianB->mobile,
        'role' => SchoolRole::Parent,
    ]);

    expect($openB->fresh()?->open_flag)->toBe(1);

    // Revoking clears open_flag so a new invitation for the same guardian is allowed.
    $openA->revoke();
    expect($openA->fresh()?->open_flag)->toBeNull();

    [$secondA] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $guardianA->id,
        'name' => $guardianA->name,
        'mobile' => $guardianA->mobile,
        'role' => SchoolRole::Parent,
    ]);

    $parentUser = User::factory()->mobileOnly('+919876543210')->create();
    $secondA->accept($parentUser);

    expect($secondA->fresh()?->open_flag)->toBeNull();

    // Multiple closed historical rows (revoked + accepted) plus a new open invitation are allowed.
    [$thirdA] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $guardianA->id,
        'name' => $guardianA->name,
        'mobile' => $guardianA->mobile,
        'role' => SchoolRole::Parent,
    ]);

    expect($thirdA->fresh()?->open_flag)->toBe(1);
});

test('invitations index school_id mobile open_flag non-uniquely and null guardian_id on guardian deletion while protecting mass assignment', function () {
    $school = School::factory()->create();
    $father = Guardian::factory()->for($school)->create(['mobile' => '9876543210']);
    $mother = Guardian::factory()->for($school)->create(['mobile' => '9876543210']);

    expect(fn () => new Invitation([
        'guardian_id' => $father->id,
        'name' => 'Mass Assigned Invite',
        'mobile' => '9876543210',
        'role' => SchoolRole::Parent,
    ]))->toThrow(MassAssignmentException::class);

    // Two guardians sharing one mobile number in the same school may both have open invitations.
    [$fatherInvite] = Invitation::createWithToken([
        'school_id' => $school->id,
        'guardian_id' => $father->id,
        'name' => $father->name,
        'mobile' => $father->mobile,
        'role' => SchoolRole::Parent,
    ]);

    [$motherInvite] = Invitation::createWithToken([
        'school_id' => $school->id,
        'guardian_id' => $mother->id,
        'name' => $mother->name,
        'mobile' => $mother->mobile,
        'role' => SchoolRole::Parent,
    ]);

    expect($fatherInvite->fresh()?->open_flag)->toBe(1)
        ->and($motherInvite->fresh()?->open_flag)->toBe(1)
        ->and(Schema::hasIndex('invitations', ['school_id', 'mobile', 'open_flag']))->toBeTrue();

    $father->delete();

    expect($fatherInvite->fresh()?->guardian_id)->toBeNull();
});

test('MobileMasker masks mobile numbers without leaking prefix and handles null or short inputs safely', function (?string $input, string $expected) {
    expect(MobileMasker::mask($input))->toBe($expected);
})->with([
    'e164 indian mobile' => ['+919876543210', '******3210'],
    '10-digit indian mobile' => ['9876543210', '******3210'],
    'leading zero indian mobile' => ['09876543210', '******3210'],
    'formatted indian mobile' => ['+91 98765 43210', '******3210'],
    'non-indian long mobile' => ['+14155552671', '*******2671'],
    '7-digit number' => ['1234567', '***4567'],
    '6-digit short number' => ['123456', '****56'],
    '5-digit short number' => ['12345', '***45'],
    '4-digit short string' => ['3210', '***'],
    '2-digit short string' => ['12', '***'],
    'non-digit string' => ['abc', '***'],
    'empty string' => ['', '***'],
    'whitespace string' => ['   ', '***'],
    'null input' => [null, '***'],
]);

test('invitation maskedMobile and maskedContact mask email and mobile contacts safely', function () {
    $emailOnly = Invitation::factory()->forEmail('asha.rao@example.com')->create();
    $mobileOnly = Invitation::factory()->forMobile('+919876543210')->create();
    $both = Invitation::factory()->create([
        'email' => 'asha.rao@example.com',
        'mobile' => '9876543210',
    ]);
    $neither = Invitation::factory()->make([
        'email' => null,
        'mobile' => null,
    ]);

    expect($emailOnly->maskedMobile())->toBe('***')
        ->and($emailOnly->maskedContact())->toBe('as***@example.com')
        ->and($mobileOnly->maskedMobile())->toBe('******3210')
        ->and($mobileOnly->maskedContact())->toBe('******3210')
        ->and($both->maskedMobile())->toBe('******3210')
        ->and($both->maskedContact())->toBe('as***@example.com / ******3210')
        ->and($neither->maskedContact())->toBe('***');
});

test('User::hasVerifiedContact verifies email or email-free verified mobile and rejects unverified email even with verified mobile', function (array $attributes, bool $expected) {
    $user = User::factory()->make($attributes);

    expect($user->hasVerifiedContact())->toBe($expected);
})->with([
    'verified email only' => [
        ['email' => 'parent@example.com', 'email_verified_at' => '2026-12-01 10:00:00', 'mobile' => null, 'mobile_verified_at' => null],
        true,
    ],
    'verified email with unverified mobile' => [
        ['email' => 'parent@example.com', 'email_verified_at' => '2026-12-01 10:00:00', 'mobile' => '+919876543210', 'mobile_verified_at' => null],
        true,
    ],
    'email-free verified mobile' => [
        ['email' => null, 'email_verified_at' => null, 'mobile' => '+919876543210', 'mobile_verified_at' => '2026-12-01 10:00:00'],
        true,
    ],
    'unverified email with verified mobile' => [
        ['email' => 'parent@example.com', 'email_verified_at' => null, 'mobile' => '+919876543210', 'mobile_verified_at' => '2026-12-01 10:00:00'],
        false,
    ],
    'unverified email only' => [
        ['email' => 'parent@example.com', 'email_verified_at' => null, 'mobile' => null, 'mobile_verified_at' => null],
        false,
    ],
    'email-free unverified mobile' => [
        ['email' => null, 'email_verified_at' => null, 'mobile' => '+919876543210', 'mobile_verified_at' => null],
        false,
    ],
    'no email and no mobile even with timestamps' => [
        ['email' => null, 'email_verified_at' => '2026-12-01 10:00:00', 'mobile' => null, 'mobile_verified_at' => '2026-12-01 10:00:00'],
        false,
    ],
]);

test('non-staff memberships have no staff profile while staff profiles generate sequential STF codes per school', function () {
    $school = School::factory()->create();
    $otherSchool = School::factory()->create();
    $parentUser = User::factory()->create();
    $staffOneUser = User::factory()->create();
    $staffTwoUser = User::factory()->create();
    $otherSchoolStaffUser = User::factory()->create();

    $parentMembership = Membership::factory()
        ->for($school)
        ->for($parentUser)
        ->create();

    $staffOneMembership = Membership::factory()
        ->for($school)
        ->for($staffOneUser)
        ->create();
    $defaultModelProfile = new StaffProfile(['joined_at' => now()]);
    $defaultModelProfile->school_id = $school->id;
    $defaultModelProfile->membership_id = $staffOneMembership->id;
    $defaultModelProfile->save();

    $staffTwoMembership = Membership::factory()
        ->for($school)
        ->for($staffTwoUser)
        ->create();
    $defaultFactoryProfile = StaffProfile::factory()
        ->active()
        ->for($school)
        ->for($staffTwoMembership)
        ->create();

    $otherSchoolMembership = Membership::factory()
        ->for($otherSchool)
        ->for($otherSchoolStaffUser)
        ->create();
    $otherSchoolProfile = StaffProfile::factory()
        ->active()
        ->for($otherSchool)
        ->for($otherSchoolMembership)
        ->create();

    expect($parentMembership->fresh()?->staffProfile)->toBeNull()
        ->and($defaultModelProfile->fresh()?->staff_code)->toBe('STF-0001')
        ->and($defaultFactoryProfile->fresh()?->staff_code)->toBe('STF-0002')
        ->and($otherSchoolProfile->fresh()?->staff_code)->toBe('STF-0001');
});

test('parent-only memberships have no staff profile while active and disabled staff memberships do', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $parentOnly = Membership::factory()
        ->for($school)
        ->for(User::factory()->create())
        ->create();

    $activeStaffMembership = Membership::factory()
        ->for($school)
        ->for(User::factory()->create())
        ->create();
    StaffProfile::factory()->active()->for($school)->for($activeStaffMembership)->create();

    $disabledStaffMembership = Membership::factory()
        ->disabled()
        ->for($school)
        ->for(User::factory()->create())
        ->create();
    StaffProfile::factory()->disabled(['Teacher'])->for($school)->for($disabledStaffMembership)->create();

    expect($parentOnly->staffProfile)->toBeNull()
        ->and($activeStaffMembership->refresh()->staffProfile)->not->toBeNull()
        ->and($disabledStaffMembership->refresh()->staffProfile)->not->toBeNull();
});
