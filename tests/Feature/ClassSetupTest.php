<?php

use App\Actions\Classes\ReorderSchoolClasses;
use App\Enums\SchoolClassStatus;
use App\Enums\SchoolRole;
use App\Livewire\Setup\Classes;
use App\Models\Activity;
use App\Models\ClassSubject;
use App\Models\FeeStructureLine;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/**
 * Create a user with an active membership and the given school role inside the school.
 */
function setupUserWithClassRole(School $school, SchoolRole $role, ?User $existingUser = null): User
{
    test()->seed(PermissionSeeder::class);

    $user = $existingUser ?? User::factory()->create();

    Membership::factory()->active()->for($user)->for($school)->create();

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    setPermissionsTeamId(null);

    return $user;
}

/**
 * Enter a school's authorization context for class component testing.
 */
function actInSchoolForClasses(User $user, School $school): void
{
    test()->actingAs($user);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
}

/**
 * Extract the decoded Livewire snapshot for the embedded Classes child component.
 *
 * @return array<string, mixed>
 */
function classSnapshotFromHtml(string $html): array
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

    foreach ($matches[1] as $encoded) {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5), true);

        if (($decoded['memo']['name'] ?? null) === 'setup.classes') {
            return $decoded;
        }
    }

    test()->fail('Classes Livewire snapshot not found in response.');
}

it('redirects guests to login when visiting the classes setup page', function () {
    $school = School::factory()->active()->create();

    $this->get(route('setup.academic-setup', ['school' => $school->id, 'tab' => 'classes']))
        ->assertRedirect(route('login'));
});

it('returns 404 when a non-member visits the classes setup page', function () {
    $this->seed(PermissionSeeder::class);

    $school = School::factory()->active()->create();
    $outsider = User::factory()->create();

    $this->actingAs($outsider)
        ->get(route('setup.academic-setup', ['school' => $school->id, 'tab' => 'classes']))
        ->assertNotFound();
});

it('forbids Parent and Student roles from opening the classes setup page', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithClassRole($school, $role);

    $this->actingAs($user)
        ->get(route('setup.academic-setup', ['school' => $school->id, 'tab' => 'classes']))
        ->assertForbidden();
})->with([
    'Parent' => [SchoolRole::Parent],
    'Student' => [SchoolRole::Student],
]);

it('allows Teacher and Accountant to view classes without management controls', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithClassRole($school, $role);

    CurrentSchool::set($school);
    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 5',
        'short_name' => '5',
        'sort_order' => 8,
    ]);
    CurrentSchool::forget();

    $this->actingAs($user)
        ->get(route('setup.academic-setup', ['school' => $school->id, 'tab' => 'classes']))
        ->assertOk()
        ->assertSeeLivewire(Classes::class)
        ->assertSee('Class 5')
        ->assertSee('Active')
        ->assertDontSee('data-test="add-class-button"', false)
        ->assertDontSee('data-test="edit-class-'.$schoolClass->id.'"', false);
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
]);

it('forbids Teacher and Accountant from mutating classes through Livewire actions', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithClassRole($school, $role);

    CurrentSchool::set($school);
    $activeClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 1',
        'short_name' => '1',
        'sort_order' => 1,
    ]);
    $inactiveClass = SchoolClass::factory()->for($school)->inactive()->create([
        'name' => 'Old Class',
        'short_name' => 'Old',
        'sort_order' => 2,
    ]);

    actInSchoolForClasses($user, $school);

    $originalOrder = SchoolClass::ordered()->pluck('id')->all();

    Livewire::test(Classes::class)
        ->call('openCreateModal')
        ->assertForbidden();

    Livewire::test(Classes::class)
        ->call('openEditModal', $activeClass->id)
        ->assertForbidden();

    Livewire::test(Classes::class)
        ->set('form.name', 'Class 9')
        ->set('form.status', SchoolClassStatus::Inactive->value)
        ->call('save')
        ->assertForbidden();

    Livewire::test(Classes::class)
        ->call('reorder', $inactiveClass->id, 0)
        ->assertForbidden();

    expect($activeClass->fresh()->isInactive())->toBeFalse()
        ->and($inactiveClass->fresh()->isInactive())->toBeTrue()
        ->and(SchoolClass::ordered()->pluck('id')->all())->toBe($originalOrder)
        ->and(SchoolClass::count())->toBe(2);
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
]);

