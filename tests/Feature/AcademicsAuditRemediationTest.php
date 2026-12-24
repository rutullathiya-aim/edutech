<?php

use App\Actions\AcademicYears\Concerns\InteractsWithAcademicYearActions;
use App\Actions\AcademicYears\UpdateAcademicYear;
use App\Actions\Attendance\AssignClassTeacher;
use App\Actions\Attendance\UpdateWeeklyOffDays;
use App\Actions\Classes\Concerns\InteractsWithClassActions;
use App\Actions\Classes\UpdateSchoolClass;
use App\Actions\Holidays\CreateHoliday;
use App\Actions\Holidays\DeleteHoliday;
use App\Actions\Holidays\UpdateHoliday;
use App\Actions\Sections\CreateSection;
use App\Actions\Sections\DeleteSection;
use App\Actions\Sections\UpdateSection;
use App\Actions\Subjects\Concerns\InteractsWithSubjectActions;
use App\Actions\Subjects\UpdateSubject;
use App\Enums\SchoolRole;
use App\Enums\SubjectStatus;
use App\Livewire\Academics\AcademicYearFormModal;
use App\Livewire\Academics\ClassFormModal;
use App\Livewire\Academics\HolidayFormModal;
use App\Livewire\Academics\Holidays;
use App\Livewire\Academics\SectionFormModal;
use App\Livewire\Academics\Sections;
use App\Livewire\Academics\Settings;
use App\Livewire\Academics\SubjectFormModal;
use App\Models\AcademicYear;
use App\Models\Holiday;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\Subject;
use App\Models\User;
use App\Support\TenantPermissions;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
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
 * Provision an active school member with optional StaffProfile row.
 *
 * @return array{user: User, membership: Membership, staffProfile: StaffProfile|null}
 */
function seedAcademicsMember(School $school, SchoolRole $role, bool $withStaffProfile = true, ?string $name = null): array
{
    $user = User::factory()->create($name !== null ? ['name' => $name] : []);
    $membership = Membership::factory()->active()->for($user)->for($school)->create();
    $staffProfile = $withStaffProfile && $role->isStaff()
        ? StaffProfile::factory()->active()->for($school)->for($membership)->create()
        : null;

    TenantPermissions::runForSchool(
        $school->id,
        [$user],
        static fn () => $user->assignRole($role->value),
        alwaysClearRelations: true,
    );

    return [
        'user' => $user,
        'membership' => $membership,
        'staffProfile' => $staffProfile,
    ];
}

it('enforces 403 before 404 across Academics modals and actions for view-only users', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    ['user' => $teacherA] = seedAcademicsMember($schoolA, SchoolRole::Teacher);

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->current()->create();
    $classB = SchoolClass::factory()->for($schoolB)->create();
    $sectionB = Section::factory()->for($schoolB)->for($yearB)->for($classB)->create();
    $subjectB = Subject::factory()->for($schoolB)->create();
    $holidayB = Holiday::factory()->for($schoolB)->for($yearB)->create([
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
    ]);

    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);

    // Actions return AuthorizationException (403), never ModelNotFoundException (404), for cross-school targets.
    expect(fn () => app(UpdateAcademicYear::class)->handle($teacherA, $yearB, ['name' => 'Nope']))->toThrow(AuthorizationException::class);
    expect(fn () => app(UpdateSchoolClass::class)->handle($teacherA, $classB, ['name' => 'Nope']))->toThrow(AuthorizationException::class);
    expect(fn () => app(UpdateSection::class)->handle($teacherA, $sectionB, ['name' => 'Nope']))->toThrow(AuthorizationException::class);
    expect(fn () => app(DeleteSection::class)->handle($teacherA, $sectionB, 'token'))->toThrow(AuthorizationException::class);
    expect(fn () => app(UpdateSubject::class)->handle($teacherA, $subjectB, ['name' => 'Nope']))->toThrow(AuthorizationException::class);
    expect(fn () => app(UpdateHoliday::class)->handle($teacherA, $holidayB, ['name' => 'Nope']))->toThrow(AuthorizationException::class);
    expect(fn () => app(DeleteHoliday::class)->handle($teacherA, $holidayB, 'token'))->toThrow(AuthorizationException::class);
    expect(fn () => app(AssignClassTeacher::class)->handle($teacherA, $sectionB, null, 'token'))->toThrow(AuthorizationException::class);

    // Livewire modals abort 403 before 404 for both cross-school ULIDs and non-existent strings.
    $missingUlid = (string) Str::ulid();

    foreach ([$yearB->id, $missingUlid] as $id) {
        Livewire::actingAs($teacherA)->test(AcademicYearFormModal::class)->call('openEditModal', $id)->assertForbidden();
    }

    foreach ([$classB->id, $missingUlid] as $id) {
        Livewire::actingAs($teacherA)->test(ClassFormModal::class)->call('openEditModal', $id)->assertForbidden();
    }

    foreach ([$sectionB->id, $missingUlid] as $id) {
        Livewire::actingAs($teacherA)->test(SectionFormModal::class)->call('openEditModal', $id)->assertForbidden();
        Livewire::actingAs($teacherA)->test(Sections::class)->call('confirmDelete', $id)->assertForbidden();
    }

    foreach ([$subjectB->id, $missingUlid] as $id) {
        Livewire::actingAs($teacherA)->test(SubjectFormModal::class)->call('openEditModal', $id)->assertForbidden();
    }

    foreach ([$holidayB->id, $missingUlid] as $id) {
        Livewire::actingAs($teacherA)->test(HolidayFormModal::class)->call('openEditModal', $id)->assertForbidden();
        Livewire::actingAs($teacherA)->test(Holidays::class)->call('confirmDelete', $id)->assertForbidden();
    }
});

