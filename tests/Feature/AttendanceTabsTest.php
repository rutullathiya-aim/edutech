<?php

use App\Actions\Attendance\ExportMonthlyAttendance;
use App\Actions\Attendance\TakeAttendance;
use App\Enums\AttendanceStatus;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Livewire\Attendance\DailyAttendance\Index as DailyAttendance;
use App\Livewire\Attendance\MonthlyAttendance\Index as MonthlyAttendance;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    CarbonImmutable::setTestNow('2026-11-26 09:00:00 Asia/Kolkata');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

/**
 * Provision an active school member for attendance tab tests.
 */
function createTabsMember(School $school, SchoolRole $role, string $name): User
{
    $user = User::factory()->create(['name' => $name]);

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

/**
 * Create a current year with Class 4 A (taught by the teacher), B, and C, then select the school.
 *
 * @return array{year: AcademicYear, sectionA: Section, sectionB: Section, sectionC: Section}
 */
function createTabsStructure(School $school, User $teacher): array
{
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 4', 'sort_order' => 4]);

    $sectionA = Section::factory()->for($school)->for($year)->for($schoolClass)->create([
        'name' => 'A',
        'class_teacher_user_id' => $teacher->id,
    ]);
    $sectionB = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'B']);
    $sectionC = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'C']);

    return compact('year', 'sectionA', 'sectionB', 'sectionC');
}

function enrollTabsStudent(School $school, AcademicYear $year, Section $section, string $name, int $rollNumber): Enrollment
{
    $student = Student::factory()->for($school)->create(['name' => $name]);

    return Enrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $student->id,
        'academic_year_id' => $year->id,
        'section_id' => $section->id,
        'roll_number' => $rollNumber,
        'enrolled_on' => '2026-04-01',
    ]);
}

/**
 * Take a new register for a section and date.
 *
 * @param  array<string, AttendanceStatus>  $statuses
 * @param  array<string, string>  $remarks
 */
function takeTabsRegister(User $actor, Section $section, string $date, array $statuses, array $remarks = []): void
{
    app(TakeAttendance::class)->handle(
        $actor,
        $section,
        $date,
        array_map(static fn (AttendanceStatus $status): string => $status->value, $statuses),
        0,
        $remarks,
    );
}

