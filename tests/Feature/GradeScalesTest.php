<?php

use App\Actions\GradeScales\AddStandardGradeScale;
use App\Actions\GradeScales\CreateGradeScale;
use App\Actions\GradeScales\DeleteGradeScale;
use App\Actions\GradeScales\MakeGradeScaleDefault;
use App\Actions\GradeScales\UpdateGradeScale;
use App\Enums\SchoolRole;
use App\Livewire\Exams\GradeScaleFormModal;
use App\Livewire\Exams\GradeScales;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\GradeScale;
use App\Models\GradeScaleBand;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\StaffProfile;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/**
 * Create a user with an active membership in the school and the given role.
 */
function createGradeScaleMember(School $school, SchoolRole $role): User
{
    $user = User::factory()->create();
    $membership = Membership::factory()->active()->for($user)->for($school)->create();

    if ($role->isStaff()) {
        StaffProfile::factory()->active()->for($school)->for($membership)->create();
    }

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    setPermissionsTeamId(null);

    return $user;
}

/**
 * Sign in and enter the school's tenant and permission context.
 */
function actInSchoolForGradeScales(User $user, School $school): void
{
    test()->actingAs($user);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
}

/**
 * Build three valid bands: A from 75%, B from 50%, and C from 0%.
 *
 * @return list<array{grade: string, min_percent: string}>
 */
function threeGradeBands(): array
{
    return [
        ['grade' => 'A', 'min_percent' => '75'],
        ['grade' => 'B', 'min_percent' => '50'],
        ['grade' => 'C', 'min_percent' => '0'],
    ];
}

/**
 * Get a scale's bands as grade => lowest percentage, highest first.
 *
 * @return array<string, string>
 */
function gradeScaleBandMap(GradeScale $scale): array
{
    return GradeScaleBand::query()
        ->where('grade_scale_id', $scale->id)
        ->orderByDesc('min_percent')
        ->pluck('min_percent', 'grade')
        ->all();
}

test('only exam managers can open grade scales or change them', function () {
    $school = School::factory()->active()->create();
    $owner = createGradeScaleMember($school, SchoolRole::Owner);
    $teacher = createGradeScaleMember($school, SchoolRole::Teacher);
    $accountant = createGradeScaleMember($school, SchoolRole::Accountant);

    actInSchoolForGradeScales($teacher, $school);
    Livewire::test(GradeScales::class)->assertForbidden();
    expect(fn () => app(CreateGradeScale::class)->handle($teacher, ['name' => 'Primary', 'bands' => threeGradeBands()]))
        ->toThrow(AuthorizationException::class);

    actInSchoolForGradeScales($accountant, $school);
    Livewire::test(GradeScales::class)->assertForbidden();

    actInSchoolForGradeScales($owner, $school);
    Livewire::test(GradeScales::class)
        ->assertOk()
        ->assertSee('No grade scales yet');
});

