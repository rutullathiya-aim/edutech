<?php

use App\Actions\Attendance\ExportMonthlyAttendance;
use App\Actions\Attendance\TakeAttendance;
use App\Enums\AttendanceStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Enums\StudentStatus;
use App\Livewire\Attendance\DailyAttendance\Mark as AttendanceMark;
use App\Livewire\Attendance\MonthlyAttendance\Index as MonthlyAttendance;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Support\Spreadsheet;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Cell;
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
 * Provision an active member with role for monthly attendance export tests.
 */
function createExportMember(School $school, SchoolRole $role, ?string $name = null): User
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
 * Read every worksheet row of an XLSX file into plain value arrays via OpenSpout.
 *
 * @return list<list<mixed>>
 */
function readExportedXlsxRows(string $filePath): array
{
    $reader = Spreadsheet::openXlsxReader($filePath);
    $rows = [];

    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $values = array_map(
                    static fn (Cell $cell): mixed => $cell->getValue(),
                    $row->cells,
                );
                ksort($values);
                $rows[] = array_values($values);
            }

            break;
        }
    } finally {
        $reader->close();
    }

    return $rows;
}

test('Monthly attendance export generates XLSX in private tmp with mid-month leaver blanks, holiday/Sunday markers, formula escaping, percentages, and present footer', function () {
    CarbonImmutable::setTestNow('2026-11-30 10:00:00 Asia/Kolkata');

    $school = School::factory()->active()->create([
        'name' => '=Demo Academy',
    ]);
    $admin = createExportMember($school, SchoolRole::Admin);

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
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);

    // Holiday on Wednesday 2026-11-11. Sundays in Nov 2026 are 1, 8, 15, 22, 29.
    Holiday::factory()->create([
        'school_id' => $school->id,
        'academic_year_id' => $year->id,
        'starts_on' => '2026-11-11',
        'ends_on' => '2026-11-11',
        'name' => 'Annual Day',
    ]);

    // Roll 1: student whose name begins with '=' to prove formula injection neutralization.
    $formulaStudent = Student::factory()->for($school)->create(['name' => '=SUM(A1:A5)']);
    $formulaEnrollment = Enrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $formulaStudent->id,
        'academic_year_id' => $year->id,
        'section_id' => $section->id,
        'roll_number' => 1,
        'enrolled_on' => '2026-04-01',
    ]);

    // Roll 2: student leaving mid-month on 2026-11-05 (marked on Nov 2, 3, 4; blank on/after Nov 5).
    $leaverStudent = Student::factory()->for($school)->create([
        'name' => 'Kiran Leaver',
        'status' => StudentStatus::Left,
    ]);
    $leaverEnrollment = Enrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $leaverStudent->id,
        'academic_year_id' => $year->id,
        'section_id' => $section->id,
        'roll_number' => 2,
        'status' => EnrollmentStatus::Left,
        'enrolled_on' => '2026-04-01',
        'left_on' => '2026-11-05',
    ]);

    // Unassigned roll: regular active student.
    $activeStudent = Student::factory()->for($school)->create(['name' => 'Meera Active']);
    $activeEnrollment = Enrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $activeStudent->id,
        'academic_year_id' => $year->id,
        'section_id' => $section->id,
        'roll_number' => null,
        'enrolled_on' => '2026-04-01',
    ]);

    // Late joiner with 0 marked days in November -> Attendance % cell stays empty ''.
    $unmarkedStudent = Student::factory()->for($school)->create(['name' => 'Rohan LateJoiner']);
    Enrollment::factory()->create([
        'school_id' => $school->id,
        'student_id' => $unmarkedStudent->id,
        'academic_year_id' => $year->id,
        'section_id' => $section->id,
        'roll_number' => null,
        'enrolled_on' => '2026-11-20',
    ]);

    setPermissionsTeamId($school->id);
    $takeAttendance = app(TakeAttendance::class);

    // Nov 2 (Mon): all 3 Present
    $takeAttendance->handle($admin, $section, '2026-11-02', [
        $formulaEnrollment->id => AttendanceStatus::Present->value,
        $leaverEnrollment->id => AttendanceStatus::Present->value,
        $activeEnrollment->id => AttendanceStatus::Present->value,
    ], 0);

    // Nov 3 (Tue): formula Late, leaver Present, active Absent
    $takeAttendance->handle($admin, $section, '2026-11-03', [
        $formulaEnrollment->id => AttendanceStatus::Late->value,
        $leaverEnrollment->id => AttendanceStatus::Present->value,
        $activeEnrollment->id => AttendanceStatus::Absent->value,
    ], 0);

    // Nov 4 (Wed): formula Half day, leaver Half day, active Present
    $takeAttendance->handle($admin, $section, '2026-11-04', [
        $formulaEnrollment->id => AttendanceStatus::HalfDay->value,
        $leaverEnrollment->id => AttendanceStatus::HalfDay->value,
        $activeEnrollment->id => AttendanceStatus::Present->value,
    ], 0);

    // Nov 5 (Thu): leaver already left (excluded by ResolveRegister); formula Absent, active Present
    $takeAttendance->handle($admin, $section, '2026-11-05', [
        $formulaEnrollment->id => AttendanceStatus::Absent->value,
        $activeEnrollment->id => AttendanceStatus::Present->value,
    ], 0);

    // Nov 6 (Fri): formula Leave, active Present
    $takeAttendance->handle($admin, $section, '2026-11-06', [
        $formulaEnrollment->id => AttendanceStatus::Leave->value,
        $activeEnrollment->id => AttendanceStatus::Present->value,
    ], 0);

    $exporter = app(ExportMonthlyAttendance::class);
    RateLimiter::clear(ExportMonthlyAttendance::rateLimitKey($school->id, $admin->id));

    $section->load('schoolClass:id,name');
    $tempPath = $exporter->buildTempFile($admin, $section, '2026-11');

    try {
        expect(file_exists($tempPath))->toBeTrue()
            ->and(str_starts_with(
                (string) realpath($tempPath),
                (string) realpath(Spreadsheet::tempDirectory()),
            ))->toBeTrue();

        $rows = readExportedXlsxRows($tempPath);

        // Row 0: title banner, Row 1: column headers, Row 2: weekday initials, Rows 3-6: 4 students, Row 7: Daily present count footer
        expect($rows)->toHaveCount(8)
            ->and($rows[0][0])->toBe("'=Demo Academy — Class 6 - A — November 2026");

        // Verify header columns: Roll No, Student Name, 1..30, P, A, L, H, LV, Days Marked, Attendance %
        $headers = $rows[1];
        expect($headers[0])->toBe('Roll No')
            ->and($headers[1])->toBe('Student Name')
            ->and($headers[2])->toBe('1')
            ->and($headers[12])->toBe('11')
            ->and($headers[31])->toBe('30')
            ->and($headers[32])->toBe('P')
            ->and($headers[37])->toBe('Days Marked')
            ->and($headers[38])->toBe('Attendance %');

        // Weekday initial row directly under day numbers (Nov 1 = Sunday 'S', Nov 2 = 'M', Nov 3 = 'T', Nov 4 = 'W', ...)
        $weekdayRow = $rows[2];
        expect($weekdayRow[1])->toBe('Day')
            ->and($weekdayRow[2])->toBe('S')
            ->and($weekdayRow[3])->toBe('M')
            ->and($weekdayRow[4])->toBe('T')
            ->and($weekdayRow[5])->toBe('W')
            ->and($weekdayRow[6])->toBe('T')
            ->and($weekdayRow[7])->toBe('F')
            ->and($weekdayRow[8])->toBe('S');

        // Student Row 1 (Roll 1, '=SUM(A1:A5)' -> "'=SUM(A1:A5)"):
        // Weighted % = 50 (numeric, not string '50.0%')
        $formulaRow = $rows[3];
        expect($formulaRow[0])->toBe(1)
            ->and($formulaRow[1])->toBe("'=SUM(A1:A5)")
            ->and($formulaRow[2])->toBe('-') // Nov 1 Sunday
            ->and($formulaRow[3])->toBe('P') // Nov 2
            ->and($formulaRow[4])->toBe('L') // Nov 3
            ->and($formulaRow[5])->toBe('H') // Nov 4
            ->and($formulaRow[6])->toBe('A') // Nov 5
            ->and($formulaRow[7])->toBe('LV') // Nov 6
            ->and($formulaRow[8])->toBe('') // Nov 7 unmarked
            ->and($formulaRow[12])->toBe('-') // Nov 11 Annual Day holiday
            ->and($formulaRow[32])->toBe(1) // P
            ->and($formulaRow[33])->toBe(1) // A
            ->and($formulaRow[34])->toBe(1) // L
            ->and($formulaRow[35])->toBe(1) // H
            ->and($formulaRow[36])->toBe(1) // LV
            ->and($formulaRow[37])->toBe(5) // Days Marked
            ->and(is_int($formulaRow[38]) || is_float($formulaRow[38]))->toBeTrue()
            ->and((float) $formulaRow[38])->toBe(50.0);

        // Student Row 2 (Roll 2, Kiran Leaver, left_on = 2026-11-05):
        // Nov 2 P, Nov 3 P, Nov 4 H => 83.3 (numeric); every day on & after Nov 5 (cols 6..31) is blank!
        $leaverRow = $rows[4];
        expect($leaverRow[0])->toBe(2)
            ->and($leaverRow[1])->toBe('Kiran Leaver')
            ->and($leaverRow[2])->toBe('-') // Nov 1 Sunday (still active)
            ->and($leaverRow[3])->toBe('P')
            ->and($leaverRow[4])->toBe('P')
            ->and($leaverRow[5])->toBe('H')
            ->and($leaverRow[6])->toBe('') // Nov 5 leaving date -> blank
            ->and($leaverRow[12])->toBe('') // Nov 11 holiday after leaving -> blank
            ->and($leaverRow[31])->toBe('') // Nov 30 -> blank
            ->and($leaverRow[37])->toBe(3)
            ->and(is_int($leaverRow[38]) || is_float($leaverRow[38]))->toBeTrue()
            ->and((float) $leaverRow[38])->toBe(83.3);

        // Student Row 3 (Roll null -> '—', Meera Active): 4 P, 1 A => 80 (numeric)
        $activeRow = $rows[5];
        expect($activeRow[0])->toBe('—')
            ->and($activeRow[1])->toBe('Meera Active')
            ->and($activeRow[32])->toBe(4)
            ->and($activeRow[33])->toBe(1)
            ->and($activeRow[37])->toBe(5)
            ->and(is_int($activeRow[38]) || is_float($activeRow[38]))->toBeTrue()
            ->and((float) $activeRow[38])->toBe(80.0);

        // Student Row 4 (Rohan LateJoiner, 0 marked days): blanks before enrolled_on (Nov 20), empty '' for Attendance %
        $unmarkedRow = $rows[6];
        expect($unmarkedRow[1])->toBe('Rohan LateJoiner')
            ->and($unmarkedRow[3])->toBe('') // Nov 2 before enrolled_on
            ->and($unmarkedRow[23])->toBe('-') // Nov 22 Sunday while enrolled
            ->and($unmarkedRow[37])->toBe(0)
            ->and($unmarkedRow[38])->toBe('');

        // Footer row (Daily present count using AttendanceStatus::countsAsPresent()):
        $footerRow = $rows[7];
        expect($footerRow[1])->toBe('Daily present count')
            ->and($footerRow[2])->toBe('-')
            ->and($footerRow[3])->toBe(3)
            ->and($footerRow[4])->toBe(2)
            ->and($footerRow[5])->toBe(3)
            ->and($footerRow[6])->toBe(1)
            ->and($footerRow[7])->toBe(1)
            ->and($footerRow[8])->toBe('')
            ->and($footerRow[12])->toBe('-')
            ->and($footerRow[32])->toBe(7) // Total P across 13 marked student-days
            ->and($footerRow[37])->toBe(13)
            ->and(is_int($footerRow[38]) || is_float($footerRow[38]))->toBeTrue()
            ->and((float) $footerRow[38])->toBe(69.2); // (7 P + 1 L + 2*0.5 H) / 13 = 9.0 / 13 = 69.2
    } finally {
        @unlink($tempPath);
    }
});

