<?php

use App\Actions\AcademicYears\CreateAcademicYear;
use App\Actions\AcademicYears\UpdateAcademicYear;
use App\Concerns\AcademicYearValidationRules;
use App\Enums\AcademicYearStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\FeeChargeKind;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\AttendanceSession;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeInstallment;
use App\Models\FeeReceipt;
use App\Models\Holiday;
use App\Models\Membership;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use App\Policies\AcademicYearPolicy;
use App\Rules\AcademicYearDateRange;
use App\Rules\AcademicYearName;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Create an active school member with the given role for action tests.
 */
function createAcademicYearActionActor(School $school, SchoolRole $role): User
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
 * Helper to expose AcademicYearValidationRules for feature tests.
 */
function academicYearValidator(array $data, ?string $academicYearId = null): Illuminate\Validation\Validator
{
    $rulesProvider = new class
    {
        use AcademicYearValidationRules;

        /**
         * @return array<string, array<int, mixed>>
         */
        public function rules(?string $id = null): array
        {
            return $this->academicYearRules($id);
        }
    };

    return Validator::make($data, $rulesProvider->rules($academicYearId));
}

it('creates an academic year with a 26-character ULID', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $academicYear = AcademicYear::factory()->for($school)->create();

    expect($academicYear->id)->toBeString()
        ->and(strlen($academicYear->id))->toBe(26)
        ->and(Str::isUlid($academicYear->id))->toBeTrue();
});

it('isolates academic years to the current school', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $yearA = AcademicYear::factory()->for($schoolA)->create(['name' => '2026-27']);

    CurrentSchool::set($schoolB);
    AcademicYear::factory()->for($schoolB)->create(['name' => '2026-27']);

    CurrentSchool::set($schoolA);
    $results = AcademicYear::all();

    expect($results)->toHaveCount(1)
        ->and($results->first()?->id)->toBe($yearA->id);
});

it('fails closed when querying academic years without a current school', function () {
    CurrentSchool::forget();

    expect(fn () => AcademicYear::count())->toThrow(NoCurrentSchoolException::class);
});

it('auto-fills school_id when creating an academic year in a tenant context', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $year = AcademicYear::create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);

    expect($year->school_id)->toBe($school->id);
});

it('refuses cross-school writes when another school is current', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);

    $year = new AcademicYear([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);
    $year->school_id = $schoolB->id;

    expect(fn () => $year->save())
        ->toThrow(LogicException::class, 'Cross-school write refused');
});

it('prevents changing school_id after an academic year is created', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $year = AcademicYear::factory()->for($schoolA)->create();

    $year->school_id = $schoolB->id;

    expect(fn () => $year->save())
        ->toThrow(LogicException::class, 'The school_id cannot be changed once a record is created.');
});

it('enforces at most one current academic year per school at the database level', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    AcademicYear::factory()->for($school)->current()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);

    $second = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $second->is_current = true;

    expect(fn () => $second->save())->toThrow(UniqueConstraintViolationException::class);
});

it('allows different schools to each have a current academic year simultaneously', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $yearA = AcademicYear::factory()->for($schoolA)->current()->create();

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->current()->create();

    CurrentSchool::set($schoolA);
    expect(AcademicYear::current()->pluck('id')->all())->toBe([$yearA->id]);

    CurrentSchool::set($schoolB);
    expect(AcademicYear::current()->pluck('id')->all())->toBe([$yearB->id]);
});

it('switches the current academic year off the previous year and onto the chosen year with an audit entry', function () {
    $school = School::factory()->create();
    $actor = createAcademicYearActionActor($school, SchoolRole::Owner);
    CurrentSchool::set($school);

    $oldYear = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);
    $newYear = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    app(UpdateAcademicYear::class)->handle($actor, $newYear, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'status' => AcademicYearStatus::Current->value,
        'expected_version' => $newYear->versionToken(),
    ]);

    expect($oldYear->fresh()->is_current)->toBeFalse()
        ->and($oldYear->fresh()->current_flag)->toBeNull()
        ->and($newYear->fresh()->is_current)->toBeTrue()
        ->and($newYear->fresh()->current_flag)->toBe(1);

    $audit = Activity::where('event', 'academic_year_marked_current')
        ->where('subject_id', $newYear->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->school_id)->toBe($school->id)
        ->and($audit->causer_id)->toBe($actor->id)
        ->and($audit->properties?->get('previous_academic_year_id'))->toBe($oldYear->id);
});

it('refuses modifying name, dates, or current flag on a closed academic year', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $closedYear = AcademicYear::factory()->for($school)->closed()->create([
        'name' => '2024-25',
        'starts_on' => '2024-04-01',
        'ends_on' => '2025-03-31',
    ]);

    expect(fn () => $closedYear->update(['ends_on' => '2025-04-15']))
        ->toThrow(LogicException::class, 'A closed academic year cannot be modified.');

    $closedYear->refresh();
    expect(fn () => $closedYear->update(['name' => '2024-99']))
        ->toThrow(LogicException::class, 'A closed academic year cannot be modified.');

    $otherSchool = School::factory()->create();
    $closedYear->refresh();
    expect(fn () => $closedYear->forceFill(['school_id' => $otherSchool->id])->save())
        ->toThrow(LogicException::class, 'A closed academic year cannot be modified.');

    $closedYear->refresh();
    expect($closedYear->save())->toBeTrue();
});

it('refuses reopening a closed academic year or rewriting when it was closed', function (?string $closedAt) {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $closedYear = AcademicYear::factory()->for($school)->closed()->create();
    $closedYear->closed_at = $closedAt;

    expect(fn () => $closedYear->save())
        ->toThrow(LogicException::class, 'A closed academic year cannot be modified.');

    expect($closedYear->fresh()->isClosed())->toBeTrue();
})->with([
    'reopen' => [null],
    'rewrite closing time' => ['2030-01-01 00:00:00'],
]);

it('refuses deleting the current academic year or a closed academic year while allowing deleting open non-current years', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $currentYear = AcademicYear::factory()->for($school)->current()->create();
    $closedYear = AcademicYear::factory()->for($school)->closed()->create();
    $openYear = AcademicYear::factory()->for($school)->create();

    expect(fn () => $currentYear->delete())
        ->toThrow(LogicException::class, 'The current academic year cannot be deleted.');

    expect(fn () => $closedYear->delete())
        ->toThrow(LogicException::class, 'A closed academic year cannot be deleted.');

    $openYear->delete();
    $this->assertModelMissing($openYear);
});

it('refuses saving an academic year when start or end dates are missing', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    expect(fn () => AcademicYear::create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
    ]))->toThrow(InvalidArgumentException::class, 'Both start date and end date are required for an academic year.');
});

