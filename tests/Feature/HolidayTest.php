<?php

use App\Actions\Holidays\CreateHoliday;
use App\Actions\Holidays\DeleteHoliday;
use App\Actions\Holidays\UpdateHoliday;
use App\Enums\HolidayType;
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
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
        'name' => 'School A Holiday',
    ]);

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->current()->create();
    Holiday::factory()->for($schoolB)->for($yearB)->create([
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
        'name' => 'School B Holiday',
    ]);

    CurrentSchool::set($schoolA);

    expect(Holiday::pluck('id')->all())->toBe([$holidayA->id]);
});

it('guards mass assignment of school_id and enforces saving invariants, ordered/range scopes, and forceDelete denial', function () {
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
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
        'name' => 'Mass Assign Blocked',
    ]))->toThrow(MassAssignmentException::class);

    expect(fn () => Holiday::create([
        'academic_year_id' => $year->id,
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
        'name' => '   ',
    ]))->toThrow(InvalidArgumentException::class, 'A holiday name is required.');

    expect(fn () => Holiday::create([
        'academic_year_id' => $year->id,
        'starts_on' => null,
        'ends_on' => null,
        'name' => 'Missing Date',
    ]))->toThrow(InvalidArgumentException::class, 'Both start date and end date are required for a holiday.');

    expect(fn () => Holiday::create([
        'academic_year_id' => $year->id,
        'starts_on' => '2026-08-16',
        'ends_on' => '2026-08-15',
        'name' => 'Inverted Range',
    ]))->toThrow(InvalidArgumentException::class, 'The holiday end date must be on or after the start date.');

    expect(fn () => Holiday::create([
        'academic_year_id' => $year->id,
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
        'name' => 'Null Type',
        'type' => null,
    ]))->toThrow(InvalidArgumentException::class, 'A valid holiday type is required.');

    expect(fn () => Holiday::create([
        'academic_year_id' => $year->id,
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
        'name' => 'Invalid Type',
        'type' => 'seasonal',
    ]))->toThrow(ValueError::class);

    $vacation = app(CreateHoliday::class)->handle($owner, [
        'academic_year_id' => $year->id,
        'starts_on' => '2026-12-25',
        'ends_on' => '2027-01-01',
        'name' => 'Christmas Vacation',
        'type' => HolidayType::Vacation->value,
    ]);
    $singleDay = app(CreateHoliday::class)->handle($owner, [
        'academic_year_id' => $year->id,
        'starts_on' => '2026-08-15',
        'name' => 'Independence Day',
    ]);

    expect(Holiday::ordered()->pluck('id')->all())->toBe([$singleDay->id, $vacation->id])
        ->and($vacation->isMultiDay())->toBeTrue()
        ->and($vacation->isVacation())->toBeTrue()
        ->and($vacation->isGeneral())->toBeFalse()
        ->and($vacation->type)->toBe(HolidayType::Vacation)
        ->and($vacation->dayCount())->toBe(8)
        ->and($vacation->formattedDateRange())->toBe('25/12/2026 – 01/01/2027')
        ->and($vacation->formattedDuration())->toBe('8 days')
        ->and($singleDay->isMultiDay())->toBeFalse()
        ->and($singleDay->isGeneral())->toBeTrue()
        ->and($singleDay->isVacation())->toBeFalse()
        ->and($singleDay->type)->toBe(HolidayType::General)
        ->and($singleDay->dayCount())->toBe(1)
        ->and($singleDay->formattedDateRange())->toBe('15/08/2026')
        ->and($singleDay->formattedDuration())->toBe('1 day')
        ->and(Holiday::coveringDate('2026-12-28')->pluck('id')->all())->toBe([$vacation->id])
        ->and(Holiday::coveringDate('2027-01-02')->count())->toBe(0);

    // AcademicYear::strandedDateBounds catches shrinking across multi-day holiday bounds.
    $stranded = $year->strandedDateBounds('2026-04-01', '2026-12-31');
    expect($stranded['latest_after_end']?->toDateString())->toBe('2027-01-01');
});