test('Daily registers show each section state, filter by class, section, and register state, and keep the date in range', function () {
    $school = School::factory()->active()->create();
    $admin = createTabsMember($school, SchoolRole::Admin, 'Ramesh Admin');
    $teacher = createTabsMember($school, SchoolRole::Teacher, 'Priya Teacher');
    ['year' => $year, 'sectionA' => $sectionA, 'sectionB' => $sectionB, 'sectionC' => $sectionC] = createTabsStructure($school, $teacher);

    $aarav = enrollTabsStudent($school, $year, $sectionA, 'Aarav Shah', 1);
    $diya = enrollTabsStudent($school, $year, $sectionA, 'Diya Patel', 2);
    enrollTabsStudent($school, $year, $sectionB, 'Bela Rao', 1);

    $classFive = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);
    $sectionD = Section::factory()->for($school)->for($year)->for($classFive)->create(['name' => 'A']);

    takeTabsRegister($teacher, $sectionA, '2026-11-26', [
        $aarav->id => AttendanceStatus::Present,
        $diya->id => AttendanceStatus::Absent,
    ]);

    $teacherMembership = Membership::query()->where('school_id', $school->id)->where('user_id', $teacher->id)->firstOrFail();
    StaffProfile::factory()->active()->for($school)->for($teacherMembership)->create();

    $rowFor = static fn (Section $section): string => 'data-test="daily-row-'.$section->id.'"';

    Livewire::actingAs($admin)->test(DailyAttendance::class)
        ->assertSee('data-test="daily-teacher-link-'.$sectionA->id.'"', false)
        ->assertSee(route('staff.show', ['school' => $school->id, 'membership' => $teacherMembership->id]), false)
        ->assertSeeInOrder(['data-test="daily-marked-by-'.$sectionA->id.'"', 'Marked ', 'by', 'data-test="marked-by-taken-link"', 'Priya Teacher'], false)
        ->assertSeeInOrder(['data-test="daily-status-counts-'.$sectionA->id.'"', '1 P', '1 A', '0 L', '0 H', '0 LV'], false)
        ->assertDontSee('data-test="daily-summary"', false)
        ->assertSee('data-test="status-marked-'.$sectionA->id.'"', false)
        ->assertSee('data-test="status-unmarked-'.$sectionB->id.'"', false)
        ->assertSee('data-test="status-no-students-'.$sectionC->id.'"', false)
        ->assertSee('data-test="edit-attendance-'.$sectionA->id.'"', false)
        ->assertSee('data-test="take-attendance-'.$sectionB->id.'"', false)
        ->assertDontSee('data-test="take-attendance-'.$sectionC->id.'"', false)
        ->assertDontSee('data-test="daily-search"', false)
        ->set('sectionFilter', $sectionB->id)
        ->assertSet('sectionFilter', '')
        ->set('classFilter', $sectionA->class_id)
        ->assertSee($rowFor($sectionA), false)
        ->assertSee($rowFor($sectionB), false)
        ->assertDontSee($rowFor($sectionD), false)
        ->set('sectionFilter', $sectionB->id)
        ->assertSee($rowFor($sectionB), false)
        ->assertDontSee($rowFor($sectionA), false)
        ->set('classFilter', $classFive->id)
        ->assertSet('sectionFilter', '')
        ->assertSee($rowFor($sectionD), false)
        ->assertDontSee($rowFor($sectionB), false)
        ->set('classFilter', 'not-a-class')
        ->assertSet('classFilter', '')
        ->set('registerFilter', 'not_marked')
        ->assertSee($rowFor($sectionB), false)
        ->assertDontSee($rowFor($sectionA), false)
        ->assertDontSee($rowFor($sectionC), false)
        ->set('registerFilter', 'no_students')
        ->assertSet('registerFilter', '')
        ->set('registerFilter', 'not-a-filter')
        ->assertSet('registerFilter', '')
        ->set('date', 'not-a-date')
        ->assertSet('date', '2026-11-26')
        ->set('date', '2026-12-01')
        ->assertSet('date', '2026-11-26')
        ->call('shiftDate', 7)
        ->assertSet('date', '2026-11-26')
        ->call('shiftDate', -1)
        ->assertSet('date', '2026-11-25')
        ->assertSee('data-test="status-unmarked-'.$sectionA->id.'"', false);

    // Class teachers see only their sections, take registers up to 2 days back, and older registers open read-only.
    Livewire::actingAs($teacher)->test(DailyAttendance::class)
        ->assertSee('data-test="edit-attendance-'.$sectionA->id.'"', false)
        ->assertDontSee('data-test="daily-teacher-link-'.$sectionA->id.'"', false)
        ->assertDontSee('data-test="marked-by-taken-link"', false)
        ->assertSeeInOrder(['data-test="daily-marked-by-'.$sectionA->id.'"', 'by', 'Priya Teacher'], false)
        ->assertDontSee($rowFor($sectionB), false)
        ->call('shiftDate', -1)
        ->assertSee('data-test="take-attendance-'.$sectionA->id.'"', false)
        ->set('date', '2026-11-23')
        ->assertSee('data-test="view-attendance-'.$sectionA->id.'"', false)
        ->assertDontSee('data-test="take-attendance-'.$sectionA->id.'"', false);
});

test('Monthly attendance tab shows the section grid and reports a refused export as a toast', function () {
    $school = School::factory()->active()->create();
    $admin = createTabsMember($school, SchoolRole::Admin, 'Ramesh Admin');
    $teacher = createTabsMember($school, SchoolRole::Teacher, 'Priya Teacher');
    ['year' => $year, 'sectionA' => $sectionA] = createTabsStructure($school, $teacher);

    $aarav = enrollTabsStudent($school, $year, $sectionA, 'Aarav Shah', 1);
    $diya = enrollTabsStudent($school, $year, $sectionA, 'Diya Patel', 2);

    takeTabsRegister($admin, $sectionA, '2026-11-02', [
        $aarav->id => AttendanceStatus::Present,
        $diya->id => AttendanceStatus::Absent,
    ]);

    $component = Livewire::actingAs($admin)->test(MonthlyAttendance::class, ['sectionId' => $sectionA->id, 'month' => '2026-11'])
        ->assertSee('data-test="monthly-register-grid"', false)
        ->assertSee('data-test="register-row-'.$aarav->id.'"', false)
        ->assertSee('data-test="register-row-'.$diya->id.'"', false)
        ->assertSee('Present each day');

    $rateKey = ExportMonthlyAttendance::rateLimitKey($school->id, $admin->id);

    for ($attempt = 0; $attempt < ExportMonthlyAttendance::HOURLY_LIMIT; $attempt++) {
        RateLimiter::hit($rateKey, 3600);
    }

    try {
        $component->call('export')
            ->assertNoFileDownloaded()
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_starts_with((string) ($params['slots']['text'] ?? ''), 'Too many monthly attendance exports.'));
    } finally {
        RateLimiter::clear($rateKey);
    }
});

