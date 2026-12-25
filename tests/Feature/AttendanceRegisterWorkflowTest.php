<?php

use App\Actions\Attendance\ClearAttendanceRegister;
use App\Actions\Attendance\TakeAttendance;
use App\Actions\Holidays\CreateHoliday;
use App\Enums\AttendanceStatus;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Livewire\Attendance\Mark as AttendanceMark;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Enrollment;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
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
 * Provision an active school member for register workflow tests.
 */
function createWorkflowMember(School $school, SchoolRole $role, string $name): User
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
 * Create a current year with Class 7 A (taught by the teacher), B, and C.
 *
 * @return array{year: AcademicYear, sectionA: Section, sectionB: Section, sectionC: Section}
 */
function createWorkflowStructure(School $school, User $teacher): array
{
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 7', 'sort_order' => 7]);

    $sectionA = Section::factory()->for($school)->for($year)->for($schoolClass)->create([
        'name' => 'A',
        'class_teacher_user_id' => $teacher->id,
    ]);
    $sectionB = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'B']);
    $sectionC = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'C']);

    CurrentSchool::forget();

    return compact('year', 'sectionA', 'sectionB', 'sectionC');
}

function enrollWorkflowStudent(School $school, AcademicYear $year, Section $section, string $name, int $rollNumber): Enrollment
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

test('ClearAttendanceRegister deletes the register and its records, logs the counts without names, and frees the date for a holiday', function () {
    CarbonImmutable::setTestNow('2026-11-26 09:00:00 Asia/Kolkata');

    $school = School::factory()->active()->create();
    $admin = createWorkflowMember($school, SchoolRole::Admin, 'Ramesh Admin');
    $teacher = createWorkflowMember($school, SchoolRole::Teacher, 'Priya Teacher');
    $structure = createWorkflowStructure($school, $teacher);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $aarav = enrollWorkflowStudent($school, $structure['year'], $structure['sectionA'], 'Aarav Shah', 1);
    $diya = enrollWorkflowStudent($school, $structure['year'], $structure['sectionA'], 'Diya Patel', 2);

    $session = app(TakeAttendance::class)->handle($teacher, $structure['sectionA'], '2026-11-26', [
        $aarav->id => AttendanceStatus::Present->value,
        $diya->id => AttendanceStatus::Absent->value,
    ], 0);

    $clearRegister = app(ClearAttendanceRegister::class);
    $date = CarbonImmutable::parse('2026-11-26');
    $holidayInput = [
        'academic_year_id' => $structure['year']->id,
        'starts_on' => '2026-11-26',
        'ends_on' => '2026-11-26',
        'name' => 'Rain Closure',
    ];

    // Only managers can clear, even for the teacher's own section.
    expect(fn () => $clearRegister->handle($teacher, $structure['sectionA'], $date, 1))
        ->toThrow(AuthorizationException::class);

    // A register that changed since it was opened is not cleared.
    expect(fn () => $clearRegister->handle($admin, $structure['sectionA'], $date, 2))
        ->toThrow(ValidationException::class);

    // While the register exists, no holiday can cover the date.
    expect(fn () => app(CreateHoliday::class)->handle($admin, $holidayInput))
        ->toThrow(ValidationException::class);

    $clearRegister->handle($admin, $structure['sectionA'], $date, 1);

    expect(AttendanceSession::query()->whereKey($session->id)->exists())->toBeFalse()
        ->and(AttendanceRecord::query()->where('attendance_session_id', $session->id)->count())->toBe(0);

    $clearedLog = Activity::query()->where('event', 'attendance_cleared')->sole();

    expect($clearedLog->causer_id)->toBe($admin->id)
        ->and($clearedLog->subject_id)->toBe($session->id)
        ->and($clearedLog->properties?->get('date'))->toBe('2026-11-26')
        ->and($clearedLog->properties?->get('counts'))->toEqual([
            'present' => 1,
            'absent' => 1,
            'late' => 0,
            'half_day' => 0,
            'leave' => 0,
        ])
        ->and(json_encode($clearedLog->toArray()))->not->toContain('Aarav Shah')->not->toContain('Diya Patel');

    // Clearing again reports that the register is gone, and the date can now become a holiday.
    expect(fn () => $clearRegister->handle($admin, $structure['sectionA'], $date, 1))
        ->toThrow(ValidationException::class);

    expect(app(CreateHoliday::class)->handle($admin, $holidayInput)->name)->toBe('Rain Closure');
});

