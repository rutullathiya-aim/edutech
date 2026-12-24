<?php

use App\Actions\Subjects\CreateSubject;
use App\Actions\Subjects\UpdateSubject;
use App\Concerns\SubjectValidationRules;
use App\Enums\SchoolRole;
use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\Activity;
use App\Models\Membership;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

/**
 * Helper to expose SubjectValidationRules for feature tests.
 *
 * @param  array<string, mixed>  $data
 */
function subjectValidator(array $data, ?string $subjectId = null): Illuminate\Validation\Validator
{
    $provider = new class
    {
        use SubjectValidationRules;

        /**
         * @return array<string, array<int, mixed>>
         */
        public function rules(?string $id = null): array
        {
            return $this->subjectRules($id);
        }
    };

    return Validator::make($data, $provider->rules($subjectId));
}

it('creates Subject records with 26-character ULIDs and consistent school ownership', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $subject = Subject::factory()->for($school)->create([
        'name' => 'Mathematics',
        'code' => '041',
        'kind' => SubjectKind::Scholastic,
    ]);

    expect($subject->id)->toBeString()
        ->and(strlen($subject->id))->toBe(26)
        ->and(Str::isUlid($subject->id))->toBeTrue()
        ->and($subject->school_id)->toBe($school->id)
        ->and($subject->kind)->toBe(SubjectKind::Scholastic);
});

it('isolates subjects to the current school', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $subjectA = Subject::factory()->for($schoolA)->create(['name' => 'Mathematics', 'code' => '041']);

    CurrentSchool::set($schoolB);
    Subject::factory()->for($schoolB)->create(['name' => 'Mathematics', 'code' => '041']);

    CurrentSchool::set($schoolA);

    expect(Subject::pluck('id')->all())->toBe([$subjectA->id]);
});

it('fails closed when querying Subject without a current school', function () {
    CurrentSchool::forget();

    expect(fn () => Subject::count())->toThrow(NoCurrentSchoolException::class);
});

it('auto-fills school_id, blocks cross-school writes, and prevents changing school_id on Subject', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);

    $subjectA = Subject::create([
        'name' => 'Physics',
        'code' => '042',
        'kind' => SubjectKind::Scholastic,
    ]);

    expect($subjectA->school_id)->toBe($schoolA->id);

    $foreignSubject = new Subject(['name' => 'Art', 'kind' => SubjectKind::CoScholastic]);
    $foreignSubject->school_id = $schoolB->id;
    expect(fn () => $foreignSubject->save())
        ->toThrow(LogicException::class, 'Cross-school write refused');

    $subjectA->school_id = $schoolB->id;
    expect(fn () => $subjectA->save())
        ->toThrow(LogicException::class, 'The school_id cannot be changed once a record is created.');
});

it('rejects duplicate subject names or codes within one school while allowing multiple null codes and duplicates across schools', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $math = Subject::factory()->for($schoolA)->create([
        'name' => 'Mathematics',
        'code' => '041',
    ]);
    // Multiple subjects without code (null) are allowed in same school
    Subject::factory()->for($schoolA)->create(['name' => 'Art Education', 'code' => null]);
    Subject::factory()->for($schoolA)->create(['name' => 'Work Education', 'code' => '   ']);

    expect(subjectValidator(['name' => 'Mathematics', 'code' => '099', 'kind' => SubjectKind::Scholastic->value])->fails())->toBeTrue()
        ->and(subjectValidator(['name' => 'Math Alt', 'code' => '041', 'kind' => SubjectKind::Scholastic->value])->fails())->toBeTrue()
        ->and(subjectValidator(['name' => 'Mathematics', 'code' => '041', 'kind' => SubjectKind::Scholastic->value], $math->id)->passes())->toBeTrue();

    expect(fn () => Subject::factory()->for($schoolA)->create(['name' => 'Mathematics', 'code' => '999']))
        ->toThrow(UniqueConstraintViolationException::class);

    expect(fn () => Subject::factory()->for($schoolA)->create(['name' => 'Another Math', 'code' => '041']))
        ->toThrow(UniqueConstraintViolationException::class);

    CurrentSchool::set($schoolB);
    expect(subjectValidator(['name' => 'Mathematics', 'code' => '041', 'kind' => SubjectKind::Scholastic->value])->passes())->toBeTrue();

    $otherMath = Subject::factory()->for($schoolB)->create(['name' => 'Mathematics', 'code' => '041']);
    expect($otherMath->name)->toBe('Mathematics');
});