test('Daily registers normalize tampered non-string filters, dates, and day steps, and reset every filter', function () {
    $school = School::factory()->active()->create();
    $admin = createTabsMember($school, SchoolRole::Admin, 'Ramesh Admin');
    $teacher = createTabsMember($school, SchoolRole::Teacher, 'Priya Teacher');
    ['sectionA' => $sectionA] = createTabsStructure($school, $teacher);

    $component = Livewire::actingAs($admin)->test(DailyAttendance::class);

    foreach ([['nested'], null, 42] as $tampered) {
        $component->set('classFilter', $tampered)->assertSet('classFilter', '')
            ->set('sectionFilter', $tampered)->assertSet('sectionFilter', '')
            ->set('registerFilter', $tampered)->assertSet('registerFilter', '')
            ->set('date', $tampered)->assertSet('date', '2026-11-26');
    }

    foreach (['-1', 0, 2, null, ['x']] as $tamperedStep) {
        $component->call('shiftDate', $tamperedStep)->assertSet('date', '2026-11-26');
    }

    $component->set('classFilter', $sectionA->class_id)
        ->set('sectionFilter', $sectionA->id)
        ->set('registerFilter', 'not_marked')
        ->assertSee('data-test="reset-daily-filters"', false)
        ->call('resetFilters')
        ->assertSet('classFilter', '')
        ->assertSet('sectionFilter', '')
        ->assertSet('registerFilter', '')
        ->assertDontSee('data-test="reset-daily-filters"', false);
});

test('Monthly attendance keeps teachers to their own sections, normalizes tampered months and steps, and links the class teacher profile for staff viewers', function () {
    $school = School::factory()->active()->create();
    $admin = createTabsMember($school, SchoolRole::Admin, 'Ramesh Admin');
    $teacher = createTabsMember($school, SchoolRole::Teacher, 'Priya Teacher');
    ['sectionA' => $sectionA, 'sectionB' => $sectionB] = createTabsStructure($school, $teacher);

    $teacherMembership = Membership::query()->where('school_id', $school->id)->where('user_id', $teacher->id)->firstOrFail();
    StaffProfile::factory()->active()->for($school)->for($teacherMembership)->create();
    $teacherProfileUrl = route('staff.show', ['school' => $school->id, 'membership' => $teacherMembership->id]);

    // A class teacher asking for another section's grid, directly or later, gets their own section instead.
    $teacherComponent = Livewire::actingAs($teacher)->test(MonthlyAttendance::class, ['sectionId' => $sectionB->id])
        ->assertSet('sectionId', $sectionA->id)
        ->assertDontSee('value="'.$sectionB->id.'"', false)
        ->assertDontSee('data-test="register-teacher-link"', false)
        ->assertSee('Priya Teacher');

    foreach ([$sectionB->id, 'not-a-section', ['nested'], null] as $tamperedSection) {
        $teacherComponent->set('sectionId', $tamperedSection)->assertSet('sectionId', $sectionA->id);
    }

    $adminComponent = Livewire::actingAs($admin)->test(MonthlyAttendance::class, ['sectionId' => $sectionA->id])
        ->assertSet('month', '2026-11')
        ->assertSee('data-test="register-teacher-link"', false)
        ->assertSee($teacherProfileUrl, false);

    foreach (['not-a-month', '2026-13', '2027-01', ['2026-10'], null] as $tamperedMonth) {
        $adminComponent->set('month', $tamperedMonth)->assertSet('month', '2026-11');
    }

    foreach (['-1', 0, 2, null, ['x']] as $tamperedStep) {
        $adminComponent->call('shiftMonth', $tamperedStep)->assertSet('month', '2026-11');
    }

    $adminComponent->call('shiftMonth', 1)
        ->assertSet('month', '2026-11')
        ->call('shiftMonth', -1)
        ->assertSet('month', '2026-10')
        ->set('sectionId', $sectionB->id)
        ->assertSet('sectionId', $sectionB->id)
        ->assertDontSee('data-test="register-teacher-link"', false);
});
