<?php

use App\Actions\Attendance\TakeAttendance;
use App\Actions\Attendance\UpdateWeeklyOffDays;
use App\Actions\Students\AdmitStudent;
use App\Enums\AttendanceStatus;
use App\Enums\Gender;
use App\Enums\MembershipStatus;
use App\Enums\Religion;
use App\Enums\SchoolRole;
use App\Enums\SocialCategory;
use App\Livewire\Attendance\DailyAttendance\Index as DailyAttendance;
use App\Livewire\Attendance\DailyAttendance\Mark as AttendanceMark;
use App\Models\AcademicYear;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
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
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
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
 * Provision a school member for attendance screen tests.
 */
function createScreenAttendanceMember(School $school, SchoolRole $role, ?string $name = null): User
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
 * Create a school year, class, and sections for attendance screen tests.
 *
 * @return array{year: AcademicYear, schoolClass: SchoolClass, sectionA: Section, sectionB: Section}
 */
function createScreenAttendanceStructure(School $school, ?User $teacherA = null, ?User $teacherB = null): array
{
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 5',
        'short_name' => '5',
        'sort_order' => 5,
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
 * Admit or enroll a student in a section for screen tests.
 */
function enrollScreenAttendanceStudent(School $school, AcademicYear $year, Section $section, string $name, int $rollNumber): Enrollment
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

test('attendance routes enforce tenant scope, strict Y-m-d date format, sidebar visibility, and role authorization', function () {
    CarbonImmutable::setTestNow('2026-11-26 09:30:00 Asia/Kolkata');

    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();

    $owner = createScreenAttendanceMember($school, SchoolRole::Owner, 'School Owner');
    $teacherA = createScreenAttendanceMember($school, SchoolRole::Teacher, 'Priya Teacher');
    $teacherB = createScreenAttendanceMember($school, SchoolRole::Teacher, 'Ravi Teacher');
    $accountant = createScreenAttendanceMember($school, SchoolRole::Accountant);
    $parent = createScreenAttendanceMember($school, SchoolRole::Parent);
    $student = createScreenAttendanceMember($school, SchoolRole::Student);
    $outsider = createScreenAttendanceMember($otherSchool, SchoolRole::Owner);

    $structure = createScreenAttendanceStructure($school, $teacherA, $teacherB);
    $otherStructure = createScreenAttendanceStructure($otherSchool, $outsider);

    $indexUrl = route('attendance.index', ['school' => $school->id]);
    $markSectionAUrl = route('attendance.mark', ['school' => $school->id, 'section' => $structure['sectionA']->id, 'date' => '2026-11-26']);
    $markSectionBUrl = route('attendance.mark', ['school' => $school->id, 'section' => $structure['sectionB']->id, 'date' => '2026-11-26']);

    // Owner and assigned Teacher see Attendance link in sidebar and access their allowed pages.
    $this->actingAs($owner)->get($indexUrl)
        ->assertOk()
        ->assertSee($indexUrl, false)
        ->assertSee('Class 5')
        ->assertSee('Priya Teacher')
        ->assertSee('Ravi Teacher');

    // Teacher sees ONLY their assigned section on the Daily attendance tab (never sectionB); sectionB's marking URL is a 404 like a missing section.
    $this->actingAs($teacherA)->get($indexUrl)
        ->assertOk()
        ->assertSee($indexUrl, false)
        ->assertSee('Class 5 – A')
        ->assertDontSee('Class 5 – B')
        ->assertSee($markSectionAUrl, false)
        ->assertDontSee($markSectionBUrl, false);

    $this->actingAs($teacherA)->get($markSectionAUrl)->assertOk();
    $this->actingAs($teacherA)->get($markSectionBUrl)->assertNotFound();

    // Non-Y-m-d or impossible dates return 404.
    $this->actingAs($owner)->get("/{$school->id}/attendance/{$structure['sectionA']->id}/today")->assertNotFound();
    $this->actingAs($owner)->get("/{$school->id}/attendance/{$structure['sectionA']->id}/26-11-2026")->assertNotFound();
    $this->actingAs($owner)->get("/{$school->id}/attendance/{$structure['sectionA']->id}/2026-02-30")->assertNotFound();

    // Cross-school section ID and outsider return 404.
    $this->actingAs($owner)->get("/{$school->id}/attendance/{$otherStructure['sectionA']->id}/2026-11-26")->assertNotFound();
    $this->actingAs($outsider)->get($indexUrl)->assertNotFound();
    $this->actingAs($outsider)->get($markSectionAUrl)->assertNotFound();

    // Accountant, Parent, and Student are denied on both routes and do not see Attendance sidebar group on dashboard.
    foreach ([$accountant, $parent, $student] as $deniedUser) {
        $this->actingAs($deniedUser)->get($indexUrl)->assertForbidden();
        $this->actingAs($deniedUser)->get($markSectionAUrl)->assertForbidden();
    }

    $this->actingAs($teacherA)->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="sidebar-attendance"', false);

    $this->actingAs($accountant)->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertDontSee('data-test="sidebar-attendance"', false);
});

test('Marking screen defaults new sessions to Present, enforces locked properties, saves with remarks, shows conflicts, and hides sensitive data from snapshot', function () {
    CarbonImmutable::setTestNow('2026-11-26 09:15:00 Asia/Kolkata');

    $school = School::factory()->active()->create();
    $teacher = createScreenAttendanceMember($school, SchoolRole::Teacher, 'Priya Teacher');
    $admin = createScreenAttendanceMember($school, SchoolRole::Admin, 'Ramesh Admin');
    $structure = createScreenAttendanceStructure($school, $teacher);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    // Admit a student with full guardian + sensitive fields to assert zero leakage into Livewire snapshot/DOM.
    $admittedStudent = app(AdmitStudent::class)->handle(
        $admin,
        [
            'admission_no' => 'ATT-PRIV-001',
            'admission_date' => '2026-04-01',
            'name' => 'Aarav Sharma',
            'date_of_birth' => '2015-05-10',
            'gender' => Gender::Male->value,
            'social_category' => SocialCategory::General->value,
            'religion' => Religion::Parsi->value,
            'apaar_id' => '998877665544',
            'pen' => '11223344556',
            'aadhaar_last4' => '7654',
            'address_line' => 'Secret Street 42',
        ],
        [
            [
                'name' => 'Secret Father Name',
                'mobile' => '9876501234',
                'relationship' => 'father',
                'is_primary' => true,
            ],
        ],
        [
            'academic_year_id' => $structure['year']->id,
            'section_id' => $structure['sectionA']->id,
            'roll_number' => 1,
            'enrolled_on' => '2026-04-01',
        ],
        true,
    );

    $e1 = $admittedStudent->enrollments()->firstOrFail();
    $e2 = enrollScreenAttendanceStudent($school, $structure['year'], $structure['sectionA'], 'Diya Patel', 2);

    $lw = Livewire::actingAs($teacher)->test(AttendanceMark::class, [
        'section' => $structure['sectionA']->id,
        'date' => '2026-11-26',
    ]);

    // Defaults every student to Present and version 0.
    $lw->assertOk()
        ->assertSet('sectionId', $structure['sectionA']->id)
        ->assertSet('date', '2026-11-26')
        ->assertSet('version', 0)
        ->assertSet("statuses.{$e1->id}", 'present')
        ->assertSet("statuses.{$e2->id}", 'present')
        ->assertSee('Aarav Sharma')
        ->assertSee('Diya Patel')
        ->assertSee('data-test="undo-attendance-changes"', false)
        ->assertSee('data-test="save-attendance-button"', false)
        ->assertSeeInOrder(['data-test="mark-students-table"', 'Roll no.', 'Student', 'Attendance', 'Note'], false)
        ->assertSee('data-test="select-all-students"', false)
        ->assertSee('data-test="select-student-'.$e1->id.'"', false)
        ->assertSee('data-test="bulk-mark-bar"', false)
        ->assertSee('data-test="bulk-mark-absent"', false)
        ->assertSeeInOrder(['data-test="mark-status-filter"', 'All students (2)', 'Present (2)', 'Absent (0)', 'Late (0)'], false)
        ->assertSee('data-test="leave-page-modal"', false)
        ->assertDontSee('window.confirm', false);

    // Privacy check: snapshot.data contains ONLY sectionId, date, version, statuses, remarks, the history flag, and zero guardian/sensitive strings.
    $snapshotData = $lw->snapshot['data'] ?? [];
    expect(array_keys($snapshotData))->toBe(['sectionId', 'date', 'version', 'statuses', 'remarks', 'showHistory']);

    $serializedSnapshotAndHtml = json_encode($lw->snapshot).$lw->html();
    expect($serializedSnapshotAndHtml)->not->toContain(
        'Secret Father Name',
        '9876501234',
        '998877665544',
        '11223344556',
        '7654',
        'Parsi',
        'Secret Street 42',
    );

    // Locked properties reject client tampering.
    expect(fn () => $lw->set('sectionId', $structure['sectionB']->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    expect(fn () => $lw->set('date', '2026-11-25'))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    expect(fn () => $lw->set('version', 99))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // Teacher marks Diya absent with a remark and saves.
    $lw->set("statuses.{$e2->id}", AttendanceStatus::Absent->value)
        ->set("remarks.{$e2->id}", 'Fever reported')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('version', 1)
        ->assertSee('Marked 9:15 AM by Priya Teacher')
        ->assertDispatched(AttendanceMark::REGISTER_LOADED_EVENT);

    expect(AttendanceRecord::query()->where('enrollment_id', $e2->id)->firstOrFail()->status)
        ->toBe(AttendanceStatus::Absent);

    // Saving again without edits keeps the version and says nothing changed.
    $lw->call('save')
        ->assertHasNoErrors()
        ->assertSet('version', 1)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'No changes to save.');

    // A remark with a hidden character is refused.
    expect(fn () => app(TakeAttendance::class)->handle($teacher, $structure['sectionA'], '2026-11-26', [
        $e1->id => AttendanceStatus::Present->value,
        $e2->id => AttendanceStatus::Absent->value,
    ], 1, [$e2->id => "Fever\u{200B} reported"]))->toThrow(ValidationException::class, 'The remark contains characters that are not allowed.');

    // Concurrent Admin edits the session to version 2, causing teacher's stale version-1 screen to show conflict banner.
    CarbonImmutable::setTestNow('2026-11-26 10:10:00 Asia/Kolkata');

    app(TakeAttendance::class)->handle($admin, $structure['sectionA'], '2026-11-26', [
        $e1->id => AttendanceStatus::Present->value,
        $e2->id => AttendanceStatus::Late->value,
    ], 1, [$e2->id => 'Reached late']);

    $lw->set("statuses.{$e1->id}", AttendanceStatus::Absent->value)
        ->call('save')
        ->assertHasErrors(['version'])
        ->assertSee('data-test="version-conflict-banner"', false)
        ->assertSee('Attendance for this class was updated by Ramesh Admin at 10:10 AM')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_starts_with($params['slots']['text'] ?? '', 'Attendance for this class was updated by Ramesh Admin at 10:10 AM'));

    // Reload register syncs latest version 2 cleanly.
    $lw->call('reloadRegister')
        ->assertHasNoErrors()
        ->assertSet('version', 2)
        ->assertSet("statuses.{$e1->id}", AttendanceStatus::Present->value)
        ->assertSet("statuses.{$e2->id}", AttendanceStatus::Late->value)
        ->assertSet("remarks.{$e2->id}", 'Reached late')
        ->assertSee('Marked 9:15 AM by Priya Teacher · edited 10:10 AM by Ramesh Admin');
});

test('Marking screen shows read-only view for teachers on past dates and suppresses no-attendance banner when an existing session exists on a weekly off', function () {
    CarbonImmutable::setTestNow('2026-11-28 11:00:00 Asia/Kolkata'); // Saturday 28 Nov

    $school = School::factory()->active()->create();
    $teacher = createScreenAttendanceMember($school, SchoolRole::Teacher, 'Priya Teacher');
    $admin = createScreenAttendanceMember($school, SchoolRole::Admin, 'Ramesh Admin');
    $structure = createScreenAttendanceStructure($school, $teacher);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $e1 = enrollScreenAttendanceStudent($school, $structure['year'], $structure['sectionA'], 'Aarav Sharma', 1);

    // Take Saturday 2026-11-21 attendance BEFORE Saturday becomes a weekly off.
    $saturdayExisting = '2026-11-21';
    $takeAttendance = app(TakeAttendance::class);
    $takeAttendance->handle($admin, $structure['sectionA'], $saturdayExisting, [
        $e1->id => AttendanceStatus::Present->value,
    ], 0);

    app(UpdateWeeklyOffDays::class)->handle($admin, [6, 7], $school->weeklyOffDaysVersionToken());
    $school->refresh();
    CurrentSchool::set($school);

    // 1. Existing Saturday session: NO "no attendance" banner for Admin OR Teacher; Admin can edit, Teacher gets read-only saved view.
    Livewire::actingAs($admin)->test(AttendanceMark::class, [
        'section' => $structure['sectionA']->id,
        'date' => $saturdayExisting,
    ])
        ->assertDontSee('data-test="mark-non-working-banner"', false)
        ->assertSee('data-test="save-attendance-button"', false)
        ->set("statuses.{$e1->id}", AttendanceStatus::Late->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('version', 2);

    // A student added after the session was already saved appears defaulted to Present with a "New" badge.
    $lateJoiner = enrollScreenAttendanceStudent($school, $structure['year'], $structure['sectionA'], 'Bhavna Late Joiner', 2);

    Livewire::actingAs($admin)->test(AttendanceMark::class, [
        'section' => $structure['sectionA']->id,
        'date' => $saturdayExisting,
    ])
        ->assertSet("statuses.{$e1->id}", AttendanceStatus::Late->value)
        ->assertSet("statuses.{$lateJoiner->id}", AttendanceStatus::Present->value)
        ->assertDontSee('data-test="new-student-badge-'.$e1->id.'"', false)
        ->assertSee('data-test="new-student-badge-'.$lateJoiner->id.'"', false)
        ->assertSee('New');

    // Teacher opening that saved Saturday session sees the read-only saved status & counts footer (no Save button).
    // A forced save is refused with a toast instead of a 403 page, and nothing changes.
    Livewire::actingAs($teacher)->test(AttendanceMark::class, [
        'section' => $structure['sectionA']->id,
        'date' => $saturdayExisting,
    ])
        ->assertSet("statuses.{$e1->id}", AttendanceStatus::Late->value)
        ->assertSee('data-test="attendance-sticky-footer"', false)
        ->assertSeeInOrder([
            'data-test="footer-badge-present"', 'Present',
            'data-test="footer-badge-absent"', 'Absent',
            'data-test="footer-badge-half_day"', 'Half day',
            'data-test="footer-badge-leave"', 'Leave',
        ], false)
        ->assertDontSee('data-test="save-attendance-button"', false)
        ->set("statuses.{$e1->id}", AttendanceStatus::Absent->value)
        ->call('save')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'You can no longer edit this register. Your changes were not saved.')
        ->assertSet("statuses.{$e1->id}", AttendanceStatus::Late->value)
        ->assertSet('version', 2);

    // 2. Teacher on an unmarked working date before the 2-day edit window (Tuesday 2026-11-24) sees blank status, "Not taken", no counts footer, and cannot save.
    Livewire::actingAs($teacher)->test(AttendanceMark::class, [
        'section' => $structure['sectionA']->id,
        'date' => '2026-11-24',
    ])
        ->assertSet("statuses.{$e1->id}", '')
        ->assertSee('Not taken')
        ->assertSee('data-test="not-taken-badge-'.$e1->id.'"', false)
        ->assertSee('data-test="mark-readonly-notice"', false)
        ->assertSee('Class teachers can take registers up to 2 days back.')
        ->assertDontSee('data-test="select-all-students"', false)
        ->assertDontSee('data-test="select-student-'.$e1->id.'"', false)
        ->assertDontSee('data-test="bulk-mark-bar"', false)
        ->assertDontSee('data-test="attendance-sticky-footer"', false)
        ->assertDontSee('data-test="save-attendance-button"', false)
        ->call('save')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'You can no longer edit this register. Your changes were not saved.');

    expect(AttendanceSession::query()->where('section_id', $structure['sectionA']->id)->where('date', '2026-11-24')->exists())->toBeFalse();

    // 3. Unmarked Sunday (2026-11-22) or Holiday shows "no attendance" banner, "Not taken" rows without fake Present counts on Mark screen, and Today banner.
    Holiday::factory()->for($school)->for($structure['year'])->create([
        'starts_on' => '2026-11-25',
        'ends_on' => '2026-11-25',
        'name' => 'Annual Day',
    ]);

    Livewire::actingAs($admin)->test(AttendanceMark::class, [
        'section' => $structure['sectionA']->id,
        'date' => '2026-11-22',
    ])
        ->assertSet("statuses.{$e1->id}", '')
        ->assertSee('Not taken')
        ->assertSee('data-test="mark-non-working-banner"', false)
        ->assertSee('Sunday: no attendance')
        ->assertDontSee('data-test="attendance-sticky-footer"', false)
        ->assertDontSee('data-test="save-attendance-button"', false);

    // Non-working days show only the banner on the Daily attendance tab: no registers table and no filters.
    Livewire::actingAs($admin)->test(DailyAttendance::class, ['date' => '2026-11-22'])
        ->assertSee('Sunday: no attendance')
        ->assertSee('No register can be taken on this date.')
        ->assertDontSee('data-test="daily-registers"', false)
        ->assertDontSee('data-test="daily-row-'.$structure['sectionA']->id.'"', false)
        ->assertDontSee('data-test="daily-register-filter"', false);

    Livewire::actingAs($admin)->test(DailyAttendance::class, ['date' => '2026-11-25'])
        ->assertSee('Annual Day: no attendance')
        ->assertDontSee('data-test="daily-registers"', false);

    Livewire::actingAs($admin)->test(DailyAttendance::class, ['date' => '2026-11-24'])
        ->assertDontSee('data-test="daily-non-working-banner"', false)
        ->assertSee('data-test="daily-registers"', false);
});

