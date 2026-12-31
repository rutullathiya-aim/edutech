<?php

use App\Enums\SchoolClassStatus;
use App\Enums\SchoolRole;
use App\Livewire\Academics\Classes\ClassFormModal;
use App\Livewire\Academics\Classes\Index as Classes;
use App\Models\Activity;
use App\Models\FeeStructureLine;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Policies\SchoolClassPolicy;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
 * Extract the decoded Livewire snapshot for an embedded class component.
 *
 * @return array<string, mixed>
 */
function classSnapshotFromHtml(string $html, string $componentName = 'academics.classes'): array
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

    foreach ($matches[1] as $encoded) {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5), true);

        if (($decoded['memo']['name'] ?? null) === $componentName) {
            return $decoded;
        }
    }

    test()->fail("{$componentName} Livewire snapshot not found in response.");
}

it('redirects guests to login when visiting the classes setup page', function () {
    $school = School::factory()->active()->create();

    $this->get(route('academics.index', ['school' => $school->id, 'tab' => 'classes']))
        ->assertRedirect(route('login'));
});

it('returns 404 when a non-member visits the classes setup page', function () {
    $this->seed(PermissionSeeder::class);

    $school = School::factory()->active()->create();
    $outsider = User::factory()->create();

    $this->actingAs($outsider)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'classes']))
        ->assertNotFound();
});

