<?php

use App\Actions\Staff\UpdateStaff;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Livewire\Staff\StaffFormModal;
use App\Models\Activity;
use App\Models\Membership;
use App\Models\School;
use App\Models\StaffProfile;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

/**
 * Create a staff member with a profile in the given status and role, leaving the school context entered.
 */
function createEmploymentDetailsStaff(School $school, SchoolRole $role, MembershipStatus $status = MembershipStatus::Active): Membership
{
    $user = User::factory()->create();
    $membership = Membership::factory()->create([
        'school_id' => $school->id,
        'user_id' => $user->id,
        'status' => $status,
        'disabled_at' => $status === MembershipStatus::Disabled ? now() : null,
    ]);

    ($status === MembershipStatus::Disabled ? StaffProfile::factory()->disabled([$role->value]) : StaffProfile::factory()->active())
        ->for($school)
        ->for($membership)
        ->create();

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    if ($status === MembershipStatus::Active) {
        $user->unsetRelation('roles')->unsetRelation('permissions');
        $user->assignRole($role->value);
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    return $membership->fresh(['staffProfile', 'user']) ?? $membership;
}

/**
 * Update the staff member's employment details as the office would, keeping role and status.
 *
 * @param  array<string, mixed>  $details
 */
function updateEmploymentDetails(User $actor, Membership $membership, array $details, SchoolRole $role = SchoolRole::Teacher, MembershipStatus $status = MembershipStatus::Active): Membership
{
    $fresh = $membership->fresh(['staffProfile', 'user']) ?? $membership;

    return app(UpdateStaff::class)->handle($actor, $fresh, [
        'role' => $role->value,
        'status' => $status->value,
        'expected_version' => $fresh->staffProfile?->versionToken($fresh->user, $fresh),
        ...$details,
    ]);
}

test('the office records and clears a staff member\'s qualification, with an audit trail', function () {
    $school = School::factory()->active()->create();
    $admin = createEmploymentDetailsStaff($school, SchoolRole::Admin)->user;
    $teacher = createEmploymentDetailsStaff($school, SchoolRole::Teacher);

    updateEmploymentDetails($admin, $teacher, ['qualification' => '  M.Sc. (Physics), B.Ed. ']);
    $activity = Activity::query()->where('event', 'staff_updated')->latest('id')->firstOrFail();

    expect($teacher->staffProfile->fresh()?->qualification)->toBe('M.Sc. (Physics), B.Ed.')
        ->and($activity->properties->get('changes')['qualification'])->toEqual(['old' => null, 'new' => 'M.Sc. (Physics), B.Ed.']);

    updateEmploymentDetails($admin, $teacher, ['qualification' => '']);

    expect($teacher->staffProfile->fresh()?->qualification)->toBeNull()
        ->and(fn () => updateEmploymentDetails($admin, $teacher, ['qualification' => '=HYPERLINK("x")']))->toThrow(ValidationException::class, 'Value cannot start with = or @.')
        ->and(fn () => updateEmploymentDetails($admin, $teacher, ['qualification' => ['B.Ed.']]))->toThrow(
            fn (ValidationException $exception) => expect($exception->errors()['qualification'] ?? [])->toHaveCount(1),
        );
});

test('a disabled staff member\'s details cannot change until they are re-enabled', function () {
    $school = School::factory()->active()->create();
    $admin = createEmploymentDetailsStaff($school, SchoolRole::Admin)->user;
    $disabledTeacher = createEmploymentDetailsStaff($school, SchoolRole::Teacher, MembershipStatus::Disabled);

    expect(fn () => updateEmploymentDetails($admin, $disabledTeacher, ['qualification' => 'B.Ed.']))
        ->toThrow(ValidationException::class, 'A disabled staff member can only be re-enabled.')
        ->and($disabledTeacher->staffProfile->fresh()?->qualification)->toBeNull();
});

test('the staff edit modal saves the qualification and the profile page shows it', function () {
    $school = School::factory()->active()->create();
    $admin = createEmploymentDetailsStaff($school, SchoolRole::Admin)->user;
    $teacher = createEmploymentDetailsStaff($school, SchoolRole::Teacher);

    Livewire::actingAs($admin)->test(StaffFormModal::class)
        ->call('openEditModal', $teacher->id)
        ->assertSet('form.qualification', '')
        ->set('form.qualification', 'M.A. (English), B.Ed.')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false);

    $this->actingAs($admin)
        ->get(route('staff.show', ['school' => $school->id, 'membership' => $teacher->id]))
        ->assertOk()
        ->assertSee('M.A. (English), B.Ed.');
});

test('an Owner edits their own staff ID, joining date, and qualification while their role and status stay read-only', function () {
    $school = School::factory()->active()->create();
    $owner = createEmploymentDetailsStaff($school, SchoolRole::Owner);

    Livewire::actingAs($owner->user)->test(StaffFormModal::class)
        ->call('openEditModal', $owner->id)
        ->assertSet('editingSelf', true)
        ->assertSeeHtml('data-test="staff-role-readonly"')
        ->assertDontSeeHtml('data-test="staff-status-select"')
        ->set('form.staff_code', 'prn-01')
        ->set('form.joined_at', '2015-06-01')
        ->set('form.qualification', 'M.A., B.Ed.')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false);

    $profile = $owner->staffProfile->fresh();
    $activity = Activity::query()->where('event', 'staff_updated')->latest('id')->firstOrFail();

    expect($profile?->staff_code)->toBe('PRN-01')
        ->and($profile?->joined_at->toDateString())->toBe('2015-06-01')
        ->and($profile?->qualification)->toBe('M.A., B.Ed.')
        ->and($profile?->isActive())->toBeTrue()
        ->and($owner->user->fresh()?->staffRoleForSchool($school->id))->toBe(SchoolRole::Owner)
        ->and($activity->causer_id)->toBe($owner->user_id);
});

test('employment details are editable by a manager above the staff member, or by staff who manage staff on their own record', function () {
    $school = School::factory()->active()->create();
    $owner = createEmploymentDetailsStaff($school, SchoolRole::Owner);
    $admin = createEmploymentDetailsStaff($school, SchoolRole::Admin);
    $otherAdmin = createEmploymentDetailsStaff($school, SchoolRole::Admin);
    $teacher = createEmploymentDetailsStaff($school, SchoolRole::Teacher);

    expect($owner->user->can('updateEmploymentDetails', $owner))->toBeTrue()
        ->and($owner->user->can('update', $owner))->toBeFalse()
        ->and($owner->user->can('updateEmploymentDetails', $admin))->toBeTrue()
        ->and($admin->user->can('updateEmploymentDetails', $admin))->toBeTrue()
        ->and($admin->user->can('updateEmploymentDetails', $teacher))->toBeTrue()
        ->and($admin->user->can('updateEmploymentDetails', $owner))->toBeFalse()
        ->and($admin->user->can('updateEmploymentDetails', $otherAdmin))->toBeFalse()
        ->and($teacher->user->can('updateEmploymentDetails', $teacher))->toBeFalse();
});
