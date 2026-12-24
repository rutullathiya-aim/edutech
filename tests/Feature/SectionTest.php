<?php

use App\Actions\Sections\CreateSection;
use App\Actions\Sections\DeleteSection;
use App\Actions\Sections\UpdateSection;
use App\Concerns\SectionValidationRules;
use App\Enums\SchoolClassStatus;
use App\Enums\SchoolRole;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Helper to expose SectionValidationRules for feature tests.
 *
 * @param  array<string, mixed>  $data
 */
function sectionValidator(
    array $data,
    ?string $academicYearId = null,
    ?string $classId = null,
    ?string $sectionId = null,
): Illuminate\Validation\Validator {
    $rulesProvider = new class
    {
        use SectionValidationRules;

        /**
         * @return array<string, array<int, mixed>>
         */
        public function rules(?string $yearId = null, ?string $cId = null, ?string $id = null): array
        {
            return $this->sectionRules($yearId, $cId, $id);
        }
    };

    $yearId = $academicYearId ?? (is_string($data['academic_year_id'] ?? null) ? $data['academic_year_id'] : null);
    $cId = $classId ?? (is_string($data['class_id'] ?? null) ? $data['class_id'] : null);

    return Validator::make($data, $rulesProvider->rules($yearId, $cId, $sectionId));
}

it('creates a section with a 26-character ULID and consistent school across related factory models', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $section = Section::factory()->recycle($school)->create();

    expect($section->id)->toBeString()
        ->and(strlen($section->id))->toBe(26)
        ->and(Str::isUlid($section->id))->toBeTrue()
        ->and($section->school_id)->toBe($school->id)
        ->and($section->academicYear->school_id)->toBe($school->id)
        ->and($section->schoolClass->school_id)->toBe($school->id);

    CurrentSchool::forget();

    $standalone = Section::factory()->create();
    CurrentSchool::set($standalone->school);

    expect($standalone->academicYear->school_id)->toBe($standalone->school_id)
        ->and($standalone->schoolClass->school_id)->toBe($standalone->school_id);
});

it('isolates sections to the current school', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $sectionA = Section::factory()->recycle($schoolA)->create(['name' => 'A']);

    CurrentSchool::set($schoolB);
    Section::factory()->recycle($schoolB)->create(['name' => 'A']);

    CurrentSchool::set($schoolA);
    $results = Section::all();

    expect($results)->toHaveCount(1)
        ->and($results->first()?->id)->toBe($sectionA->id);
});

it('fails closed when querying sections without a current school', function () {
    CurrentSchool::forget();

    expect(fn () => Section::count())->toThrow(NoCurrentSchoolException::class);
});

it('auto-fills school_id when creating a section in a tenant context', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();

    $section = Section::create([
        'academic_year_id' => $year->id,
        'class_id' => $schoolClass->id,
        'name' => 'A',
        'capacity' => 35,
        'room' => 'Room 101',
    ]);

    expect($section->school_id)->toBe($school->id);
});

it('refuses cross-school writes when another school is current', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->create();
    $classB = SchoolClass::factory()->for($schoolB)->create();

    CurrentSchool::set($schoolA);

    $section = new Section([
        'academic_year_id' => $yearB->id,
        'class_id' => $classB->id,
        'name' => 'A',
    ]);
    $section->school_id = $schoolB->id;

    expect(fn () => $section->save())
        ->toThrow(LogicException::class, 'Cross-school write refused');
});

it('prevents changing school_id after a section is created', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $section = Section::factory()->recycle($schoolA)->create();

    $section->school_id = $schoolB->id;

    expect(fn () => $section->save())
        ->toThrow(LogicException::class, 'The school_id cannot be changed once a record is created.');
});

it('enforces composite foreign keys at the database level against cross-school academic years and classes', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $yearA = AcademicYear::factory()->for($schoolA)->create();
    $classA = SchoolClass::factory()->for($schoolA)->create();

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->create();
    $classB = SchoolClass::factory()->for($schoolB)->create();

    CurrentSchool::set($schoolA);

    expect(fn () => Section::create([
        'academic_year_id' => $yearB->id,
        'class_id' => $classA->id,
        'name' => 'A',
    ]))->toThrow(QueryException::class);

    expect(fn () => Section::create([
        'academic_year_id' => $yearA->id,
        'class_id' => $classB->id,
        'name' => 'A',
    ]))->toThrow(QueryException::class);
});