it('forbids Parent and Student roles from opening the classes setup page', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithClassRole($school, $role);

    $this->actingAs($user)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'classes']))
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
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'classes']))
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

    Livewire::test(ClassFormModal::class)
        ->call('openCreateModal')
        ->assertForbidden();

    Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $activeClass->id)
        ->assertForbidden();

    Livewire::test(ClassFormModal::class)
        ->set('form.name', 'Class 9')
        ->set('form.status', SchoolClassStatus::Inactive->value)
        ->call('save')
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
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'classes']))
        ->assertOk()
        ->assertSeeLivewire(Classes::class)
        ->assertSee('No class found')
        ->assertSee('data-test="add-class-button"', false)
        ->assertDontSee('archive-grade')
        ->assertDontSee('restore-grade');

    actInSchoolForClasses($user, $school);

    // Create custom class with blank short_name & sort_order -> status select omitted on create, optional sort_order auto-assigned
    $createComponent = Livewire::test(ClassFormModal::class)
        ->call('openCreateModal')
        ->assertSet('showFormModal', true)
        ->assertSet('form.status', SchoolClassStatus::Active->value)
        ->assertSet('form.sort_order', '')
        ->assertSeeHtml('wire:model="form.sort_order"')
        ->assertSeeHtml('data-test="class-sort-order-input"')
        ->assertSee('Sort order (optional)')
        ->assertDontSeeHtml('data-test="class-status-select"')
        ->assertDontSeeHtml('data-test="inactivate-class-warning"');

    expect($createComponent->get('statusOptions'))->toBe([SchoolClassStatus::Active]);

    $createComponent
        ->set('form.name', 'Playgroup')
        ->set('form.short_name', '')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(ClassFormModal::CLASSES_CHANGED_EVENT)
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('editingWasActive', false)
        ->assertSet('editingVersion', null)
        ->assertSet('form.name', '')
        ->assertSet('form.short_name', '')
        ->assertSet('form.sort_order', '')
        ->assertSet('form.status', SchoolClassStatus::Active->value);

    $customClass = SchoolClass::where('name', 'Playgroup')->first();
    expect($customClass)->not->toBeNull()
        ->and($customClass->short_name)->toBeNull()
        ->and($customClass->sort_order)->toBe(1)
        ->and($customClass->isActive())->toBeTrue();

    // Edit active class -> status select and required prefilled sort_order shown, warning shown live only when switching Active -> Inactive
    $editComponent = Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $customClass->id)
        ->assertSet('editingId', $customClass->id)
        ->assertSet('editingWasActive', true)
        ->assertSet('form.sort_order', 1)
        ->assertSet('form.status', SchoolClassStatus::Active->value)
        ->assertSeeHtml('wire:model="form.sort_order"')
        ->assertSee('Sort order')
        ->assertSeeHtml('data-test="class-sort-order-input"')
        ->assertSeeHtml('data-test="class-status-select"')
        ->assertSeeHtml('x-show="willInactivate"')
        ->assertSeeHtml('data-test="inactivate-class-warning"');

    expect($editComponent->get('statusOptions'))->toBe(SchoolClassStatus::cases());

    $editComponent
        ->set('form.name', 'Pre-Nursery')
        ->set('form.short_name', 'Pre')
        ->set('form.status', SchoolClassStatus::Inactive->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editingId', null);

    expect($customClass->fresh()->name)->toBe('Pre-Nursery')
        ->and($customClass->fresh()->short_name)->toBe('Pre')
        ->and($customClass->fresh()->sort_order)->toBe(1)
        ->and($customClass->fresh()->isInactive())->toBeTrue();

    // Edit already-inactive class -> no inactivation warning shown and re-activation works cleanly
    Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $customClass->id)
        ->assertSet('editingWasActive', false)
        ->assertSet('form.status', SchoolClassStatus::Inactive->value)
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
        ->and(array_keys($editAudit->attribute_changes?->toArray()['attributes'] ?? []))->toBe(['name', 'short_name']);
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

    Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $classB->id)
        ->assertNotFound();

    $pageResponse = $this->actingAs($ownerA)
        ->get(route('academics.index', ['school' => $schoolA->id, 'tab' => 'classes']))
        ->assertOk();

    $snapshot = classSnapshotFromHtml($pageResponse->getContent(), 'academics.classes.class-form-modal');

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

    expect(fn () => Livewire::test(ClassFormModal::class)->set('editingId', $schoolClass->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(ClassFormModal::class)->set('isNameLocked', true))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(ClassFormModal::class)->set('editingOriginalName', $schoolClass->name))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(ClassFormModal::class)->set('editingWasActive', false))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(ClassFormModal::class)->set('editingVersion', 'tampered-version'))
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

    Livewire::test(ClassFormModal::class)
        ->set('form.name', '')
        ->call('save')
        ->assertHasErrors(['form.name']);

    $class1 = SchoolClass::where('name', 'Class 1')->firstOrFail();

    Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $class1->id)
        ->set('form.status', 'invalid-status')
        ->call('save')
        ->assertHasErrors(['form.status']);

    Livewire::test(ClassFormModal::class)
        ->set('form.name', 'Class 1')
        ->call('save')
        ->assertHasErrors(['form.name']);

    Livewire::test(ClassFormModal::class)
        ->set('form.name', 'Class 10')
        ->set('form.short_name', 'TooLongShort')
        ->call('save')
        ->assertHasErrors(['form.short_name']);

    // Control and bidirectional-override characters are rejected, like staff names.
    Livewire::test(ClassFormModal::class)
        ->set('form.name', "Class \u{202E}01")
        ->set('form.short_name', "1\u{0007}")
        ->call('save')
        ->assertHasErrors([
            'form.name' => 'The class name contains characters that are not allowed.',
            'form.short_name' => 'The short name contains characters that are not allowed.',
        ]);

    expect(SchoolClass::query()->where('name', 'like', 'Class %01')->exists())->toBeFalse();

    // Name used in School B is allowed in School A and create always enforces Active even if client tampers status
    Livewire::test(ClassFormModal::class)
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

    Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $schoolClass->id)
        ->set('form.status', 'invalid-status')
        ->call('save')
        ->assertHasErrors(['form.status'])
        ->set('showFormModal', false)
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('editingVersion', null)
        ->assertSet('form.name', '')
        ->assertSet('form.short_name', '')
        ->assertSet('form.sort_order', '')
        ->assertSet('form.status', SchoolClassStatus::Active->value);

    $view = file_get_contents(resource_path('views/livewire/academics/classes/index.blade.php'));
    $modalView = file_get_contents(resource_path('views/livewire/academics/classes/class-form-modal.blade.php'));

    expect($modalView)->toBeString()
        ->and($modalView)->toContain('<flux:modal.close>')
        ->and($modalView)->toContain('wire:model="form.status"')
        ->and($modalView)->not->toContain('wire:model.live')
        ->and($modalView)->toContain('willInactivate')
        ->and($modalView)->toContain(':disabled="$isNameLocked"')
        ->and($modalView)->toContain('data-test="class-status-select"')
        ->and($modalView)->toContain('data-test="class-sort-order-input"')
        ->and($modalView)->toContain('wire:model="form.sort_order"')
        ->and($modalView)->not->toContain('wire:click="cancel"');

    expect($view)->toBeString()
        ->and($view)->toContain('data-test="empty-classes-row"')
        ->and($view)->not->toContain("{{ __('Order') }}")
        ->and($view)->not->toContain('wire:sort')
        ->and($view)->not->toContain('wire:sort:item')
        ->and($view)->not->toContain('wire:sort:handle')
        ->and($view)->not->toContain('wire:sort:ignore')
        ->and($view)->not->toContain('grip-vertical')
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
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'classes']))
        ->assertOk()
        ->getContent();

    expect(Route::has('setup.classes'))->toBeFalse()
        ->and(Route::has('setup.grades'))->toBeFalse()
        ->and($content)
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('<script>alert(1)</script>');
});

