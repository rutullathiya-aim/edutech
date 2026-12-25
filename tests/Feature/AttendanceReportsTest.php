<?php

use App\Actions\Attendance\TakeAttendance;
use App\Enums\AttendanceStatus;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Livewire\Attendance\Reports as AttendanceReports;
use App\Livewire\Students\Show\Index as StudentShow;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    DB::disableQueryLog();
    DB::flushQueryLog();
});

afterEach(function (): void {
    DB::disableQueryLog();
    DB::flushQueryLog();
    CarbonImmutable::setTestNow();
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

/**
 * Provision an active member with role for attendance reporting tests.
 */
function createReportMember(School $school, SchoolRole $role, ?string $name = null): User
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

/**
 * Create a school academic year, class, and two sections for reporting tests.
 *
 * @return array{year: AcademicYear, schoolClass: SchoolClass, sectionA: Section, sectionB: Section}
 */
function createReportStructure(School $school, ?User $teacherA = null, ?User $teacherB = null): array
{
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 6',
        'short_name' => '6',
        'sort_order' => 6,
    ]);

    $sectionA = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);
    $sectionB = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'B']);

    if ($teacherA instanceof User) {
        $sectionA->class_teacher_user_id = $teacherA->id;
        $sectionA->save();
    }

    if ($teacherB instanceof User) {
        $sectionB->class_teacher_user_id = $teacherB->id;
        $sectionB->save();
    }

    CurrentSchool::forget();

    return compact('year', 'schoolClass', 'sectionA', 'sectionB');
}

/**
 * Enroll a student for attendance reporting tests.
 */
function enrollReportStudent(School $school, AcademicYear $year, Section $section, string $name, int $rollNumber): Enrollment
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

test('AttendanceStatus::weightedPercentage handles half days, late, leave, and 0 marked days without divide-by-zero', function () {
    expect(AttendanceStatus::weightedPercentage(0, 0, 0, 0, 0))->toBeNull()
        ->and(AttendanceStatus::weightedPercentage(1, 0, 0, 1, 0))->toBe(75.0)
        ->and(AttendanceStatus::weightedPercentage(0, 1, 1, 0, 0))->toBe(50.0)
        ->and(AttendanceStatus::weightedPercentage(1, 0, 0, 0, 1))->toBe(50.0)
        ->and(AttendanceStatus::weightedPercentage(2, 1, 1, 1, 1))->toBe(58.3);
});