it('allows Owner and Admin to create, edit, and toggle active/inactive class status with audit logs', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithClassRole($school, $role);

    $this->actingAs($user)
        ->get(route('setup.academic-setup', ['school' => $school->id, 'tab' => 'classes']))
        ->assertOk()
        ->assertSeeLivewire(Classes::class)
        ->assertSee('No class found')
        ->assertSee('data-test="add-class-button"', false)
        ->assertDontSee('archive-grade')
        ->assertDontSee('restore-grade');

    actInSchoolForClasses($user, $school);

    // Create custom class with blank short_name -> status select and sort_order omitted on create, stored as null & Active by default
    $createComponent = Livewire::test(Classes::class)
        ->call('openCreateModal')
        ->assertSet('showFormModal', true)
        ->assertSet('form.status', SchoolClassStatus::Active->value)
        ->assertDontSeeHtml('wire:model="form.sort_order"')
        ->assertDontSeeHtml('wire:model="sort_order"')
        ->assertDontSee('Sort order')
        ->assertDontSeeHtml('data-test="class-status-select"')
        ->assertDontSeeHtml('data-test="inactivate-class-warning"');

    expect($createComponent->get('statusOptions'))->toBe([SchoolClassStatus::Active]);

    $createComponent
        ->set('form.name', 'Playgroup')
        ->set('form.short_name', '')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('editingWasActive', false)
        ->assertSet('editingVersion', null)
        ->assertSet('form.name', '')
        ->assertSet('form.short_name', '')
        ->assertSet('form.status', SchoolClassStatus::Active->value);

    $customClass = SchoolClass::where('name', 'Playgroup')->first();
    expect($customClass)->not->toBeNull()
        ->and($customClass->short_name)->toBeNull()
        ->and($customClass->sort_order)->toBe(1)
        ->and($customClass->isActive())->toBeTrue();

    // Edit active class -> status select shown, sort_order omitted, warning shown live only when switching Active -> Inactive
    $editComponent = Livewire::test(Classes::class)
        ->call('openEditModal', $customClass->id)
        ->assertSet('editingId', $customClass->id)
        ->assertSet('editingWasActive', true)
        ->assertSet('form.status', SchoolClassStatus::Active->value)
        ->assertSet('willInactivateClass', false)
        ->assertDontSeeHtml('wire:model="form.sort_order"')
        ->assertDontSee('Sort order')
        ->assertSeeHtml('data-test="class-status-select"')
        ->assertDontSeeHtml('data-test="inactivate-class-warning"');

    expect($editComponent->get('statusOptions'))->toBe(SchoolClassStatus::cases());

    $editComponent
        ->set('form.name', 'Pre-Nursery')
        ->set('form.short_name', 'Pre')
        ->set('form.status', SchoolClassStatus::Inactive->value)
        ->assertSet('willInactivateClass', true)
        ->assertSeeHtml('data-test="inactivate-class-warning"')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editingId', null);

    expect($customClass->fresh()->name)->toBe('Pre-Nursery')
        ->and($customClass->fresh()->short_name)->toBe('Pre')
        ->and($customClass->fresh()->sort_order)->toBe(1)
        ->and($customClass->fresh()->isInactive())->toBeTrue();

    // Edit already-inactive class -> no inactivation warning shown and re-activation works cleanly
    Livewire::test(Classes::class)
        ->call('openEditModal', $customClass->id)
        ->assertSet('editingWasActive', false)
        ->assertSet('form.status', SchoolClassStatus::Inactive->value)
        ->assertSet('willInactivateClass', false)
        ->assertDontSeeHtml('data-test="inactivate-class-warning"')
        ->set('form.status', SchoolClassStatus::Active->value)
        ->call('save')
        ->assertHasNoErrors();

    expect($customClass->fresh()->isActive())->toBeTrue();

    $events = Activity::where('log_name', 'school_class')
        ->where('subject_id', $customClass->id)
        ->orderBy('id')
        ->pluck('event')
        ->all();

    expect($events)->toBe([
        'created',
        'updated',
        'school_class_inactivated',
        'school_class_activated',
    ]);

    $editAudit = Activity::where('log_name', 'school_class')
        ->where('subject_id', $customClass->id)
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($editAudit)->not->toBeNull()
        ->and($editAudit->school_id)->toBe($school->id)
        ->and($editAudit->causer_id)->toBe($user->id)
        ->and(array_keys($editAudit->attribute_changes?->toArray()['attributes'] ?? []))->toContain('name', 'status');
})->with([
    'Owner' => [SchoolRole::Owner],
    'Admin' => [SchoolRole::Admin],
]);

it('blocks IDOR attempts against another schools class in Livewire and over HTTP', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $ownerA = setupUserWithClassRole($schoolA, SchoolRole::Owner);

    CurrentSchool::set($schoolB);
    $classB = SchoolClass::factory()->for($schoolB)->create([
        'name' => 'Class 1',
        'sort_order' => 1,
    ]);

    actInSchoolForClasses($ownerA, $schoolA);

    Livewire::test(Classes::class)
        ->call('openEditModal', $classB->id)
        ->assertNotFound();

    $pageResponse = $this->actingAs($ownerA)
        ->get(route('setup.academic-setup', ['school' => $schoolA->id, 'tab' => 'classes']))
        ->assertOk();

    $snapshot = classSnapshotFromHtml($pageResponse->getContent());

    $this->actingAs($ownerA)
        ->withHeader('X-Livewire', 'true')
        ->postJson(route('default-livewire.update'), [
            '_token' => csrf_token(),
            'components' => [
                [
                    'snapshot' => json_encode($snapshot),
                    'updates' => [],
                    'calls' => [
                        ['path' => '', 'method' => 'openEditModal', 'params' => [$classB->id]],
                    ],
                ],
            ],
        ])
        ->assertNotFound();

    expect(CurrentSchool::id())->toBeNull()
        ->and(getPermissionsTeamId())->toBeNull();

    CurrentSchool::set($schoolB);
    expect($classB->fresh()->isActive())->toBeTrue();
});