it('rejects another schools academic year or class via scoped exists validation rules', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $yearA = AcademicYear::factory()->for($schoolA)->create();
    $classA = SchoolClass::factory()->for($schoolA)->create();

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->create();
    $classB = SchoolClass::factory()->for($schoolB)->create();

    CurrentSchool::set($schoolA);

    $foreignYearValidator = sectionValidator([
        'academic_year_id' => $yearB->id,
        'class_id' => $classA->id,
        'name' => 'A',
    ]);
    expect($foreignYearValidator->fails())->toBeTrue()
        ->and($foreignYearValidator->errors()->has('academic_year_id'))->toBeTrue();

    $foreignClassValidator = sectionValidator([
        'academic_year_id' => $yearA->id,
        'class_id' => $classB->id,
        'name' => 'A',
    ]);
    expect($foreignClassValidator->fails())->toBeTrue()
        ->and($foreignClassValidator->errors()->has('class_id'))->toBeTrue();
});

it('refuses closed academic years and inactive classes in both validation and the model saving hook', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $openYear = AcademicYear::factory()->for($school)->create();
    $closedYear = AcademicYear::factory()->for($school)->closed()->create();
    $activeClass = SchoolClass::factory()->for($school)->create();
    $inactiveClass = SchoolClass::factory()->for($school)->inactive()->create();

    $closedYearValidator = sectionValidator([
        'academic_year_id' => $closedYear->id,
        'class_id' => $activeClass->id,
        'name' => 'A',
    ]);
    expect($closedYearValidator->fails())->toBeTrue()
        ->and($closedYearValidator->errors()->has('academic_year_id'))->toBeTrue();

    $inactiveClassValidator = sectionValidator([
        'academic_year_id' => $openYear->id,
        'class_id' => $inactiveClass->id,
        'name' => 'A',
    ]);
    expect($inactiveClassValidator->fails())->toBeTrue()
        ->and($inactiveClassValidator->errors()->has('class_id'))->toBeTrue();

    expect(fn () => Section::create([
        'academic_year_id' => $closedYear->id,
        'class_id' => $activeClass->id,
        'name' => 'A',
    ]))->toThrow(LogicException::class, 'Cannot save a section in a closed academic year.');

    expect(fn () => Section::create([
        'academic_year_id' => $openYear->id,
        'class_id' => $inactiveClass->id,
        'name' => 'A',
    ]))->toThrow(LogicException::class, 'Cannot assign an inactive class to a section.');

    // Editing room on an existing section remains valid if its class becomes inactive later, while changing to closed year fails
    $section = Section::create([
        'academic_year_id' => $openYear->id,
        'class_id' => $activeClass->id,
        'name' => 'A',
        'room' => '101',
    ]);

    $activeClass->status = SchoolClassStatus::Inactive;
    $activeClass->save();

    $section->update(['room' => '102']);
    expect($section->fresh()->room)->toBe('102');

    // Moving a section belonging to a closed year (or creating/editing once year closes) is refused
    $yearToClose = AcademicYear::factory()->for($school)->create();
    $freshClass = SchoolClass::factory()->for($school)->create();
    $sectionInSoonClosedYear = Section::create([
        'academic_year_id' => $yearToClose->id,
        'class_id' => $freshClass->id,
        'name' => 'B',
    ]);

    $yearToClose->closed_at = now();
    $yearToClose->save();

    expect(fn () => $sectionInSoonClosedYear->update(['room' => '202']))
        ->toThrow(LogicException::class, 'Cannot save a section in a closed academic year.');

    expect(fn () => $sectionInSoonClosedYear->update(['academic_year_id' => $openYear->id]))
        ->toThrow(LogicException::class, 'Cannot modify a section belonging to a closed academic year.');

    $sectionInSoonClosedYear->refresh();

    expect(fn () => $sectionInSoonClosedYear->delete())
        ->toThrow(LogicException::class, 'Cannot delete a section in a closed academic year.');
});