test('Dashboard displays today school attendance percentage and unmarked link for managers, and Mark today card for teachers', function () {
    CarbonImmutable::setTestNow('2026-11-26 10:00:00 Asia/Kolkata');

    $school = School::factory()->active()->create();
    $owner = createReportMember($school, SchoolRole::Owner, 'School Owner');
    $teacherA = createReportMember($school, SchoolRole::Teacher, 'Priya Teacher');
    $teacherB = createReportMember($school, SchoolRole::Teacher, 'Ravi Teacher');
    $accountant = createReportMember($school, SchoolRole::Accountant);

    $structure = createReportStructure($school, $teacherA, $teacherB);

    CurrentSchool::set($school);
    $e1 = enrollReportStudent($school, $structure['year'], $structure['sectionA'], 'Student One', 1);
    $e2 = enrollReportStudent($school, $structure['year'], $structure['sectionA'], 'Student Two', 2);
    $e3 = enrollReportStudent($school, $structure['year'], $structure['sectionA'], 'Student Three', 3);
    $e4 = enrollReportStudent($school, $structure['year'], $structure['sectionA'], 'Student Four', 4);
    $b1 = enrollReportStudent($school, $structure['year'], $structure['sectionB'], 'Student Five', 1);

    setPermissionsTeamId($school->id);

    // Take attendance for sectionA only: 2 P, 1 H, 1 A = (2 + 0.5) / 4 = 62.5%; sectionB stays unmarked.
    app(TakeAttendance::class)->handle($teacherA, $structure['sectionA'], '2026-11-26', [
        $e1->id => AttendanceStatus::Present->value,
        $e2->id => AttendanceStatus::Present->value,
        $e3->id => AttendanceStatus::HalfDay->value,
        $e4->id => AttendanceStatus::Absent->value,
    ], 0);

    $filteredUrl = route('attendance.index', ['school' => $school->id, 'status' => 'not_marked']);

    // Owner sees 62.5% and "1 section not marked" linking directly to ?status=not_marked.
    $this->actingAs($owner)->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="dashboard-attendance-tiles"', false)
        ->assertSee('62.5%')
        ->assertSee('1 section not marked')
        ->assertSee($filteredUrl, false);

    // Following that link opens the Daily tab with the Not marked filter already applied (showing sectionB, hiding sectionA).
    $this->actingAs($owner)->get($filteredUrl)
        ->assertOk()
        ->assertSee('status-unmarked-'.$structure['sectionB']->id, false)
        ->assertDontSee('status-marked-'.$structure['sectionA']->id, false);

    // Teacher B (unmarked sectionB) sees "Mark today" card pointing straight to sectionB's marking URL.
    $markSectionBUrl = route('attendance.mark', ['school' => $school->id, 'section' => $structure['sectionB']->id, 'date' => '2026-11-26']);
    $markSectionAUrl = route('attendance.mark', ['school' => $school->id, 'section' => $structure['sectionA']->id, 'date' => '2026-11-26']);

    $this->actingAs($teacherB)->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertDontSee('data-test="dashboard-attendance-tiles"', false)
        ->assertSee('data-test="teacher-mark-today-card"', false)
        ->assertSee('Class 6 – B')
        ->assertSee($markSectionBUrl, false)
        ->assertDontSee($markSectionAUrl, false);

    // Teacher A (already marked sectionA) sees 62.5% and Update link.
    $this->actingAs($teacherA)->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="teacher-mark-today-card"', false)
        ->assertSee('Marked · 62.5%')
        ->assertSee($markSectionAUrl, false);

    // Accountant (no attendance permissions) sees neither manager tiles nor teacher card.
    $this->actingAs($accountant)->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertDontSee('data-test="dashboard-attendance-tiles"', false)
        ->assertDontSee('data-test="teacher-mark-today-card"', false);

    expect($b1)->not->toBeNull();
});

test('Section range overview calculates weighted percentages across dates and scopes teachers cleanly', function () {
    CarbonImmutable::setTestNow('2026-11-26 10:00:00 Asia/Kolkata');

    $school = School::factory()->active()->create();
    $admin = createReportMember($school, SchoolRole::Admin);
    $teacherA = createReportMember($school, SchoolRole::Teacher, 'Priya Teacher');
    $teacherB = createReportMember($school, SchoolRole::Teacher, 'Ravi Teacher');

    $structure = createReportStructure($school, $teacherA, $teacherB);

    CurrentSchool::set($school);
    $a1 = enrollReportStudent($school, $structure['year'], $structure['sectionA'], 'Aarav', 1);
    $a2 = enrollReportStudent($school, $structure['year'], $structure['sectionA'], 'Bhavna', 2);
    enrollReportStudent($school, $structure['year'], $structure['sectionB'], 'Chetan', 1);

    setPermissionsTeamId($school->id);
    $takeAttendance = app(TakeAttendance::class);

    // Out of requested November range (October session): must NOT affect November percentage.
    $takeAttendance->handle($admin, $structure['sectionA'], '2026-10-15', [
        $a1->id => AttendanceStatus::Absent->value,
        $a2->id => AttendanceStatus::Absent->value,
    ], 0);

    // In range: 2026-11-10 (P + A = 1.0/2) and 2026-11-20 (P + H = 1.5/2) => total 2.5 / 4 = 62.5%.
    $takeAttendance->handle($admin, $structure['sectionA'], '2026-11-10', [
        $a1->id => AttendanceStatus::Present->value,
        $a2->id => AttendanceStatus::Absent->value,
    ], 0);
    $takeAttendance->handle($admin, $structure['sectionA'], '2026-11-20', [
        $a1->id => AttendanceStatus::Present->value,
        $a2->id => AttendanceStatus::HalfDay->value,
    ], 0);

    // Admin sees Section A at 62.5% (2 sessions) and Section B at — (0 sessions, no divide-by-zero).
    Livewire::actingAs($admin)->test(AttendanceReports::class, [
        'rangeStart' => '2026-11-01',
        'rangeEnd' => '2026-11-26',
    ])
        ->assertOk()
        ->assertSee('data-test="section-range-overview"', false)
        ->assertSee('data-test="range-row-'.$structure['sectionA']->id.'"', false)
        ->assertSee('data-test="range-row-'.$structure['sectionB']->id.'"', false)
        ->assertSee('62.5%');

    // Teacher A sees only Section A in the report (Section B hidden).
    Livewire::actingAs($teacherA)->test(AttendanceReports::class, [
        'rangeStart' => '2026-11-01',
        'rangeEnd' => '2026-11-26',
    ])
        ->assertOk()
        ->assertSee('data-test="range-row-'.$structure['sectionA']->id.'"', false)
        ->assertDontSee('data-test="range-row-'.$structure['sectionB']->id.'"', false);
});