it('locks server-owned modal properties on classes against client-side tampering', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 1',
        'sort_order' => 1,
    ]);

    actInSchoolForClasses($owner, $school);

    expect(fn () => Livewire::test(Classes::class)->set('editingId', $schoolClass->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(Classes::class)->set('isNameLocked', true))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(Classes::class)->set('editingOriginalName', $schoolClass->name))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(Classes::class)->set('editingWasActive', false))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(Classes::class)->set('editingVersion', 'tampered-version'))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('validates class name, short name, sort order, status, and uniqueness inside the Livewire form', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $owner = setupUserWithClassRole($schoolA, SchoolRole::Owner);

    CurrentSchool::set($schoolA);
    SchoolClass::factory()->for($schoolA)->create([
        'name' => 'Class 1',
        'sort_order' => 1,
    ]);

    CurrentSchool::set($schoolB);
    SchoolClass::factory()->for($schoolB)->create([
        'name' => 'Class 2',
        'sort_order' => 2,
    ]);

    actInSchoolForClasses($owner, $schoolA);

    Livewire::test(Classes::class)
        ->set('form.name', '')
        ->call('save')
        ->assertHasErrors(['form.name']);

    $class1 = SchoolClass::where('name', 'Class 1')->firstOrFail();

    Livewire::test(Classes::class)
        ->call('openEditModal', $class1->id)
        ->set('form.status', 'invalid-status')
        ->call('save')
        ->assertHasErrors(['form.status']);

    Livewire::test(Classes::class)
        ->set('form.name', 'Class 1')
        ->call('save')
        ->assertHasErrors(['form.name']);

    Livewire::test(Classes::class)
        ->set('form.name', 'Class 10')
        ->set('form.short_name', 'TooLongShort')
        ->call('save')
        ->assertHasErrors(['form.short_name']);

    // Name used in School B is allowed in School A and create always enforces Active even if client tampers status
    Livewire::test(Classes::class)
        ->set('form.name', 'Class 2')
        ->set('form.short_name', '2')
        ->set('form.status', SchoolClassStatus::Inactive->value)
        ->call('save')
        ->assertHasNoErrors();

    $createdInSchoolA = SchoolClass::where('name', 'Class 2')->first();

    expect($createdInSchoolA)->not->toBeNull()
        ->and($createdInSchoolA->isActive())->toBeTrue()
        ->and($createdInSchoolA->sort_order)->toBe(2);
});

it('resets class form fields and validation errors when resetting the modal form', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 1',
        'short_name' => '1',
        'sort_order' => 1,
    ]);

    actInSchoolForClasses($owner, $school);

    Livewire::test(Classes::class)
        ->call('openEditModal', $schoolClass->id)
        ->set('form.status', 'invalid-status')
        ->call('save')
        ->assertHasErrors(['form.status'])
        ->call('resetForm')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('editingVersion', null)
        ->assertSet('form.name', '')
        ->assertSet('form.short_name', '')
        ->assertSet('form.status', SchoolClassStatus::Active->value);

    $view = file_get_contents(resource_path('views/livewire/setup/classes.blade.php'));

    expect($view)->toBeString()
        ->and($view)->toContain('<flux:modal.close>')
        ->and($view)->toContain('data-test="empty-classes-row"')
        ->and($view)->toContain('wire:model.live="form.status"')
        ->and($view)->toContain('willInactivateClass')
        ->and($view)->toContain(':readonly="$isNameLocked"')
        ->and($view)->toContain('data-test="class-status-select"')
        ->and($view)->toContain('wire:sort')
        ->and($view)->toContain('wire:sort:item')
        ->and($view)->toContain('wire:sort:handle')
        ->and($view)->toContain('wire:sort:ignore')
        ->and($view)->toContain('grip-vertical')
        ->and($view)->not->toContain('wire:model="form.sort_order"')
        ->and($view)->not->toContain('wire:model="sort_order"')
        ->and($view)->not->toContain('wire:click="cancel"');
});