it('refuses marking a closed academic year as current directly on the model', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $closedYear = AcademicYear::factory()->for($school)->closed()->create();
    $closedYear->is_current = true;

    expect(fn () => $closedYear->save())
        ->toThrow(LogicException::class, 'A closed academic year cannot be marked as current.');
});

it('refuses an end date on or before the start date even without validation', function (string $startsOn, string $endsOn) {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    expect(fn () => AcademicYear::create([
        'name' => '2026-27',
        'starts_on' => $startsOn,
        'ends_on' => $endsOn,
    ]))->toThrow(InvalidArgumentException::class, 'The academic year end date must be after the start date.');
})->with([
    'end before start' => ['2027-04-01', '2026-03-31'],
    'end equal to start' => ['2027-04-01', '2027-04-01'],
]);

it('rejects invalid academic year name formats', function (string $badName) {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $validator = academicYearValidator([
        'name' => $badName,
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('name'))->toBeTrue();
})->with([
    'year only' => ['2027'],
    'two-digit start' => ['27-28'],
    'slash separator' => ['2027/28'],
    'four-digit end' => ['2027-2028'],
    'non-numeric' => ['abcd-ef'],
]);

it('enforces unique academic year name per school while allowing duplicate names across schools', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    CurrentSchool::set($schoolA);
    $existing = AcademicYear::factory()->for($schoolA)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $sameSchoolFail = academicYearValidator([
        'name' => '2026-27',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);
    expect($sameSchoolFail->fails())->toBeTrue()
        ->and($sameSchoolFail->errors()->has('name'))->toBeTrue();

    // Updating the same record preserves its own name cleanly
    $editSelfPass = academicYearValidator([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ], $existing->id);
    expect($editSelfPass->passes())->toBeTrue();

    // Different school may reuse the exact same name
    CurrentSchool::set($schoolB);
    $otherSchoolPass = academicYearValidator([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    expect($otherSchoolPass->passes())->toBeTrue();
});

it('rejects overlapping dates within the same school while allowing adjacent dates and editing self', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $existing = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $overlapTouch = academicYearValidator([
        'name' => '2027-28',
        'starts_on' => '2027-03-31',
        'ends_on' => '2028-03-31',
    ]);
    expect($overlapTouch->fails())->toBeTrue()
        ->and($overlapTouch->errors()->has('ends_on'))->toBeTrue();

    $adjacentPass = academicYearValidator([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);
    expect($adjacentPass->passes())->toBeTrue();

    $precedingTouchFail = academicYearValidator([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-04-01',
    ]);
    expect($precedingTouchFail->fails())->toBeTrue()
        ->and($precedingTouchFail->errors()->has('ends_on'))->toBeTrue();

    $precedingAdjacentPass = academicYearValidator([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);
    expect($precedingAdjacentPass->passes())->toBeTrue();

    $nestedOverlapFail = Validator::make([
        'form' => [
            'starts_on' => '2027-03-31',
            'ends_on' => '2028-03-31',
        ],
    ], [
        'form.ends_on' => [new AcademicYearDateRange],
    ]);
    expect($nestedOverlapFail->fails())->toBeTrue()
        ->and($nestedOverlapFail->errors()->has('form.ends_on'))->toBeTrue();

    $editSelfPass = academicYearValidator([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-30',
    ], $existing->id);
    expect($editSelfPass->passes())->toBeTrue();
});

it('rejects academic years longer than 18 months while allowing 18 months or shorter', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $tooLong = academicYearValidator([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-10-02',
    ]);
    expect($tooLong->fails())->toBeTrue()
        ->and($tooLong->errors()->has('ends_on'))->toBeTrue();

    $exactEighteenMonths = academicYearValidator([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-10-01',
    ]);
    expect($exactEighteenMonths->passes())->toBeTrue();
});

it('requires sequential YYYY-YY names and strict YYYY-MM-DD dates in validation', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    expect(academicYearValidator([
        'name' => '2026-99',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ])->errors()->has('name'))->toBeTrue();

    expect(academicYearValidator([
        'name' => '2026-28',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ])->errors()->has('name'))->toBeTrue();

    expect(academicYearValidator([
        'name' => '2027-28',
        'starts_on' => '2030-04-01',
        'ends_on' => '2031-03-31',
    ])->errors()->has('name'))->toBeTrue();

    $nestedNameMismatch = Validator::make([
        'form' => [
            'name' => '2027-28',
            'starts_on' => '2030-04-01',
        ],
    ], [
        'form.name' => [new AcademicYearName],
    ]);
    expect($nestedNameMismatch->fails())->toBeTrue()
        ->and($nestedNameMismatch->errors()->has('form.name'))->toBeTrue();

    expect(academicYearValidator([
        'name' => '2099-00',
        'starts_on' => '2099-04-01',
        'ends_on' => '2100-03-31',
    ])->passes())->toBeTrue();

    foreach (['tomorrow', '2026-04-01 13:00', '01-04-2026', '2026-02-30'] as $badDate) {
        $validator = academicYearValidator([
            'name' => '2026-27',
            'starts_on' => $badDate,
            'ends_on' => '2027-03-31',
        ]);

        expect($validator->errors()->has('starts_on'))->toBeTrue();
    }
});

it('protects school_id, is_current, closed_at, and current_flag against mass assignment', function (string $attribute, mixed $value) {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    expect(fn () => AcademicYear::create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        $attribute => $value,
    ]))->toThrow(MassAssignmentException::class);
})->with([
    'school_id' => ['school_id', '01HZX9Y8B7C6D5E4F3G2H1J0K0'],
    'is_current' => ['is_current', true],
    'closed_at' => ['closed_at', '2027-04-01 00:00:00'],
    'current_flag' => ['current_flag', 1],
]);

it('logs date changes to the activity log with school_id and only changed allowed attributes', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $year->update([
        'ends_on' => '2027-04-15',
    ]);

    /** @var Activity|null $activity */
    $activity = Activity::where('log_name', 'academic_year')
        ->where('event', 'updated')
        ->where('subject_id', $year->id)
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->school_id)->toBe($school->id);

    $changes = $activity->attribute_changes?->toArray() ?? [];
    expect($changes)->toBeArray()
        ->and(array_keys($changes['attributes'] ?? []))->toBe(['ends_on'])
        ->and(array_keys($changes['old'] ?? []))->toBe(['ends_on']);

    $beforeCount = Activity::where('subject_id', $year->id)->count();
    $year->touch();
    expect(Activity::where('subject_id', $year->id)->count())->toBe($beforeCount);
});