it('creates, updates, enforces optimistic concurrency, and transitions subjects between active and inactive via actions', function () {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();

    $owner = User::factory()->create();
    Membership::factory()->active()->for($owner)->for($school)->create();
    setPermissionsTeamId($school->id);
    $owner->assignRole(SchoolRole::Owner->value);

    $teacher = User::factory()->create();
    Membership::factory()->active()->for($teacher)->for($school)->create();
    $teacher->assignRole(SchoolRole::Teacher->value);
    setPermissionsTeamId(null);

    CurrentSchool::set($otherSchool);
    $otherSubject = Subject::factory()->for($otherSchool)->create(['name' => 'Foreign']);

    CurrentSchool::set($school);

    $createSubject = app(CreateSubject::class);
    $updateSubject = app(UpdateSubject::class);

    // Reject creating an inactive subject or invalid kind/status.
    expect(fn () => $createSubject->handle($owner, [
        'name' => 'Inactive Start',
        'kind' => SubjectKind::Scholastic->value,
        'status' => SubjectStatus::Inactive->value,
    ]))->toThrow(ValidationException::class);

    expect(fn () => Subject::create(['name' => '   ', 'kind' => SubjectKind::Scholastic]))
        ->toThrow(InvalidArgumentException::class, 'A subject name is required.');

    expect(fn () => Subject::create(['name' => 'Valid Name', 'kind' => null]))
        ->toThrow(InvalidArgumentException::class, 'A valid subject category is required.');

    $subject = $createSubject->handle($owner, [
        'name' => 'Robotics',
        'code' => '  ROB-01  ',
        'kind' => SubjectKind::CoScholastic->value,
    ]);

    expect($subject->school_id)->toBe($school->id)
        ->and($subject->code)->toBe('ROB-01')
        ->and($subject->status)->toBe(SubjectStatus::Active)
        ->and($subject->isActive())->toBeTrue();

    $initialVersion = $subject->versionToken();

    // Mark inactive via status-only update (logs subject_inactivated domain event).
    $inactive = $updateSubject->handle($owner, $subject, [
        'status' => SubjectStatus::Inactive->value,
        'expected_version' => $initialVersion,
    ]);
    $inactiveVersion = $inactive->versionToken();

    expect($inactive->isInactive())->toBeTrue()
        ->and($inactive->status)->toBe(SubjectStatus::Inactive)
        ->and($inactiveVersion)->not->toBe($initialVersion);

    $inactiveLog = Activity::query()
        ->where('log_name', 'subject')
        ->where('subject_id', $inactive->id)
        ->where('event', 'subject_inactivated')
        ->latest('id')
        ->first();
    expect($inactiveLog)->not->toBeNull();

    // Reactivate via status-only update (logs subject_activated domain event).
    $reactivated = $updateSubject->handle($owner, $inactive, [
        'status' => SubjectStatus::Active->value,
        'expected_version' => $inactiveVersion,
    ]);
    expect($reactivated->isActive())->toBeTrue();

    $activeLog = Activity::query()
        ->where('log_name', 'subject')
        ->where('subject_id', $reactivated->id)
        ->where('event', 'subject_activated')
        ->latest('id')
        ->first();
    expect($activeLog)->not->toBeNull();

    // Stale expected_version fails cleanly.
    try {
        $updateSubject->handle($owner, $reactivated, [
            'name' => 'Stale',
            'expected_version' => $inactiveVersion,
        ]);
        test()->fail('Expected stale version ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('subject');
    }

    $updated = $updateSubject->handle($owner, $reactivated, [
        'name' => 'Applied Robotics',
        'code' => 'ROB-02',
        'kind' => SubjectKind::Scholastic->value,
        'expected_version' => $reactivated->versionToken(),
    ]);
    expect($updated->name)->toBe('Applied Robotics')
        ->and($updated->code)->toBe('ROB-02')
        ->and($updated->kind)->toBe(SubjectKind::Scholastic);

    // Cross-school and Teacher mutations fail cleanly.
    expect(fn () => $updateSubject->handle($owner, $otherSubject, ['name' => 'Hijack']))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => $updateSubject->handle($teacher, $updated, ['name' => 'Denied']))
        ->toThrow(AuthorizationException::class);
});

it('protects school_id and status on Subject from mass assignment and records audit entries', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    expect(fn () => Subject::create([
        'school_id' => $school->id,
        'name' => 'Math',
        'kind' => SubjectKind::Scholastic,
    ]))->toThrow(MassAssignmentException::class);

    expect(fn () => Subject::create([
        'status' => SubjectStatus::Inactive->value,
        'name' => 'Math',
        'kind' => SubjectKind::Scholastic,
    ]))->toThrow(MassAssignmentException::class);

    $subject = Subject::factory()->for($school)->create(['name' => 'History']);
    $subject->update(['name' => 'World History', 'code' => '027']);

    $audit = Activity::where('log_name', 'subject')
        ->where('event', 'updated')
        ->where('subject_id', $subject->id)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->school_id)->toBe($school->id);
});

it('orders scholastic subjects alphabetically before co-scholastic subjects', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    Subject::factory()->for($school)->coScholastic()->create(['name' => 'Art Education']);
    Subject::factory()->for($school)->create(['name' => 'Science', 'kind' => SubjectKind::Scholastic]);
    Subject::factory()->for($school)->create(['name' => 'English', 'kind' => SubjectKind::Scholastic]);
    Subject::factory()->for($school)->coScholastic()->create(['name' => 'Work Education']);

    expect(Subject::ordered()->pluck('name')->all())->toBe([
        'English',
        'Science',
        'Art Education',
        'Work Education',
    ]);
});