it('escapes class names rendered on the setup page', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    SchoolClass::factory()->for($school)->create([
        'name' => '<script>alert(1)</script>',
        'sort_order' => 1,
    ]);
    CurrentSchool::forget();

    $content = $this->actingAs($owner)
        ->get(route('setup.academic-setup', ['school' => $school->id, 'tab' => 'classes']))
        ->assertOk()
        ->getContent();

    expect(Route::has('setup.classes'))->toBeFalse()
        ->and(Route::has('setup.grades'))->toBeFalse()
        ->and($content)
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('<script>alert(1)</script>');
});

it('renders drag-and-drop sorting directives only for managers and omits them for view-only staff', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);
    $teacher = setupUserWithClassRole($school, SchoolRole::Teacher);

    CurrentSchool::set($school);
    $first = SchoolClass::factory()->for($school)->create(['name' => 'Nursery', 'sort_order' => 1]);
    $second = SchoolClass::factory()->for($school)->create(['name' => 'LKG', 'sort_order' => 2]);

    actInSchoolForClasses($owner, $school);

    Livewire::test(Classes::class)
        ->assertSeeHtml('wire:sort="reorder"')
        ->assertSeeHtml("wire:sort:item=\"{$first->id}\"")
        ->assertSeeHtml("wire:sort:item=\"{$second->id}\"")
        ->assertSeeHtml('wire:sort:handle')
        ->assertSeeHtml("data-test=\"drag-class-{$first->id}\"")
        ->assertDontSeeHtml('wire:model="sort_order"');

    actInSchoolForClasses($teacher, $school);

    Livewire::test(Classes::class)
        ->assertDontSeeHtml('wire:sort="reorder"')
        ->assertDontSeeHtml('wire:sort:item')
        ->assertDontSeeHtml('wire:sort:handle')
        ->assertDontSeeHtml("data-test=\"drag-class-{$first->id}\"");
});

it('auto-assigns sequential sort_order on create and preserves sort_order on edit', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $classA = SchoolClass::factory()->for($school)->create(['name' => 'Nursery', 'sort_order' => 2]);
    SchoolClass::factory()->for($school)->create(['name' => 'LKG', 'sort_order' => 5]);

    actInSchoolForClasses($owner, $school);

    Livewire::test(Classes::class)
        ->set('form.name', 'UKG')
        ->set('form.short_name', 'UKG')
        ->call('save')
        ->assertHasNoErrors();

    $created = SchoolClass::where('name', 'UKG')->first();

    expect($created)->not->toBeNull()
        ->and($created->sort_order)->toBe(6);

    Livewire::test(Classes::class)
        ->call('openEditModal', $classA->id)
        ->set('form.name', 'Pre-Nursery')
        ->call('save')
        ->assertHasNoErrors();

    expect($classA->fresh()->name)->toBe('Pre-Nursery')
        ->and($classA->fresh()->sort_order)->toBe(2);
});

it('reorders classes cleanly via Livewire drag-and-drop action without unique constraint conflicts or duplicate audit logs', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $nursery = SchoolClass::factory()->for($school)->create(['name' => 'Nursery', 'sort_order' => 1]);
    $lkg = SchoolClass::factory()->for($school)->create(['name' => 'LKG', 'sort_order' => 2]);
    $ukg = SchoolClass::factory()->for($school)->create(['name' => 'UKG', 'sort_order' => 3]);
    $class1 = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 4]);

    actInSchoolForClasses($owner, $school);

    // Move bottom row to the top (position 0)
    Livewire::test(Classes::class)
        ->call('reorder', $class1->id, 0)
        ->assertHasNoErrors();

    expect(SchoolClass::ordered()->pluck('id')->all())
        ->toBe([$class1->id, $nursery->id, $lkg->id, $ukg->id])
        ->and($class1->fresh()->sort_order)->toBe(1)
        ->and($nursery->fresh()->sort_order)->toBe(2)
        ->and($lkg->fresh()->sort_order)->toBe(3)
        ->and($ukg->fresh()->sort_order)->toBe(4);

    // Move top row down to index 2
    Livewire::test(Classes::class)
        ->call('reorder', $class1->id, 2)
        ->assertHasNoErrors();

    expect(SchoolClass::ordered()->pluck('id')->all())
        ->toBe([$nursery->id, $lkg->id, $class1->id, $ukg->id])
        ->and($nursery->fresh()->sort_order)->toBe(1)
        ->and($lkg->fresh()->sort_order)->toBe(2)
        ->and($class1->fresh()->sort_order)->toBe(3)
        ->and($ukg->fresh()->sort_order)->toBe(4);

    // Activity logs for the moved class record only actual final transitions (4 -> 1 and 1 -> 3), no temporary offset noise
    $class1Updates = Activity::where('log_name', 'school_class')
        ->where('subject_id', $class1->id)
        ->where('event', 'updated')
        ->orderBy('id')
        ->get();

    expect($class1Updates)->toHaveCount(2)
        ->and($class1Updates[0]->attribute_changes?->toArray()['old']['sort_order'] ?? null)->toBe(4)
        ->and($class1Updates[0]->attribute_changes?->toArray()['attributes']['sort_order'] ?? null)->toBe(1)
        ->and($class1Updates[1]->attribute_changes?->toArray()['old']['sort_order'] ?? null)->toBe(1)
        ->and($class1Updates[1]->attribute_changes?->toArray()['attributes']['sort_order'] ?? null)->toBe(3);

    // Dropping on the same index is a no-op with zero extra audit entries
    $auditCountBeforeNoOp = Activity::where('log_name', 'school_class')->count();

    Livewire::test(Classes::class)
        ->call('reorder', $class1->id, 2)
        ->assertHasNoErrors();

    expect(Activity::where('log_name', 'school_class')->count())->toBe($auditCountBeforeNoOp);

    // Out-of-bounds large index clamps safely to the last position
    Livewire::test(Classes::class)
        ->call('reorder', $nursery->id, 999)
        ->assertHasNoErrors();

    expect(SchoolClass::ordered()->pluck('id')->all())
        ->toBe([$lkg->id, $class1->id, $ukg->id, $nursery->id]);

    // Negative or non-numeric positions fail validation without altering order
    Livewire::test(Classes::class)
        ->call('reorder', $lkg->id, -1)
        ->assertHasErrors(['position']);

    Livewire::test(Classes::class)
        ->call('reorder', $lkg->id, 'invalid')
        ->assertHasErrors(['position']);

    expect(SchoolClass::ordered()->pluck('id')->all())
        ->toBe([$lkg->id, $class1->id, $ukg->id, $nursery->id]);
});