test('Section range overview uses a constant query budget for 5 sections vs 40 sections', function () {
    CarbonImmutable::setTestNow('2026-11-26 10:00:00 Asia/Kolkata');

    $counts = [];

    foreach ([5, 40] as $sectionCount) {
        $school = School::factory()->active()->create();
        $admin = createReportMember($school, SchoolRole::Admin);
        CurrentSchool::set($school);

        $year = AcademicYear::factory()->for($school)->current()->create([
            'starts_on' => '2026-04-01',
            'ends_on' => '2027-03-31',
        ]);
        $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
        $sections = [];

        foreach (range(1, $sectionCount) as $i) {
            $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => "R{$i}"]);
            enrollReportStudent($school, $year, $section, "Student {$i}", 1);
            $sections[] = $section;
        }

        setPermissionsTeamId($school->id);
        $firstEnrollment = Enrollment::query()->where('section_id', $sections[0]->id)->firstOrFail();
        app(TakeAttendance::class)->handle($admin, $sections[0], '2026-11-26', [
            $firstEnrollment->id => AttendanceStatus::Present->value,
        ], 0);

        $admin->can('viewAny', AttendanceSession::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::actingAs($admin)->test(AttendanceReports::class, [
            'rangeStart' => '2026-11-01',
            'rangeEnd' => '2026-11-26',
        ])->assertOk();
        $counts[] = count(DB::getQueryLog());
        DB::disableQueryLog();
    }

    expect($counts[1])->toBe($counts[0]);
});