test('Monthly attendance export uses at most 3 data queries regardless of student count', function () {
    CarbonImmutable::setTestNow('2026-11-30 10:00:00 Asia/Kolkata');

    $counts = [];
    $dataQueryCounts = [];

    foreach ([2, 30] as $studentCount) {
        $school = School::factory()->active()->create();
        $admin = createExportMember($school, SchoolRole::Admin);

        CurrentSchool::set($school);

        $year = AcademicYear::factory()->for($school)->current()->create([
            'starts_on' => '2026-04-01',
            'ends_on' => '2027-03-31',
        ]);
        $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 4', 'sort_order' => 4]);
        $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);

        $statuses = [];

        foreach (range(1, $studentCount) as $roll) {
            $student = Student::factory()->for($school)->create(['name' => "Student {$roll}"]);
            $enrollment = Enrollment::factory()->create([
                'school_id' => $school->id,
                'student_id' => $student->id,
                'academic_year_id' => $year->id,
                'section_id' => $section->id,
                'roll_number' => $roll,
                'enrolled_on' => '2026-04-01',
            ]);
            $statuses[$enrollment->id] = AttendanceStatus::Present->value;
        }

        Holiday::factory()->create([
            'school_id' => $school->id,
            'academic_year_id' => $year->id,
            'starts_on' => '2026-11-11',
            'ends_on' => '2026-11-11',
            'name' => 'Festival',
        ]);

        setPermissionsTeamId($school->id);
        $takeAttendance = app(TakeAttendance::class);
        $takeAttendance->handle($admin, $section, '2026-11-02', $statuses, 0);
        $takeAttendance->handle($admin, $section, '2026-11-03', $statuses, 0);
        $takeAttendance->handle($admin, $section, '2026-11-04', $statuses, 0);

        Gate::forUser($admin)->authorize('export', [AttendanceSession::class, $section]);
        $section->load('schoolClass:id,name');
        RateLimiter::clear(ExportMonthlyAttendance::rateLimitKey($school->id, $admin->id));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $tempPath = app(ExportMonthlyAttendance::class)->buildTempFile($admin, $section, '2026-11');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        @unlink($tempPath);

        $counts[] = count($queries);
        $dataQueries = collect($queries)->filter(static function (array $entry): bool {
            $sql = strtolower($entry['query']);

            return preg_match('/from [`"](enrollments|attendance_records|holidays)[`"]/', $sql) === 1;
        });
        $dataQueryCounts[] = $dataQueries->count();
    }

    expect($counts[1])->toBe($counts[0])
        ->and($dataQueryCounts[0])->toBe(3)
        ->and($dataQueryCounts[1])->toBe(3);
});