it('rejects cross-tenant and invalid class IDs during drag-and-drop reordering', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $ownerA = setupUserWithClassRole($schoolA, SchoolRole::Owner);

    CurrentSchool::set($schoolA);
    $classA1 = SchoolClass::factory()->for($schoolA)->create(['name' => 'Class A1', 'sort_order' => 1]);
    $classA2 = SchoolClass::factory()->for($schoolA)->create(['name' => 'Class A2', 'sort_order' => 2]);

    CurrentSchool::set($schoolB);
    $classB1 = SchoolClass::factory()->for($schoolB)->create(['name' => 'Class B1', 'sort_order' => 1]);

    actInSchoolForClasses($ownerA, $schoolA);

    Livewire::test(Classes::class)
        ->call('reorder', $classB1->id, 0)
        ->assertNotFound();

    Livewire::test(Classes::class)
        ->call('reorder', 'not-a-ulid', 0)
        ->assertNotFound();

    expect($classA1->fresh()->sort_order)->toBe(1)
        ->and($classA2->fresh()->sort_order)->toBe(2)
        ->and($classB1->fresh()->sort_order)->toBe(1);

    expect(fn () => app(ReorderSchoolClasses::class)->handle($ownerA, $classB1, 0))
        ->toThrow(ModelNotFoundException::class);
});

it('displays total, active, and inactive class stat cards above the classes table scoped to the current school', function (SchoolRole $role) {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $user = setupUserWithClassRole($schoolA, $role);

    actInSchoolForClasses($user, $schoolA);

    Livewire::test(Classes::class)
        ->assertSeeHtml('data-test="classes-stats"')
        ->assertSeeHtml('data-test="stat-total-classes"')
        ->assertSeeHtml('data-test="stat-active-classes"')
        ->assertSeeHtml('data-test="stat-inactive-classes"')
        ->assertSee('Total classes')
        ->assertSee('Active classes')
        ->assertSee('Inactive classes')
        ->assertSet('stats.total_count', 0)
        ->assertSet('stats.active_count', 0)
        ->assertSet('stats.inactive_count', 0);

    // Populate School B to ensure foreign school classes never affect current school counts
    CurrentSchool::set($schoolB);
    SchoolClass::factory()->for($schoolB)->create(['name' => 'Foreign Class', 'sort_order' => 1]);

    CurrentSchool::set($schoolA);
    SchoolClass::factory()->for($schoolA)->create(['name' => 'Nursery', 'sort_order' => 1]);
    SchoolClass::factory()->for($schoolA)->create(['name' => 'LKG', 'sort_order' => 2]);
    SchoolClass::factory()->for($schoolA)->inactive()->create(['name' => 'Archived Prep', 'sort_order' => 3]);

    actInSchoolForClasses($user, $schoolA);

    Livewire::test(Classes::class)
        ->assertSet('stats.total_count', 3)
        ->assertSet('stats.active_count', 2)
        ->assertSet('stats.inactive_count', 1)
        ->assertDontSee('Foreign Class');
})->with([
    'Owner' => [SchoolRole::Owner],
    'Teacher' => [SchoolRole::Teacher],
]);

