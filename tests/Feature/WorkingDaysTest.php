<?php

use App\Actions\Attendance\UpdateWeeklyOffDays;
use App\Actions\Holidays\CreateHoliday;
use App\Actions\Holidays\DeleteHoliday;
use App\Actions\Holidays\UpdateHoliday;
use App\Enums\HolidayType;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Livewire\Academics\Holidays\HolidayFormModal;
use App\Livewire\Academics\Holidays\Index as SetupHolidays;
use App\Livewire\Academics\Settings as AcademicsSettings;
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
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

/**
 * Provision an active school member with the given role for working-day tests.
 */
function createWorkingDaysMember(School $school, SchoolRole $role, ?string $name = null): User
{
    $user = User::factory()->create($name !== null ? ['name' => $name] : []);

    Membership::factory()
        ->state(['status' => MembershipStatus::Active])
        ->for($user)
        ->for($school)
        ->create();

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    setPermissionsTeamId(null);

    return $user;
}

test('School::today uses Asia/Kolkata across UTC date boundaries and weekly_off_days defaults to Sunday with mass-assignment protection', function () {
    CarbonImmutable::setTestNow('2026-11-26 23:30:00 UTC');

    $istSchool = School::factory()->active()->create();

    // 23:30 UTC on 26 Nov is 05:00 IST on 27 Nov.
    expect($istSchool->today()->toDateString())->toBe('2026-11-27');

    // 18:29 UTC on 26 Nov is 23:59 IST on 26 Nov.
    CarbonImmutable::setTestNow('2026-11-26 18:29:00 UTC');
    expect($istSchool->today()->toDateString())->toBe('2026-11-26');

    CarbonImmutable::setTestNow('2026-11-26 23:30:00 UTC');

    // Fresh school defaults weekly_off_days to [7] (Sunday) and detects off days correctly.
    expect($istSchool->weeklyOffDays())->toBe([7])
        ->and($istSchool->isWeeklyOff(CarbonImmutable::parse('2026-11-29')))->toBeTrue() // Sunday
        ->and($istSchool->isWeeklyOff(CarbonImmutable::parse('2026-11-28')))->toBeFalse() // Saturday
        ->and($istSchool->isWeeklyOff(CarbonImmutable::parse('2026-11-30')))->toBeFalse(); // Monday

    // Explicit empty array remains [] (never confused with null fallback [7]).
    $istSchool->weekly_off_days = [];
    $istSchool->save();
    $istSchool->refresh();

    expect($istSchool->weeklyOffDays())->toBe([])
        ->and($istSchool->isWeeklyOff(CarbonImmutable::parse('2026-11-29')))->toBeFalse();

    // Direct null falls back safely to [7].
    $istSchool->weekly_off_days = null;
    expect($istSchool->weeklyOffDays())->toBe([7]);

    // weekly_off_days is guarded against mass assignment.
    expect(fn () => School::create([
        'name' => 'Mass Assign Guard',
        'weekly_off_days' => [6, 7],
    ]))->toThrow(MassAssignmentException::class);

    expect(fn () => $istSchool->fill(['weekly_off_days' => [6, 7]]))
        ->toThrow(MassAssignmentException::class);
});