test('a scale must cover every percentage with unique grades', function (array $bands, string $errorKey) {
    $school = School::factory()->active()->create();
    $owner = createGradeScaleMember($school, SchoolRole::Owner);
    actInSchoolForGradeScales($owner, $school);

    try {
        app(CreateGradeScale::class)->handle($owner, ['name' => 'Primary', 'bands' => $bands]);
        $this->fail('The scale should have been rejected.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($errorKey);
    }

    expect(GradeScale::query()->count())->toBe(0);
})->with([
    'no grade starts at 0%' => [[['grade' => 'A', 'min_percent' => '60'], ['grade' => 'B', 'min_percent' => '30']], 'bands'],
    'one grade only' => [[['grade' => 'A', 'min_percent' => '0']], 'bands'],
    'repeated grade' => [[['grade' => 'A', 'min_percent' => '50'], ['grade' => 'a', 'min_percent' => '0']], 'bands.1.grade'],
    'repeated percentage' => [[['grade' => 'A', 'min_percent' => '0'], ['grade' => 'B', 'min_percent' => '0.00']], 'bands.1.min_percent'],
    'percentage above 100' => [[['grade' => 'A', 'min_percent' => '101'], ['grade' => 'B', 'min_percent' => '0']], 'bands.0.min_percent'],
    'three decimal places' => [[['grade' => 'A', 'min_percent' => '50.125'], ['grade' => 'B', 'min_percent' => '0']], 'bands.0.min_percent'],
    'grade with a space' => [[['grade' => 'A 1', 'min_percent' => '50'], ['grade' => 'B', 'min_percent' => '0']], 'bands.0.grade'],
]);

test('the first scale becomes the default and later scales do not', function () {
    $school = School::factory()->active()->create();
    $owner = createGradeScaleMember($school, SchoolRole::Owner);
    actInSchoolForGradeScales($owner, $school);
    $action = app(CreateGradeScale::class);

    $first = $action->handle($owner, ['name' => '  Primary  ', 'bands' => threeGradeBands()]);
    $second = $action->handle($owner, ['name' => 'Senior', 'bands' => threeGradeBands()]);

    expect($first->name)->toBe('Primary')
        ->and($first->is_default)->toBeTrue()
        ->and($second->is_default)->toBeFalse()
        ->and(gradeScaleBandMap($first))->toBe(['A' => '75.00', 'B' => '50.00', 'C' => '0.00']);

    $createdLog = Activity::query()->where('subject_id', $first->id)->sole();

    expect($createdLog->event)->toBe('created')
        ->and($createdLog->causer_id)->toBe($owner->id)
        ->and($createdLog->properties?->get('bands'))->toBe([
            ['grade' => 'A', 'min_percent' => '75.00'],
            ['grade' => 'B', 'min_percent' => '50.00'],
            ['grade' => 'C', 'min_percent' => '0.00'],
        ]);

    expect(fn () => $action->handle($owner, ['name' => 'primary', 'bands' => threeGradeBands()]))
        ->toThrow(ValidationException::class, 'Another grade scale already has this name.');
});

test('changing grades is logged and refused once a locked exam or a closed year uses the scale', function () {
    $school = School::factory()->active()->create();
    $owner = createGradeScaleMember($school, SchoolRole::Owner);
    actInSchoolForGradeScales($owner, $school);
    $action = app(UpdateGradeScale::class);

    $scale = app(CreateGradeScale::class)->handle($owner, ['name' => 'Primary', 'bands' => threeGradeBands()]);
    $newBands = [['grade' => 'A+', 'min_percent' => '90'], ...threeGradeBands()];

    $updated = $action->handle($owner, $scale, ['name' => 'Primary scale', 'bands' => $newBands, 'expected_version' => $scale->load('bands')->versionToken()]);

    expect($updated->name)->toBe('Primary scale')
        ->and(gradeScaleBandMap($updated))->toBe(['A+' => '90.00', 'A' => '75.00', 'B' => '50.00', 'C' => '0.00']);

    $bandsLog = Activity::query()->where('subject_id', $scale->id)->where('event', 'grade_scale_bands_changed')->sole();
    expect($bandsLog->properties?->get('old_bands'))->toHaveCount(3)
        ->and($bandsLog->properties?->get('new_bands'))->toHaveCount(4);

    $year = AcademicYear::factory()->for($school)->current()->create();
    $exam = Exam::factory()->forYear($year)->locked($owner)->create();
    ExamClass::factory()->forExamAndClass($exam, SchoolClass::factory()->for($school)->create())->create(['grade_scale_id' => $scale->id]);

    $updated->load('bands');

    expect(fn () => $action->handle($owner, $updated, ['name' => 'Primary scale', 'bands' => threeGradeBands(), 'expected_version' => $updated->versionToken()]))
        ->toThrow(ValidationException::class, 'These grades are used by a locked exam or a closed year');

    $renamed = $action->handle($owner, $updated, ['name' => 'Junior', 'bands' => $newBands, 'expected_version' => $updated->versionToken()]);
    expect($renamed->name)->toBe('Junior');

    $exam->forceFill(['locked_at' => null, 'locked_by' => null])->save();
    $year->forceFill(['is_current' => false, 'closed_at' => now()])->save();
    $renamed->load('bands');

    expect(fn () => $action->handle($owner, $renamed, ['name' => 'Junior', 'bands' => threeGradeBands(), 'expected_version' => $renamed->versionToken()]))
        ->toThrow(ValidationException::class, 'These grades are used by a locked exam or a closed year');
});

test('a scale changed in another session cannot be saved over', function () {
    $school = School::factory()->active()->create();
    $owner = createGradeScaleMember($school, SchoolRole::Owner);
    actInSchoolForGradeScales($owner, $school);

    $scale = app(CreateGradeScale::class)->handle($owner, ['name' => 'Primary', 'bands' => threeGradeBands()]);
    $staleVersion = $scale->load('bands')->versionToken();

    app(UpdateGradeScale::class)->handle($owner, $scale, ['name' => 'Primary', 'bands' => [...threeGradeBands(), ['grade' => 'D', 'min_percent' => '25']], 'expected_version' => $staleVersion]);

    expect(fn () => app(UpdateGradeScale::class)->handle($owner, $scale, ['name' => 'Other', 'bands' => threeGradeBands(), 'expected_version' => $staleVersion]))
        ->toThrow(ValidationException::class, 'This grade scale was changed in another session.');
});

test('the default scale and scales used by an exam cannot be deleted', function () {
    $school = School::factory()->active()->create();
    $owner = createGradeScaleMember($school, SchoolRole::Owner);
    actInSchoolForGradeScales($owner, $school);
    $action = app(DeleteGradeScale::class);

    $default = GradeScale::factory()->for($school)->standard()->create();
    $used = GradeScale::factory()->for($school)->withStandardBands()->create();
    $unused = GradeScale::factory()->for($school)->withStandardBands()->create();
    $year = AcademicYear::factory()->for($school)->current()->create();
    $exam = Exam::factory()->forYear($year)->create();
    ExamClass::factory()->forExamAndClass($exam, SchoolClass::factory()->for($school)->create())->create(['grade_scale_id' => $used->id]);

    expect(fn () => $action->handle($owner, $default, $default->load('bands')->versionToken()))
        ->toThrow(ValidationException::class, 'The default scale cannot be deleted.')
        ->and(fn () => $action->handle($owner, $used, $used->load('bands')->versionToken()))
        ->toThrow(ValidationException::class, 'This scale is used by an exam');

    $action->handle($owner, $unused, $unused->load('bands')->versionToken());

    expect(GradeScale::query()->whereKey($unused->id)->exists())->toBeFalse()
        ->and(GradeScaleBand::query()->where('grade_scale_id', $unused->id)->count())->toBe(0);
});

test('making a scale the default moves the default flag', function () {
    $school = School::factory()->active()->create();
    $owner = createGradeScaleMember($school, SchoolRole::Owner);
    actInSchoolForGradeScales($owner, $school);

    $oldDefault = GradeScale::factory()->for($school)->standard()->create();
    $newDefault = GradeScale::factory()->for($school)->withStandardBands()->create();

    app(MakeGradeScaleDefault::class)->handle($owner, $newDefault);

    expect($oldDefault->refresh()->is_default)->toBeFalse()
        ->and($newDefault->refresh()->is_default)->toBeTrue();
});

test('the CBSE scale can be added once and becomes the default of a school without one', function () {
    $school = School::factory()->active()->create();
    $owner = createGradeScaleMember($school, SchoolRole::Owner);
    actInSchoolForGradeScales($owner, $school);

    $scale = app(AddStandardGradeScale::class)->handle($owner);

    expect($scale->name)->toBe('CBSE')
        ->and($scale->is_default)->toBeTrue()
        ->and(gradeScaleBandMap($scale))->toBe([
            'A1' => '91.00', 'A2' => '81.00', 'B1' => '71.00', 'B2' => '61.00',
            'C1' => '51.00', 'C2' => '41.00', 'D' => '33.00', 'E' => '0.00',
        ]);

    expect(fn () => app(AddStandardGradeScale::class)->handle($owner))
        ->toThrow(ValidationException::class, 'Another grade scale already has this name.');
});

test('a percentage earns the grade of the highest band it reaches', function (float $percent, string $grade) {
    $school = School::factory()->active()->create();
    CurrentSchool::set($school);

    $scale = GradeScale::factory()->for($school)->standard()->create()->load('bands');

    expect($scale->gradeFor($percent))->toBe($grade);
})->with([
    'full marks' => [100.0, 'A1'],
    'lowest A1' => [91.0, 'A1'],
    'just below A1' => [90.99, 'A2'],
    'lowest pass' => [33.0, 'D'],
    'just below pass' => [32.99, 'E'],
    'zero' => [0.0, 'E'],
]);

test('managers add, edit, make default, and delete scales from the grade scales tab', function () {
    $school = School::factory()->active()->create();
    $owner = createGradeScaleMember($school, SchoolRole::Owner);
    actInSchoolForGradeScales($owner, $school);

    Livewire::test(GradeScales::class)
        ->call('addStandardScale')
        ->assertSee('CBSE')
        ->assertSee('91% and above');

    Livewire::test(GradeScaleFormModal::class)
        ->call('openCreateModal')
        ->set('name', 'Primary')
        ->set('bands', [['grade' => 'A', 'min_percent' => '60'], ['grade' => 'A', 'min_percent' => '30'], ['grade' => 'B', 'min_percent' => '0']])
        ->call('save')
        ->assertHasErrors(['bands.1.grade'])
        ->set('bands', threeGradeBands())
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(GradeScaleFormModal::CHANGED_EVENT)
        ->assertSet('showFormModal', false);

    $primary = GradeScale::query()->where('name', 'Primary')->sole();

    Livewire::test(GradeScaleFormModal::class)
        ->call('openEditModal', $primary->id)
        ->assertSet('bands', threeGradeBands())
        ->call('addBand')
        ->set('bands.2', ['grade' => 'C', 'min_percent' => '25'])
        ->set('bands.3', ['grade' => 'D', 'min_percent' => '0'])
        ->call('save')
        ->assertHasNoErrors();

    expect(gradeScaleBandMap($primary))->toBe(['A' => '75.00', 'B' => '50.00', 'C' => '25.00', 'D' => '0.00']);

    $tab = Livewire::test(GradeScales::class)
        ->call('makeDefault', $primary->id);

    expect($primary->refresh()->is_default)->toBeTrue();

    $cbse = GradeScale::query()->where('name', 'CBSE')->sole();

    $tab->call('confirmDelete', $cbse->id)
        ->assertSet('showDeleteModal', true)
        ->call('delete')
        ->assertSet('showDeleteModal', false);

    expect(GradeScale::query()->whereKey($cbse->id)->exists())->toBeFalse();
});

test('the grade scales tab rejects tampered or another school\'s scales without changing anything', function () {
    $school = School::factory()->active()->create();
    $owner = createGradeScaleMember($school, SchoolRole::Owner);
    $otherScale = GradeScale::factory()->for(School::factory()->active()->create())->withStandardBands()->create(['is_default' => false]);
    actInSchoolForGradeScales($owner, $school);
    $default = GradeScale::factory()->for($school)->standard()->create();

    foreach (['not-a-ulid', ['array'], null] as $tamperedId) {
        Livewire::test(GradeScales::class)->call('makeDefault', $tamperedId)->assertNotFound();
        Livewire::test(GradeScales::class)->call('confirmDelete', $tamperedId)->assertNotFound();
    }

    Livewire::test(GradeScales::class)->call('confirmDelete', $otherScale->id)->assertNotFound();

    Livewire::test(GradeScales::class)
        ->call('makeDefault', $otherScale->id)
        ->set('showDeleteModal', true)
        ->assertSet('showDeleteModal', false)
        ->call('delete')
        ->assertSet('showDeleteModal', false);

    expect($default->refresh()->is_default)->toBeTrue()
        ->and($otherScale->refresh()->is_default)->toBeFalse()
        ->and(GradeScale::query()->withoutGlobalScopes()->whereKey($otherScale->id)->exists())->toBeTrue();
});