it('recomputes class stat cards live when creating or toggling active and inactive status', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);

    actInSchoolForClasses($owner, $school);

    $component = Livewire::test(Classes::class)
        ->assertSet('stats.total_count', 1)
        ->assertSet('stats.active_count', 1)
        ->assertSet('stats.inactive_count', 0);

    $component
        ->call('openCreateModal')
        ->set('form.name', 'Class 2')
        ->set('form.short_name', '2')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('stats.total_count', 2)
        ->assertSet('stats.active_count', 2)
        ->assertSet('stats.inactive_count', 0);

    $class2 = SchoolClass::where('name', 'Class 2')->firstOrFail();

    $component
        ->call('openEditModal', $class2->id)
        ->set('form.status', SchoolClassStatus::Inactive->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('stats.total_count', 2)
        ->assertSet('stats.active_count', 1)
        ->assertSet('stats.inactive_count', 1);

    $component
        ->call('openEditModal', $class2->id)
        ->set('form.status', SchoolClassStatus::Active->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('stats.total_count', 2)
        ->assertSet('stats.active_count', 2)
        ->assertSet('stats.inactive_count', 0);
});

it('filters classes by search text and status while disabling drag-and-drop reordering until filters are cleared', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithClassRole($school, $role);

    CurrentSchool::set($school);
    $nursery = SchoolClass::factory()->for($school)->create(['name' => 'Nursery', 'short_name' => 'NUR', 'sort_order' => 1]);
    $lkg = SchoolClass::factory()->for($school)->inactive()->create(['name' => 'LKG', 'short_name' => 'KG1', 'sort_order' => 2]);
    $class1 = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'short_name' => '1', 'sort_order' => 3]);

    actInSchoolForClasses($user, $school);

    $component = Livewire::test(Classes::class)
        ->assertSeeHtml('data-test="classes-search"')
        ->assertSeeHtml('data-test="classes-status-filter"')
        ->assertDontSeeHtml('data-test="reset-classes-filters"')
        ->assertSet('hasActiveFilters', false);

    expect($component->get('filteredClasses')->pluck('name')->all())
        ->toBe(['Nursery', 'LKG', 'Class 1']);

    // Search by short_name matches cleanly while school stats remain unchanged
    $component
        ->set('search', ' kg1 ')
        ->assertSet('hasActiveFilters', true)
        ->assertSeeHtml('data-test="reset-classes-filters"')
        ->assertDontSeeHtml('wire:sort="reorder"')
        ->assertDontSeeHtml('wire:sort:handle')
        ->assertSet('stats.total_count', 3)
        ->assertSet('stats.active_count', 2)
        ->assertSet('stats.inactive_count', 1);

    expect($component->get('filteredClasses')->pluck('name')->all())
        ->toBe(['LKG']);

    // Filter by Active status only
    $component
        ->set('search', '')
        ->set('statusFilter', SchoolClassStatus::Active->value)
        ->assertSet('hasActiveFilters', true)
        ->assertSeeHtml('data-test="reset-classes-filters"');

    expect($component->get('filteredClasses')->pluck('name')->all())
        ->toBe(['Nursery', 'Class 1']);

    // Filter by Inactive status only -> Actions column & Edit button remain visible for managers so classes stay toggleable
    $component->set('statusFilter', SchoolClassStatus::Inactive->value);

    expect($component->get('filteredClasses')->pluck('name')->all())
        ->toBe(['LKG'])
        ->and($component->get('canActOnRows'))->toBe($role === SchoolRole::Owner);

    if ($role === SchoolRole::Owner) {
        $component->assertSeeHtml("data-test=\"edit-class-{$lkg->id}\"");
    }

    // Mismatched search + status displays filtered empty state and hides empty Actions column without modifying total stats
    $component
        ->set('search', 'Nursery')
        ->set('statusFilter', SchoolClassStatus::Inactive->value)
        ->assertSet('canActOnRows', false)
        ->assertSee('No class found');

    expect($component->get('filteredClasses'))->toHaveCount(0);

    // Direct reorder attempt while filtered is blocked safely for managers without altering order
    if ($role === SchoolRole::Owner) {
        $component
            ->call('reorder', $class1->id, 0)
            ->assertHasErrors(['position']);

        expect(SchoolClass::ordered()->pluck('id')->all())
            ->toBe([$nursery->id, $lkg->id, $class1->id]);
    }

    // Resetting filters restores full list and hides Reset button (and restores drag sorting for managers)
    $component
        ->call('resetFilters')
        ->assertSet('search', '')
        ->assertSet('statusFilter', '')
        ->assertSet('hasActiveFilters', false)
        ->assertDontSeeHtml('data-test="reset-classes-filters"');

    if ($role === SchoolRole::Owner) {
        $component
            ->assertSeeHtml('wire:sort="reorder"')
            ->assertSeeHtml('wire:sort:handle');
    }

    expect($component->get('filteredClasses')->pluck('name')->all())
        ->toBe(['Nursery', 'LKG', 'Class 1']);

    // Unknown status filter and non-string payloads fall back cleanly without crashing
    $component
        ->set('statusFilter', 'bogus')
        ->assertSet('hasActiveFilters', false);

    $component
        ->set('search', ['unexpected'])
        ->set('statusFilter', null)
        ->assertSet('search', '')
        ->assertSet('statusFilter', '')
        ->assertSet('hasActiveFilters', false);

    expect($component->get('filteredClasses')->pluck('name')->all())
        ->toBe(['Nursery', 'LKG', 'Class 1']);
})->with([
    'Owner' => [SchoolRole::Owner],
    'Teacher' => [SchoolRole::Teacher],
]);