it('supports single/multi-day creation, partial updates, concurrency tokens, overlap & attendance guards, activity logs, and closed-year precedence', function () {
    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();

    $owner = setupUserWithHolidayRole($school, SchoolRole::Owner);
    $teacher = setupUserWithHolidayRole($school, SchoolRole::Teacher);

    CurrentSchool::set($otherSchool);
    $otherYear = AcademicYear::factory()->for($otherSchool)->current()->create();
    $otherHoliday = Holiday::factory()->for($otherSchool)->for($otherYear)->create([
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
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

    $vacation = $createHoliday->handle($owner, [
        'academic_year_id' => $year->id,
        'starts_on' => '2026-12-25',
        'ends_on' => '2027-01-01',
        'name' => 'Christmas Vacation',
        'type' => HolidayType::Vacation->value,
    ]);

    $initialToken = $vacation->versionToken();

    // Invalid type is rejected cleanly at the action validation boundary.
    try {
        $createHoliday->handle($owner, [
            'academic_year_id' => $year->id,
            'starts_on' => '2026-10-20',
            'name' => 'Invalid Holiday',
            'type' => 'seasonal',
        ]);
        test()->fail('Expected invalid holiday type ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('type');
    }

    // Multi-day holiday blocks creating an attendance session on any covered day.
    expect($owner->can('create', [AttendanceSession::class, $section, '2026-12-28']))->toBeFalse();

    // Partial update preserves starts_on, ends_on, and type while renaming, updates versionToken(), and logs audit changes.
    $renamed = $updateHoliday->handle($owner, $vacation, [
        'name' => 'Winter Vacation',
        'expected_version' => $initialToken,
    ]);

    expect($renamed->starts_on->toDateString())->toBe('2026-12-25')
        ->and($renamed->ends_on->toDateString())->toBe('2027-01-01')
        ->and($renamed->name)->toBe('Winter Vacation')
        ->and($renamed->type)->toBe(HolidayType::Vacation)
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
        'starts_on' => '2026-12-25',
        'ends_on' => '2027-01-01',
        'name' => 'Winter Vacation',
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

    // Creating a second holiday overlapping the vacation fails cleanly.
    try {
        $createHoliday->handle($owner, [
            'academic_year_id' => $year->id,
            'starts_on' => '2026-12-30',
            'ends_on' => '2027-01-05',
            'name' => 'New Year Break',
        ]);
        test()->fail('Expected overlapping holiday ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('starts_on');
    }

    // Moving a holiday so its range spans a recorded attendance session fails cleanly.
    $holidayTwo = $createHoliday->handle($owner, [
        'academic_year_id' => $year->id,
        'starts_on' => '2026-08-15',
        'name' => 'Independence Day',
    ]);

    try {
        $updateHoliday->handle($owner, $holidayTwo, [
            'starts_on' => '2026-08-13',
            'ends_on' => '2026-08-16',
            'expected_version' => $holidayTwo->versionToken(),
        ]);
        test()->fail('Expected attendance conflict ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('starts_on');
    }

    // Expanding a single-day holiday into a conflict-free range and collapsing via ends_on: '' both succeed.
    $expanded = $updateHoliday->handle($owner, $holidayTwo, [
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-17',
        'expected_version' => $holidayTwo->versionToken(),
    ]);
    expect($expanded->dayCount())->toBe(3);

    $collapsed = $updateHoliday->handle($owner, $expanded, [
        'starts_on' => '2026-08-16',
        'ends_on' => '',
        'expected_version' => $expanded->versionToken(),
    ]);
    expect($collapsed->starts_on->toDateString())->toBe('2026-08-16')
        ->and($collapsed->ends_on->toDateString())->toBe('2026-08-16')
        ->and($collapsed->isMultiDay())->toBeFalse();

    // Cross-school holiday actions fail with ModelNotFoundException.
    expect(fn () => $updateHoliday->handle($owner, $otherHoliday, ['name' => 'Hijack']))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => $deleteHoliday->handle($owner, $otherHoliday))
        ->toThrow(ModelNotFoundException::class);

    // Teacher is forbidden from updating holidays.
    expect(fn () => $updateHoliday->handle($teacher, $collapsed, ['name' => 'Denied']))
        ->toThrow(AuthorizationException::class);

    // Closed year precedence beats stale expected_version on both update and delete.
    $year->is_current = false;
    $year->closed_at = now();
    $year->save();

    try {
        $updateHoliday->handle($owner, $collapsed, [
            'name' => 'Too Late',
            'expected_version' => 'stale-version',
        ]);
        test()->fail('Expected closed-year ValidationException on update.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('academic_year_id');
    }

    try {
        $deleteHoliday->handle($owner, $collapsed, 'stale-version');
        test()->fail('Expected closed-year ValidationException on delete.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('academic_year_id');
    }
});