it('renders only class, short name, status, and actions columns without order column or drag handles', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);
    $teacher = setupUserWithClassRole($school, SchoolRole::Teacher);

    CurrentSchool::set($school);
    $first = SchoolClass::factory()->for($school)->create(['name' => 'Nursery', 'short_name' => 'NUR', 'sort_order' => 1]);
    SchoolClass::factory()->for($school)->create(['name' => 'LKG', 'short_name' => '', 'sort_order' => 2]);

    actInSchoolForClasses($owner, $school);

    Livewire::test(Classes::class)
        ->assertSee('Class')
        ->assertSee('Short name')
        ->assertSee('Status')
        ->assertSee('Actions')
        ->assertDontSee('Order')
        ->assertDontSeeHtml('wire:sort')
        ->assertDontSeeHtml('wire:sort:item')
        ->assertDontSeeHtml('wire:sort:handle')
        ->assertDontSeeHtml("data-test=\"drag-class-{$first->id}\"")
        ->assertSeeHtml("data-test=\"edit-class-{$first->id}\"");

    actInSchoolForClasses($teacher, $school);

    Livewire::test(Classes::class)
        ->assertSee('Class')
        ->assertSee('Short name')
        ->assertSee('Status')
        ->assertDontSee('Order')
        ->assertDontSee('Actions')
        ->assertDontSeeHtml('wire:sort')
        ->assertDontSeeHtml("data-test=\"edit-class-{$first->id}\"");
});

it('auto-assigns blank sort_order on create and shifts colliding classes when sort_order is set in the modal', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $nursery = SchoolClass::factory()->for($school)->create(['name' => 'Nursery', 'sort_order' => 1]);
    $lkg = SchoolClass::factory()->for($school)->create(['name' => 'LKG', 'sort_order' => 2]);
    $ukg = SchoolClass::factory()->for($school)->create(['name' => 'UKG', 'sort_order' => 3]);

    actInSchoolForClasses($owner, $school);

    // Blank sort_order auto-assigns next order (4)
    Livewire::test(ClassFormModal::class)
        ->call('openCreateModal')
        ->set('form.name', 'Class 1')
        ->set('form.short_name', '1')
        ->call('save')
        ->assertHasNoErrors();

    $class1 = SchoolClass::where('name', 'Class 1')->firstOrFail();
    expect($class1->sort_order)->toBe(4);

    // Entering an occupied sort_order inserts at 2 and shifts 2..4 to 3..5
    Livewire::test(ClassFormModal::class)
        ->call('openCreateModal')
        ->set('form.name', 'Prep')
        ->set('form.short_name', 'PRP')
        ->set('form.sort_order', '2')
        ->call('save')
        ->assertHasNoErrors();

    $prep = SchoolClass::where('name', 'Prep')->firstOrFail();

    expect($prep->sort_order)->toBe(2)
        ->and($nursery->fresh()->sort_order)->toBe(1)
        ->and($lkg->fresh()->sort_order)->toBe(3)
        ->and($ukg->fresh()->sort_order)->toBe(4)
        ->and($class1->fresh()->sort_order)->toBe(5)
        ->and(SchoolClass::ordered()->pluck('name')->all())->toBe(['Nursery', 'Prep', 'LKG', 'UKG', 'Class 1']);

    // Clearing required sort_order on edit fails validation cleanly; updating to 2 shifts existing classes forward
    Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $class1->id)
        ->assertSet('form.sort_order', 5)
        ->set('form.sort_order', '')
        ->call('save')
        ->assertHasErrors(['form.sort_order']);

    Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $class1->id)
        ->set('form.sort_order', '2')
        ->call('save')
        ->assertHasNoErrors();

    expect(SchoolClass::ordered()->pluck('name')->all())
        ->toBe(['Nursery', 'Class 1', 'Prep', 'LKG', 'UKG']);
});

it('automatically renders red required asterisks only on Flux fields with a required attribute', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);

    actInSchoolForClasses($owner, $school);

    // On create, only Class name is required (1 asterisk); Short name and optional Sort order omit asterisks
    $createHtml = Livewire::test(ClassFormModal::class)
        ->call('openCreateModal')
        ->html();

    expect(substr_count($createHtml, 'data-required-mark'))->toBe(1)
        ->and($createHtml)->toContain('novalidate');

    // On edit, Class name, Sort order, and Status are required (3 asterisks)
    $editHtml = Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $schoolClass->id)
        ->html();

    expect(substr_count($editHtml, 'data-required-mark'))->toBe(3);
});