test('Daily registers filter to Not marked and use the same query budget for 5 sections and 40 sections', function () {
    CarbonImmutable::setTestNow('2026-11-26 10:00:00 Asia/Kolkata');

    // School with 5 sections
    $smallSchool = School::factory()->active()->create();
    $smallAdmin = createScreenAttendanceMember($smallSchool, SchoolRole::Admin);
    CurrentSchool::set($smallSchool);
    $smallYear = AcademicYear::factory()->for($smallSchool)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $smallClass = SchoolClass::factory()->for($smallSchool)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $smallSections = [];
    foreach (range(1, 5) as $i) {
        $section = Section::factory()->for($smallSchool)->for($smallYear)->for($smallClass)->create(['name' => "S{$i}"]);
        enrollScreenAttendanceStudent($smallSchool, $smallYear, $section, "Small Child {$i}", 1);
        $smallSections[] = $section;
    }

    // Mark first section in small school
    setPermissionsTeamId($smallSchool->id);
    $smallFirstEnrollment = Enrollment::query()->where('section_id', $smallSections[0]->id)->firstOrFail();
    app(TakeAttendance::class)->handle($smallAdmin, $smallSections[0], '2026-11-26', [
        $smallFirstEnrollment->id => AttendanceStatus::Present->value,
    ], 0);

    // School with 40 sections
    $largeSchool = School::factory()->active()->create();
    $largeAdmin = createScreenAttendanceMember($largeSchool, SchoolRole::Admin);
    CurrentSchool::set($largeSchool);
    $largeYear = AcademicYear::factory()->for($largeSchool)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $largeClass = SchoolClass::factory()->for($largeSchool)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $largeSections = [];
    foreach (range(1, 40) as $i) {
        $section = Section::factory()->for($largeSchool)->for($largeYear)->for($largeClass)->create(['name' => "L{$i}"]);
        enrollScreenAttendanceStudent($largeSchool, $largeYear, $section, "Large Child {$i}", 1);
        $largeSections[] = $section;
    }

    // Mark first section in large school
    setPermissionsTeamId($largeSchool->id);
    $largeFirstEnrollment = Enrollment::query()->where('section_id', $largeSections[0]->id)->firstOrFail();
    app(TakeAttendance::class)->handle($largeAdmin, $largeSections[0], '2026-11-26', [
        $largeFirstEnrollment->id => AttendanceStatus::Present->value,
    ], 0);

    // Warm Spatie permission cache and compare exact overview query budgets (5 sections vs 40 sections).
    CurrentSchool::set($smallSchool);
    setPermissionsTeamId($smallSchool->id);
    $smallAdmin->can('viewAny', AttendanceSession::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $smallLw = Livewire::actingAs($smallAdmin)->test(DailyAttendance::class);
    $smallQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    $smallLw->assertSee('status-marked-'.$smallSections[0]->id, false)
        ->assertSee('100.0%')
        ->assertSee('S1')
        ->assertSee('S2')
        ->set('registerFilter', 'not_marked')
        ->assertDontSee('status-marked-'.$smallSections[0]->id, false)
        ->assertSee('status-unmarked-'.$smallSections[1]->id, false);

    CurrentSchool::set($largeSchool);
    setPermissionsTeamId($largeSchool->id);
    $largeAdmin->can('viewAny', AttendanceSession::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::actingAs($largeAdmin)->test(DailyAttendance::class)
        ->assertSee('status-marked-'.$largeSections[0]->id, false);
    $largeQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeQueryCount)->toBe($smallQueryCount);
});