test('Monthly attendance export enforces attendance.view, teacher section scoping, tenant isolation, and hourly rate limit', function () {
    CarbonImmutable::setTestNow('2026-11-30 10:00:00 Asia/Kolkata');

    $schoolA = School::factory()->active()->create(['name' => 'School A']);
    $schoolB = School::factory()->active()->create(['name' => 'School B']);

    $ownerA = createExportMember($schoolA, SchoolRole::Owner);
    $teacherA = createExportMember($schoolA, SchoolRole::Teacher);
    $accountantA = createExportMember($schoolA, SchoolRole::Accountant);
    $adminB = createExportMember($schoolB, SchoolRole::Admin);

    CurrentSchool::set($schoolA);

    $yearA = AcademicYear::factory()->for($schoolA)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $classA = SchoolClass::factory()->for($schoolA)->create(['name' => 'Class 3', 'sort_order' => 3]);
    $sectionA1 = Section::factory()->for($schoolA)->for($yearA)->for($classA)->create([
        'name' => 'A',
        'class_teacher_user_id' => $teacherA->id,
    ]);
    $sectionA2 = Section::factory()->for($schoolA)->for($yearA)->for($classA)->create([
        'name' => 'B',
        'class_teacher_user_id' => null,
    ]);

    $exporter = app(ExportMonthlyAttendance::class);

    // Owner can export any section in School A.
    setPermissionsTeamId($schoolA->id);
    $ownerPath = $exporter->buildTempFile($ownerA, $sectionA2->load('schoolClass:id,name'), '2026-11');
    expect(file_exists($ownerPath))->toBeTrue();
    @unlink($ownerPath);

    // Teacher A can export their own section (A1) via Action and via the Monthly attendance tab and the Take attendance page.
    $teacherPath = $exporter->buildTempFile($teacherA, $sectionA1->load('schoolClass:id,name'), '2026-11');
    expect(file_exists($teacherPath))->toBeTrue();
    @unlink($teacherPath);

    Livewire::actingAs($teacherA)->test(MonthlyAttendance::class, [
        'sectionId' => $sectionA1->id,
        'month' => '2026-11',
    ])
        ->call('export')
        ->assertFileDownloaded('school-a-monthly-attendance-class-3-a-2026-11.xlsx');

    Livewire::actingAs($teacherA)->test(AttendanceMark::class, [
        'section' => $sectionA1->id,
        'date' => '2026-11-30',
    ])
        ->call('exportMonthlyAttendance')
        ->assertFileDownloaded('school-a-monthly-attendance-class-3-a-2026-11.xlsx');

    // Teacher A is refused for another teacher's section (A2).
    expect(fn () => $exporter->buildTempFile($teacherA, $sectionA2, '2026-11'))
        ->toThrow(AuthorizationException::class);

    // The Monthly attendance tab never offers it: a requested A2 falls back to the teacher's own section.
    Livewire::actingAs($teacherA)->test(MonthlyAttendance::class, [
        'sectionId' => $sectionA2->id,
        'month' => '2026-11',
    ])
        ->assertSet('sectionId', $sectionA1->id)
        ->assertDontSee('Class 3 – B');

    // Accountant lacks attendance.view and is refused.
    expect(fn () => $exporter->buildTempFile($accountantA, $sectionA1, '2026-11'))
        ->toThrow(AuthorizationException::class);

    // Tenant isolation: Admin of School B scoped to School B cannot export School A's section.
    CurrentSchool::set($schoolB);
    setPermissionsTeamId($schoolB->id);

    expect(fn () => $exporter->buildTempFile($adminB, $sectionA1, '2026-11'))
        ->toThrow(ModelNotFoundException::class);

    Livewire::actingAs($adminB)->test(MonthlyAttendance::class, [
        'sectionId' => $sectionA1->id,
        'month' => '2026-11',
    ])
        ->assertSet('sectionId', '')
        ->assertSee('data-test="register-empty-state"', false);

    expect($adminB->can('export', [AttendanceSession::class, $sectionA1]))->toBeFalse();

    // Hourly rate limit stops export before creating any file or querying register tables.
    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);
    $rateKey = ExportMonthlyAttendance::rateLimitKey($schoolA->id, $teacherA->id);
    RateLimiter::clear($rateKey);

    for ($i = 0; $i < ExportMonthlyAttendance::HOURLY_LIMIT; $i++) {
        RateLimiter::hit($rateKey, 3600);
    }

    try {
        $exporter->buildTempFile($teacherA, $sectionA1, '2026-11');
        test()->fail('Expected ValidationException when hourly export rate limit is reached.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('export');
    } finally {
        RateLimiter::clear($rateKey);
    }

    // Future month export is rejected cleanly by action validation without burning rate limit.
    try {
        $exporter->buildTempFile($teacherA, $sectionA1, '2026-12');
        test()->fail('Expected ValidationException for future month export.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('month');
    }
});

test('Monthly attendance tab limits the month picker to the current month and defaults to previous month during days 1 to 5', function () {
    CarbonImmutable::setTestNow('2026-12-03 10:00:00 Asia/Kolkata');

    $school = School::factory()->active()->create([
        'name' => 'Test School',
    ]);
    $teacher = createExportMember($school, SchoolRole::Teacher);

    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 2', 'sort_order' => 2]);
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create([
        'name' => 'A',
        'class_teacher_user_id' => $teacher->id,
    ]);

    setPermissionsTeamId($school->id);

    Livewire::actingAs($teacher)->test(MonthlyAttendance::class)
        ->assertOk()
        ->assertSee('data-test="register-month-input"', false)
        ->assertSee('max="2026-12"', false)
        ->assertSet('month', '2026-11')
        ->assertSet('sectionId', $section->id)
        ->set('month', '2027-01')
        ->assertSet('month', '2026-12')
        ->call('export')
        ->assertFileDownloaded('test-school-monthly-attendance-class-2-a-2026-12.xlsx');
});