test('ClearAttendanceRegister refuses a register in a closed academic year', function () {
    CarbonImmutable::setTestNow('2026-11-26 09:00:00 Asia/Kolkata');

    $school = School::factory()->active()->create();
    $admin = createWorkflowMember($school, SchoolRole::Admin, 'Ramesh Admin');
    $teacher = createWorkflowMember($school, SchoolRole::Teacher, 'Priya Teacher');
    $structure = createWorkflowStructure($school, $teacher);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $aarav = enrollWorkflowStudent($school, $structure['year'], $structure['sectionA'], 'Aarav Shah', 1);

    app(TakeAttendance::class)->handle($admin, $structure['sectionA'], '2026-11-26', [
        $aarav->id => AttendanceStatus::Present->value,
    ], 0);

    AcademicYear::query()->whereKey($structure['year']->id)->update(['is_current' => false, 'closed_at' => now()]);

    expect(fn () => app(ClearAttendanceRegister::class)->handle($admin, $structure['sectionA'], CarbonImmutable::parse('2026-11-26'), 1))
        ->toThrow(AuthorizationException::class);

    expect(AttendanceSession::query()->count())->toBe(1);
});

test('Take attendance page lets managers clear a register, refuses teachers with a toast, and records the clear in the history', function () {
    CarbonImmutable::setTestNow('2026-11-26 09:00:00 Asia/Kolkata');

    $school = School::factory()->active()->create();
    $admin = createWorkflowMember($school, SchoolRole::Admin, 'Ramesh Admin');
    $teacher = createWorkflowMember($school, SchoolRole::Teacher, 'Priya Teacher');
    $structure = createWorkflowStructure($school, $teacher);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $aarav = enrollWorkflowStudent($school, $structure['year'], $structure['sectionA'], 'Aarav Shah', 1);
    $markParameters = ['section' => $structure['sectionA']->id, 'date' => '2026-11-26'];
    $statuses = [$aarav->id => AttendanceStatus::Present->value];

    app(TakeAttendance::class)->handle($teacher, $structure['sectionA'], '2026-11-26', $statuses, 0);

    // The teacher sees no clear action, and a forced call is refused without deleting anything.
    Livewire::actingAs($teacher)->test(AttendanceMark::class, $markParameters)
        ->assertDontSee('data-test="mark-clear-register"', false)
        ->call('clearRegister')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'You can no longer clear this register.');

    expect(AttendanceSession::query()->count())->toBe(1);

    Livewire::actingAs($admin)->test(AttendanceMark::class, $markParameters)
        ->assertSee('data-test="mark-clear-register"', false)
        ->call('clearRegister')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Register cleared.')
        ->assertDispatched(AttendanceMark::REGISTER_LOADED_EVENT)
        ->assertSet('version', 0)
        ->assertSee('data-test="mark-not-taken-badge"', false)
        ->assertDontSee('data-test="mark-clear-register"', false)
        ->call('openHistory')
        ->assertSee('data-test="history-entry-attendance_cleared"', false)
        ->assertSee('data-test="history-entry-attendance_taken"', false);

    expect(AttendanceSession::query()->count())->toBe(0);
});

test('History lists who took and edited the register with each student change, newest first', function () {
    CarbonImmutable::setTestNow('2026-11-26 09:00:00 Asia/Kolkata');

    $school = School::factory()->active()->create();
    $admin = createWorkflowMember($school, SchoolRole::Admin, 'Ramesh Admin');
    $teacher = createWorkflowMember($school, SchoolRole::Teacher, 'Priya Teacher');
    $structure = createWorkflowStructure($school, $teacher);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $aarav = enrollWorkflowStudent($school, $structure['year'], $structure['sectionA'], 'Aarav Shah', 1);
    $diya = enrollWorkflowStudent($school, $structure['year'], $structure['sectionA'], 'Diya Patel', 2);

    app(TakeAttendance::class)->handle($teacher, $structure['sectionA'], '2026-11-26', [
        $aarav->id => AttendanceStatus::Present->value,
        $diya->id => AttendanceStatus::Absent->value,
    ], 0);

    CarbonImmutable::setTestNow('2026-11-26 10:30:00 Asia/Kolkata');

    app(TakeAttendance::class)->handle($admin, $structure['sectionA'], '2026-11-26', [
        $aarav->id => AttendanceStatus::Present->value,
        $diya->id => AttendanceStatus::Late->value,
    ], 1, [$diya->id => 'Bus late']);

    $component = Livewire::actingAs($teacher)->test(AttendanceMark::class, [
        'section' => $structure['sectionA']->id,
        'date' => '2026-11-26',
    ])
        ->assertSet('showHistory', false)
        ->assertDontSee('Register edited')
        ->call('openHistory')
        ->assertSet('showHistory', true)
        ->assertSeeHtmlInOrder(['Register edited', 'Ramesh Admin', '26/11/2026, 10:30 AM', 'Register taken', 'Priya Teacher', '26/11/2026, 9:00 AM'])
        ->assertSee('Absent → Late')
        ->assertSee('“Bus late”');

    expect($component->instance()->historyEntries)->toHaveCount(2)
        ->and($component->instance()->historyEntries[0]['changes'])->toBe([[
            'student' => 'Diya Patel',
            'from' => 'Absent',
            'to' => 'Late',
            'remark_from' => null,
            'remark_to' => 'Bus late',
            'remark_changed' => true,
        ]]);
});