it('omits stat cards above the classes table while maintaining current-school isolation', function (SchoolRole $role) {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $user = setupUserWithClassRole($schoolA, $role);

    actInSchoolForClasses($user, $schoolA);

    Livewire::test(Classes::class)
        ->assertDontSeeHtml('data-test="classes-stats"')
        ->assertDontSeeHtml('data-test="stat-total-classes"')
        ->assertDontSeeHtml('data-test="stat-active-classes"')
        ->assertDontSeeHtml('data-test="stat-inactive-classes"');

    // Populate School B to ensure foreign school classes never leak into current school rows
    CurrentSchool::set($schoolB);
    SchoolClass::factory()->for($schoolB)->create(['name' => 'Foreign Class', 'sort_order' => 1]);

    CurrentSchool::set($schoolA);
    SchoolClass::factory()->for($schoolA)->create(['name' => 'Nursery', 'sort_order' => 1]);
    SchoolClass::factory()->for($schoolA)->create(['name' => 'LKG', 'sort_order' => 2]);
    SchoolClass::factory()->for($schoolA)->inactive()->create(['name' => 'Archived Prep', 'sort_order' => 3]);

    actInSchoolForClasses($user, $schoolA);

    Livewire::test(Classes::class)
        ->assertDontSeeHtml('data-test="classes-stats"')
        ->assertSee('Nursery')
        ->assertSee('LKG')
        ->assertSee('Archived Prep')
        ->assertDontSee('Foreign Class');
})->with([
    'Owner' => [SchoolRole::Owner],
    'Teacher' => [SchoolRole::Teacher],
]);

it('filters classes by search text and status cleanly', function (SchoolRole $role) {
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

    // Search by short_name matches cleanly
    $component
        ->set('search', ' kg1 ')
        ->assertSet('hasActiveFilters', true)
        ->assertSeeHtml('data-test="reset-classes-filters"');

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

    // Resetting filters restores full list and hides Reset button
    $component
        ->call('resetFilters')
        ->assertSet('search', '')
        ->assertSet('statusFilter', '')
        ->assertSet('hasActiveFilters', false)
        ->assertDontSeeHtml('data-test="reset-classes-filters"');

    expect($component->get('filteredClasses')->pluck('name')->all())
        ->toBe(['Nursery', 'LKG', 'Class 1']);

    // Unknown status filter and non-string payloads fall back cleanly without crashing
    $component
        ->set('statusFilter', 'bogus')
        ->assertSet('statusFilter', '')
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
        ->set('search', str_repeat('c', 250));

    expect(mb_strlen((string) $component->get('search')))->toBe(100);

    Livewire::test(ClassFormModal::class)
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

    actInSchoolForClasses($teacher, $school);

    Livewire::test(ClassFormModal::class)
        ->set('showFormModal', true)
        ->assertSet('showFormModal', false);

    Livewire::test(Classes::class)
        ->assertSet('canManage', false)
        ->assertDontSeeLivewire(ClassFormModal::class);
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

    $host = Livewire::test(Classes::class)
        ->assertSeeLivewire(ClassFormModal::class)
        ->set('statusFilter', SchoolClassStatus::Inactive->value)
        ->assertSet('canActOnRows', false)
        ->assertSet('canManage', true)
        ->assertDontSee('Class 1');

    $activeClass->forceFill(['status' => SchoolClassStatus::Inactive])->save();

    $host->dispatch(ClassFormModal::CLASSES_CHANGED_EVENT)
        ->assertSee('Class 1');

    $activeClass->forceFill(['status' => SchoolClassStatus::Active])->save();

    $deleteRaceComponent = Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $activeClass->id);

    $activeClass->delete();

    $deleteRaceComponent
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(ClassFormModal::CLASSES_CHANGED_EVENT)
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

    $firstSession = Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $schoolClass->id)
        ->set('form.name', 'Stale Name');

    Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $schoolClass->id)
        ->set('form.name', 'Fresh Name')
        ->call('save')
        ->assertHasNoErrors();

    $firstSession
        ->call('save')
        ->assertHasErrors(['form.school_class'])
        ->assertDispatched(ClassFormModal::CLASSES_CHANGED_EVENT);

    expect($schoolClass->fresh()->name)->toBe('Fresh Name');
});

