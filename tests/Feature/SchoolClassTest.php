<?php

use App\Actions\Classes\CreateSchoolClass;
use App\Actions\Classes\UpdateSchoolClass;
use App\Concerns\ClassValidationRules;
use App\Enums\SchoolClassStatus;
use App\Enums\SchoolRole;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\Activity;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Create an active school member with the given role for class action tests.
 */
function createClassActionActor(School $school, SchoolRole $role): User
{
    test()->seed(PermissionSeeder::class);

    $user = User::factory()->create();
    Membership::factory()->active()->for($user)->for($school)->create();

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');

    return $user;
}

/**
 * Helper to expose ClassValidationRules for feature tests.
 *
 * @param  array<string, mixed>  $data
 */
function classValidator(array $data, ?string $classId = null): Illuminate\Validation\Validator
{
    $rulesProvider = new class
    {
        use ClassValidationRules;

        /**
         * @return array<string, array<int, mixed>>
         */
        public function rules(?string $id = null): array
        {
            return [
                ...$this->classRules($id),
                'status' => $this->classStatusRules(allowInactive: true),
            ];
        }
    };

    return Validator::make($data, $rulesProvider->rules($classId));
}

it('creates a class with a 26-character ULID and active default status', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $schoolClass = SchoolClass::factory()->for($school)->create();

    expect($schoolClass->id)->toBeString()
        ->and(strlen($schoolClass->id))->toBe(26)
        ->and(Str::isUlid($schoolClass->id))->toBeTrue()
        ->and($schoolClass->status)->toBe(SchoolClassStatus::Active)
        ->and($schoolClass->isActive())->toBeTrue()
        ->and($schoolClass->isInactive())->toBeFalse();
});

it('enforces class name, sort_order bounds, and status invariants at the model saving layer', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    expect(fn () => (new SchoolClass(['name' => '   ', 'sort_order' => 1]))->save())
        ->toThrow(InvalidArgumentException::class, 'A class name is required.');

    expect(fn () => (new SchoolClass(['name' => 'Class 1']))->save())
        ->toThrow(InvalidArgumentException::class, 'A valid integer sort order is required for a class.');

    expect(fn () => (new SchoolClass(['name' => 'Class 1', 'sort_order' => -1]))->save())
        ->toThrow(InvalidArgumentException::class, 'The class sort order must be between 0 and 50.');

    expect(fn () => (new SchoolClass(['name' => 'Class 1', 'sort_order' => 51]))->save())
        ->toThrow(InvalidArgumentException::class, 'The class sort order must be between 0 and 50.');

    $classWithNullStatus = new SchoolClass(['name' => 'Class 1', 'sort_order' => 1]);
    $classWithNullStatus->setRawAttributes([
        ...$classWithNullStatus->getAttributes(),
        'status' => null,
    ]);

    expect(fn () => $classWithNullStatus->save())
        ->toThrow(InvalidArgumentException::class, 'A valid class status is required.');
});

it('isolates classes to the current school', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $classA = SchoolClass::factory()->for($schoolA)->create(['name' => 'Class 1', 'sort_order' => 1]);

    CurrentSchool::set($schoolB);
    SchoolClass::factory()->for($schoolB)->create(['name' => 'Class 1', 'sort_order' => 1]);

    CurrentSchool::set($schoolA);
    $results = SchoolClass::all();

    expect($results)->toHaveCount(1)
        ->and($results->first()?->id)->toBe($classA->id);
});

it('fails closed when querying classes without a current school', function () {
    CurrentSchool::forget();

    expect(fn () => SchoolClass::count())->toThrow(NoCurrentSchoolException::class);
});

it('auto-fills school_id when creating a class in a tenant context', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $schoolClass = SchoolClass::create([
        'name' => 'Class 5',
        'short_name' => '5',
        'sort_order' => 8,
    ]);

    expect($schoolClass->school_id)->toBe($school->id)
        ->and($schoolClass->status)->toBe(SchoolClassStatus::Active);
});

it('refuses cross-school writes when another school is current', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);

    $schoolClass = new SchoolClass([
        'name' => 'Class 5',
        'short_name' => '5',
        'sort_order' => 8,
    ]);
    $schoolClass->school_id = $schoolB->id;

    expect(fn () => $schoolClass->save())
        ->toThrow(LogicException::class, 'Cross-school write refused');
});