it('creates and updates academic years through actions with authorization, atomic validation, IDOR guard, and safe bad-type rejection', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    $admin = createAcademicYearActionActor($schoolA, SchoolRole::Admin);
    $teacher = createAcademicYearActionActor($schoolA, SchoolRole::Teacher);

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);

    $createAction = app(CreateAcademicYear::class);
    $updateAction = app(UpdateAcademicYear::class);

    expect(fn () => $createAction->handle($teacher, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'status' => AcademicYearStatus::Open->value,
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => $createAction->handle($admin, [
        'name' => null,
        'starts_on' => ['bad'],
        'ends_on' => ['bad'],
        'status' => ['bad'],
    ]))->toThrow(ValidationException::class);

    expect(fn () => $createAction->handle($admin, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'status' => AcademicYearStatus::Closed->value,
    ]))->toThrow(ValidationException::class);

    $created = $createAction->handle($admin, [
        'name' => ' 2026-27 ',
        'starts_on' => ' 2026-04-01 ',
        'ends_on' => ' 2027-03-31 ',
        'status' => AcademicYearStatus::Open->value,
    ]);

    expect($created->name)->toBe('2026-27')
        ->and($created->starts_on->toDateString())->toBe('2026-04-01')
        ->and($created->ends_on->toDateString())->toBe('2027-03-31')
        ->and($created->status())->toBe(AcademicYearStatus::Open);

    // Duplicate name and overlapping dates raise friendly validation errors atomically.
    expect(fn () => $createAction->handle($admin, [
        'name' => '2026-27',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
        'status' => AcademicYearStatus::Open->value,
    ]))->toThrow(ValidationException::class);

    expect(fn () => $createAction->handle($admin, [
        'name' => '2027-28',
        'starts_on' => '2027-03-31',
        'ends_on' => '2028-03-31',
        'status' => AcademicYearStatus::Open->value,
    ]))->toThrow(ValidationException::class);

    // Creating directly as Current succeeds cleanly.
    $secondAsCurrent = $createAction->handle($admin, [
        'name' => '2028-29',
        'starts_on' => '2028-04-01',
        'ends_on' => '2029-03-31',
        'status' => AcademicYearStatus::Current->value,
    ]);
    expect($secondAsCurrent->status())->toBe(AcademicYearStatus::Current);

    expect(fn () => $updateAction->handle($teacher, $created, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-04-10',
        'status' => AcademicYearStatus::Open->value,
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => $updateAction->handle($admin, $yearB, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-04-10',
        'status' => AcademicYearStatus::Open->value,
    ]))->toThrow(ModelNotFoundException::class);

    // Renaming succeeds cleanly when no linked data exists yet.
    $updated = $updateAction->handle($admin, $created, [
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
        'status' => AcademicYearStatus::Current->value,
        'expected_version' => $created->versionToken(),
    ]);
    expect($updated->name)->toBe('2027-28')
        ->and($updated->is_current)->toBeTrue()
        ->and($secondAsCurrent->fresh()->is_current)->toBeFalse();

    // Switching Current -> Open leaves both years Open.
    $demoted = $updateAction->handle($admin, $updated, [
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
        'status' => AcademicYearStatus::Open->value,
        'expected_version' => $updated->versionToken(),
    ]);
    expect($demoted->is_current)->toBeFalse();

    // Closing requires matching typed year name, clears is_current even on the sole current year, and freezes edits.
    $updateAction->handle($admin, $demoted, [
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
        'status' => AcademicYearStatus::Current->value,
        'expected_version' => $demoted->versionToken(),
    ]);

    expect(fn () => $updateAction->handle($admin, $demoted->fresh(), [
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
        'status' => AcademicYearStatus::Closed->value,
        'close_confirmation' => 'wrong-year',
        'expected_version' => $demoted->fresh()->versionToken(),
    ]))->toThrow(ValidationException::class);

    $closed = $updateAction->handle($admin, $demoted->fresh(), [
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
        'status' => AcademicYearStatus::Closed->value,
        'close_confirmation' => '2027-28',
        'expected_version' => $demoted->fresh()->versionToken(),
    ]);
    expect($closed->isClosed())->toBeTrue()
        ->and($closed->is_current)->toBeFalse()
        ->and($closed->status())->toBe(AcademicYearStatus::Closed);

    $closeAudit = Activity::where('log_name', 'academic_year')
        ->where('event', 'academic_year_closed')
        ->where('subject_id', $closed->id)
        ->first();
    expect($closeAudit)->not->toBeNull()
        ->and($closeAudit->causer_id)->toBe($admin->id)
        ->and($closeAudit->properties?->get('was_current'))->toBeTrue();

    try {
        $updateAction->handle($admin, $closed, [
            'name' => '2027-28',
            'starts_on' => '2027-04-01',
            'ends_on' => '2028-04-15',
            'status' => AcademicYearStatus::Open->value,
        ]);
        test()->fail('Expected ValidationException when editing a closed academic year.');
    } catch (ValidationException $exception) {
        expect($exception->errors())
            ->toBe(['academic_year' => [__('A closed academic year cannot be edited.')]]);
    }
});