it('rejects non-effectively-active staff as class teachers in CreateSection and UpdateSection', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = seedAcademicsMember($school, SchoolRole::Owner);
    ['user' => $disabledProfileUser, 'staffProfile' => $disabledProfile] = seedAcademicsMember($school, SchoolRole::Teacher, name: 'Split Brain Teacher');
    ['user' => $missingProfileUser] = seedAcademicsMember($school, SchoolRole::Teacher, withStaffProfile: false, name: 'Missing Profile Teacher');

    $disabledProfile?->disable([SchoolRole::Teacher->value]);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);

    foreach ([$disabledProfileUser, $missingProfileUser] as $invalidTeacher) {
        try {
            app(CreateSection::class)->handle($owner, [
                'academic_year_id' => $year->id,
                'class_id' => $schoolClass->id,
                'name' => 'B',
                'class_teacher_user_id' => $invalidTeacher->id,
            ]);
            test()->fail('Expected CreateSection to reject non-effectively-active staff.');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey('class_teacher_user_id');
        }

        try {
            app(UpdateSection::class)->handle($owner, $section, [
                'class_teacher_user_id' => $invalidTeacher->id,
                'expected_version' => $section->versionToken(),
            ]);
            test()->fail('Expected UpdateSection to reject non-effectively-active staff.');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey('class_teacher_user_id');
        }
    }
});

it('fails closed on missing or blank expected_version across Academics update, delete, assign, and settings actions', function () {
    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();

    ['user' => $owner] = seedAcademicsMember($school, SchoolRole::Owner);
    ['user' => $teacher] = seedAcademicsMember($school, SchoolRole::Teacher);

    CurrentSchool::set($otherSchool);
    $otherYear = AcademicYear::factory()->for($otherSchool)->current()->create();
    $otherClass = SchoolClass::factory()->for($otherSchool)->create();
    $otherSection = Section::factory()->for($otherSchool)->for($otherYear)->for($otherClass)->create();

    CurrentSchool::set($school);
    setPermissionsTeamId($otherSchool->id);

    $year = AcademicYear::factory()->for($school)->current()->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create();
    $subject = Subject::factory()->for($school)->create();
    $holiday = Holiday::factory()->for($school)->for($year)->create([
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
    ]);

    // AssignClassTeacher returns 404 for an authorized Owner on a cross-school section and restores Spatie team context.
    expect(fn () => app(AssignClassTeacher::class)->handle($owner, $otherSection, $teacher, 'token'))
        ->toThrow(ModelNotFoundException::class);
    expect(getPermissionsTeamId())->toBe($otherSchool->id);

    // Every update/delete action rejects null and blank expected_version, and restores Spatie team context.
    foreach ([null, ''] as $missingToken) {
        expect(fn () => app(UpdateAcademicYear::class)->handle($owner, $year, ['expected_version' => $missingToken]))
            ->toThrow(ValidationException::class);
        expect(fn () => app(UpdateSchoolClass::class)->handle($owner, $schoolClass, ['expected_version' => $missingToken]))
            ->toThrow(ValidationException::class);
        expect(fn () => app(UpdateSection::class)->handle($owner, $section, ['expected_version' => $missingToken]))
            ->toThrow(ValidationException::class);
        expect(fn () => app(DeleteSection::class)->handle($owner, $section, $missingToken))
            ->toThrow(ValidationException::class);
        expect(fn () => app(UpdateSubject::class)->handle($owner, $subject, ['expected_version' => $missingToken]))
            ->toThrow(ValidationException::class);
        expect(fn () => app(UpdateHoliday::class)->handle($owner, $holiday, ['expected_version' => $missingToken]))
            ->toThrow(ValidationException::class);
        expect(fn () => app(DeleteHoliday::class)->handle($owner, $holiday, $missingToken))
            ->toThrow(ValidationException::class);
        expect(fn () => app(AssignClassTeacher::class)->handle($owner, $section, $teacher, $missingToken))
            ->toThrow(ValidationException::class);
        expect(fn () => app(UpdateWeeklyOffDays::class)->handle($owner, [6, 7], $missingToken))
            ->toThrow(ValidationException::class);
    }

    expect(getPermissionsTeamId())->toBe($otherSchool->id);

    // Settings Livewire detects stale concurrent edits and refreshes its editingVersion and checkbox state.
    setPermissionsTeamId($school->id);
    $settingsLw = Livewire::actingAs($owner)->test(Settings::class);
    app(UpdateWeeklyOffDays::class)->handle($owner, [6, 7], $school->weeklyOffDaysVersionToken());

    $settingsLw
        ->set('weeklyOffMap.1', true)
        ->call('save')
        ->assertHasErrors(['weekly_off_days'])
        ->assertSet('weeklyOffMap.1', false)
        ->assertSet('weeklyOffMap.6', true)
        ->assertSet('weeklyOffMap.7', true);
});

