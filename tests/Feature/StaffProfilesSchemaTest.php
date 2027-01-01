<?php

use App\Actions\Schools\RegisterSchool;
use App\Concerns\StaffValidationRules;
use App\Enums\IndianState;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\Membership;
use App\Models\School;
use App\Models\StaffProfile;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

afterEach(function (): void {
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

it('creates staff_profiles with expected columns and indexes and keeps staff_code off memberships', function () {
    expect(Schema::hasColumns('staff_profiles', [
        'id',
        'school_id',
        'membership_id',
        'staff_code',
        'status',
        'joined_at',
        'disabled_at',
        'disabled_roles',
        'created_at',
        'updated_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumn('memberships', 'staff_code'))->toBeFalse()
        ->and(Schema::hasIndex('staff_profiles', ['school_id', 'staff_code'], 'unique'))->toBeTrue()
        ->and(Schema::hasIndex('staff_profiles', ['school_id', 'membership_id'], 'unique'))->toBeTrue()
        ->and(Schema::hasIndex('staff_profiles', ['membership_id'], 'unique'))->toBeTrue()
        ->and(Schema::hasIndex('staff_profiles', ['school_id', 'status', 'joined_at', 'membership_id']))->toBeTrue()
        ->and(Schema::hasIndex('staff_profiles', ['school_id', 'joined_at', 'membership_id']))->toBeTrue()
        ->and(Schema::hasTable('staff_code_sequences'))->toBeTrue()
        ->and(strtolower(Schema::getColumnType('staff_profiles', 'joined_at')))->toBe('date')
        ->and(Schema::hasIndex('memberships', ['school_id', 'id'], 'unique'))->toBeTrue()
        ->and(Schema::hasIndex('memberships', ['user_id', 'status']))->toBeTrue()
        ->and(Schema::hasIndex('invitations', ['school_id', 'open_flag', 'guardian_id', 'role', 'expires_at']))->toBeTrue()
        ->and(Schema::hasIndex('invitations', ['school_id', 'guardian_id', 'created_at']))->toBeTrue()
        ->and(Schema::hasIndex('invitations', ['school_id', 'open_flag', 'guardian_id', 'created_at', 'id']))->toBeTrue()
        ->and(Schema::hasIndex('invitations', ['school_id', 'created_at']))->toBeFalse()
        ->and(Schema::hasIndex('activity_log', ['school_id', 'log_name', 'event', 'created_at']))->toBeTrue()
        ->and(Schema::hasColumn('invitations', 'resend_count'))->toBeTrue()
        ->and(Schema::hasColumn('invitation_send_counters', 'created_count'))->toBeTrue()
        ->and(Schema::hasIndex('invitations', ['school_id', 'email']))->toBeFalse()
        ->and(Schema::hasIndex('invitations', ['school_id', 'mobile']))->toBeFalse()
        ->and(Schema::hasIndex('attendance_sessions', ['school_id', 'taken_by']))->toBeTrue()
        ->and(Schema::hasIndex('fee_receipts', ['school_id', 'collected_by']))->toBeTrue();
});

it('enforces unique staff_code per school while allowing identical codes across different schools', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    $profileA1 = StaffProfile::factory()->for($schoolA)->create(['staff_code' => 'STF-0042']);
    $profileB1 = StaffProfile::factory()->for($schoolB)->create(['staff_code' => 'STF-0042']);

    expect($profileA1->staff_code)->toBe('STF-0042')
        ->and($profileB1->staff_code)->toBe('STF-0042');

    expect(fn () => StaffProfile::factory()->for($schoolA)->create(['staff_code' => 'STF-0042']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('generates sequential staff codes per school, reserves one for a null staff_code, and skips contiguous manual codes in batches', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    $firstA = StaffProfile::factory()->for($schoolA)->create();
    $secondA = StaffProfile::factory()->for($schoolA)->create();
    $firstB = StaffProfile::factory()->for($schoolB)->create();
    $explicitNull = StaffProfile::factory()->for($schoolA)->create(['staff_code' => null]);

    expect($firstA->staff_code)->toBe('STF-0001')
        ->and($secondA->staff_code)->toBe('STF-0002')
        ->and($firstB->staff_code)->toBe('STF-0001')
        ->and($explicitNull->fresh()?->staff_code)->toBe('STF-0003');

    // Writes that bypass the model cannot leave a staff member without a code.
    expect(fn () => DB::table('staff_profiles')->insert([
        'id' => (string) Str::ulid(),
        'school_id' => $schoolA->id,
        'membership_id' => Membership::factory()->for($schoolA)->create()->id,
        'staff_code' => null,
        'status' => 'active',
        'joined_at' => now()->toDateString(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // Ignores non-matching prefixes and oversized overflow values, uppercases lowercase input, and rolls past 4 digits.
    StaffProfile::factory()->for($schoolA)->create(['staff_code' => 'EMP-9999']);
    StaffProfile::factory()->for($schoolA)->create(['staff_code' => 'STF-9999999999999999999']);
    $lowerCaseProfile = StaffProfile::factory()->for($schoolA)->create(['staff_code' => 'stf-0004']);
    expect($lowerCaseProfile->staff_code)->toBe('STF-0004')
        ->and(StaffProfile::reserveNextStaffCode($schoolA->id))->toBe('STF-0005');

    // Fill >100 contiguous manual codes starting at STF-0005 and verify batched lookup skips them cleanly.
    $manualRows = [];
    $now = now();
    for ($number = 5; $number <= 110; $number++) {
        $membershipId = Membership::factory()->for($schoolA)->create()->id;
        $manualRows[] = [
            'id' => (string) Str::ulid(),
            'school_id' => $schoolA->id,
            'membership_id' => $membershipId,
            'staff_code' => 'STF-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT),
            'status' => 'active',
            'joined_at' => $now->toDateString(),
            'disabled_at' => null,
            'disabled_roles' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    DB::table('staff_profiles')->insert($manualRows);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $nextAfterBatch = StaffProfile::reserveNextStaffCode($schoolA->id);
    $reserveQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($nextAfterBatch)->toBe('STF-0111')
        ->and(count($reserveQueries))->toBeLessThan(10);

    // Enforces disabled_roles CHECK constraint on MySQL (disabled requires a non-empty array, active requires null).
    if (Schema::getConnection()->getDriverName() === 'mysql') {
        expect(fn () => DB::table('staff_profiles')->insert([
            'id' => (string) Str::ulid(),
            'school_id' => $schoolA->id,
            'membership_id' => Membership::factory()->for($schoolA)->create()->id,
            'staff_code' => 'STF-9100',
            'status' => 'disabled',
            'joined_at' => $now->toDateString(),
            'disabled_at' => $now,
            'disabled_roles' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]))->toThrow(QueryException::class);

        expect(fn () => DB::table('staff_profiles')->insert([
            'id' => (string) Str::ulid(),
            'school_id' => $schoolA->id,
            'membership_id' => Membership::factory()->for($schoolA)->create()->id,
            'staff_code' => 'STF-9102',
            'status' => 'disabled',
            'joined_at' => $now->toDateString(),
            'disabled_at' => $now,
            'disabled_roles' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]))->toThrow(QueryException::class);

        expect(fn () => DB::table('staff_profiles')->insert([
            'id' => (string) Str::ulid(),
            'school_id' => $schoolA->id,
            'membership_id' => Membership::factory()->for($schoolA)->create()->id,
            'staff_code' => 'STF-9101',
            'status' => 'active',
            'joined_at' => $now->toDateString(),
            'disabled_at' => null,
            'disabled_roles' => json_encode(['Teacher'], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]))->toThrow(QueryException::class);
    }
});

it('supports lifecycle transitions, factory states, and versionToken changes', function () {
    $school = School::factory()->create();

    $activeProfile = StaffProfile::factory()->active()->for($school)->create(['staff_code' => 'STF-0010']);
    $disabledProfile = StaffProfile::factory()->disabled(['Admin', 'Teacher'])->for($school)->create(['staff_code' => 'STF-0011']);

    expect(fn () => StaffProfile::query()->get())->toThrow(NoCurrentSchoolException::class);

    CurrentSchool::set($school);

    expect($activeProfile->isActive())->toBeTrue()
        ->and($activeProfile->isDisabled())->toBeFalse()
        ->and($disabledProfile->isDisabled())->toBeTrue()
        ->and($disabledProfile->isActive())->toBeFalse()
        ->and($disabledProfile->disabled_roles)->toBe(['Admin', 'Teacher']);

    $activeMembership = $activeProfile->membership;
    $activeUser = $activeMembership->user;

    $initialToken = $activeProfile->versionToken($activeUser, $activeMembership);
    expect($activeProfile->versionToken($activeUser, $activeMembership))->toBe($initialToken);

    $activeProfile->disable(['Teacher', 'Accountant', 'Teacher']);
    $activeProfile->refresh();

    expect($activeProfile->status)->toBe(MembershipStatus::Disabled)
        ->and($activeProfile->disabled_at)->not->toBeNull()
        ->and($activeProfile->disabled_roles)->toBe(['Teacher', 'Accountant'])
        ->and($activeProfile->versionToken($activeUser, $activeMembership))->not->toBe($initialToken);

    $disabledToken = $activeProfile->versionToken($activeUser, $activeMembership);
    $activeProfile->activate();
    $activeProfile->refresh();

    expect($activeProfile->status)->toBe(MembershipStatus::Active)
        ->and($activeProfile->disabled_at)->toBeNull()
        ->and($activeProfile->disabled_roles)->toBeNull()
        ->and($activeProfile->staff_code)->toBe('STF-0010')
        ->and($activeProfile->versionToken($activeUser, $activeMembership))->not->toBe($disabledToken);
});

it('guards membership_id immutability, disabled profile edits and deletes, and sanitizes disabled_roles', function () {
    $school = School::factory()->create();
    $otherMembership = Membership::factory()->for($school)->create();
    $profile = StaffProfile::factory()->active()->for($school)->create(['staff_code' => 'STF-0090']);

    $profile->membership_id = $otherMembership->id;
    expect(fn () => $profile->save())->toThrow(LogicException::class);

    $profile->refresh();
    $profile->disable(['Teacher', 'Parent', 'NotARole', 'Teacher']);
    $profile->refresh();

    expect($profile->disabled_roles)->toBe(['Teacher']);

    $profile->staff_code = 'STF-0091';
    expect(fn () => $profile->save())->toThrow(LogicException::class);

    $profile->refresh();
    expect(fn () => $profile->delete())->toThrow(LogicException::class);

    DB::table('staff_profiles')->where('id', $profile->id)->update([
        'disabled_roles' => json_encode([123, null, 'Teacher'], JSON_THROW_ON_ERROR),
    ]);
    $profile->refresh();
    expect($profile->displayRole())->toBe(SchoolRole::Teacher);
});

it('returns live highest staff role when active and highest staff role from disabled_roles when disabled', function () {
    $this->seed(PermissionSeeder::class);

    $school = School::factory()->create();
    $activeUser = User::factory()->create();
    $activeMembership = Membership::factory()->active()->for($school)->for($activeUser)->create();
    $activeProfile = StaffProfile::factory()->active()->for($school)->for($activeMembership)->create();

    setPermissionsTeamId($school->id);
    $activeUser->assignRole([SchoolRole::Parent->value, SchoolRole::Teacher->value, SchoolRole::Accountant->value]);
    $activeUser->unsetRelation('roles')->unsetRelation('permissions');
    setPermissionsTeamId(null);

    $disabledUser = User::factory()->create();
    $disabledMembership = Membership::factory()->active()->for($school)->for($disabledUser)->create();
    $disabledProfile = StaffProfile::factory()
        ->disabled([SchoolRole::Parent->value, SchoolRole::Teacher->value, SchoolRole::Admin->value])
        ->for($school)
        ->for($disabledMembership)
        ->create();

    $nonStaffDisabledProfile = StaffProfile::factory()
        ->disabled([SchoolRole::Parent->value])
        ->for($school)
        ->create();

    CurrentSchool::set($school);

    $activeProfile->load('membership.user');
    $disabledProfile->load('membership.user');
    $nonStaffDisabledProfile->load('membership.user');

    expect($activeProfile->displayRole($activeUser))->toBe(SchoolRole::Accountant)
        ->and($activeProfile->displayRole())->toBe(SchoolRole::Accountant)
        ->and($activeMembership->fresh(['staffProfile', 'user'])?->staffRole())->toBe(SchoolRole::Accountant)
        ->and($disabledProfile->displayRole($disabledUser))->toBe(SchoolRole::Admin)
        ->and($disabledProfile->displayRole())->toBe(SchoolRole::Admin)
        ->and($disabledMembership->fresh(['staffProfile', 'user'])?->staffRole())->toBe(SchoolRole::Admin)
        ->and($nonStaffDisabledProfile->displayRole())->toBeNull();
});

it('rejects cross-school membership_id writes on staff_profiles at the database level', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $membershipB = Membership::factory()->for($schoolB)->create();

    expect(fn () => DB::table('staff_profiles')->insert([
        'id' => (string) Str::ulid(),
        'school_id' => $schoolA->id,
        'membership_id' => $membershipB->id,
        'staff_code' => 'STF-9001',
        'status' => 'active',
        'joined_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('creates both an active membership and an active staff profile with staff_code when registering a school', function () {
    $this->seed(PermissionSeeder::class);

    $result = app(RegisterSchool::class)->handle([
        'school_name' => 'Sunrise Public School',
        'state' => IndianState::Maharashtra->value,
        'city' => 'Pune',
        'board' => 'CBSE',
        'name' => 'Asha Rao',
        'email' => 'asha.owner@example.com',
        'mobile' => '9876543210',
        'password' => 'StrongPass!123',
        'password_confirmation' => 'StrongPass!123',
        'terms' => true,
    ]);

    $membership = Membership::query()
        ->where('school_id', $result['school']->id)
        ->where('user_id', $result['user']->id)
        ->first();

    $staffProfile = $membership?->staffProfile;

    expect($membership)->not->toBeNull()
        ->and($membership?->isActive())->toBeTrue()
        ->and($staffProfile)->not->toBeNull()
        ->and($staffProfile?->school_id)->toBe($result['school']->id)
        ->and($staffProfile?->isActive())->toBeTrue()
        ->and($staffProfile?->staff_code)->toBe('STF-0001')
        ->and($staffProfile?->joined_at)->not->toBeNull()
        ->and($membership?->staffRole())->toBe(SchoolRole::Owner);
});

it('distinguishes parent-only memberships from staff profiles', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $parentOnly = Membership::factory()->for($school)->for(User::factory()->create())->create();

    $staffMembership = Membership::factory()->for($school)->for(User::factory()->create())->create();
    StaffProfile::factory()->for($school)->for($staffMembership)->create();

    expect($parentOnly->staffProfile)->toBeNull()
        ->and($staffMembership->refresh()->staffProfile)->not->toBeNull();
});

it('validates staff_code uniqueness against staff_profiles scoped to the school and ignoring the given profile id', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    $profileA = StaffProfile::factory()->for($schoolA)->create(['staff_code' => 'STF-0100']);
    StaffProfile::factory()->for($schoolB)->create(['staff_code' => 'STF-0200']);

    $helper = new class
    {
        use StaffValidationRules;

        /** @return array<int, mixed> */
        public function rules(string $schoolId, ?string $ignoreStaffProfileId = null): array
        {
            return $this->staffCodeRules($schoolId, $ignoreStaffProfileId);
        }
    };

    $duplicateValidator = Validator::make(
        ['staff_code' => 'STF-0100'],
        ['staff_code' => $helper->rules($schoolA->id)],
    );
    $selfUpdateValidator = Validator::make(
        ['staff_code' => 'STF-0100'],
        ['staff_code' => $helper->rules($schoolA->id, $profileA->id)],
    );
    $otherSchoolValidator = Validator::make(
        ['staff_code' => 'STF-0200'],
        ['staff_code' => $helper->rules($schoolA->id)],
    );

    expect($duplicateValidator->fails())->toBeTrue()
        ->and($selfUpdateValidator->passes())->toBeTrue()
        ->and($otherSchoolValidator->passes())->toBeTrue()
        ->and(fn () => $helper->rules(''))->toThrow(InvalidArgumentException::class)
        ->and(Validator::make(['staff_code' => "STF-0300\n"], ['staff_code' => $helper->rules($schoolA->id)])->fails())->toBeTrue()
        ->and(Validator::make(['staff_code' => "STF\x000300"], ['staff_code' => $helper->rules($schoolA->id)])->fails())->toBeTrue()
        ->and(Validator::make(['staff_code' => "STF\u{00A0}0300"], ['staff_code' => $helper->rules($schoolA->id)])->fails())->toBeTrue();
});