test('UpdateWeeklyOffDays enforces attendance.manage, validates weekday bounds, keeps one working day, and logs changes', function () {
    $school = School::factory()->active()->create();
    $owner = createWorkingDaysMember($school, SchoolRole::Owner);
    $admin = createWorkingDaysMember($school, SchoolRole::Admin);
    $teacher = createWorkingDaysMember($school, SchoolRole::Teacher);
    $accountant = createWorkingDaysMember($school, SchoolRole::Accountant);
    $parent = createWorkingDaysMember($school, SchoolRole::Parent);
    $student = createWorkingDaysMember($school, SchoolRole::Student);

    CurrentSchool::set($school);

    $action = app(UpdateWeeklyOffDays::class);

    foreach ([$teacher, $accountant, $parent, $student] as $unauthorized) {
        setPermissionsTeamId($school->id);
        expect(fn () => $action->handle($unauthorized, [6, 7]))->toThrow(AuthorizationException::class);
    }

    setPermissionsTeamId($school->id);

    // Rejects invalid bounds, duplicates, and marking every day off.
    expect(fn () => $action->handle($owner, [0, 7], $school->weeklyOffDaysVersionToken()))->toThrow(ValidationException::class);
    expect(fn () => $action->handle($owner, [8], $school->weeklyOffDaysVersionToken()))->toThrow(ValidationException::class);
    expect(fn () => $action->handle($owner, [7, 7], $school->weeklyOffDaysVersionToken()))->toThrow(ValidationException::class);
    expect(fn () => $action->handle($owner, [1, 2, 3, 4, 5, 6, 7], $school->weeklyOffDaysVersionToken()))->toThrow(ValidationException::class);

    // Owner saves unsorted string/int weekdays -> stored sorted as [6, 7] with audit entry.
    $updated = $action->handle($owner, ['7', 6], $school->weeklyOffDaysVersionToken());
    expect($updated->weeklyOffDays())->toBe([6, 7]);

    $logCountAfterSave = Activity::query()->where('event', 'weekly_off_days_updated')->count();
    expect($logCountAfterSave)->toBe(1);

    // Re-saving same days is idempotent with no duplicate log entry.
    $action->handle($admin, [6, 7], $updated->weeklyOffDaysVersionToken());
    expect(Activity::query()->where('event', 'weekly_off_days_updated')->count())->toBe(1);

    // Admin can configure 0 weekly off days (7-day schedule).
    $zeroOff = $action->handle($admin, [], $updated->weeklyOffDaysVersionToken());
    expect($zeroOff->weeklyOffDays())->toBe([]);
});