it('translates unique constraint violations to the exact field without substring false positives', function () {
    $makeUniqueException = static fn (string $message): UniqueConstraintViolationException => new UniqueConstraintViolationException(
        'mysql',
        'insert into test values (?)',
        [],
        new Exception($message),
    );

    $subjectTranslator = new class
    {
        use InteractsWithSubjectActions;

        public function translate(UniqueConstraintViolationException $exception): ValidationException
        {
            return $this->translateUniqueConstraintViolation($exception);
        }
    };

    $yearTranslator = new class
    {
        use InteractsWithAcademicYearActions;

        public function translate(UniqueConstraintViolationException $exception): ValidationException
        {
            return $this->translateUniqueConstraintViolation($exception);
        }
    };

    $classTranslator = new class
    {
        use InteractsWithClassActions;

        public function translate(UniqueConstraintViolationException $exception): ValidationException
        {
            return $this->translateUniqueConstraintViolation($exception);
        }
    };

    expect($subjectTranslator->translate($makeUniqueException("Duplicate entry '01-Unicode' for key 'subjects.subjects_school_name_unique'"))->errors())
        ->toHaveKey('name')
        ->not->toHaveKey('code');

    expect($subjectTranslator->translate($makeUniqueException("Duplicate entry '01-CS101' for key 'subjects.subjects_school_code_unique'"))->errors())
        ->toHaveKey('code');

    expect($subjectTranslator->translate($makeUniqueException('UNIQUE constraint failed: subjects.school_id, subjects.code'))->errors())
        ->toHaveKey('code');

    expect($yearTranslator->translate($makeUniqueException("Duplicate entry '01-1' for key 'academic_years.ay_school_current_unique'"))->errors())
        ->toHaveKey('status');

    expect($yearTranslator->translate($makeUniqueException("Duplicate entry '01-2026-27' for key 'academic_years.ay_school_name_unique'"))->errors())
        ->toHaveKey('name');

    expect($classTranslator->translate($makeUniqueException("Duplicate entry '01-2' for key 'classes.classes_school_sort_unique'"))->errors())
        ->toHaveKey('sort_order');

    expect($classTranslator->translate($makeUniqueException("Duplicate entry '01-Class 1' for key 'classes.classes_school_name_unique'"))->errors())
        ->toHaveKey('name');
});