it('clamps oversized search queries and cleans up edit state when dismissing or tampering with showFormModal', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);
    $teacher = setupUserWithClassRole($school, SchoolRole::Teacher);

    CurrentSchool::set($school);
    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 1',
        'short_name' => '1',
        'sort_order' => 1,
    ]);

    actInSchoolForClasses($owner, $school);

    $component = Livewire::test(Classes::class)
        ->set('search', str_repeat('c', 250))
        ->call('openEditModal', $schoolClass->id)
        ->set('form.name', '')
        ->call('save')
        ->assertHasErrors(['form.name'])
        ->set('showFormModal', false)
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('editingVersion', null)
        ->assertSet('form.name', '')
        ->assertSet('form.short_name', '')
        ->assertSet('form.status', SchoolClassStatus::Active->value);

    expect(mb_strlen((string) $component->get('search')))->toBe(100);

    actInSchoolForClasses($teacher, $school);

    Livewire::test(Classes::class)
        ->set('showFormModal', true)
        ->assertSet('showFormModal', false)
        ->assertSet('canManage', false);
});

it('keeps the class form modal available when filters hide row actions and handles concurrent deletion on save', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $activeClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 1',
        'short_name' => '1',
        'sort_order' => 1,
    ]);

    actInSchoolForClasses($owner, $school);

    Livewire::test(Classes::class)
        ->set('statusFilter', SchoolClassStatus::Inactive->value)
        ->assertSet('canActOnRows', false)
        ->assertSet('canManage', true)
        ->assertSeeHtml('class-form-modal');

    $deleteRaceComponent = Livewire::test(Classes::class)
        ->call('openEditModal', $activeClass->id);

    $activeClass->delete();

    $deleteRaceComponent
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('editingVersion', null);
});

it('rejects stale UI saves when another session updates the class while the edit modal is open', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 1',
        'short_name' => '1',
        'sort_order' => 1,
    ]);

    actInSchoolForClasses($owner, $school);

    $firstSession = Livewire::test(Classes::class)
        ->call('openEditModal', $schoolClass->id)
        ->set('form.name', 'Stale Name');

    Livewire::test(Classes::class)
        ->call('openEditModal', $schoolClass->id)
        ->set('form.name', 'Fresh Name')
        ->call('save')
        ->assertHasNoErrors();

    $firstSession
        ->call('save')
        ->assertHasErrors(['form.school_class']);

    expect($schoolClass->fresh()->name)->toBe('Fresh Name');
});

it('locks class name edits once linked records exist and recovers gracefully on concurrent link races', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);

    $linkedViaSection = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    Section::factory()->for($school)->create(['class_id' => $linkedViaSection->id]);

    $linkedViaSubject = SchoolClass::factory()->for($school)->create(['name' => 'Class 2', 'sort_order' => 2]);
    ClassSubject::factory()->for($school)->create(['class_id' => $linkedViaSubject->id]);

    $linkedViaFee = SchoolClass::factory()->for($school)->create(['name' => 'Class 3', 'sort_order' => 3]);
    FeeStructureLine::factory()->for($school)->create(['class_id' => $linkedViaFee->id]);

    $concurrentlyLinkedClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 4',
        'short_name' => '4',
        'sort_order' => 4,
    ]);

    actInSchoolForClasses($owner, $school);

    foreach ([$linkedViaSection, $linkedViaSubject, $linkedViaFee] as $linkedClass) {
        Livewire::test(Classes::class)
            ->call('openEditModal', $linkedClass->id)
            ->assertSet('isNameLocked', true)
            ->assertSeeHtml('data-test="name-locked-hint"')
            ->set('form.name', 'Tampered Name')
            ->call('save')
            ->assertHasErrors(['form.name'])
            ->set('form.name', $linkedClass->name)
            ->set('form.short_name', 'UPD')
            ->set('form.status', SchoolClassStatus::Inactive->value)
            ->call('save')
            ->assertHasNoErrors();

        expect($linkedClass->fresh()->short_name)->toBe('UPD')
            ->and($linkedClass->fresh()->isInactive())->toBeTrue();
    }

    // Concurrent record creation mid-edit locks name, restores original form.name, and lets next save succeed
    $raceComponent = Livewire::test(Classes::class)
        ->call('openEditModal', $concurrentlyLinkedClass->id)
        ->assertSet('isNameLocked', false);

    Section::factory()->for($school)->create([
        'class_id' => $concurrentlyLinkedClass->id,
    ]);

    $raceComponent
        ->set('form.name', 'Class Four Renamed')
        ->set('form.short_name', 'IV')
        ->call('save')
        ->assertHasErrors(['form.name'])
        ->assertSet('isNameLocked', true)
        ->assertSet('form.name', 'Class 4')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false);

    expect($concurrentlyLinkedClass->fresh()->name)->toBe('Class 4')
        ->and($concurrentlyLinkedClass->fresh()->short_name)->toBe('IV');
});