it('locks class name edits once linked records exist and recovers gracefully on concurrent link races', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);

    $linkedViaSection = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    Section::factory()->for($school)->create(['class_id' => $linkedViaSection->id]);

    $linkedViaFee = SchoolClass::factory()->for($school)->create(['name' => 'Class 2', 'sort_order' => 2]);
    FeeStructureLine::factory()->for($school)->create(['class_id' => $linkedViaFee->id]);

    $concurrentlyLinkedClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 3',
        'short_name' => '3',
        'sort_order' => 3,
    ]);

    actInSchoolForClasses($owner, $school);

    foreach ([$linkedViaSection, $linkedViaFee] as $linkedClass) {
        Livewire::test(ClassFormModal::class)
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
    $raceComponent = Livewire::test(ClassFormModal::class)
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
        ->assertSet('form.name', 'Class 3')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false);

    expect($concurrentlyLinkedClass->fresh()->name)->toBe('Class 3')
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

    Livewire::test(ClassFormModal::class)
        ->set('form.name', null)
        ->set('form.short_name', ['invalid'])
        ->call('save')
        ->assertHasErrors(['form.name', 'form.short_name']);

    $tamperedStatus = Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $schoolClass->id)
        ->set('form.status', ['invalid'])
        ->call('save')
        ->assertHasErrors(['form.status']);

    expect($tamperedStatus->errors()->get('form.status'))->toHaveCount(1);

    Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $schoolClass->id)
        ->set('form.sort_order', ['0'])
        ->call('save')
        ->assertHasErrors(['form.sort_order']);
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
        ->assertSee('Class 1');
    $renderQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $classSelects = array_filter(
        $renderQueries,
        static fn (array $entry): bool => str_contains($entry['query'], 'from `classes`'),
    );

    expect($classSelects)->toHaveCount(1);

    // Creating a class from the modal auto-assigns sort_order and runs only the name uniqueness check (1 aggregate)
    $createComponent = Livewire::test(ClassFormModal::class)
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
    $statusComponent = Livewire::test(ClassFormModal::class)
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
    $shortNameComponent = Livewire::test(ClassFormModal::class)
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
    $raceComponent = Livewire::test(ClassFormModal::class)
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

it('evaluates per-row update authorization beyond the first class and opens the modal through browser events', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    $firstClass = SchoolClass::factory()->for($school)->create(['name' => 'First', 'sort_order' => 1]);
    $secondClass = SchoolClass::factory()->for($school)->create(['name' => 'Second', 'sort_order' => 2]);

    actInSchoolForClasses($owner, $school);

    $policyWithFirstDenied = new class extends SchoolClassPolicy
    {
        public function update(User $user, SchoolClass $schoolClass): bool
        {
            return $schoolClass->name !== 'First' && parent::update($user, $schoolClass);
        }
    };

    Gate::policy(SchoolClass::class, $policyWithFirstDenied::class);

    try {
        $component = Livewire::test(Classes::class)
            ->assertSet('canActOnRows', true)
            ->assertDontSeeHtml("data-test=\"edit-class-{$firstClass->id}\"")
            ->assertSeeHtml("data-test=\"edit-class-{$secondClass->id}\"")
            ->assertSeeHtml(ClassFormModal::OPEN_CREATE_EVENT)
            ->assertSeeHtml(ClassFormModal::OPEN_EDIT_EVENT);

        expect($component->get('rowActions'))->toBe([
            $firstClass->id => ['update' => false],
            $secondClass->id => ['update' => true],
        ]);

        Livewire::test(ClassFormModal::class)
            ->call('openCreateModal')
            ->assertSeeHtml('wire:submit="save"')
            ->assertSeeHtml('data-test="save-class-button"');
    } finally {
        Gate::policy(SchoolClass::class, SchoolClassPolicy::class);
    }
});

it('shows Class marked inactive toast only on Active to Inactive transition and Class updated when editing an already-inactive class', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Grade 1',
        'short_name' => '1',
        'sort_order' => 1,
    ]);

    actInSchoolForClasses($owner, $school);

    // Active -> Inactive transition emits "Class marked inactive."
    Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $schoolClass->id)
        ->set('form.status', SchoolClassStatus::Inactive->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Class marked inactive.');

    // Editing an already-inactive class without changing status emits "Class updated."
    Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $schoolClass->id)
        ->set('form.short_name', 'I')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Class updated.');
});

it('tells the user when a class is marked active again or saved without changes', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithClassRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $schoolClass = SchoolClass::factory()->for($school)->inactive()->create([
        'name' => 'Grade 2',
        'sort_order' => 1,
    ]);

    actInSchoolForClasses($owner, $school);

    Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $schoolClass->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'No changes to save.');

    Livewire::test(ClassFormModal::class)
        ->call('openEditModal', $schoolClass->id)
        ->set('form.status', SchoolClassStatus::Active->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Class marked active.');

    expect($schoolClass->fresh()?->isActive())->toBeTrue();
});