it('avoids loading class-teacher candidates for read-only viewers and reuses locked academic years during creation', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = seedAcademicsMember($school, SchoolRole::Owner);
    ['user' => $teacher] = seedAcademicsMember($school, SchoolRole::Teacher, name: 'Viewer Teacher');
    ['user' => $disabledTeacher, 'membership' => $disabledMembership, 'staffProfile' => $disabledProfile] = seedAcademicsMember($school, SchoolRole::Teacher, name: 'Former Teacher');

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $section = app(CreateSection::class)->handle($owner, [
        'academic_year_id' => $year->id,
        'class_id' => $schoolClass->id,
        'name' => 'A',
    ]);
    $sectionQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $sectionYearQueries = array_filter(
        $sectionQueries,
        static fn (array $entry): bool => preg_match('/^select .*from [`"]academic_years[`"]/i', $entry['query']) === 1,
    );
    $sectionClassQueries = array_filter(
        $sectionQueries,
        static fn (array $entry): bool => preg_match('/^select .*from [`"]classes[`"]/i', $entry['query']) === 1,
    );
    $sectionExistsQueries = array_filter(
        $sectionQueries,
        static fn (array $entry): bool => preg_match('/exists\s*\(|count\(\*\)/i', $entry['query']) === 1
            && (str_contains($entry['query'], 'academic_years') || str_contains($entry['query'], 'classes')),
    );

    // 1 lock query + 1 model saving-guard query per parent table; zero duplicate Rule::exists/validation queries.
    expect($sectionYearQueries)->toHaveCount(2)
        ->and($sectionClassQueries)->toHaveCount(2)
        ->and($sectionExistsQueries)->toHaveCount(0);

    DB::flushQueryLog();
    DB::enableQueryLog();
    app(CreateHoliday::class)->handle($owner, [
        'academic_year_id' => $year->id,
        'starts_on' => '2026-08-15',
        'name' => 'Independence Day',
    ]);
    $holidayQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $holidayYearQueries = array_filter(
        $holidayQueries,
        static fn (array $entry): bool => preg_match('/^select .*from [`"]academic_years[`"]/i', $entry['query']) === 1,
    );
    $holidayExistsQueries = array_filter(
        $holidayQueries,
        static fn (array $entry): bool => preg_match('/exists\s*\(|count\(\*\)/i', $entry['query']) === 1
            && str_contains($entry['query'], 'academic_years'),
    );

    expect($holidayYearQueries)->toHaveCount(2)
        ->and($holidayExistsQueries)->toHaveCount(0);

    // Assign and disable a teacher, then confirm read-only Teacher sees Disabled badge without loading candidates.
    $section->class_teacher_user_id = $disabledTeacher->id;
    $section->save();
    $disabledProfile?->disable([SchoolRole::Teacher->value]);
    $disabledMembership->disable();

    // openEditModal eager-loads academicYear, schoolClass, and classTeacher (1 query per relation via IN, zero lazy single-row lookups).
    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::actingAs($owner)
        ->test(SectionFormModal::class)
        ->call('openEditModal', $section->id)
        ->assertSet('editingOriginalClassTeacherName', 'Former Teacher');
    $editQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $lazySingleTeacherQueries = array_filter(
        $editQueries,
        static fn (array $entry): bool => preg_match('/from [`"]users[`"] where [`"]users[`"]\.[`"]id[`"] = \?/i', $entry['query']) === 1,
    );
    expect($lazySingleTeacherQueries)->toHaveCount(0);

    // Read-only viewers never mount the form modal, so its class-teacher candidates are never loaded.
    Livewire::actingAs($teacher)
        ->test(Sections::class)
        ->assertSee('Former Teacher')
        ->assertSee('data-test="teacher-disabled-badge-'.$section->id.'"', false)
        ->assertDontSeeLivewire(SectionFormModal::class);

    // Non-string academic_year_id values do not throw TypeError on Sections or Holidays.
    Livewire::actingAs($owner)
        ->test(Sections::class)
        ->set('academic_year_id', ['tampered'])
        ->assertOk();

    Livewire::actingAs($owner)
        ->test(Holidays::class)
        ->set('academic_year_id', null)
        ->assertOk();
});

it('enforces sections.capacity and subjects.kind CHECK constraints and blocks deleting inactive subjects', function () {
    $school = School::factory()->active()->create();
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->current()->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();

    if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        foreach ([0, 201] as $invalidCapacity) {
            expect(fn () => DB::table('sections')->insert([
                'id' => (string) Str::ulid(),
                'school_id' => $school->id,
                'academic_year_id' => $year->id,
                'class_id' => $schoolClass->id,
                'name' => 'Z'.$invalidCapacity,
                'capacity' => $invalidCapacity,
                'created_at' => now(),
                'updated_at' => now(),
            ]))->toThrow(QueryException::class);
        }

        expect(fn () => DB::table('subjects')->insert([
            'id' => (string) Str::ulid(),
            'school_id' => $school->id,
            'name' => 'Invalid Kind Subject',
            'kind' => 'extracurricular',
            'status' => SubjectStatus::Active->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    }

    $inactiveSubject = Subject::factory()->for($school)->inactive()->create();
    expect(fn () => $inactiveSubject->delete())
        ->toThrow(LogicException::class, 'An inactive subject cannot be deleted.');
});