it('locks academic year name once linked data exists and prevents shrinking dates past existing dated records', function () {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $section = Section::factory()->for($school)->create([
        'academic_year_id' => $year->id,
    ]);

    $updateAction = app(UpdateAcademicYear::class);

    // Linked section locks the name even when dates can still change.
    expect(fn () => $updateAction->handle($admin, $year, [
        'name' => '2027-28',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'status' => AcademicYearStatus::Open->value,
    ]))->toThrow(ValidationException::class);

    // Add dated records spanning 2026-05-10 through 2027-02-20 across modules.
    $enrollment = Enrollment::factory()->forSection($section)->create([
        'enrolled_on' => '2026-05-10',
        'status' => EnrollmentStatus::Left,
        'left_on' => '2027-01-15',
    ]);

    Holiday::factory()->for($school)->create([
        'academic_year_id' => $year->id,
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
    ]);

    AttendanceSession::factory()->for($school)->create([
        'academic_year_id' => $year->id,
        'section_id' => $section->id,
        'date' => '2026-09-01',
    ]);

    FeeInstallment::factory()->for($school)->create([
        'academic_year_id' => $year->id,
        'due_date' => '2026-10-10',
    ]);

    FeeReceipt::factory()->for($school)->create([
        'academic_year_id' => $year->id,
        'enrollment_id' => $enrollment->id,
        'paid_on' => '2027-02-20',
    ]);

    FeeCharge::factory()->for($school)->create([
        'academic_year_id' => $year->id,
        'enrollment_id' => $enrollment->id,
        'fee_installment_id' => null,
        'kind' => FeeChargeKind::Manual,
        'due_date' => '2027-03-05',
    ]);

    // Shrinking starts_on past earliest dated record (2026-05-10) fails on starts_on.
    try {
        $updateAction->handle($admin, $year, [
            'name' => '2026-27',
            'starts_on' => '2026-05-11',
            'ends_on' => '2027-03-31',
            'status' => AcademicYearStatus::Open->value,
            'expected_version' => $year->versionToken(),
        ]);
        test()->fail('Expected ValidationException when moving starts_on past earliest dated record.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('starts_on');
    }

    // Shrinking ends_on before latest manual fee charge due_date (2027-03-05) fails on ends_on.
    try {
        $updateAction->handle($admin, $year, [
            'name' => '2026-27',
            'starts_on' => '2026-04-01',
            'ends_on' => '2027-03-04',
            'status' => AcademicYearStatus::Open->value,
            'expected_version' => $year->versionToken(),
        ]);
        test()->fail('Expected ValidationException when moving ends_on before latest dated record.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('ends_on');
    }

    // Tightening dates that still keep every dated record inside [starts_on, ends_on] succeeds.
    $shrunk = $updateAction->handle($admin, $year, [
        'name' => '2026-27',
        'starts_on' => '2026-05-10',
        'ends_on' => '2027-03-05',
        'status' => AcademicYearStatus::Open->value,
        'expected_version' => $year->versionToken(),
    ]);

    expect($shrunk->starts_on->toDateString())->toBe('2026-05-10')
        ->and($shrunk->ends_on->toDateString())->toBe('2027-03-05');
});

it('allows changing the dates of a year whose late-fee charge is dated after the year ends', function () {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $section = Section::factory()->for($school)->create(['academic_year_id' => $year->id]);
    $enrollment = Enrollment::factory()->forSection($section)->create(['enrolled_on' => '2026-04-01']);
    FeeCharge::factory()->for($school)->create([
        'academic_year_id' => $year->id,
        'enrollment_id' => $enrollment->id,
        'fee_installment_id' => null,
        'kind' => FeeChargeKind::LateFee,
        'due_date' => '2027-04-10',
    ]);

    $updated = app(UpdateAcademicYear::class)->handle($admin, $year, [
        'name' => '2026-27',
        'starts_on' => '2026-03-25',
        'ends_on' => '2027-03-20',
        'status' => AcademicYearStatus::Open->value,
        'expected_version' => $year->versionToken(),
    ]);

    expect($updated->starts_on->toDateString())->toBe('2026-03-25')
        ->and($updated->ends_on->toDateString())->toBe('2027-03-20');
});

it('treats an academic year as ended only after its last day in the school timezone', function (string $timezone, string $today, bool $hasEnded) {
    $academicYear = new AcademicYear([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $result = $academicYear->hasEndedAsOf(CarbonImmutable::parse($today, $timezone)->startOfDay());

    expect($result)->toBe($hasEnded);
})->with([
    'last day in India' => ['Asia/Kolkata', '2027-03-31', false],
    'day after in India' => ['Asia/Kolkata', '2027-04-01', true],
    'last day west of UTC' => ['America/New_York', '2027-03-31', false],
    'day after west of UTC' => ['America/New_York', '2027-04-01', true],
]);

it('lists every table that references an academic year as a linked record', function () {
    $tablesReferencingYears = collect(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false))
        ->filter(fn (string $table): bool => Schema::hasColumn($table, 'academic_year_id'))
        ->sort()
        ->values()
        ->all();
    $academicYear = new AcademicYear;

    $listedTables = collect(array_keys(AcademicYear::LINKED_RECORD_DATE_COLUMNS))
        ->map(fn (string $relation): string => $academicYear->{$relation}()->getRelated()->getTable())
        ->sort()
        ->values()
        ->all();

    expect($listedTables)->toBe($tablesReferencingYears);
});

it('lists only date columns that exist on the linked tables', function () {
    $academicYear = new AcademicYear;

    foreach (AcademicYear::LINKED_RECORD_DATE_COLUMNS as $relation => $dateColumns) {
        $table = $academicYear->{$relation}()->getRelated()->getTable();

        expect(Schema::hasColumns($table, $dateColumns))->toBeTrue("A listed date column is missing from {$table}.");
    }
});

it('refuses CreateAcademicYear and UpdateAcademicYear for non-authorized roles or inactive memberships', function () {
    $school = School::factory()->create();
    $teacher = createAcademicYearActionActor($school, SchoolRole::Teacher);
    $disabledAdmin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    expect(fn () => app(UpdateAcademicYear::class)->handle($teacher, $year, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'status' => AcademicYearStatus::Current->value,
    ]))->toThrow(AuthorizationException::class);

    Membership::query()
        ->where('school_id', $school->id)
        ->where('user_id', $disabledAdmin->id)
        ->update(['status' => MembershipStatus::Disabled->value, 'disabled_at' => now()]);

    expect(fn () => app(CreateAcademicYear::class)->handle($disabledAdmin, [
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
        'status' => AcademicYearStatus::Open->value,
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => app(UpdateAcademicYear::class)->handle($disabledAdmin, $year, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-30',
        'status' => AcademicYearStatus::Open->value,
    ]))->toThrow(AuthorizationException::class);
});

it('refuses CreateAcademicYear and UpdateAcademicYear inside the lock when the school becomes inactive', function (SchoolStatus $status, ?int $trialOffsetDays) {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    School::query()
        ->whereKey($school->id)
        ->update([
            'status' => $status->value,
            'trial_ends_at' => $trialOffsetDays === null ? null : now()->addDays($trialOffsetDays),
        ]);

    expect(fn () => app(CreateAcademicYear::class)->handle($admin, [
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
        'status' => AcademicYearStatus::Open->value,
    ]))->toThrow(AuthorizationException::class, 'School is currently unavailable.');

    expect(fn () => app(UpdateAcademicYear::class)->handle($admin, $year, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-30',
        'status' => AcademicYearStatus::Open->value,
    ]))->toThrow(AuthorizationException::class, 'School is currently unavailable.');

    $year->refresh();

    expect(AcademicYear::query()->count())->toBe(1)
        ->and($year->ends_on->toDateString())->toBe('2027-03-31')
        ->and($year->is_current)->toBeFalse();
})->with([
    'suspended school' => [SchoolStatus::Suspended, null],
    'cancelled school' => [SchoolStatus::Cancelled, null],
    'expired trial school' => [SchoolStatus::Trial, -1],
]);

it('rejects missing action input keys with ValidationException and validates start year sanity bounds', function () {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $createAction = app(CreateAcademicYear::class);

    try {
        $createAction->handle($admin, []);
        test()->fail('Expected ValidationException when input keys are omitted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKeys(['name', 'starts_on', 'ends_on', 'status']);
    }

    expect(academicYearValidator([
        'name' => '0000-01',
        'starts_on' => '0000-04-01',
        'ends_on' => '0001-03-31',
    ])->errors()->has('name'))->toBeTrue();

    expect(academicYearValidator([
        'name' => '2101-02',
        'starts_on' => '2101-04-01',
        'ends_on' => '2102-03-31',
    ])->errors()->has('name'))->toBeTrue();
});

it('batches linked-data and stranded-date checks into single SQL queries', function () {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    Holiday::factory()->for($school)->create([
        'academic_year_id' => $year->id,
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $hasLinked = $year->hasLinkedData();
    $hasLinkedQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($hasLinked)->toBeTrue()
        ->and($hasLinkedQueries)->toHaveCount(1);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $strandedExpand = $year->strandedDateBounds('2026-03-01', '2027-04-30');
    $expandQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($strandedExpand)->toBe([
        'earliest_before_start' => null,
        'latest_after_end' => null,
    ])->and($expandQueries)->toHaveCount(0);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $strandedShrink = $year->strandedDateBounds('2026-09-01', '2026-08-01');
    $shrinkQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($strandedShrink['earliest_before_start']?->toDateString())->toBe('2026-08-15')
        ->and($strandedShrink['latest_after_end']?->toDateString())->toBe('2026-08-15')
        ->and($shrinkQueries)->toHaveCount(1);
});

it('allows shifting starts_on across a calendar year when name is locked and blocks simultaneous edits when closing or stale', function () {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    Section::factory()->for($school)->create([
        'academic_year_id' => $year->id,
    ]);

    $updateAction = app(UpdateAcademicYear::class);
    $staleVersion = $year->versionToken();

    // Shifting starts_on into 2025 works cleanly when keeping the locked 2026-27 name.
    $shifted = $updateAction->handle($admin, $year, [
        'name' => '2026-27',
        'starts_on' => '2025-12-15',
        'ends_on' => '2027-03-31',
        'status' => AcademicYearStatus::Open->value,
        'expected_version' => $staleVersion,
    ]);

    expect($shifted->starts_on->toDateString())->toBe('2025-12-15')
        ->and($shifted->is_current)->toBeFalse();

    $unmarkedAudit = Activity::where('log_name', 'academic_year')
        ->where('event', 'academic_year_unmarked_current')
        ->where('subject_id', $shifted->id)
        ->first();
    expect($unmarkedAudit)->not->toBeNull();

    // Reusing stale version is rejected.
    expect(fn () => $updateAction->handle($admin, $shifted, [
        'name' => '2026-27',
        'starts_on' => '2025-12-15',
        'ends_on' => '2027-03-31',
        'status' => AcademicYearStatus::Open->value,
        'expected_version' => $staleVersion,
    ]))->toThrow(ValidationException::class);

    // Malformed non-string expected_version fails closed instead of bypassing optimistic locking.
    try {
        $updateAction->handle($admin, $shifted, [
            'name' => '2026-27',
            'starts_on' => '2025-12-15',
            'ends_on' => '2027-04-15',
            'status' => AcademicYearStatus::Open->value,
            'expected_version' => ['tampered'],
        ]);
        test()->fail('Expected ValidationException when expected_version is malformed.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('academic_year')
            ->and($shifted->fresh()->ends_on->toDateString())->toBe('2027-03-31');
    }

    // Changing dates simultaneously while closing is rejected cleanly.
    expect(fn () => $updateAction->handle($admin, $shifted, [
        'name' => '2026-27',
        'starts_on' => '2026-01-01',
        'ends_on' => '2027-03-31',
        'status' => AcademicYearStatus::Closed->value,
        'close_confirmation' => '2026-27',
        'expected_version' => $shifted->versionToken(),
    ]))->toThrow(ValidationException::class);
});

it('checks active membership only once per save when creating or promoting an academic year as current', function () {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $createAction = app(CreateAcademicYear::class);
    $updateAction = app(UpdateAcademicYear::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $year = $createAction->handle($admin, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'status' => AcademicYearStatus::Open->value,
    ]);
    DB::disableQueryLog();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $createdCurrent = $createAction->handle($admin, [
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
        'status' => AcademicYearStatus::Current->value,
    ]);
    $createQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $createMembershipQueries = array_filter(
        $createQueries,
        static fn (array $entry): bool => preg_match('/["`]memberships["`]/', $entry['query']) === 1,
    );

    expect($createdCurrent->is_current)->toBeTrue()
        ->and($createMembershipQueries)->toHaveCount(1);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $freshYear = $year->fresh();
    $promoted = $updateAction->handle($admin, $freshYear, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'status' => AcademicYearStatus::Current->value,
        'expected_version' => $freshYear->versionToken(),
    ]);
    $updateQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $updateMembershipQueries = array_filter(
        $updateQueries,
        static fn (array $entry): bool => preg_match('/["`]memberships["`]/', $entry['query']) === 1,
    );

    expect($promoted->is_current)->toBeTrue()
        ->and($updateMembershipQueries)->toHaveCount(1);
});

it('bails on malformed academic year names without running a uniqueness query', function (string $badName) {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $validator = academicYearValidator([
        'name' => $badName,
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $fails = $validator->fails();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $uniquenessQueries = array_filter(
        $queries,
        static fn (array $entry): bool => preg_match('/count\(\*\)/i', $entry['query']) === 1,
    );

    expect($fails)->toBeTrue()
        ->and($validator->errors()->get('name'))->toHaveCount(1)
        ->and($uniquenessQueries)->toHaveCount(0);
})->with([
    'non-matching regex' => ['invalid'],
    'non-sequential suffix' => ['2026-29'],
]);

it('skips the stranded-date scan when shrinking dates of an unlinked academic year', function () {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $updateAction = app(UpdateAcademicYear::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $updated = $updateAction->handle($admin, $year, [
        'name' => '2026-27',
        'starts_on' => '2026-06-01',
        'ends_on' => '2027-02-28',
        'status' => AcademicYearStatus::Open->value,
        'expected_version' => $year->versionToken(),
    ]);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $strandedDateQueries = array_filter(
        $queries,
        static fn (array $entry): bool => preg_match('/e_0|l_0/i', $entry['query']) === 1,
    );

    expect($updated->starts_on->toDateString())->toBe('2026-06-01')
        ->and($updated->ends_on->toDateString())->toBe('2027-02-28')
        ->and($strandedDateQueries)->toHaveCount(0);
});

it('looks up the previous current academic year via current_flag so only the active row is locked', function () {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $oldCurrent = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);
    $target = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $targetToken = $target->versionToken();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $promoted = app(UpdateAcademicYear::class)->handle($admin, $target, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'status' => AcademicYearStatus::Current->value,
        'expected_version' => $targetToken,
    ]);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $previousCurrentLookups = array_filter(
        $queries,
        static fn (array $entry): bool => preg_match('/["`]current_flag["`]\s*=\s*\?/i', $entry['query']) === 1,
    );
    $unindexedLookups = array_filter(
        $queries,
        static fn (array $entry): bool => preg_match('/SELECT .*["`]is_current["`]\s*=/i', $entry['query']) === 1,
    );

    expect($promoted->is_current)->toBeTrue()
        ->and($oldCurrent->fresh()->is_current)->toBeFalse()
        ->and($previousCurrentLookups)->toHaveCount(1)
        ->and($unindexedLookups)->toHaveCount(0);

    $explain = DB::select(
        'EXPLAIN SELECT * FROM academic_years WHERE current_flag = ? AND id != ? AND academic_years.school_id = ? LIMIT 1 FOR UPDATE',
        [1, $oldCurrent->id, $school->id],
    );

    expect($explain)->not->toBeEmpty()
        ->and($explain[0]->key ?? null)->toBe('ay_school_current_unique');
});

it('scopes Spatie team authorization to the target school and restores prior team context on academic year actions', function (?string $useOtherSchool) {
    $school = School::factory()->create();
    $otherSchool = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    $priorTeamId = $useOtherSchool !== null ? $otherSchool->id : null;
    CurrentSchool::set($school);
    setPermissionsTeamId($priorTeamId);

    $created = app(CreateAcademicYear::class)->handle($admin, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'status' => AcademicYearStatus::Open->value,
    ]);

    expect(getPermissionsTeamId())->toBe($priorTeamId);

    $updated = app(UpdateAcademicYear::class)->handle($admin, $created, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-30',
        'status' => AcademicYearStatus::Open->value,
        'expected_version' => $created->versionToken(),
    ]);

    expect(getPermissionsTeamId())->toBe($priorTeamId);

    $promoted = app(UpdateAcademicYear::class)->handle($admin, $updated, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-30',
        'status' => AcademicYearStatus::Current->value,
        'expected_version' => $updated->versionToken(),
    ]);

    expect($promoted->is_current)->toBeTrue()
        ->and($promoted->ends_on->toDateString())->toBe('2027-03-30')
        ->and(getPermissionsTeamId())->toBe($priorTeamId);
})->with([
    'unset team context' => [null],
    'different school team context' => ['other'],
]);

it('checks linked data and stranded date bounds without requiring CurrentSchool and short-circuits unsaved models', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    Holiday::factory()->for($school)->create([
        'academic_year_id' => $year->id,
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
    ]);

    CurrentSchool::forget();

    expect($year->hasLinkedData())->toBeTrue();

    $stranded = $year->strandedDateBounds('2026-09-01', '2026-08-01');

    expect($stranded['earliest_before_start']?->toDateString())->toBe('2026-08-15')
        ->and($stranded['latest_after_end']?->toDateString())->toBe('2026-08-15');

    $unsaved = new AcademicYear([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $unsavedHasLinked = $unsaved->hasLinkedData();
    $unsavedStranded = $unsaved->strandedDateBounds('2027-05-01', '2028-02-01');
    $unsavedQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($unsavedHasLinked)->toBeFalse()
        ->and($unsavedStranded)->toBe([
            'earliest_before_start' => null,
            'latest_after_end' => null,
        ])
        ->and($unsavedQueries)->toHaveCount(0);
});

it('clamps enrollment dates by calendar day across timezones and rejects empty date strings on save', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $firstDayIst = CarbonImmutable::parse('2026-04-01 00:30:00', 'Asia/Kolkata');
    $lastDayNy = CarbonImmutable::parse('2027-03-31 22:00:00', 'America/New_York');
    $beforeYear = CarbonImmutable::parse('2026-03-15 10:00:00', 'Asia/Kolkata');
    $afterYear = CarbonImmutable::parse('2027-04-05 10:00:00', 'America/New_York');

    expect($year->resolveEnrollmentDate($firstDayIst)->toDateString())->toBe('2026-04-01')
        ->and($year->resolveEnrollmentDate($lastDayNy)->toDateString())->toBe('2027-03-31')
        ->and($year->resolveEnrollmentDate($beforeYear)->toDateString())->toBe('2026-04-01')
        ->and($year->resolveEnrollmentDate($afterYear)->toDateString())->toBe('2027-03-31');

    expect(fn () => $year->resolveEnrollmentDate('   '))
        ->toThrow(InvalidArgumentException::class, 'The admission date cannot be empty.');

    expect(fn () => AcademicYear::create([
        'name' => '2027-28',
        'starts_on' => '',
        'ends_on' => '2028-03-31',
    ]))->toThrow(InvalidArgumentException::class, 'Both start date and end date are required for an academic year.');
});

it('skips unchanged uniqueness and shrink-overlap queries and keeps returned current_flag and versionToken usable', function () {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $created = app(CreateAcademicYear::class)->handle($admin, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'status' => AcademicYearStatus::Current->value,
    ]);

    expect($created->current_flag)->toBe(1);

    $updateAction = app(UpdateAcademicYear::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $shrunk = $updateAction->handle($admin, $created, [
        'name' => '2026-27',
        'starts_on' => '2026-04-05',
        'ends_on' => '2027-03-25',
        'status' => AcademicYearStatus::Current->value,
        'expected_version' => $created->versionToken(),
    ]);
    $shrinkQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $uniquenessQueries = array_filter(
        $shrinkQueries,
        static fn (array $entry): bool => preg_match('/count\(\*\)/i', $entry['query']) === 1,
    );
    $overlapQueries = array_filter(
        $shrinkQueries,
        static fn (array $entry): bool => str_starts_with(strtolower($entry['query']), 'select')
            && str_contains($entry['query'], 'starts_on')
            && str_contains($entry['query'], 'ends_on'),
    );

    expect($uniquenessQueries)->toHaveCount(0)
        ->and($overlapQueries)->toHaveCount(0)
        ->and($shrunk->starts_on->toDateString())->toBe('2026-04-05');

    $demoted = $updateAction->handle($admin, $shrunk, [
        'name' => '2026-27',
        'starts_on' => '2026-04-05',
        'ends_on' => '2027-03-25',
        'status' => AcademicYearStatus::Open->value,
        'expected_version' => $shrunk->versionToken(),
    ]);

    expect($demoted->current_flag)->toBeNull()
        ->and($demoted->is_current)->toBeFalse();
});

it('attaches out-of-tolerance start-year errors to starts_on when linked records lock the academic year name', function () {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $linkedYear = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    Section::factory()->for($school)->create(['academic_year_id' => $linkedYear->id]);

    try {
        app(UpdateAcademicYear::class)->handle($admin, $linkedYear, [
            'name' => '2026-27',
            'starts_on' => '2024-04-01',
            'ends_on' => '2027-03-31',
            'status' => AcademicYearStatus::Open->value,
            'expected_version' => $linkedYear->versionToken(),
        ]);
        test()->fail('Expected ValidationException for out-of-tolerance start date.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('starts_on')
            ->and($exception->errors())->not->toHaveKey('name');
    }
});

it('skips linked-data scans on pure date extensions, avoids duplicate status activity logs, and checks makeCurrent before inserting', function () {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $linkedYear = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    Section::factory()->for($school)->create(['academic_year_id' => $linkedYear->id]);

    // Extending dates without renaming + promoting to Current logs ends_on once and skips has_linked_data
    DB::flushQueryLog();
    DB::enableQueryLog();
    $updated = app(UpdateAcademicYear::class)->handle($admin, $linkedYear, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-04-15',
        'status' => AcademicYearStatus::Current->value,
        'expected_version' => $linkedYear->versionToken(),
    ]);
    $updateQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $linkedDataQueries = array_filter(
        $updateQueries,
        static fn (array $entry): bool => str_contains($entry['query'], 'has_linked_data'),
    );

    expect($linkedDataQueries)->toHaveCount(0)
        ->and($updated->ends_on->toDateString())->toBe('2027-04-15')
        ->and($updated->is_current)->toBeTrue();

    $updatedActivities = Activity::where('log_name', 'academic_year')
        ->where('subject_id', $linkedYear->id)
        ->where('event', 'updated')
        ->get();
    $markedCurrentActivities = Activity::where('log_name', 'academic_year')
        ->where('subject_id', $linkedYear->id)
        ->where('event', 'academic_year_marked_current')
        ->get();

    expect($updatedActivities)->toHaveCount(1)
        ->and(array_keys($updatedActivities[0]->attribute_changes?->toArray()['attributes'] ?? []))
        ->toBe(['ends_on'])
        ->and($markedCurrentActivities)->toHaveCount(1);

    // Denying makeCurrent when creating fails before inserting a row
    $policyWithoutMakeCurrent = new class extends AcademicYearPolicy
    {
        public function makeCurrent(User $user, AcademicYear $academicYear): bool
        {
            return false;
        }
    };

    Gate::policy(AcademicYear::class, $policyWithoutMakeCurrent::class);
    $yearsBeforeCreate = AcademicYear::count();

    try {
        expect(fn () => app(CreateAcademicYear::class)->handle($admin, [
            'name' => '2027-28',
            'starts_on' => '2027-05-01',
            'ends_on' => '2028-03-31',
            'status' => AcademicYearStatus::Current->value,
        ]))->toThrow(AuthorizationException::class);
    } finally {
        Gate::policy(AcademicYear::class, AcademicYearPolicy::class);
    }

    expect(AcademicYear::count())->toBe($yearsBeforeCreate);
});

it('expands drifted linked years, skips linked-data scans on malformed dates, authorizes makeCurrent before writing, preserves enrollment timezone, and customizes name regex message', function () {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $driftedLinkedYear = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2025-12-15',
        'ends_on' => '2027-03-31',
    ]);
    Section::factory()->for($school)->create(['academic_year_id' => $driftedLinkedYear->id]);

    // Extending ends_on on a linked year whose starts_on drifted by one year keeps tolerance = 1
    $expanded = app(UpdateAcademicYear::class)->handle($admin, $driftedLinkedYear, [
        'name' => '2026-27',
        'starts_on' => '2025-12-15',
        'ends_on' => '2027-04-30',
        'status' => AcademicYearStatus::Open->value,
        'expected_version' => $driftedLinkedYear->versionToken(),
    ]);

    expect($expanded->ends_on->toDateString())->toBe('2027-04-30');

    // Invalid date input fails Laravel validation without querying has_linked_data
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        app(UpdateAcademicYear::class)->handle($admin, $expanded, [
            'name' => '2026-27',
            'starts_on' => 'not-a-date',
            'ends_on' => '2027-04-30',
            'status' => AcademicYearStatus::Open->value,
            'expected_version' => $expanded->versionToken(),
        ]);
        test()->fail('Expected ValidationException was not thrown for invalid starts_on.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('starts_on');
    } finally {
        $invalidDateQueries = DB::getQueryLog();
        DB::disableQueryLog();
    }

    $linkedDataOnInvalidInput = array_filter(
        $invalidDateQueries,
        static fn (array $entry): bool => str_contains($entry['query'], 'has_linked_data'),
    );

    expect($linkedDataOnInvalidInput)->toHaveCount(0);

    // Denying makeCurrent during a combined date edit + Current promotion fails before writing any UPDATE or INSERT
    $policyWithoutMakeCurrent = new class extends AcademicYearPolicy
    {
        public function makeCurrent(User $user, AcademicYear $academicYear): bool
        {
            return false;
        }
    };

    Gate::policy(AcademicYear::class, $policyWithoutMakeCurrent::class);
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        expect(fn () => app(UpdateAcademicYear::class)->handle($admin, $expanded, [
            'name' => '2026-27',
            'starts_on' => '2025-12-15',
            'ends_on' => '2027-05-15',
            'status' => AcademicYearStatus::Current->value,
            'expected_version' => $expanded->versionToken(),
        ]))->toThrow(AuthorizationException::class);
    } finally {
        $makeCurrentQueries = DB::getQueryLog();
        DB::disableQueryLog();
        Gate::policy(AcademicYear::class, AcademicYearPolicy::class);
    }

    $writeQueries = array_filter(
        $makeCurrentQueries,
        static fn (array $entry): bool => preg_match('/^\s*(update|insert)\b/i', $entry['query']) === 1,
    );

    expect($writeQueries)->toHaveCount(0)
        ->and($expanded->fresh()->ends_on->toDateString())->toBe('2027-04-30');

    // resolveEnrollmentDate preserves the caller's timezone
    $kolkataDate = CarbonImmutable::parse('2026-06-15 10:30:00', 'Asia/Kolkata');
    $resolvedDate = $expanded->resolveEnrollmentDate($kolkataDate);

    expect($resolvedDate->toDateString())->toBe('2026-06-15')
        ->and($resolvedDate->getTimezone()->getName())->toBe('Asia/Kolkata');

    // Name format regex uses the custom actionable validation message
    try {
        app(CreateAcademicYear::class)->handle($admin, [
            'name' => '2026-2027',
            'starts_on' => '2026-04-01',
            'ends_on' => '2027-03-31',
            'status' => AcademicYearStatus::Open->value,
        ]);
        test()->fail('Expected ValidationException was not thrown for invalid name format.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['name'][0])->toBe('The academic year name must use the YYYY-YY format (for example, 2026-27).');
    }

    // Creating directly as Current demotes prior current year and inserts with is_current = true in a single write
    $priorCurrent = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $createdCurrent = app(CreateAcademicYear::class)->handle($admin, [
        'name' => '2028-29',
        'starts_on' => '2028-04-01',
        'ends_on' => '2029-03-31',
        'status' => AcademicYearStatus::Current->value,
    ]);
    $createCurrentQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $academicYearUpdates = array_filter(
        $createCurrentQueries,
        static fn (array $entry): bool => preg_match('/^\s*update\s+[`"]?academic_years[`"]?/i', $entry['query']) === 1,
    );

    $createdActivity = Activity::where('log_name', 'academic_year')
        ->where('subject_id', $createdCurrent->id)
        ->where('event', 'created')
        ->first();
    $markedCurrentActivity = Activity::where('log_name', 'academic_year')
        ->where('subject_id', $createdCurrent->id)
        ->where('event', 'academic_year_marked_current')
        ->first();

    expect($createdCurrent->is_current)->toBeTrue()
        ->and($priorCurrent->fresh()->is_current)->toBeFalse()
        ->and($academicYearUpdates)->toHaveCount(1)
        ->and($createdActivity?->attribute_changes?->toArray()['attributes']['is_current'] ?? null)->toBeTrue()
        ->and($markedCurrentActivity?->properties?->get('previous_academic_year_id'))->toBe($priorCurrent->id);

    // Clearing dates on a closed year fails closed-immutability before missing-date validation
    $closedYear = AcademicYear::factory()->for($school)->closed()->create([
        'name' => '2024-25',
        'starts_on' => '2024-04-01',
        'ends_on' => '2025-03-31',
    ]);
    $closedYear->setRawAttributes([
        ...$closedYear->getAttributes(),
        'starts_on' => '',
    ]);

    expect(fn () => $closedYear->save())
        ->toThrow(LogicException::class, 'A closed academic year cannot be modified.');
});

it('enforces non-blank name in saving while preserving closed immutability and orders newest first via scopeOrdered', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $blankNameYear = new AcademicYear([
        'name' => '   ',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    expect(fn () => $blankNameYear->save())
        ->toThrow(InvalidArgumentException::class, 'An academic year name is required.');

    $closedYear = AcademicYear::factory()->for($school)->closed()->create([
        'name' => '2024-25',
        'starts_on' => '2024-04-01',
        'ends_on' => '2025-03-31',
    ]);
    $closedYear->setRawAttributes([
        ...$closedYear->getAttributes(),
        'name' => '',
    ]);

    expect(fn () => $closedYear->save())
        ->toThrow(LogicException::class, 'A closed academic year cannot be modified.');

    $olderYear = AcademicYear::factory()->for($school)->create([
        'name' => '2023-24',
        'starts_on' => '2023-04-01',
        'ends_on' => '2024-03-31',
    ]);
    $newerYear = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    expect(AcademicYear::ordered()->pluck('id')->all())
        ->toBe([$newerYear->id, $closedYear->id, $olderYear->id]);
});

it('keeps tolerance 1 on drifted linked years when ends_on is invalid and supports omitted partial update keys cleanly', function () {
    $school = School::factory()->create();
    $admin = createAcademicYearActionActor($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $driftedYear = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2025-12-15',
        'ends_on' => '2027-03-31',
    ]);
    Section::factory()->for($school)->create(['academic_year_id' => $driftedYear->id]);

    // Invalid ends_on with valid drifted starts_on does not trigger a spurious name error
    try {
        app(UpdateAcademicYear::class)->handle($admin, $driftedYear, [
            'name' => '2026-27',
            'starts_on' => '2025-12-15',
            'ends_on' => 'not-a-date',
            'status' => AcademicYearStatus::Open->value,
            'expected_version' => $driftedYear->versionToken(),
        ]);
        test()->fail('Expected ValidationException was not thrown for invalid ends_on.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('ends_on')
            ->and($exception->errors())->not->toHaveKey('name');
    }

    // Omitting unchanged keys preserves existing name, starts_on, and status
    $freshDrifted = $driftedYear->fresh();
    $partiallyUpdated = app(UpdateAcademicYear::class)->handle($admin, $freshDrifted, [
        'ends_on' => '2027-05-31',
        'expected_version' => $freshDrifted->versionToken(),
    ]);

    expect($partiallyUpdated->name)->toBe('2026-27')
        ->and($partiallyUpdated->starts_on->toDateString())->toBe('2025-12-15')
        ->and($partiallyUpdated->ends_on->toDateString())->toBe('2027-05-31')
        ->and($partiallyUpdated->status())->toBe(AcademicYearStatus::Open);

    // Explicit blank ends_on still fails required validation
    try {
        app(UpdateAcademicYear::class)->handle($admin, $partiallyUpdated, [
            'ends_on' => '',
            'expected_version' => $partiallyUpdated->versionToken(),
        ]);
        test()->fail('Expected ValidationException was not thrown for blank ends_on.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('ends_on');
    }
});

it('enforces AcademicYearPolicy manageAny and denies delete, and customizes required and max messages', function () {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $owner = createAcademicYearActionActor($schoolA, SchoolRole::Owner);
    $teacher = createAcademicYearActionActor($schoolA, SchoolRole::Teacher);
    $parent = createAcademicYearActionActor($schoolA, SchoolRole::Parent);

    CurrentSchool::set($schoolA);
    $yearA = AcademicYear::factory()->for($schoolA)->create(['name' => '2026-27']);

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->create(['name' => '2026-27']);

    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);

    expect($owner->can('manageAny', AcademicYear::class))->toBeTrue()
        ->and($teacher->can('manageAny', AcademicYear::class))->toBeFalse()
        ->and($parent->can('manageAny', AcademicYear::class))->toBeFalse()
        ->and($owner->can('update', $yearA))->toBeTrue()
        ->and($owner->can('update', $yearB))->toBeFalse()
        ->and($owner->can('delete', $yearA))->toBeFalse();

    try {
        app(CreateAcademicYear::class)->handle($owner, [
            'name' => '',
            'starts_on' => '',
            'ends_on' => '',
            'status' => AcademicYearStatus::Open->value,
        ]);
        test()->fail('Expected ValidationException for missing required academic year fields.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['name'][0] ?? null)->toBe('The academic year name is required.')
            ->and($exception->errors()['starts_on'][0] ?? null)->toBe('The start date is required.')
            ->and($exception->errors()['ends_on'][0] ?? null)->toBe('The end date is required.');
    }

    try {
        app(CreateAcademicYear::class)->handle($owner, [
            'name' => str_repeat('2', 21),
            'starts_on' => '2026-04-01',
            'ends_on' => '2027-03-31',
            'status' => AcademicYearStatus::Open->value,
        ]);
        test()->fail('Expected ValidationException for over-length academic year name.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['name'][0] ?? null)->toBe('The academic year name may not exceed 20 characters.');
    }
});