it('prevents changing school_id after a class is created', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $schoolClass = SchoolClass::factory()->for($schoolA)->create();

    $schoolClass->school_id = $schoolB->id;

    expect(fn () => $schoolClass->save())
        ->toThrow(LogicException::class, 'The school_id cannot be changed once a record is created.');
});

it('rejects duplicate class name in the same school while allowing matching names and sort orders across schools', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $existing = SchoolClass::factory()->for($schoolA)->create([
        'name' => 'Class 5',
        'short_name' => '5',
        'sort_order' => 8,
    ]);

    $duplicateName = classValidator([
        'name' => 'Class 5',
        'short_name' => 'V',
        'sort_order' => 9,
        'status' => SchoolClassStatus::Active->value,
    ]);
    expect($duplicateName->fails())->toBeTrue()
        ->and($duplicateName->errors()->has('name'))->toBeTrue();

    // Sort order collisions are resolved by shifting existing classes rather than rejected in base validation
    $collidingSort = classValidator([
        'name' => 'Class 6',
        'short_name' => '6',
        'sort_order' => 8,
        'status' => SchoolClassStatus::Active->value,
    ]);
    expect($collidingSort->passes())->toBeTrue();

    $editSelf = classValidator([
        'name' => 'Class 5',
        'short_name' => '5',
        'sort_order' => 8,
        'status' => SchoolClassStatus::Inactive->value,
    ], $existing->id);
    expect($editSelf->passes())->toBeTrue();

    CurrentSchool::set($schoolB);
    $otherSchoolSameValues = classValidator([
        'name' => 'Class 5',
        'short_name' => '5',
        'sort_order' => 8,
        'status' => SchoolClassStatus::Active->value,
    ]);
    expect($otherSchoolSameValues->passes())->toBeTrue();
});

it('enforces unique name and sort_order per school at the database level', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    SchoolClass::factory()->for($school)->create([
        'name' => 'Nursery',
        'sort_order' => 1,
    ]);

    expect(fn () => SchoolClass::factory()->for($school)->create([
        'name' => 'Nursery',
        'sort_order' => 2,
    ]))->toThrow(UniqueConstraintViolationException::class);

    expect(fn () => SchoolClass::factory()->for($school)->create([
        'name' => 'LKG',
        'sort_order' => 1,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('rejects invalid class names, short names, sort orders, and statuses', function (array $overrides, string $errorField) {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $validator = classValidator(array_merge([
        'name' => 'Class 1',
        'short_name' => '1',
        'sort_order' => 4,
        'status' => SchoolClassStatus::Active->value,
    ], $overrides));

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has($errorField))->toBeTrue();
})->with([
    'missing name' => [['name' => ''], 'name'],
    'name over 30 chars' => [['name' => str_repeat('a', 31)], 'name'],
    'short name over 10 chars' => [['short_name' => str_repeat('a', 11)], 'short_name'],
    'negative sort order' => [['sort_order' => -1], 'sort_order'],
    'sort order above 50' => [['sort_order' => 51], 'sort_order'],
    'decimal sort order' => [['sort_order' => 1.5], 'sort_order'],
    'whole float sort order' => [['sort_order' => 1.0], 'sort_order'],
    'boolean true sort order' => [['sort_order' => true], 'sort_order'],
    'boolean false sort order' => [['sort_order' => false], 'sort_order'],
    'invalid status' => [['status' => 'archived'], 'status'],
]);

it('hides inactive classes in the active scope and sorts by sort_order in ordered scope', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $second = SchoolClass::factory()->for($school)->create(['name' => 'Class 2', 'sort_order' => 5]);
    $inactive = SchoolClass::factory()->for($school)->inactive()->create(['name' => 'Pre-Nursery', 'sort_order' => 1]);
    $first = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 4]);

    expect($inactive->isInactive())->toBeTrue()
        ->and($inactive->isActive())->toBeFalse()
        ->and($first->isInactive())->toBeFalse()
        ->and($first->isActive())->toBeTrue();

    $activeOrderedIds = SchoolClass::active()->ordered()->pluck('id')->all();

    expect($activeOrderedIds)->toBe([$first->id, $second->id]);
});