test('Student profile displays weighted year/monthly percentages, below-75 badge, missed dates list, and 0-day safe fallback', function () {
    CarbonImmutable::setTestNow('2026-11-26 10:00:00 Asia/Kolkata');

    $school = School::factory()->active()->create();
    $admin = createReportMember($school, SchoolRole::Admin);
    $accountant = createReportMember($school, SchoolRole::Accountant);
    $structure = createReportStructure($school);

    CurrentSchool::set($school);
    $lowStudentEnrollment = enrollReportStudent($school, $structure['year'], $structure['sectionA'], 'Kabir Below 75', 1);
    $goodStudentEnrollment = enrollReportStudent($school, $structure['year'], $structure['sectionA'], 'Diya Above 75', 2);
    $unmarkedStudentEnrollment = enrollReportStudent($school, $structure['year'], $structure['sectionB'], 'Meera Unmarked', 1);

    setPermissionsTeamId($school->id);
    $takeAttendance = app(TakeAttendance::class);

    // Create 4 marked sessions for sectionA + 1 session in sectionB later (sectionB's session date must NOT dilute sectionA students!).
    // October: 2026-10-10 & 2026-10-12
    // Kabir Oct: Present, HalfDay => 1.5 / 2 = 75.0%
    // Diya Oct: Present, Late => 2.0 / 2 = 100.0%
    $takeAttendance->handle($admin, $structure['sectionA'], '2026-10-10', [
        $lowStudentEnrollment->id => AttendanceStatus::Present->value,
        $goodStudentEnrollment->id => AttendanceStatus::Present->value,
    ], 0);
    $takeAttendance->handle($admin, $structure['sectionA'], '2026-10-12', [
        $lowStudentEnrollment->id => AttendanceStatus::HalfDay->value,
        $goodStudentEnrollment->id => AttendanceStatus::Late->value,
    ], 0, [$lowStudentEnrollment->id => 'Doctor visit']);

    // November: 2026-11-10 & 2026-11-11
    // Kabir Nov: Absent, Leave => 0.0 / 2 = 0.0% (overall: 1.5 / 4 = 37.5% -> Below 75%!)
    // Diya Nov: Present, HalfDay => 1.5 / 2 = 75.0% (overall: 3.5 / 4 = 87.5% -> NO Below 75% badge!)
    $takeAttendance->handle($admin, $structure['sectionA'], '2026-11-10', [
        $lowStudentEnrollment->id => AttendanceStatus::Absent->value,
        $goodStudentEnrollment->id => AttendanceStatus::Present->value,
    ], 0);
    $takeAttendance->handle($admin, $structure['sectionA'], '2026-11-11', [
        $lowStudentEnrollment->id => AttendanceStatus::Leave->value,
        $goodStudentEnrollment->id => AttendanceStatus::HalfDay->value,
    ], 0, [$lowStudentEnrollment->id => 'Family event']);

    // Check Kabir (< 75%): 37.5%, Below 75% badge, monthly % (75.0% Oct, 0.0% Nov), not-present dates (12/10/2026 H, 10/11/2026 A, 11/11/2026 LV).
    $lowStudent = Student::query()->findOrFail($lowStudentEnrollment->student_id);

    Livewire::actingAs($admin)->test(StudentShow::class, ['student' => $lowStudent])
        ->assertOk()
        ->assertSee('data-test="student-attendance-section"', false)
        ->assertSee('37.5%')
        ->assertSee('data-test="below-75-attendance-badge"', false)
        ->assertSee('Leave (including medical leave) count against total attendance days.')
        ->assertSee('October 2026')
        ->assertSee('75.0%')
        ->assertSee('12/10/2026 · H (Doctor visit)')
        ->assertSee('November 2026')
        ->assertSee('0.0%')
        ->assertSee('10/11/2026 · A')
        ->assertSee('11/11/2026 · LV (Family event)');

    // Check Diya (87.5%): half day counted as 0.5, Late counted as 1.0 (not listed in missed dates!), NO Below 75% badge.
    $goodStudent = Student::query()->findOrFail($goodStudentEnrollment->student_id);

    Livewire::actingAs($admin)->test(StudentShow::class, ['student' => $goodStudent])
        ->assertOk()
        ->assertSee('87.5%')
        ->assertDontSee('data-test="below-75-attendance-badge"', false)
        ->assertSee('100.0%')
        ->assertSee('11/11/2026 · H')
        ->assertDontSee('12/10/2026 · L');

    // Check Meera (0 marked days): shows '—' cleanly without divide-by-zero or Below 75% warning.
    $unmarkedStudent = Student::query()->findOrFail($unmarkedStudentEnrollment->student_id);

    Livewire::actingAs($admin)->test(StudentShow::class, ['student' => $unmarkedStudent])
        ->assertOk()
        ->assertSee('No attendance recorded yet')
        ->assertSeeInOrder(['student-attendance-percentage', '—'], false)
        ->assertDontSee('data-test="below-75-attendance-badge"', false);

    // Accountant (has StudentsView without AttendanceView) views profile without seeing attendance section.
    Livewire::actingAs($accountant)->test(StudentShow::class, ['student' => $lowStudent])
        ->assertOk()
        ->assertDontSee('data-test="student-attendance-section"', false);
});

