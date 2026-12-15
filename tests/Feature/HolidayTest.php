<?php

use App\Actions\Holidays\CreateHoliday;
use App\Actions\Holidays\DeleteHoliday;
use App\Actions\Holidays\UpdateHoliday;
use App\Enums\SchoolRole;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\AttendanceSession;
use App\Models\Holiday;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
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
 * Provision an active school member for holiday feature tests.
 */
function setupUserWithHolidayRole(School $school, SchoolRole $role): User
{
    $user = User::factory()->create();
    Membership::factory()->active()->for($user)->for($school)->create();

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    setPermissionsTeamId(null);

    return $user;
}

it('isolates holidays by school and fails closed without an active tenant', function () {
    expect(fn () => Holiday::count())->toThrow(NoCurrentSchoolException::class);

    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    CurrentSchool::set($schoolA);
    $yearA = AcademicYear::factory()->for($schoolA)->current()->create();
    $holidayA = Holiday::factory()->for($schoolA)->for($yearA)->create([
        'date' => '2026-08-15',
        'name' => 'School A Holiday',
    ]);

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->current()->create();
    Holiday::factory()->for($schoolB)->for($yearB)->create([
        'date' => '2026-08-15',
        'name' => 'School B Holiday',
    ]);

    CurrentSchool::set($schoolA);

    expect(Holiday::pluck('id')->all())->toBe([$holidayA->id]);
});

it('guards mass assignment of school_id and enforces saving invariants, ordered scope, and forceDelete denial', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithHolidayRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    expect($owner->can('forceDelete', Holiday::factory()->make(['school_id' => $school->id])))->toBeFalse();

    expect(fn () => Holiday::create([
        'school_id' => $school->id,
        'academic_year_id' => $year->id,
        'date' => '2026-08-15',
        'name' => 'Mass Assign Blocked',
    ]))->toThrow(MassAssignmentException::class);

    expect(fn () => Holiday::create([
        'academic_year_id' => $year->id,
        'date' => '2026-08-15',
        'name' => '   ',
    ]))->toThrow(InvalidArgumentException::class, 'A holiday name is required.');

    expect(fn () => Holiday::create([
        'academic_year_id' => $year->id,
        'date' => null,
        'name' => 'Missing Date',
    ]))->toThrow(InvalidArgumentException::class, 'A holiday date is required.');

    $later = app(CreateHoliday::class)->handle($owner, [
        'academic_year_id' => $year->id,
        'date' => '2026-10-02',
        'name' => 'Gandhi Jayanti',
    ]);
    $earlier = app(CreateHoliday::class)->handle($owner, [
        'academic_year_id' => $year->id,
        'date' => '2026-08-15',
        'name' => 'Independence Day',
    ]);

    expect(Holiday::ordered()->pluck('id')->all())->toBe([$earlier->id, $later->id]);
});

it('supports partial updates, concurrency tokens, attendance-session guards on date moves, activity logs, and closed-year precedence', function () {
    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();

    $owner = setupUserWithHolidayRole($school, SchoolRole::Owner);
    $teacher = setupUserWithHolidayRole($school, SchoolRole::Teacher);

    CurrentSchool::set($otherSchool);
    $otherYear = AcademicYear::factory()->for($otherSchool)->current()->create();
    $otherHoliday = Holiday::factory()->for($otherSchool)->for($otherYear)->create([
        'date' => '2026-08-15',
        'name' => 'Other Holiday',
    ]);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create();
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);

    AttendanceSession::factory()
        ->for($school)
        ->for($year)
        ->for($section)
        ->create([
            'date' => '2026-08-14',
            'taken_by' => $owner->id,
            'updated_by' => $owner->id,
        ]);

    $createHoliday = app(CreateHoliday::class);
    $updateHoliday = app(UpdateHoliday::class);
    $deleteHoliday = app(DeleteHoliday::class);

    $holiday = $createHoliday->handle($owner, [
        'academic_year_id' => $year->id,
        'date' => '2026-08-15',
        'name' => 'Independence Day',
    ]);

    $initialToken = $holiday->versionToken();

    // Partial update preserves date while changing name, updates versionToken(), and logs audit changes.
    $renamed = $updateHoliday->handle($owner, $holiday, [
        'name' => 'Independence Day Holiday',
        'expected_version' => $initialToken,
    ]);

    expect($renamed->date->toDateString())->toBe('2026-08-15')
        ->and($renamed->name)->toBe('Independence Day Holiday')
        ->and($renamed->versionToken())->not->toBe($initialToken);

    $activity = Activity::query()
        ->where('log_name', 'holiday')
        ->where('subject_id', $renamed->id)
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->school_id)->toBe($school->id);

    // No-op update with matching version token does not write a redundant activity entry.
    $beforeNoopCount = Activity::where('subject_id', $renamed->id)->count();
    $updateHoliday->handle($owner, $renamed, [
        'date' => '2026-08-15',
        'name' => 'Independence Day Holiday',
        'expected_version' => $renamed->versionToken(),
    ]);
    expect(Activity::where('subject_id', $renamed->id)->count())->toBe($beforeNoopCount);

    // Stale expected_version fails cleanly.
    try {
        $updateHoliday->handle($owner, $renamed, [
            'name' => 'Stale Save',
            'expected_version' => $initialToken,
        ]);
        test()->fail('Expected stale version ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('holiday');
    }

    // Moving a holiday onto a date that has recorded attendance_sessions fails cleanly.
    try {
        $updateHoliday->handle($owner, $renamed, [
            'date' => '2026-08-14',
            'expected_version' => $renamed->versionToken(),
        ]);
        test()->fail('Expected attendance conflict ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('date');
    }

    // Moving a holiday onto an available open-year date succeeds.
    $moved = $updateHoliday->handle($owner, $renamed, [
        'date' => '2026-08-16',
        'expected_version' => $renamed->versionToken(),
    ]);
    expect($moved->date->toDateString())->toBe('2026-08-16');

    // Cross-school holiday actions fail with ModelNotFoundException.
    expect(fn () => $updateHoliday->handle($owner, $otherHoliday, ['name' => 'Hijack']))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => $deleteHoliday->handle($owner, $otherHoliday))
        ->toThrow(ModelNotFoundException::class);

    // Teacher is forbidden from updating holidays.
    expect(fn () => $updateHoliday->handle($teacher, $moved, ['name' => 'Denied']))
        ->toThrow(AuthorizationException::class);

    // Closed year precedence beats stale expected_version on both update and delete.
    $year->is_current = false;
    $year->closed_at = now();
    $year->save();

    try {
        $updateHoliday->handle($owner, $moved, [
            'name' => 'Too Late',
            'expected_version' => 'stale-version',
        ]);
        test()->fail('Expected closed-year ValidationException on update.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('academic_year_id');
    }

    try {
        $deleteHoliday->handle($owner, $moved, 'stale-version');
        test()->fail('Expected closed-year ValidationException on delete.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('academic_year_id');
    }
});