test('holidays schema composite FKs prevent cross-school years, enforce school+date uniqueness, and guard closed years', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    CurrentSchool::set($schoolA);
    $yearA = AcademicYear::factory()->for($schoolA)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $closedYearA = AcademicYear::factory()->for($schoolA)->closed()->create([
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    // Composite FK (school_id, academic_year_id) refuses cross-school year link even when CurrentSchool matches schoolA.
    CurrentSchool::set($schoolA);
    $crossHoliday = new Holiday([
        'academic_year_id' => $yearB->id,
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
        'name' => 'Cross School Independence Day',
    ]);
    expect(fn () => $crossHoliday->save())->toThrow(QueryException::class);

    // Inverted range fails model validation, and valid range succeeds across different schools.
    $holidayA = Holiday::factory()->for($schoolA)->for($yearA)->create([
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
        'name' => 'Independence Day',
    ]);
    expect(fn () => Holiday::factory()->for($schoolA)->for($yearA)->create([
        'starts_on' => '2026-08-16',
        'ends_on' => '2026-08-15',
        'name' => 'Inverted Holiday',
    ]))->toThrow(InvalidArgumentException::class);

    CurrentSchool::set($schoolB);
    $holidayB = Holiday::factory()->for($schoolB)->for($yearB)->create([
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-17',
        'name' => 'Independence Break',
    ]);
    expect($holidayB->starts_on->toDateString())->toBe('2026-08-15')
        ->and($holidayB->ends_on->toDateString())->toBe('2026-08-17');

    // Referential integrity blocks deleting a non-current academic year while holidays exist.
    CurrentSchool::set($schoolA);
    $deletableCandidateYear = AcademicYear::factory()->for($schoolA)->create([
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);
    Holiday::factory()->for($schoolA)->for($deletableCandidateYear)->create([
        'starts_on' => '2027-08-15',
        'ends_on' => '2027-08-15',
        'name' => 'FK Guard Holiday',
    ]);
    expect(fn () => $deletableCandidateYear->delete())->toThrow(QueryException::class);

    // Model guard rejects creating or saving a holiday in a closed academic year.
    expect(fn () => Holiday::create([
        'academic_year_id' => $closedYearA->id,
        'starts_on' => '2025-08-15',
        'ends_on' => '2025-08-15',
        'name' => 'Closed Year Holiday',
    ]))->toThrow(LogicException::class);

    $holidayA->academic_year_id = $closedYearA->id;
    expect(fn () => $holidayA->save())->toThrow(LogicException::class);
});

test('CreateHoliday, UpdateHoliday, and DeleteHoliday enforce attendance.manage, date bounds, uniqueness, closed years, and tenant isolation', function () {
    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();

    $owner = createWorkingDaysMember($school, SchoolRole::Owner);
    $admin = createWorkingDaysMember($school, SchoolRole::Admin);
    $teacher = createWorkingDaysMember($school, SchoolRole::Teacher);
    $accountant = createWorkingDaysMember($school, SchoolRole::Accountant);
    $parent = createWorkingDaysMember($school, SchoolRole::Parent);
    $student = createWorkingDaysMember($school, SchoolRole::Student);
    $otherOwner = createWorkingDaysMember($otherSchool, SchoolRole::Owner);

    CurrentSchool::set($otherSchool);
    $otherYear = AcademicYear::factory()->for($otherSchool)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    CurrentSchool::set($school);
    $openYear = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $closedYear = AcademicYear::factory()->for($school)->closed()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);

    $createHoliday = app(CreateHoliday::class);
    $updateHoliday = app(UpdateHoliday::class);
    $deleteHoliday = app(DeleteHoliday::class);

    foreach ([$teacher, $accountant, $parent, $student] as $unauthorized) {
        setPermissionsTeamId($school->id);
        expect(fn () => $createHoliday->handle($unauthorized, [
            'academic_year_id' => $openYear->id,
            'starts_on' => '2026-08-15',
            'name' => 'Independence Day',
        ]))->toThrow(AuthorizationException::class);
    }

    setPermissionsTeamId($school->id);

    // Date outside academic year bounds is rejected.
    expect(fn () => $createHoliday->handle($owner, [
        'academic_year_id' => $openYear->id,
        'starts_on' => '2026-03-31',
        'name' => 'Too Early',
    ]))->toThrow(ValidationException::class);

    expect(fn () => $createHoliday->handle($owner, [
        'academic_year_id' => $openYear->id,
        'starts_on' => '2027-03-30',
        'ends_on' => '2027-04-01',
        'name' => 'Too Late',
    ]))->toThrow(ValidationException::class);

    // Closed academic year is rejected.
    expect(fn () => $createHoliday->handle($owner, [
        'academic_year_id' => $closedYear->id,
        'starts_on' => '2025-08-15',
        'name' => 'Closed Year Holiday',
    ]))->toThrow(ValidationException::class);

    // Disallowed leading '=' or '@' formula characters are rejected.
    expect(fn () => $createHoliday->handle($owner, [
        'academic_year_id' => $openYear->id,
        'starts_on' => '2026-08-15',
        'name' => '=cmd|calc',
    ]))->toThrow(ValidationException::class);

    // Cross-school year lookup fails validation cleanly.
    expect(fn () => $createHoliday->handle($owner, [
        'academic_year_id' => $otherYear->id,
        'starts_on' => '2026-08-15',
        'name' => 'Other School Holiday',
    ]))->toThrow(ValidationException::class);

    // Owner creates single-day and multi-day holidays cleanly inside year bounds (including inclusive start/end dates).
    $holiday = $createHoliday->handle($owner, [
        'academic_year_id' => $openYear->id,
        'starts_on' => '2026-08-15',
        'name' => '  Independence Day  ',
    ]);
    $vacation = $createHoliday->handle($admin, [
        'academic_year_id' => $openYear->id,
        'starts_on' => '2026-12-25',
        'ends_on' => '2027-01-01',
        'name' => 'Christmas Vacation',
    ]);
    $boundaryHoliday = $createHoliday->handle($admin, [
        'academic_year_id' => $openYear->id,
        'starts_on' => '2027-03-31',
        'name' => 'Year End Holiday',
    ]);

    expect($holiday->name)->toBe('Independence Day')
        ->and($holiday->starts_on->toDateString())->toBe('2026-08-15')
        ->and($holiday->ends_on->toDateString())->toBe('2026-08-15')
        ->and($vacation->starts_on->toDateString())->toBe('2026-12-25')
        ->and($vacation->ends_on->toDateString())->toBe('2027-01-01')
        ->and($boundaryHoliday->starts_on->toDateString())->toBe('2027-03-31');

    // Admin updates holiday cleanly.
    $updatedHoliday = $updateHoliday->handle($admin, $holiday, [
        'starts_on' => '2026-08-15',
        'name' => 'Independence Day (India)',
        'expected_version' => $holiday->versionToken(),
    ]);
    expect($updatedHoliday->name)->toBe('Independence Day (India)');

    // Overlapping date or vacation span fails cleanly.
    expect(fn () => $createHoliday->handle($admin, [
        'academic_year_id' => $openYear->id,
        'starts_on' => '2026-12-28',
        'ends_on' => '2027-01-03',
        'name' => 'Overlapping Break',
    ]))->toThrow(ValidationException::class);

    // Unauthorized actors cannot delete holidays.
    expect(fn () => $deleteHoliday->handle($teacher, $updatedHoliday))
        ->toThrow(AuthorizationException::class);

    // Closing the year afterwards blocks DeleteHoliday both in action and model guard.
    $openYear->closed_at = now();
    $openYear->is_current = false;
    $openYear->save();

    expect(fn () => $deleteHoliday->handle($owner, $updatedHoliday))
        ->toThrow(ValidationException::class);
    expect(fn () => $updatedHoliday->fresh()->delete())
        ->toThrow(LogicException::class);

    // Admin removes open-year holiday cleanly (re-open by creating fresh year).
    $secondOpenYear = AcademicYear::factory()->for($school)->create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);
    $removable = $createHoliday->handle($admin, [
        'academic_year_id' => $secondOpenYear->id,
        'starts_on' => '2027-10-02',
        'name' => 'Gandhi Jayanti',
    ]);
    $deleteHoliday->handle($admin, $removable, $removable->versionToken());

    expect(Holiday::query()->whereKey($removable->id)->exists())->toBeFalse();

    // Cross-school holiday removal is blocked by tenant scope and ModelNotFoundException.
    CurrentSchool::set($otherSchool);
    setPermissionsTeamId($otherSchool->id);
    $otherHoliday = $createHoliday->handle($otherOwner, [
        'academic_year_id' => $otherYear->id,
        'starts_on' => '2026-08-15',
        'name' => 'Other Holiday',
    ]);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    expect(fn () => $deleteHoliday->handle($owner, $otherHoliday))
        ->toThrow(ModelNotFoundException::class);

    Livewire::actingAs($owner)
        ->test(SetupHolidays::class)
        ->call('confirmDelete', $otherHoliday->id)
        ->assertNotFound();
});

