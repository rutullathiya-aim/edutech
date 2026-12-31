<?php

use App\Actions\Attendance\ExportMonthlyRegister;
use App\Actions\Attendance\TakeAttendance;
use App\Enums\AttendanceStatus;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Livewire\Attendance\Absentees as AttendanceAbsentees;
use App\Livewire\Attendance\Daily as AttendanceDaily;
use App\Livewire\Attendance\Register as AttendanceRegister;
use App\Livewire\Attendance\Reports as AttendanceReports;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\Student;
use App\Models\StudentGuardian;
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

    Livewire::actingAs($admin)->test(AttendanceDaily::class)
        ->assertSee('data-test="daily-teacher-link-'.$sectionA->id.'"', false)
        ->assertSee(route('staff.show', ['school' => $school->id, 'membership' => $teacherMembership->id]), false)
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
    Livewire::actingAs($teacher)->test(AttendanceDaily::class)
        ->assertSee('data-test="edit-attendance-'.$sectionA->id.'"', false)
        ->assertDontSee('data-test="daily-teacher-link-'.$sectionA->id.'"', false)
        ->assertDontSee($rowFor($sectionB), false)
        ->call('shiftDate', -1)
        ->assertSee('data-test="take-attendance-'.$sectionA->id.'"', false)
        ->set('date', '2026-11-23')
        ->assertSee('data-test="view-attendance-'.$sectionA->id.'"', false)
        ->assertDontSee('data-test="take-attendance-'.$sectionA->id.'"', false);
});

test('Absentees list who missed the day with their absence streak and primary guardian, and filter by status, class, and section', function () {
    $school = School::factory()->active()->create();
    $admin = createTabsMember($school, SchoolRole::Admin, 'Ramesh Admin');
    $teacher = createTabsMember($school, SchoolRole::Teacher, 'Priya Teacher');
    ['year' => $year, 'sectionA' => $sectionA, 'sectionB' => $sectionB] = createTabsStructure($school, $teacher);

    $aarav = enrollTabsStudent($school, $year, $sectionA, 'Aarav Shah', 1);
    $diya = enrollTabsStudent($school, $year, $sectionA, 'Diya Patel', 2);
    $kabir = enrollTabsStudent($school, $year, $sectionA, 'Kabir Singh', 3);
    $bela = enrollTabsStudent($school, $year, $sectionB, 'Bela Rao', 1);

    $guardian = Guardian::factory()->for($school)->create(['name' => 'Meena Patel', 'mobile' => '+919876543210']);
    StudentGuardian::factory()->for($school)->primary()->create([
        'student_id' => $diya->student_id,
        'guardian_id' => $guardian->id,
    ]);

    takeTabsRegister($admin, $sectionA, '2026-11-25', [
        $aarav->id => AttendanceStatus::Present,
        $diya->id => AttendanceStatus::Absent,
        $kabir->id => AttendanceStatus::Present,
    ]);
    takeTabsRegister($teacher, $sectionA, '2026-11-26', [
        $aarav->id => AttendanceStatus::Present,
        $diya->id => AttendanceStatus::Absent,
        $kabir->id => AttendanceStatus::Late,
    ], [$kabir->id => 'Bus late']);
    takeTabsRegister($admin, $sectionB, '2026-11-26', [
        $bela->id => AttendanceStatus::Absent,
    ]);

    $rowFor = static fn (Enrollment $enrollment): string => 'data-test="absentee-row-'.$enrollment->id.'"';

    $component = Livewire::actingAs($admin)->test(AttendanceAbsentees::class)
        ->assertSee($rowFor($diya), false)
        ->assertSee($rowFor($kabir), false)
        ->assertSee($rowFor($bela), false)
        ->assertDontSee($rowFor($aarav), false)
        ->assertSee('data-test="absent-streak-'.$diya->id.'"', false)
        ->assertSee('2 days in a row')
        ->assertDontSee('data-test="absent-streak-'.$bela->id.'"', false)
        ->assertSee('Bus late')
        ->assertSee('Meena Patel')
        ->assertSee('data-test="absentee-guardian-mobile-'.$diya->id.'"', false)
        ->assertSee('+919876543210');

    expect($component->instance()->statusCounts)->toEqual([
        'absent' => 2,
        'late' => 1,
        'half_day' => 0,
        'leave' => 0,
    ]);

    $component
        ->set('statusFilter', AttendanceStatus::Late->value)
        ->assertSee($rowFor($kabir), false)
        ->assertDontSee($rowFor($diya), false)
        ->set('statusFilter', AttendanceStatus::Present->value)
        ->assertSet('statusFilter', '')
        ->call('resetFilters')
        ->assertDontSee('data-test="absentees-search"', false)
        ->set('sectionFilter', $sectionB->id)
        ->assertSet('sectionFilter', '')
        ->set('classFilter', $sectionB->class_id)
        ->assertSee($rowFor($bela), false)
        ->assertSee($rowFor($diya), false)
        ->set('sectionFilter', $sectionB->id)
        ->assertSee($rowFor($bela), false)
        ->assertDontSee($rowFor($diya), false)
        ->set('sectionFilter', 'not-a-section')
        ->assertSet('sectionFilter', '');

    // Class teachers see only their own section and cannot filter to another one.
    Livewire::actingAs($teacher)->test(AttendanceAbsentees::class)
        ->assertSee($rowFor($diya), false)
        ->assertDontSee($rowFor($bela), false)
        ->assertDontSee('data-test="absentees-section-filter"', false)
        ->set('sectionFilter', $sectionB->id)
        ->assertSet('sectionFilter', '')
        ->assertDontSee($rowFor($bela), false);
});