test('Save and next section opens the next section in class order that has students but no register', function () {
    CarbonImmutable::setTestNow('2026-11-26 09:00:00 Asia/Kolkata');

    $school = School::factory()->active()->create();
    $admin = createWorkflowMember($school, SchoolRole::Admin, 'Ramesh Admin');
    $teacher = createWorkflowMember($school, SchoolRole::Teacher, 'Priya Teacher');
    $structure = createWorkflowStructure($school, $teacher);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    // A and B have students; C has none, so it never needs a register.
    enrollWorkflowStudent($school, $structure['year'], $structure['sectionA'], 'Aarav Shah', 1);
    enrollWorkflowStudent($school, $structure['year'], $structure['sectionB'], 'Bela Rao', 1);

    $sectionBUrl = route('attendance.mark', ['school' => $school->id, 'section' => $structure['sectionB']->id, 'date' => '2026-11-26']);

    Livewire::actingAs($admin)->test(AttendanceMark::class, ['section' => $structure['sectionA']->id, 'date' => '2026-11-26'])
        ->assertSee('data-test="save-and-next-button"', false)
        ->call('save', true)
        ->assertHasNoErrors()
        ->assertDispatched(AttendanceMark::REGISTER_LOADED_EVENT, fn (string $event, array $params): bool => ($params['nextUrl'] ?? null) === $sectionBUrl);

    Livewire::actingAs($admin)->test(AttendanceMark::class, ['section' => $structure['sectionB']->id, 'date' => '2026-11-26'])
        ->call('save', true)
        ->assertHasNoErrors()
        ->assertDispatched(AttendanceMark::REGISTER_LOADED_EVENT, fn (string $event, array $params): bool => array_key_exists('nextUrl', $params) && $params['nextUrl'] === null)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Attendance saved. Every section with students is marked for this date.');

    expect(AttendanceSession::query()->count())->toBe(2);

    // Class teachers save without moving on.
    Livewire::actingAs($teacher)->test(AttendanceMark::class, ['section' => $structure['sectionA']->id, 'date' => '2026-11-26'])
        ->assertDontSee('data-test="save-and-next-button"', false);
});

test('Take attendance page normalizes tampered statuses and remarks instead of failing', function () {
    CarbonImmutable::setTestNow('2026-11-26 09:00:00 Asia/Kolkata');

    $school = School::factory()->active()->create();
    $teacher = createWorkflowMember($school, SchoolRole::Teacher, 'Priya Teacher');
    $structure = createWorkflowStructure($school, $teacher);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $aarav = enrollWorkflowStudent($school, $structure['year'], $structure['sectionA'], 'Aarav Shah', 1);

    Livewire::actingAs($teacher)->test(AttendanceMark::class, ['section' => $structure['sectionA']->id, 'date' => '2026-11-26'])
        ->set('statuses', 'not-an-array')
        ->assertSet('statuses', [])
        ->set('remarks', [$aarav->id => ['nested' => 'value']])
        ->assertSet('remarks', [])
        ->call('save')
        ->assertHasErrors('statuses')
        ->assertSee('Mark attendance for every student on the register before saving.')
        ->assertSee('data-test="register-validation-error"', false);

    expect(AttendanceSession::query()->count())->toBe(0);
});