it('protects school_id and status against mass assignment', function (string $attribute, mixed $value) {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    expect(fn () => SchoolClass::create([
        'name' => 'Class 1',
        'short_name' => '1',
        'sort_order' => 4,
        $attribute => $value,
    ]))->toThrow(MassAssignmentException::class);
})->with([
    'school_id' => ['school_id', '01HZX9Y8B7C6D5E4F3G2H1J0K0'],
    'status' => ['status', SchoolClassStatus::Inactive->value],
]);

it('logs renaming a class to the activity log with school_id and only allowed fields', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class One',
        'short_name' => '1',
        'sort_order' => 4,
    ]);

    $schoolClass->update([
        'name' => 'Class 1',
    ]);

    /** @var Activity|null $activity */
    $activity = Activity::where('log_name', 'school_class')
        ->where('event', 'updated')
        ->where('subject_id', $schoolClass->id)
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->school_id)->toBe($school->id);

    $changes = $activity->attribute_changes?->toArray() ?? [];
    expect($changes['attributes'] ?? [])->toBe(['name' => 'Class 1'])
        ->and($changes['old'] ?? [])->toBe(['name' => 'Class One']);
});

it('creates and updates classes through CreateSchoolClass and UpdateSchoolClass while normalizing input and enforcing authorization', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $ownerA = createClassActionActor($schoolA, SchoolRole::Owner);
    $teacherA = createClassActionActor($schoolA, SchoolRole::Teacher);

    CurrentSchool::set($schoolB);
    $classB = SchoolClass::factory()->for($schoolB)->create([
        'name' => 'Foreign Class',
        'sort_order' => 1,
    ]);

    CurrentSchool::set($schoolA);

    $created = app(CreateSchoolClass::class)->handle($ownerA, [
        'name' => '  Nursery  ',
        'short_name' => '   ',
    ]);

    expect($created->name)->toBe('Nursery')
        ->and($created->short_name)->toBeNull()
        ->and($created->sort_order)->toBe(1)
        ->and($created->isActive())->toBeTrue();

    $updated = app(UpdateSchoolClass::class)->handle($ownerA, $created, [
        'name' => '  Pre-Nursery  ',
        'short_name' => ' Pre ',
        'status' => SchoolClassStatus::Inactive->value,
        'expected_version' => $created->versionToken(),
    ]);

    expect($updated->name)->toBe('Pre-Nursery')
        ->and($updated->short_name)->toBe('Pre')
        ->and($updated->sort_order)->toBe(1)
        ->and($updated->isInactive())->toBeTrue();

    expect(fn () => app(UpdateSchoolClass::class)->handle($ownerA, $updated, [
        'name' => 'Stale Overwrite',
        'expected_version' => 'stale-version-token',
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(CreateSchoolClass::class)->handle($ownerA, [
        'name' => 'Inactive Class',
        'status' => SchoolClassStatus::Inactive->value,
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(CreateSchoolClass::class)->handle($teacherA, ['name' => 'Blocked']))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(UpdateSchoolClass::class)->handle($teacherA, $updated, ['name' => 'Blocked']))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(UpdateSchoolClass::class)->handle($ownerA, $classB, ['name' => 'Steal']))
        ->toThrow(ModelNotFoundException::class);
});

it('enforces class status check constraint at the database level', function () {
    $school = School::factory()->create();

    expect(fn () => DB::table('classes')->insert([
        'id' => (string) Str::ulid(),
        'school_id' => $school->id,
        'name' => 'Invalid Status Class',
        'short_name' => null,
        'sort_order' => 1,
        'status' => 'archived',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('handles toggleable inactive edits, no-op saves, linked-name locks, and malformed sort_order in UpdateSchoolClass', function () {
    $school = School::factory()->active()->create();
    $owner = createClassActionActor($school, SchoolRole::Owner);

    CurrentSchool::set($school);

    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Kindergarten',
        'short_name' => 'KG',
        'sort_order' => 0,
    ]);

    // Non-numeric and array sort_order fail validation cleanly even when existing sort_order is 0
    expect(fn () => app(UpdateSchoolClass::class)->handle($owner, $schoolClass, [
        'sort_order' => 'abc',
        'expected_version' => $schoolClass->versionToken(),
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateSchoolClass::class)->handle($owner, $schoolClass, [
        'sort_order' => ['1'],
        'expected_version' => $schoolClass->versionToken(),
    ]))->toThrow(ValidationException::class);

    $orderOneClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Grade 1',
        'short_name' => 'G1',
        'sort_order' => 1,
    ]);

    foreach ([true, 1.0] as $malformedSortOrder) {
        try {
            app(UpdateSchoolClass::class)->handle($owner, $orderOneClass, [
                'sort_order' => $malformedSortOrder,
                'expected_version' => $orderOneClass->versionToken(),
            ]);
            test()->fail('Expected ValidationException for malformed sort_order.');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey('sort_order');
        }
    }

    // Status-only inactivation suppresses redundant generic 'updated' audit entry
    $inactivated = app(UpdateSchoolClass::class)->handle($owner, $schoolClass, [
        'status' => SchoolClassStatus::Inactive->value,
        'expected_version' => $schoolClass->versionToken(),
    ]);

    expect($inactivated->isInactive())->toBeTrue();

    $statusOnlyEvents = Activity::where('log_name', 'school_class')
        ->where('subject_id', $schoolClass->id)
        ->orderBy('id')
        ->pluck('event')
        ->all();

    expect($statusOnlyEvents)->toBe(['created', 'school_class_inactivated']);

    // Inactive classes remain symmetrically editable and toggleable back to Active
    $reactivated = app(UpdateSchoolClass::class)->handle($owner, $inactivated, [
        'name' => 'KG Updated',
        'short_name' => 'KG1',
        'status' => SchoolClassStatus::Active->value,
        'expected_version' => $inactivated->versionToken(),
    ]);

    expect($reactivated->isActive())->toBeTrue()
        ->and($reactivated->name)->toBe('KG Updated')
        ->and($reactivated->short_name)->toBe('KG1');

    // Partial rename omitting short_name preserves existing short_name; explicit blank clears it
    $renamed = app(UpdateSchoolClass::class)->handle($owner, $reactivated, [
        'name' => 'KG Partial Rename',
        'expected_version' => $reactivated->versionToken(),
    ]);

    expect($renamed->name)->toBe('KG Partial Rename')
        ->and($renamed->short_name)->toBe('KG1');

    $clearedShort = app(UpdateSchoolClass::class)->handle($owner, $renamed, [
        'name' => $renamed->name,
        'short_name' => '',
        'expected_version' => $renamed->versionToken(),
    ]);

    expect($clearedShort->name)->toBe('KG Partial Rename')
        ->and($clearedShort->short_name)->toBeNull();

    // No-op update writes zero audit entries
    $countBeforeNoOp = Activity::where('log_name', 'school_class')->count();
    app(UpdateSchoolClass::class)->handle($owner, $clearedShort, [
        'expected_version' => $clearedShort->versionToken(),
    ]);
    expect(Activity::where('log_name', 'school_class')->count())->toBe($countBeforeNoOp);

    // Linked records prevent renaming via UpdateSchoolClass directly
    Section::factory()->for($school)->create(['class_id' => $clearedShort->id]);
    $freshClearedShort = $clearedShort->fresh();

    expect(fn () => app(UpdateSchoolClass::class)->handle($owner, $freshClearedShort, [
        'name' => 'Renamed KG',
        'expected_version' => $freshClearedShort->versionToken(),
    ]))->toThrow(ValidationException::class, UpdateSchoolClass::LINKED_NAME_LOCKED_MESSAGE);

    // Explicitly passing blank/null sort_order on update fails required validation without mutating the record
    foreach (['', null] as $blankSortOrder) {
        try {
            $freshOrderOne = $orderOneClass->fresh();
            app(UpdateSchoolClass::class)->handle($owner, $freshOrderOne, [
                'sort_order' => $blankSortOrder,
                'expected_version' => $freshOrderOne->versionToken(),
            ]);
            test()->fail('Expected ValidationException for explicit blank sort_order on update.');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey('sort_order');
        }
    }
});

it('automatically shifts connected classes when creating or editing with a colliding sort_order', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $owner = createClassActionActor($schoolA, SchoolRole::Owner);

    CurrentSchool::set($schoolB);
    $otherSchoolClass = SchoolClass::factory()->for($schoolB)->create([
        'name' => 'Other School Class',
        'sort_order' => 2,
    ]);

    CurrentSchool::set($schoolA);
    $classes = [];
    foreach (range(1, 12) as $order) {
        $classes[$order] = SchoolClass::factory()->for($schoolA)->create([
            'name' => "Class {$order}",
            'short_name' => (string) $order,
            'sort_order' => $order,
        ]);
    }

    // Creating a 13th class at sort_order 2 shifts 2..12 to 3..13 without changing another school
    $inserted = app(CreateSchoolClass::class)->handle($owner, [
        'name' => 'Inserted Class',
        'short_name' => 'INS',
        'sort_order' => 2,
    ]);

    expect($inserted->sort_order)->toBe(2)
        ->and($classes[1]->fresh()->sort_order)->toBe(1)
        ->and($classes[2]->fresh()->sort_order)->toBe(3)
        ->and($classes[12]->fresh()->sort_order)->toBe(13)
        ->and($otherSchoolClass->fresh()->sort_order)->toBe(2);

    // Activity logs record clean final transition on shifted rows without temporary offset noise
    $shiftedLogs = Activity::where('log_name', 'school_class')
        ->where('subject_id', $classes[2]->id)
        ->where('event', 'updated')
        ->get();

    expect($shiftedLogs)->toHaveCount(1)
        ->and($shiftedLogs[0]->attribute_changes?->toArray()['old']['sort_order'] ?? null)->toBe(2)
        ->and($shiftedLogs[0]->attribute_changes?->toArray()['attributes']['sort_order'] ?? null)->toBe(3);

    // Moving an earlier class later (2 -> 5) shifts middle classes (3..5 -> 2..4) down by 1
    $freshInserted = $inserted->fresh();
    $movedLater = app(UpdateSchoolClass::class)->handle($owner, $freshInserted, [
        'sort_order' => 5,
        'expected_version' => $freshInserted->versionToken(),
    ]);

    expect($movedLater->sort_order)->toBe(5)
        ->and($classes[1]->fresh()->sort_order)->toBe(1)
        ->and($classes[2]->fresh()->sort_order)->toBe(2)
        ->and($classes[3]->fresh()->sort_order)->toBe(3)
        ->and($classes[4]->fresh()->sort_order)->toBe(4)
        ->and($classes[5]->fresh()->sort_order)->toBe(6)
        ->and($classes[12]->fresh()->sort_order)->toBe(13);

    // Moving a later class earlier (6 -> 2) shifts only 2..5 up by 1 while leaving 7..13 untouched
    $freshClass5 = $classes[5]->fresh();
    $movedEarlier = app(UpdateSchoolClass::class)->handle($owner, $freshClass5, [
        'sort_order' => 2,
        'expected_version' => $freshClass5->versionToken(),
    ]);

    expect($movedEarlier->sort_order)->toBe(2)
        ->and($classes[1]->fresh()->sort_order)->toBe(1)
        ->and($classes[2]->fresh()->sort_order)->toBe(3)
        ->and($classes[3]->fresh()->sort_order)->toBe(4)
        ->and($classes[4]->fresh()->sort_order)->toBe(5)
        ->and($movedLater->fresh()->sort_order)->toBe(6)
        ->and($classes[12]->fresh()->sort_order)->toBe(13);

    // Edge check: moving from sort_order 0 upward keeps all orders >= 0 without colliding
    $zeroOrderClass = app(CreateSchoolClass::class)->handle($owner, [
        'name' => 'Pre-KG',
        'sort_order' => 0,
    ]);
    $movedFromZero = app(UpdateSchoolClass::class)->handle($owner, $zeroOrderClass, [
        'sort_order' => 1,
        'expected_version' => $zeroOrderClass->versionToken(),
    ]);

    expect($movedFromZero->sort_order)->toBe(1)
        ->and($classes[1]->fresh()->sort_order)->toBe(0);
});

it('shifts only the connected chain across gaps and blocks shifts exceeding the maximum sort_order', function () {
    $school = School::factory()->active()->create();
    $owner = createClassActionActor($school, SchoolRole::Owner);

    CurrentSchool::set($school);

    $class1 = SchoolClass::factory()->for($school)->create(['name' => 'One', 'sort_order' => 1]);
    $class2 = SchoolClass::factory()->for($school)->create(['name' => 'Two', 'sort_order' => 2]);
    $class3 = SchoolClass::factory()->for($school)->create(['name' => 'Three', 'sort_order' => 3]);
    $class49 = SchoolClass::factory()->for($school)->create(['name' => 'FortyNine', 'sort_order' => 49]);
    $class50 = SchoolClass::factory()->for($school)->create(['name' => 'Fifty', 'sort_order' => 50]);

    // Gap at 4 stops chain shifting so 49 and 50 remain untouched when inserting at 2
    $insertedAt2 = app(CreateSchoolClass::class)->handle($owner, [
        'name' => 'New Two',
        'sort_order' => 2,
    ]);

    expect($insertedAt2->sort_order)->toBe(2)
        ->and($class1->fresh()->sort_order)->toBe(1)
        ->and($class2->fresh()->sort_order)->toBe(3)
        ->and($class3->fresh()->sort_order)->toBe(4)
        ->and($class49->fresh()->sort_order)->toBe(49)
        ->and($class50->fresh()->sort_order)->toBe(50);

    // Creating at 49 would push 50 -> 51 (exceeding max 50), so validation rejects without modifying rows
    expect(fn () => app(CreateSchoolClass::class)->handle($owner, [
        'name' => 'Overflow Class',
        'sort_order' => 49,
    ]))->toThrow(ValidationException::class, 'Shifting existing classes would exceed the maximum sort order of 50.');

    // Auto-assigning when max sort_order is already 50 reuses the first free slot in 1..50.
    $autoReused = app(CreateSchoolClass::class)->handle($owner, [
        'name' => 'Auto Reused',
    ]);

    expect($autoReused->sort_order)->toBe(5)
        ->and($class49->fresh()->sort_order)->toBe(49)
        ->and($class50->fresh()->sort_order)->toBe(50);

    // Moving an earlier class to 49 shifts 49 down to 48 instead of overflowing 50
    $freshClass3 = $class3->fresh();
    $movedTo49 = app(UpdateSchoolClass::class)->handle($owner, $freshClass3, [
        'sort_order' => 49,
        'expected_version' => $freshClass3->versionToken(),
    ]);

    expect($movedTo49->sort_order)->toBe(49)
        ->and($class49->fresh()->sort_order)->toBe(48)
        ->and($class50->fresh()->sort_order)->toBe(50);

    // Filling every remaining slot in 1..50 causes auto-assign to fall back to 0, and fails once 0..50 are all occupied.
    $occupied = SchoolClass::query()
        ->where('school_id', $school->id)
        ->pluck('sort_order')
        ->all();

    foreach (range(1, 50) as $slot) {
        if (! in_array($slot, $occupied, true)) {
            SchoolClass::factory()->for($school)->create([
                'name' => "Slot {$slot}",
                'sort_order' => $slot,
            ]);
        }
    }

    $autoZero = app(CreateSchoolClass::class)->handle($owner, [
        'name' => 'Auto Zero Fallback',
    ]);
    expect($autoZero->sort_order)->toBe(0);

    expect(fn () => app(CreateSchoolClass::class)->handle($owner, [
        'name' => 'Auto Full Overflow',
    ]))->toThrow(ValidationException::class);
});

it('does not duplicate status inside the generic updated activity log when fields and status change together', function () {
    $school = School::factory()->active()->create();
    $owner = createClassActionActor($school, SchoolRole::Owner);
    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Grade 1',
        'short_name' => 'G1',
        'sort_order' => 1,
    ]);

    CurrentSchool::set($school);

    $updated = app(UpdateSchoolClass::class)->handle($owner, $schoolClass, [
        'name' => 'Grade 1A',
        'short_name' => '1A',
        'status' => SchoolClassStatus::Inactive->value,
        'expected_version' => $schoolClass->versionToken(),
    ]);

    expect($updated->name)->toBe('Grade 1A')
        ->and($updated->short_name)->toBe('1A')
        ->and($updated->isInactive())->toBeTrue();

    $updatedActivities = Activity::where('log_name', 'school_class')
        ->where('subject_id', $schoolClass->id)
        ->where('event', 'updated')
        ->get();

    $inactivatedActivities = Activity::where('log_name', 'school_class')
        ->where('subject_id', $schoolClass->id)
        ->where('event', 'school_class_inactivated')
        ->get();

    expect($updatedActivities)->toHaveCount(1)
        ->and(array_keys($updatedActivities[0]->attribute_changes?->toArray()['attributes'] ?? []))
        ->toBe(['name', 'short_name'])
        ->and($inactivatedActivities)->toHaveCount(1);
});