test('Dashboard shows No attendance today instead of pending count on Sundays and school holidays when unmarked', function () {
    $school = School::factory()->active()->create();
    $owner = createReportMember($school, SchoolRole::Owner, 'School Owner');
    $structure = createReportStructure($school);

    // Declared weekday holiday (Thursday 2026-11-26: Diwali) with nothing marked.
    CarbonImmutable::setTestNow('2026-11-26 10:00:00 Asia/Kolkata');
    CurrentSchool::set($school);
    Holiday::factory()->create([
        'school_id' => $school->id,
        'academic_year_id' => $structure['year']->id,
        'starts_on' => '2026-11-26',
        'ends_on' => '2026-11-26',
        'name' => 'Diwali',
    ]);
    CurrentSchool::forget();

    $this->actingAs($owner)->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="tile-no-attendance-today"', false)
        ->assertSee('No attendance today · Diwali')
        ->assertSee('School holiday')
        ->assertDontSee('not marked');

    // Weekly off day (Sunday 2026-11-29) with nothing marked.
    CarbonImmutable::setTestNow('2026-11-29 10:00:00 Asia/Kolkata');

    $this->actingAs($owner)->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="tile-no-attendance-today"', false)
        ->assertSee('No attendance today · Sunday')
        ->assertSee('Weekly off day')
        ->assertDontSee('not marked');
});

test('Section range overview clamps boundary-crossing dates to the selected academic year, displays used range, and normalizes tampered dates', function () {
    CarbonImmutable::setTestNow('2026-04-30 10:00:00 Asia/Kolkata');

    $school = School::factory()->active()->create();
    $admin = createReportMember($school, SchoolRole::Admin);

    CurrentSchool::set($school);

    $pastYear = AcademicYear::factory()->for($school)->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
        'is_current' => false,
    ]);

    $currentYear = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 6',
        'short_name' => '6',
        'sort_order' => 6,
    ]);

    $pastSection = Section::factory()->for($school)->for($pastYear)->for($schoolClass)->create(['name' => 'PastOnly']);
    $currentSection = Section::factory()->for($school)->for($currentYear)->for($schoolClass)->create(['name' => 'A']);

    $pastEnrollment = Enrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => Student::factory()->for($school)->create(['name' => 'Past Student'])->id,
        'academic_year_id' => $pastYear->id,
        'section_id' => $pastSection->id,
        'roll_number' => 1,
        'enrolled_on' => '2025-04-01',
    ]);
    $currentEnrollment = enrollReportStudent($school, $currentYear, $currentSection, 'Current Student', 1);

    setPermissionsTeamId($school->id);
    $takeAttendance = app(TakeAttendance::class);

    $takeAttendance->handle($admin, $pastSection, '2026-03-10', [
        $pastEnrollment->id => AttendanceStatus::Absent->value,
    ], 0);
    $takeAttendance->handle($admin, $currentSection, '2026-04-10', [
        $currentEnrollment->id => AttendanceStatus::Present->value,
    ], 0);

    // Selecting 01/03/2026..30/04/2026 spans two academic years -> clamps cleanly to 01/04/2026 – 30/04/2026 (2026-27) with explicit notice.
    $component = Livewire::actingAs($admin)->test(AttendanceReports::class, [
        'rangeStart' => '2026-03-01',
        'rangeEnd' => '2026-04-30',
    ])
        ->assertOk()
        ->assertSee('Showing 01/04/2026 – 30/04/2026 (2026-27)')
        ->assertSee('data-test="range-year-clamped-notice"', false)
        ->assertSee('data-test="range-row-'.$currentSection->id.'"', false)
        ->assertDontSee('data-test="range-row-'.$pastSection->id.'"', false)
        ->assertSee('100.0%')
        ->assertSee('Absent and Leave (including medical leave) against total marked days.');

    $range = $component->instance()->range;
    expect($range['start'])->toBe('2026-04-01')
        ->and($range['end'])->toBe('2026-04-30')
        ->and($range['was_clamped'])->toBeTrue();

    // Tampered or future dates fall back safely: an invalid start becomes the first of the end's month, and the end never passes today.
    $component->set('rangeStart', 'not-a-date')
        ->assertSet('rangeStart', '2026-04-01')
        ->set('rangeEnd', '2027-01-15')
        ->assertSet('rangeEnd', '2026-04-30')
        ->set('rangeStart', ['2026-04-02'])
        ->assertSet('rangeStart', '2026-04-01');
});