test('Monthly register tab shows the section grid and reports a refused export as a toast', function () {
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

    $component = Livewire::actingAs($admin)->test(AttendanceRegister::class, ['sectionId' => $sectionA->id, 'month' => '2026-11'])
        ->assertSee('data-test="monthly-register-grid"', false)
        ->assertSee('data-test="register-row-'.$aarav->id.'"', false)
        ->assertSee('data-test="register-row-'.$diya->id.'"', false)
        ->assertSee('Present each day');

    $rateKey = ExportMonthlyRegister::rateLimitKey($school->id, $admin->id);

    for ($attempt = 0; $attempt < ExportMonthlyRegister::HOURLY_LIMIT; $attempt++) {
        RateLimiter::hit($rateKey, 3600);
    }

    try {
        $component->call('export')
            ->assertNoFileDownloaded()
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_starts_with((string) ($params['slots']['text'] ?? ''), 'Too many attendance register exports.'));
    } finally {
        RateLimiter::clear($rateKey);
    }
});

test('Attendance reports count registers taken against working days and list students below the minimum, scoped for class teachers', function () {
    $school = School::factory()->active()->create();
    $admin = createTabsMember($school, SchoolRole::Admin, 'Ramesh Admin');
    $teacher = createTabsMember($school, SchoolRole::Teacher, 'Priya Teacher');
    ['year' => $year, 'sectionA' => $sectionA, 'sectionB' => $sectionB] = createTabsStructure($school, $teacher);

    $aarav = enrollTabsStudent($school, $year, $sectionA, 'Aarav Shah', 1);
    $diya = enrollTabsStudent($school, $year, $sectionA, 'Diya Patel', 2);
    $bela = enrollTabsStudent($school, $year, $sectionB, 'Bela Rao', 1);

    // Monday 23 to Thursday 26 November: Diya misses the first two days (50%).
    foreach (['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26'] as $index => $date) {
        takeTabsRegister($admin, $sectionA, $date, [
            $aarav->id => AttendanceStatus::Present,
            $diya->id => $index < 2 ? AttendanceStatus::Absent : AttendanceStatus::Present,
        ]);
    }

    // Section B took only one of the four registers.
    takeTabsRegister($admin, $sectionB, '2026-11-26', [$bela->id => AttendanceStatus::Present]);

    $range = ['rangeStart' => '2026-11-23', 'rangeEnd' => '2026-11-26'];
    $belowRowFor = static fn (Enrollment $enrollment): string => 'data-test="below-threshold-row-'.$enrollment->id.'"';

    Livewire::actingAs($admin)->test(AttendanceReports::class, $range)
        ->assertSee('4 working days from 23/11/2026 to 26/11/2026')
        ->assertSeeHtmlInOrder([
            'data-test="range-row-'.$sectionA->id.'"', '4 of 4',
            'data-test="range-row-'.$sectionB->id.'"', '1 of 4',
        ])
        ->assertSee($belowRowFor($diya), false)
        ->assertSee('50.0%')
        ->assertDontSee($belowRowFor($aarav), false)
        ->assertDontSee($belowRowFor($bela), false);

    Livewire::actingAs($teacher)->test(AttendanceReports::class, $range)
        ->assertSee('data-test="range-row-'.$sectionA->id.'"', false)
        ->assertDontSee('data-test="range-row-'.$sectionB->id.'"', false)
        ->assertSee($belowRowFor($diya), false);
});