it('rejects tampered non-string Livewire payloads without TypeError 500s', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 1',
        'sort_order' => 1,
    ]);

    actInSchoolForClasses($owner, $school);

    Livewire::test(Classes::class)
        ->set('form.name', null)
        ->set('form.short_name', ['invalid'])
        ->call('save')
        ->assertHasErrors(['form.name', 'form.short_name']);

    Livewire::test(Classes::class)
        ->call('openEditModal', $schoolClass->id)
        ->set('form.status', ['invalid'])
        ->call('save')
        ->assertHasErrors(['form.status']);

    Livewire::test(Classes::class)
        ->call('reorder', $schoolClass->id, ['0'])
        ->assertHasErrors(['position']);
});

it('renders efficiently and avoids redundant linked-data and uniqueness queries on edits', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $unlinkedClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 1',
        'short_name' => '1',
        'sort_order' => 1,
    ]);
    $linkedClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 2',
        'short_name' => '2',
        'sort_order' => 2,
    ]);
    Section::factory()->for($school)->create(['class_id' => $linkedClass->id]);

    actInSchoolForClasses($owner, $school);

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(Classes::class)
        ->assertSet('stats.total_count', 2);
    $renderQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $classSelects = array_filter(
        $renderQueries,
        static fn (array $entry): bool => str_contains($entry['query'], 'from `classes`'),
    );

    expect($classSelects)->toHaveCount(1);

    // Creating a class from the modal auto-assigns sort_order and runs only the name uniqueness check (1 aggregate)
    $createComponent = Livewire::test(Classes::class)
        ->call('openCreateModal');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $createComponent
        ->set('form.name', 'Class 3')
        ->set('form.short_name', '3')
        ->call('save')
        ->assertHasNoErrors();
    $createQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $createAggregates = array_filter(
        $createQueries,
        static fn (array $entry): bool => str_contains($entry['query'], 'count(*)'),
    );

    expect($createAggregates)->toHaveCount(1);

    // Status-only toggle executes zero has_linked_data or uniqueness COUNT queries
    $statusComponent = Livewire::test(Classes::class)
        ->call('openEditModal', $linkedClass->id);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $statusComponent
        ->set('form.status', SchoolClassStatus::Inactive->value)
        ->call('save')
        ->assertHasNoErrors();
    $statusQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $statusUniquenessOrLinked = array_filter(
        $statusQueries,
        static fn (array $entry): bool => str_contains($entry['query'], 'has_linked_data')
            || str_contains($entry['query'], 'count(*)'),
    );

    expect($statusUniquenessOrLinked)->toHaveCount(0);

    // Editing short_name skips sort_order and name uniqueness queries
    $shortNameComponent = Livewire::test(Classes::class)
        ->call('openEditModal', $linkedClass->id);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $shortNameComponent
        ->set('form.short_name', 'II')
        ->call('save')
        ->assertHasNoErrors();
    $shortNameQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $shortNameUniquenessOrLinked = array_filter(
        $shortNameQueries,
        static fn (array $entry): bool => str_contains($entry['query'], 'has_linked_data')
            || str_contains($entry['query'], 'count(*)'),
    );

    expect($shortNameUniquenessOrLinked)->toHaveCount(0);

    // Concurrent linked rename fails fast on has_linked_data without running uniqueness queries
    $raceComponent = Livewire::test(Classes::class)
        ->call('openEditModal', $unlinkedClass->id);

    Section::factory()->for($school)->create(['class_id' => $unlinkedClass->id]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $raceComponent
        ->set('form.name', 'Class One')
        ->call('save')
        ->assertHasErrors(['form.name'])
        ->assertSet('isNameLocked', true)
        ->assertSet('form.name', 'Class 1');
    $raceQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(array_filter(
        $raceQueries,
        static fn (array $entry): bool => str_contains($entry['query'], 'has_linked_data'),
    ))->toHaveCount(1)
        ->and(array_filter(
            $raceQueries,
            static fn (array $entry): bool => str_contains($entry['query'], 'count(*)'),
        ))->toHaveCount(0);
});