it('rejects duplicate section names for the same school, year, and class while allowing them across different classes, years, or schools', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $year1 = AcademicYear::factory()->for($schoolA)->create();
    $year2 = AcademicYear::factory()->for($schoolA)->create();
    $class1 = SchoolClass::factory()->for($schoolA)->create();
    $class2 = SchoolClass::factory()->for($schoolA)->create();

    $existing = Section::factory()->for($schoolA)->for($year1)->for($class1)->create([
        'name' => 'Rose',
    ]);

    // Same school + year + class fails validation
    $duplicateValidation = sectionValidator([
        'academic_year_id' => $year1->id,
        'class_id' => $class1->id,
        'name' => 'Rose',
    ]);
    expect($duplicateValidation->fails())->toBeTrue()
        ->and($duplicateValidation->errors()->has('name'))->toBeTrue();

    // Same school + year + class fails at DB level
    expect(fn () => Section::factory()->for($schoolA)->for($year1)->for($class1)->create([
        'name' => 'Rose',
    ]))->toThrow(UniqueConstraintViolationException::class);

    // Editing self passes validation
    $editSelfValidation = sectionValidator([
        'academic_year_id' => $year1->id,
        'class_id' => $class1->id,
        'name' => 'Rose',
    ], $year1->id, $class1->id, $existing->id);
    expect($editSelfValidation->passes())->toBeTrue();

    // Different class in same year/school passes
    expect(sectionValidator([
        'academic_year_id' => $year1->id,
        'class_id' => $class2->id,
        'name' => 'Rose',
    ])->passes())->toBeTrue();

    // Different year in same class/school passes
    expect(sectionValidator([
        'academic_year_id' => $year2->id,
        'class_id' => $class1->id,
        'name' => 'Rose',
    ])->passes())->toBeTrue();

    // Different school passes
    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->create();
    $classB = SchoolClass::factory()->for($schoolB)->create();

    expect(sectionValidator([
        'academic_year_id' => $yearB->id,
        'class_id' => $classB->id,
        'name' => 'Rose',
    ])->passes())->toBeTrue();
});

it('validates section name format, capacity bounds, and room length', function (array $overrides, ?string $errorField) {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();

    $validator = sectionValidator(array_merge([
        'academic_year_id' => $year->id,
        'class_id' => $schoolClass->id,
        'name' => 'Sec 1',
        'capacity' => 40,
        'room' => 'Block A 101',
    ], $overrides));

    if ($errorField === null) {
        expect($validator->passes())->toBeTrue();
    } else {
        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->has($errorField))->toBeTrue();
    }
})->with([
    'valid letters digits space' => [['name' => 'Sec 1', 'capacity' => null, 'room' => null], null],
    'empty name' => [['name' => ''], 'name'],
    'name over 10 chars' => [['name' => str_repeat('A', 11)], 'name'],
    'name with hyphen' => [['name' => 'A-1'], 'name'],
    'name with html' => [['name' => '<script>'], 'name'],
    'capacity below 1' => [['capacity' => 0], 'capacity'],
    'capacity above 200' => [['capacity' => 201], 'capacity'],
    'non-integer capacity' => [['capacity' => 12.5], 'capacity'],
    'room over 30 chars' => [['room' => str_repeat('R', 31)], 'room'],
]);

it('prevents deleting a class or an academic year that still has sections via foreign key restrictions', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();

    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create();

    expect(fn () => $schoolClass->delete())->toThrow(QueryException::class);
    expect(fn () => $year->delete())->toThrow(QueryException::class);

    $this->assertModelExists($schoolClass);
    $this->assertModelExists($year);
    $this->assertModelExists($section);
});

it('exposes academicYear and schoolClass relationships on Section and sections relationships on parent models', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);

    expect($section->academicYear->id)->toBe($year->id)
        ->and($section->schoolClass->id)->toBe($schoolClass->id)
        ->and($year->sections->pluck('id')->all())->toBe([$section->id])
        ->and($schoolClass->sections->pluck('id')->all())->toBe([$section->id]);
});

it('protects school_id against mass assignment', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();

    expect(fn () => Section::create([
        'school_id' => $school->id,
        'academic_year_id' => $year->id,
        'class_id' => $schoolClass->id,
        'name' => 'A',
    ]))->toThrow(MassAssignmentException::class);
});

it('logs section updates to the activity log with school_id and only changed allowed attributes', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $section = Section::factory()->recycle($school)->create([
        'name' => 'A',
        'capacity' => 35,
        'room' => '101',
    ]);

    $section->update([
        'capacity' => 42,
        'room' => '105',
    ]);

    /** @var Activity|null $activity */
    $activity = Activity::where('log_name', 'section')
        ->where('event', 'updated')
        ->where('subject_id', $section->id)
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->school_id)->toBe($school->id);

    $changes = $activity->attribute_changes?->toArray() ?? [];
    expect($changes)->toBeArray()
        ->and(array_keys($changes['attributes'] ?? []))->toEqualCanonicalizing(['capacity', 'room'])
        ->and(array_keys($changes['old'] ?? []))->toEqualCanonicalizing(['capacity', 'room']);

    $beforeCount = Activity::where('subject_id', $section->id)->count();
    $section->touch();
    expect(Activity::where('subject_id', $section->id)->count())->toBe($beforeCount);
});