test('CreateHoliday rejects a range where attendance_sessions already exist', function () {
    $school = School::factory()->active()->create();
    $owner = createWorkingDaysMember($school, SchoolRole::Owner);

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

    expect(fn () => $createHoliday->handle($owner, [
        'academic_year_id' => $year->id,
        'starts_on' => '2026-08-12',
        'ends_on' => '2026-08-16',
        'name' => 'Surprise Closure',
    ]))->toThrow(ValidationException::class);

    $validHoliday = $createHoliday->handle($owner, [
        'academic_year_id' => $year->id,
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-16',
        'name' => 'Independence Weekend',
    ]);
    expect($validHoliday->starts_on->toDateString())->toBe('2026-08-15')
        ->and($validHoliday->ends_on->toDateString())->toBe('2026-08-16');
});

test('Academics Settings and Holidays tabs enforce permissions, remove the standalone sidebar link, and support full UI workflows', function () {
    $school = School::factory()->active()->create([
        'name' => 'Sunrise Public School',
    ]);
    $otherSchool = School::factory()->active()->create();

    $owner = createWorkingDaysMember($school, SchoolRole::Owner);
    $admin = createWorkingDaysMember($school, SchoolRole::Admin);
    $teacher = createWorkingDaysMember($school, SchoolRole::Teacher);
    $accountant = createWorkingDaysMember($school, SchoolRole::Accountant);
    $parent = createWorkingDaysMember($school, SchoolRole::Parent);
    $student = createWorkingDaysMember($school, SchoolRole::Student);
    $outsider = createWorkingDaysMember($otherSchool, SchoolRole::Owner);

    CurrentSchool::set($school);
    $openYear = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $closedYear = AcademicYear::factory()->for($school)->closed()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);

    $settingsUrl = route('academics.index', ['school' => $school->id, 'tab' => 'settings']);
    $holidaysUrl = route('academics.index', ['school' => $school->id, 'tab' => 'holidays']);
    $academicsUrl = route('academics.index', ['school' => $school->id]);

    expect(Route::has('setup.holidays'))->toBeFalse()
        ->and(Route::has('schools.settings'))->toBeFalse();

    // Owner and Admin access both tabs in Academics, see the Settings tab, and no longer see standalone Settings/Holidays sidebar links.
    $this->actingAs($owner)->get($settingsUrl)
        ->assertOk()
        ->assertSeeLivewire(AcademicsSettings::class)
        ->assertSee('Attendance settings')
        ->assertSee('Choose the weekly off days for Sunrise Public School.')
        ->assertDontSee('Today is')
        ->assertDontSee('Asia/Kolkata')
        ->assertSee($academicsUrl, false)
        ->assertDontSee('data-test="sidebar-attendance-settings"', false)
        ->assertDontSee('data-test="sidebar-holidays"', false)
        ->assertDontSee('/setup/holidays', false);

    $this->actingAs($admin)->get($holidaysUrl)
        ->assertOk()
        ->assertSee('Holidays')
        ->assertSee('data-test="tab-settings"', false)
        ->assertDontSee('data-test="sidebar-attendance-settings"', false);

    // Teacher can view Holidays (read-only) without Settings tab, and ?tab=settings falls back cleanly; Settings component returns 403.
    $this->actingAs($teacher)->get($holidaysUrl)
        ->assertOk()
        ->assertSee('Holidays')
        ->assertDontSee('data-test="tab-settings"', false)
        ->assertDontSee('data-test="sidebar-attendance-settings"', false)
        ->assertDontSee('data-test="add-holiday-button"', false);

    $this->actingAs($teacher)->get($settingsUrl)
        ->assertOk()
        ->assertDontSee('data-test="tab-settings"', false)
        ->assertDontSeeLivewire(AcademicsSettings::class);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    Livewire::actingAs($teacher)
        ->test(AcademicsSettings::class)
        ->assertForbidden();

    // Accountant lacks AttendanceView and AttendanceManage so Academics omits Holidays & Settings tabs and falls back cleanly.
    CurrentSchool::forget();
    $this->actingAs($accountant)->get($settingsUrl)
        ->assertOk()
        ->assertDontSee('data-test="tab-settings"', false)
        ->assertDontSeeLivewire(AcademicsSettings::class);

    $this->actingAs($accountant)->get($holidaysUrl)
        ->assertOk()
        ->assertDontSee('data-test="tab-holidays"', false)
        ->assertDontSee('data-test="tab-settings"', false)
        ->assertDontSee('Plan public and school holidays');

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    Livewire::actingAs($accountant)
        ->test(SetupHolidays::class)
        ->assertForbidden();

    Livewire::actingAs($accountant)
        ->test(AcademicsSettings::class)
        ->assertForbidden();

    CurrentSchool::forget();

    // Parent and Student are 403 on both; outsider is 404.
    foreach ([$parent, $student] as $denied) {
        $this->actingAs($denied)->get($settingsUrl)->assertForbidden();
        $this->actingAs($denied)->get($holidaysUrl)->assertForbidden();
    }

    $this->actingAs($outsider)->get($settingsUrl)->assertNotFound();
    $this->actingAs($outsider)->get($holidaysUrl)->assertNotFound();

    // Livewire Academics\Settings workflow.
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    Livewire::actingAs($owner)
        ->test(AcademicsSettings::class)
        ->assertSet('weeklyOffMap.7', true)
        ->assertSet('weeklyOffMap.6', false)
        ->set('weeklyOffMap.6', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Weekly off days updated.');

    expect($school->fresh()->weeklyOffDays())->toBe([6, 7]);

    // Saving without changing any day writes nothing and says so.
    $updatedAt = $school->fresh()->updated_at;

    Livewire::actingAs($owner)
        ->test(AcademicsSettings::class)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'No changes to save.');

    expect($school->fresh()->updated_at?->equalTo($updatedAt))->toBeTrue();

    // Selecting all 7 weekdays as off shows validation error and keeps the user's ticks for correction.
    $allOffLw = Livewire::actingAs($owner)->test(AcademicsSettings::class);
    foreach (range(1, 7) as $day) {
        $allOffLw->set("weeklyOffMap.{$day}", true);
    }
    $allOffLw->call('save')
        ->assertHasErrors(['weekly_off_days'])
        ->assertHasNoErrors(['school'])
        ->assertSet('weeklyOffMap.1', true)
        ->assertSet('weeklyOffMap.5', true);

    // Livewire Setup\Holidays modal workflow: add single/multi-day, validate bounds, edit, remove, and closed-year read-only mode.
    $holidayLw = Livewire::actingAs($owner)
        ->test(SetupHolidays::class)
        ->assertSee('2026-27');

    $holidayModal = Livewire::actingAs($owner)
        ->test(HolidayFormModal::class)
        ->call('openCreateModal', $openYear->id)
        ->set('form.starts_on', '2026-03-15')
        ->set('form.name', 'Outside Year')
        ->call('save')
        ->assertHasErrors(['form.starts_on'])
        ->set('form.starts_on', '2026-08-15')
        ->set('form.ends_on', '')
        ->set('form.name', 'Independence Day')
        ->call('save')
        ->assertHasNoErrors();

    $holidayLw->dispatch(HolidayFormModal::HOLIDAYS_CHANGED_EVENT)
        ->assertSeeHtmlInOrder(['Independence Day', '15/08/2026', '1 day', 'General']);

    $createdHoliday = Holiday::query()->where('name', 'Independence Day')->firstOrFail();

    // Edit modal extends single-day holiday into multi-day break cleanly.
    $holidayModal->call('openEditModal', $createdHoliday->id)
        ->set('form.ends_on', '2026-08-17')
        ->set('form.name', 'Independence Day Break')
        ->set('form.type', HolidayType::Vacation->value)
        ->call('save')
        ->assertHasNoErrors();

    $holidayLw->dispatch(HolidayFormModal::HOLIDAYS_CHANGED_EVENT)
        ->assertSeeHtmlInOrder(['Independence Day Break', '15/08/2026 – 17/08/2026', '3 days', 'Vacation']);

    // Switching to closed year displays read-only notice and hides add/edit/delete controls.
    $holidayLw->set('academic_year_id', $closedYear->id)
        ->assertSee('data-test="closed-year-notice"', false)
        ->assertDontSee('data-test="add-holiday-button"', false);

    // Switch back to open year and delete the holiday via the confirmation modal.
    $holidayLw->set('academic_year_id', $openYear->id)
        ->call('confirmDelete', $createdHoliday->id)
        ->assertSet('showDeleteModal', true)
        ->call('delete')
        ->assertHasNoErrors();

    expect(Holiday::query()->whereKey($createdHoliday->id)->exists())->toBeFalse();

    // Teacher cannot invoke Livewire holiday mutations directly.
    Livewire::actingAs($teacher)
        ->test(HolidayFormModal::class)
        ->set('form.starts_on', '2026-10-02')
        ->set('form.name', 'Gandhi Jayanti')
        ->call('save')
        ->assertForbidden();
});