it('enforces saving invariants, SectionPolicy forceDelete denial, ordered scope, regex newline rejection, partial updates, and closed-year precedence', function () {
    $this->seed(PermissionSeeder::class);

    $school = School::factory()->active()->create();
    $owner = User::factory()->create();
    Membership::factory()->active()->for($owner)->for($school)->create();
    setPermissionsTeamId($school->id);
    $owner->assignRole(SchoolRole::Owner->value);

    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();

    expect($owner->can('forceDelete', Section::factory()->make(['school_id' => $school->id])))->toBeFalse();

    // Model saving invariants reject blank names and invalid/out-of-range capacity
    expect(fn () => Section::create([
        'academic_year_id' => $year->id,
        'class_id' => $schoolClass->id,
        'name' => '   ',
    ]))->toThrow(InvalidArgumentException::class, 'A section name is required.');

    expect(fn () => Section::create([
        'academic_year_id' => $year->id,
        'class_id' => $schoolClass->id,
        'name' => 'A',
        'capacity' => 0,
    ]))->toThrow(InvalidArgumentException::class, 'The section capacity must be between 1 and 200.');

    expect(fn () => Section::create([
        'academic_year_id' => $year->id,
        'class_id' => $schoolClass->id,
        'name' => 'A',
        'capacity' => 201,
    ]))->toThrow(InvalidArgumentException::class, 'The section capacity must be between 1 and 200.');

    // Trailing newline is rejected by \z anchor
    expect(sectionValidator([
        'academic_year_id' => $year->id,
        'class_id' => $schoolClass->id,
        'name' => "A\n",
    ], $year->id, $schoolClass->id)->fails())->toBeTrue();

    $sectionB = app(CreateSection::class)->handle($owner, [
        'academic_year_id' => $year->id,
        'class_id' => $schoolClass->id,
        'name' => 'B',
        'capacity' => 35,
        'room' => '101',
    ]);
    $sectionA = app(CreateSection::class)->handle($owner, [
        'academic_year_id' => $year->id,
        'class_id' => $schoolClass->id,
        'name' => 'A',
        'capacity' => 40,
        'room' => '102',
    ]);

    expect(Section::ordered()->pluck('id')->all())->toBe([$sectionA->id, $sectionB->id]);

    // Partial update preserves omitted name, class_id, and capacity
    $partiallyUpdated = app(UpdateSection::class)->handle($owner, $sectionA, [
        'room' => 'Lab 2',
        'expected_version' => $sectionA->versionToken(),
    ]);

    expect($partiallyUpdated->name)->toBe('A')
        ->and($partiallyUpdated->class_id)->toBe($schoolClass->id)
        ->and($partiallyUpdated->capacity)->toBe(40)
        ->and($partiallyUpdated->room)->toBe('Lab 2');

    // Closed year check takes precedence over stale expected_version on both update and delete
    $staleVersion = $partiallyUpdated->versionToken();
    $year->closed_at = now();
    $year->save();

    try {
        app(UpdateSection::class)->handle($owner, $partiallyUpdated, [
            'room' => 'Lab 3',
            'expected_version' => 'stale-version',
        ]);
        test()->fail('Expected closed-year ValidationException on update.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('academic_year_id');
    }

    try {
        app(DeleteSection::class)->handle($owner, $partiallyUpdated, 'stale-version');
        test()->fail('Expected closed-year ValidationException on delete.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('academic_year_id');
    }

    expect($staleVersion)->toBeString();
});

it('assigns, updates, validates, and audit-logs class_teacher_user_id cleanly through CreateSection and UpdateSection', function () {
    $this->seed(PermissionSeeder::class);

    $school = School::factory()->active()->create();
    $owner = User::factory()->create();
    Membership::factory()->active()->for($owner)->for($school)->create();

    $teacherOne = User::factory()->create(['name' => 'Teacher One']);
    $teacherOneMembership = Membership::factory()->active()->for($teacherOne)->for($school)->create();
    StaffProfile::factory()->active()->for($school)->for($teacherOneMembership)->create();

    $teacherTwo = User::factory()->create(['name' => 'Teacher Two']);
    $teacherTwoMembership = Membership::factory()->active()->for($teacherTwo)->for($school)->create();
    StaffProfile::factory()->active()->for($school)->for($teacherTwoMembership)->create();

    $disabledTeacher = User::factory()->create(['name' => 'Disabled Teacher']);
    $disabledTeacherMembership = Membership::factory()->disabled()->for($disabledTeacher)->for($school)->create();
    StaffProfile::factory()->disabled([SchoolRole::Teacher->value])->for($school)->for($disabledTeacherMembership)->create();

    $parent = User::factory()->create(['name' => 'Parent User']);
    Membership::factory()->active()->for($parent)->for($school)->create();

    setPermissionsTeamId($school->id);
    $owner->assignRole(SchoolRole::Owner->value);
    $teacherOne->assignRole(SchoolRole::Teacher->value);
    $teacherTwo->assignRole(SchoolRole::Teacher->value);
    $disabledTeacher->assignRole(SchoolRole::Teacher->value);
    $parent->assignRole(SchoolRole::Parent->value);

    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();

    // Invalid/disabled/parent candidates fail validation on create.
    foreach ([$disabledTeacher->id, $parent->id, 'not-a-ulid'] as $invalidTeacherId) {
        try {
            app(CreateSection::class)->handle($owner, [
                'academic_year_id' => $year->id,
                'class_id' => $schoolClass->id,
                'name' => 'X',
                'class_teacher_user_id' => $invalidTeacherId,
            ]);
            test()->fail('Expected ValidationException for invalid class_teacher_user_id.');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey('class_teacher_user_id');
        }
    }

    // Creating a section with a class teacher persists assignment and emits class_teacher_assigned activity.
    $section = app(CreateSection::class)->handle($owner, [
        'academic_year_id' => $year->id,
        'class_id' => $schoolClass->id,
        'name' => 'A',
        'class_teacher_user_id' => $teacherOne->id,
    ]);

    expect($section->class_teacher_user_id)->toBe($teacherOne->id);

    $createTeacherLog = Activity::query()
        ->where('subject_id', $section->id)
        ->where('event', 'class_teacher_assigned')
        ->latest('id')
        ->first();

    expect($createTeacherLog)->not->toBeNull()
        ->and($createTeacherLog->properties->get('old_class_teacher_user_id'))->toBeNull()
        ->and($createTeacherLog->properties->get('new_class_teacher_user_id'))->toBe($teacherOne->id);

    $tokenBefore = $section->versionToken();

    // Reassigning only the teacher suppresses noisy empty 'updated' logs and updates versionToken().
    $logsBeforeTeacherOnlyUpdate = Activity::query()->where('subject_id', $section->id)->count();
    $updatedTeacher = app(UpdateSection::class)->handle($owner, $section, [
        'class_teacher_user_id' => $teacherTwo->id,
        'expected_version' => $tokenBefore,
    ]);

    expect($updatedTeacher->class_teacher_user_id)->toBe($teacherTwo->id)
        ->and($updatedTeacher->versionToken())->not->toBe($tokenBefore)
        ->and(Activity::query()->where('subject_id', $section->id)->count())->toBe($logsBeforeTeacherOnlyUpdate + 1);

    // If an assigned teacher is later disabled, editing unrelated fields without changing class_teacher_user_id still succeeds.
    $teacherOneMembership->disable();
    $reassignedSection = app(Section::class)->findOrFail($section->id);
    $reassignedSection->class_teacher_user_id = $teacherOne->id;
    $reassignedSection->save();
    $reassignedSection->refresh();

    $editedRoomWithDisabledTeacher = app(UpdateSection::class)->handle($owner, $reassignedSection, [
        'room' => 'Room 305',
        'class_teacher_user_id' => $teacherOne->id,
        'expected_version' => $reassignedSection->versionToken(),
    ]);

    expect($editedRoomWithDisabledTeacher->room)->toBe('Room 305')
        ->and($editedRoomWithDisabledTeacher->class_teacher_user_id)->toBe($teacherOne->id);

    // Unassigning clears class_teacher_user_id cleanly back to null.
    $unassigned = app(UpdateSection::class)->handle($owner, $editedRoomWithDisabledTeacher, [
        'class_teacher_user_id' => '',
        'expected_version' => $editedRoomWithDisabledTeacher->versionToken(),
    ]);

    expect($unassigned->class_teacher_user_id)->toBeNull();
});
