<?php

use App\Actions\AcademicYears\UpdateAcademicYear;
use App\Enums\AcademicsTab;
use App\Enums\AcademicYearStatus;
use App\Enums\SchoolRole;
use App\Livewire\Academics\AcademicYears\AcademicYearFormModal;
use App\Livewire\Academics\AcademicYears\Index as AcademicYears;
use App\Livewire\Academics\Classes\Index as Classes;
use App\Livewire\Academics\Index as AcademicsIndex;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\Holiday;
use App\Models\Membership;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use App\Policies\AcademicYearPolicy;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/**
 * Create a user with an active membership and the given school role inside the school.
 */
function setupUserWithAcademicYearRole(School $school, SchoolRole $role, ?User $existingUser = null): User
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
 * Enter a school's authorization context for component testing.
 */
function actInSchoolForAcademicYears(User $user, School $school): void
{
    test()->actingAs($user);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
}

/**
 * Extract the decoded Livewire snapshot for a nested academic year component.
 *
 * @return array<string, mixed>
 */
function academicYearsSnapshotFromHtml(string $html, string $componentName = 'academics.academic-years.academic-year-form-modal'): array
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

it('redirects guests to login when visiting the academic years setup page', function () {
    $school = School::factory()->active()->create();

    $this->get(route('academics.index', ['school' => $school->id]))
        ->assertRedirect(route('login'));
});

it('returns 404 when a non-member visits the academic years setup page', function () {
    $this->seed(PermissionSeeder::class);

    $school = School::factory()->active()->create();
    $outsider = User::factory()->create();

    $this->actingAs($outsider)
        ->get(route('academics.index', ['school' => $school->id]))
        ->assertNotFound();
});

it('forbids Parent and Student roles from opening the academic years setup page', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithAcademicYearRole($school, $role);

    $this->actingAs($user)
        ->get(route('academics.index', ['school' => $school->id]))
        ->assertForbidden();
})->with([
    'Parent' => [SchoolRole::Parent],
    'Student' => [SchoolRole::Student],
]);

it('allows Teacher and Accountant to view academic years without management controls', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithAcademicYearRole($school, $role);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    CurrentSchool::forget();

    $this->actingAs($user)
        ->get(route('academics.index', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('2026-27')
        ->assertDontSee('data-test="add-academic-year-button"', false)
        ->assertDontSee('data-test="edit-academic-year-'.$year->id.'"', false)
        ->assertDontSee('academic-year-form-modal', false);
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
]);

it('forbids Teacher and Accountant from mutating academic years through Livewire actions', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithAcademicYearRole($school, $role);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    actInSchoolForAcademicYears($user, $school);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openCreateModal')
        ->assertForbidden();

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $year->id)
        ->assertForbidden();

    Livewire::test(AcademicYearFormModal::class)
        ->set('form.name', '2027-28')
        ->set('form.starts_on', '2027-04-01')
        ->set('form.ends_on', '2028-03-31')
        ->set('form.status', AcademicYearStatus::Open->value)
        ->call('save')
        ->assertForbidden();

    expect($year->fresh()->is_current)->toBeFalse()
        ->and(AcademicYear::count())->toBe(1);
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
]);

it('allows Owner and Admin to view, create, edit, and mark an academic year as current with audit logs', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithAcademicYearRole($school, $role);

    CurrentSchool::set($school);
    $oldYear = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);

    $this->actingAs($user)
        ->get(route('academics.index', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="add-academic-year-button"', false);

    actInSchoolForAcademicYears($user, $school);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openCreateModal')
        ->assertSet('showFormModal', true)
        ->assertSet('form.status', AcademicYearStatus::Open->value)
        ->set('form.name', '2026-27')
        ->set('form.starts_on', '2026-04-01')
        ->set('form.ends_on', '2027-03-30')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('form.name', '')
        ->assertSet('form.starts_on', '')
        ->assertSet('form.ends_on', '')
        ->assertSet('form.status', AcademicYearStatus::Open->value);

    $created = AcademicYear::where('name', '2026-27')->first();
    expect($created)->not->toBeNull();

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $created->id)
        ->assertSet('editingId', $created->id)
        ->assertSet('showFormModal', true)
        ->assertSet('form.status', AcademicYearStatus::Open->value)
        ->set('form.ends_on', '2027-03-31')
        ->set('form.status', AcademicYearStatus::Current->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT)
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null);

    expect($created->fresh()->ends_on->toDateString())->toBe('2027-03-31')
        ->and($oldYear->fresh()->is_current)->toBeFalse()
        ->and($created->fresh()->is_current)->toBeTrue();

    $createAudit = Activity::where('log_name', 'academic_year')
        ->where('subject_id', $created->id)
        ->where('event', 'created')
        ->first();
    $updateAudit = Activity::where('log_name', 'academic_year')
        ->where('subject_id', $created->id)
        ->where('event', 'updated')
        ->first();
    $currentAudit = Activity::where('log_name', 'academic_year')
        ->where('subject_id', $created->id)
        ->where('event', 'academic_year_marked_current')
        ->first();

    expect($createAudit)->not->toBeNull()
        ->and($createAudit->school_id)->toBe($school->id)
        ->and($createAudit->causer_id)->toBe($user->id)
        ->and($updateAudit)->not->toBeNull()
        ->and($updateAudit->school_id)->toBe($school->id)
        ->and($currentAudit)->not->toBeNull()
        ->and($currentAudit->school_id)->toBe($school->id)
        ->and($currentAudit->causer_id)->toBe($user->id);
})->with([
    'Owner' => [SchoolRole::Owner],
    'Admin' => [SchoolRole::Admin],
]);

it('blocks IDOR attempts against another schools academic year in Livewire and over HTTP', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $ownerA = setupUserWithAcademicYearRole($schoolA, SchoolRole::Owner);

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);

    actInSchoolForAcademicYears($ownerA, $schoolA);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $yearB->id)
        ->assertNotFound();

    $pageResponse = $this->actingAs($ownerA)
        ->get(route('academics.index', ['school' => $schoolA->id]))
        ->assertOk();

    $snapshot = academicYearsSnapshotFromHtml($pageResponse->getContent());

    $this->actingAs($ownerA)
        ->withHeader('X-Livewire', 'true')
        ->postJson(route('default-livewire.update'), [
            '_token' => csrf_token(),
            'components' => [
                [
                    'snapshot' => json_encode($snapshot),
                    'updates' => [],
                    'calls' => [
                        ['path' => '', 'method' => 'openEditModal', 'params' => [$yearB->id]],
                    ],
                ],
            ],
        ])
        ->assertNotFound();

    expect(CurrentSchool::id())->toBeNull()
        ->and(getPermissionsTeamId())->toBeNull();

    CurrentSchool::set($schoolB);
    expect($yearB->fresh()->is_current)->toBeFalse();
});

it('locks the editingId property against client-side tampering', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    actInSchoolForAcademicYears($owner, $school);

    expect(fn () => Livewire::test(AcademicYearFormModal::class)->set('editingId', $year->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(AcademicYearFormModal::class)->set('isNameLocked', true))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(AcademicYearFormModal::class)->set('editingOriginalName', $year->name))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(AcademicYearFormModal::class)->set('editingWasCurrent', true))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('validates academic year format, duplicates per school, overlaps, and duration inside the Livewire form', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($schoolA, SchoolRole::Owner);

    CurrentSchool::set($schoolA);
    AcademicYear::factory()->for($schoolA)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    CurrentSchool::set($schoolB);
    AcademicYear::factory()->for($schoolB)->create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);

    actInSchoolForAcademicYears($owner, $schoolA);

    Livewire::test(AcademicYearFormModal::class)
        ->set('form.name', 'bad-format')
        ->set('form.starts_on', '2027-04-01')
        ->set('form.ends_on', '2028-03-31')
        ->call('save')
        ->assertHasErrors(['form.name']);

    Livewire::test(AcademicYearFormModal::class)
        ->set('form.name', '2026-27')
        ->set('form.starts_on', '2027-04-01')
        ->set('form.ends_on', '2028-03-31')
        ->call('save')
        ->assertHasErrors(['form.name']);

    Livewire::test(AcademicYearFormModal::class)
        ->set('form.name', '2027-28')
        ->set('form.starts_on', '2027-03-15')
        ->set('form.ends_on', '2028-03-31')
        ->call('save')
        ->assertHasErrors(['form.ends_on']);

    // Same name existing in School B succeeds in School A when dates do not overlap
    Livewire::test(AcademicYearFormModal::class)
        ->set('form.name', '2027-28')
        ->set('form.starts_on', '2027-04-01')
        ->set('form.ends_on', '2028-03-31')
        ->call('save')
        ->assertHasNoErrors();
});

it('resets form fields and validation errors when dismissing the modal and when reopening Add or Edit after closing', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    actInSchoolForAcademicYears($owner, $school);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $year->id)
        ->set('form.name', 'invalid')
        ->call('save')
        ->assertHasErrors(['form.name'])
        ->set('showFormModal', false)
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('editingOriginalName', null)
        ->assertSet('form.name', '')
        ->assertSet('form.starts_on', '')
        ->assertSet('form.ends_on', '')
        ->assertSet('form.status', AcademicYearStatus::Open->value)
        ->assertSet('form.close_confirmation', '')
        ->call('openEditModal', $year->id)
        ->set('form.name', 'invalid')
        ->call('save')
        ->assertHasErrors(['form.name'])
        ->set('showFormModal', false)
        ->call('openCreateModal')
        ->assertSet('showFormModal', true)
        ->assertHasNoErrors()
        ->assertSet('editingId', null)
        ->assertSet('editingOriginalName', null)
        ->assertSet('form.name', '')
        ->assertSet('form.starts_on', '')
        ->assertSet('form.ends_on', '')
        ->assertSet('form.status', AcademicYearStatus::Open->value)
        ->set('form.name', 'invalid')
        ->call('save')
        ->assertHasErrors(['form.name'])
        ->set('showFormModal', false)
        ->call('openEditModal', $year->id)
        ->assertSet('showFormModal', true)
        ->assertHasNoErrors()
        ->assertSet('editingId', $year->id)
        ->assertSet('form.name', '2026-27');
});

it('hides the Edit button on closed academic years and refuses editing closed years', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $closedYear = AcademicYear::factory()->for($school)->closed()->create([
        'name' => '2024-25',
        'starts_on' => '2024-04-01',
        'ends_on' => '2025-03-31',
    ]);
    $openYear = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    CurrentSchool::forget();

    $this->actingAs($owner)
        ->get(route('academics.index', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('Closed')
        ->assertDontSee('Read-only')
        ->assertDontSee('data-test="edit-academic-year-'.$closedYear->id.'"', false)
        ->assertSee('data-test="edit-academic-year-'.$openYear->id.'"', false);

    actInSchoolForAcademicYears($owner, $school);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $openYear->id)
        ->assertSet('showFormModal', true)
        ->call('openEditModal', $closedYear->id)
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null);

    expect($closedYear->fresh()->is_current)->toBeFalse();
});

it('still renders the form modal for creators when every existing academic year is closed', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    AcademicYear::factory()->for($school)->closed()->create([
        'name' => '2024-25',
        'starts_on' => '2024-04-01',
        'ends_on' => '2025-03-31',
    ]);
    CurrentSchool::forget();

    $this->actingAs($owner)
        ->get(route('academics.index', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="add-academic-year-button"', false)
        ->assertSee('academic-year-form-modal', false);
});

it('shows the School setup sidebar group based on per-school permissions and hides it on non-school pages', function () {
    $this->seed(PermissionSeeder::class);

    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    $multiRoleUser = User::factory()->create();
    Membership::factory()->active()->for($multiRoleUser)->for($schoolA)->create();
    Membership::factory()->active()->for($multiRoleUser)->for($schoolB)->create();

    setPermissionsTeamId($schoolA->id);
    $multiRoleUser->assignRole(SchoolRole::Owner->value);

    setPermissionsTeamId($schoolB->id);
    $multiRoleUser->unsetRelation('roles');
    $multiRoleUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId(null);

    $teacher = setupUserWithAcademicYearRole($schoolA, SchoolRole::Teacher);

    $this->actingAs($multiRoleUser)
        ->get(route('dashboard', ['school' => $schoolA->id]))
        ->assertOk()
        ->assertDontSee(' data-flux-sidebar-group', false)
        ->assertSee('data-test="sidebar-academics"', false)
        ->assertSee(route('academics.index', ['school' => $schoolA->id]), false)
        ->assertDontSee('/setup/classes', false)
        ->assertDontSee('/setup/grades', false)
        ->assertDontSee('>Classes<', false)
        ->assertDontSee('>Grades<', false);

    expect(Route::has('setup.classes'))->toBeFalse()
        ->and(Route::has('setup.grades'))->toBeFalse();

    $this->actingAs($teacher)
        ->get(route('dashboard', ['school' => $schoolA->id]))
        ->assertOk()
        ->assertSee('data-test="sidebar-academics"', false);

    $this->actingAs($multiRoleUser)
        ->get(route('dashboard', ['school' => $schoolB->id]))
        ->assertOk()
        ->assertDontSee('data-test="sidebar-academics"', false)
        ->assertDontSee(route('academics.index', ['school' => $schoolB->id]), false)
        ->assertDontSee('/setup/classes', false)
        ->assertDontSee('/setup/grades', false);

    $this->actingAs($multiRoleUser)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertDontSee('data-test="sidebar-academics"', false);
});

it('restores the matching school context during real Livewire HTTP update requests across schools', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    $user = setupUserWithAcademicYearRole($schoolA, SchoolRole::Owner);
    setupUserWithAcademicYearRole($schoolB, SchoolRole::Owner, $user);

    CurrentSchool::set($schoolA);
    $yearA = AcademicYear::factory()->for($schoolA)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    CurrentSchool::forget();

    // Act on School A via real HTTP Livewire endpoint
    $responseA = $this->actingAs($user)
        ->get(route('academics.index', ['school' => $schoolA->id]))
        ->assertOk();
    $snapshotA = academicYearsSnapshotFromHtml($responseA->getContent());

    $snapshotResponseA = $this->actingAs($user)
        ->withHeader('X-Livewire', 'true')
        ->postJson(route('default-livewire.update'), [
            '_token' => csrf_token(),
            'components' => [
                [
                    'snapshot' => json_encode($snapshotA),
                    'updates' => [],
                    'calls' => [
                        ['path' => '', 'method' => 'openEditModal', 'params' => [$yearA->id]],
                    ],
                ],
            ],
        ])
        ->assertOk();
    $editedSnapshotA = json_decode((string) $snapshotResponseA->json('components.0.snapshot'), true, 512, JSON_THROW_ON_ERROR);

    $this->actingAs($user)
        ->withHeader('X-Livewire', 'true')
        ->postJson(route('default-livewire.update'), [
            '_token' => csrf_token(),
            'components' => [
                [
                    'snapshot' => json_encode($editedSnapshotA),
                    'updates' => ['form.status' => AcademicYearStatus::Current->value],
                    'calls' => [
                        ['path' => '', 'method' => 'save', 'params' => []],
                    ],
                ],
            ],
        ])
        ->assertOk();

    expect(CurrentSchool::id())->toBeNull()
        ->and(getPermissionsTeamId())->toBeNull();

    // Act on School B via real HTTP Livewire endpoint
    $responseB = $this->actingAs($user)
        ->get(route('academics.index', ['school' => $schoolB->id]))
        ->assertOk();
    $snapshotB = academicYearsSnapshotFromHtml($responseB->getContent());

    $snapshotResponseB = $this->actingAs($user)
        ->withHeader('X-Livewire', 'true')
        ->postJson(route('default-livewire.update'), [
            '_token' => csrf_token(),
            'components' => [
                [
                    'snapshot' => json_encode($snapshotB),
                    'updates' => [],
                    'calls' => [
                        ['path' => '', 'method' => 'openEditModal', 'params' => [$yearB->id]],
                    ],
                ],
            ],
        ])
        ->assertOk();
    $editedSnapshotB = json_decode((string) $snapshotResponseB->json('components.0.snapshot'), true, 512, JSON_THROW_ON_ERROR);

    $this->actingAs($user)
        ->withHeader('X-Livewire', 'true')
        ->postJson(route('default-livewire.update'), [
            '_token' => csrf_token(),
            'components' => [
                [
                    'snapshot' => json_encode($editedSnapshotB),
                    'updates' => ['form.status' => AcademicYearStatus::Current->value],
                    'calls' => [
                        ['path' => '', 'method' => 'save', 'params' => []],
                    ],
                ],
            ],
        ])
        ->assertOk();

    expect(CurrentSchool::id())->toBeNull()
        ->and(getPermissionsTeamId())->toBeNull();

    CurrentSchool::set($schoolA);
    expect($yearA->fresh()->is_current)->toBeTrue();

    CurrentSchool::set($schoolB);
    expect($yearB->fresh()->is_current)->toBeTrue();
});

it('displays the Academics shell, renders AcademicYears child component, and refreshes header year on update', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    CurrentSchool::forget();

    $this->actingAs($owner)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'unknown']))
        ->assertOk()
        ->assertSee('data-test="school-header"', false)
        ->assertSee('href="'.route('dashboard', ['school' => $school->id]).'"', false)
        ->assertSeeInOrder(['Dashboard', 'Academics'])
        ->assertSee('Manage academic years, classes, sections, subjects, holidays, and settings.')
        ->assertDontSee('>Academic setup<', false)
        ->assertDontSee('>Academic Setup<', false)
        ->assertSee('Academic years')
        ->assertSee('data-test="tab-academic-years"', false)
        ->assertSeeLivewire(AcademicYears::class);

    actInSchoolForAcademicYears($owner, $school);

    $shell = Livewire::test(AcademicsIndex::class)
        ->assertSet('activeTab', 'academic-years')
        ->assertSee('No current academic year')
        ->call('setTab', 'unknown')
        ->assertSet('activeTab', 'academic-years');

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $year->id)
        ->set('form.status', AcademicYearStatus::Current->value)
        ->call('save')
        ->assertDispatched(AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT);

    $shell->dispatch(AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT)
        ->assertSee('Current year: 2026-27');
});

it('shows an ended-year warning in the form when selecting Current for an ended academic year', function () {
    CarbonImmutable::setTestNow('2026-10-15 10:00:00');

    try {
        $school = School::factory()->active()->create();
        $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

        CurrentSchool::set($school);
        $endedYear = AcademicYear::factory()->for($school)->create([
            'name' => '2025-26',
            'starts_on' => '2025-04-01',
            'ends_on' => '2026-03-31',
        ]);
        $activeYear = AcademicYear::factory()->for($school)->create([
            'name' => '2026-27',
            'starts_on' => '2026-04-01',
            'ends_on' => '2027-03-31',
        ]);

        actInSchoolForAcademicYears($owner, $school);

        // Both warnings render hidden and switch client-side against the school's IST date.
        Livewire::test(AcademicYearFormModal::class)
            ->call('openEditModal', $activeYear->id)
            ->set('form.status', AcademicYearStatus::Current->value)
            ->assertSet('schoolTodayDate', '2026-10-15')
            ->assertSeeHtml('x-show="willSwitchCurrent"')
            ->assertSeeHtml('data-test="current-year-warning"')
            ->assertSeeHtml('x-show="endedOn !== null"')
            ->assertSeeHtml('data-test="ended-year-warning"')
            ->assertSee('This academic year ended on __DATE__.');

        expect($activeYear->fresh()->is_current)->toBeFalse();

        Livewire::test(AcademicYearFormModal::class)
            ->call('openEditModal', $endedYear->id)
            ->set('form.status', AcademicYearStatus::Current->value)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showFormModal', false);

        expect($endedYear->fresh()->is_current)->toBeTrue();
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('requires typing the year name to close even the school sole current academic year', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $soleCurrentYear = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    actInSchoolForAcademicYears($owner, $school);

    $closingComponent = Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $soleCurrentYear->id)
        ->set('form.status', AcademicYearStatus::Closed->value)
        ->assertSee('data-test="close-year-warning"', false)
        ->assertSee('data-test="close-confirmation-input"', false);

    preg_match('/<button[^>]*data-test="close-academic-year-button"[^>]*>/s', $closingComponent->html(), $closeButtonMatch);
    expect($closeButtonMatch[0] ?? '')->toContain('x-bind:disabled="! confirmationMatches"');
    preg_match('/<button[^>]*data-test="save-academic-year-button"[^>]*>/s', $closingComponent->html(), $saveButtonMatch);
    expect($saveButtonMatch[0] ?? '')->toContain('x-show="! isClosing"');

    $closingComponent
        ->call('save')
        ->assertHasErrors(['form.close_confirmation'])
        ->set('form.close_confirmation', '2025-26')
        ->call('save')
        ->assertHasErrors(['form.close_confirmation'])
        ->set('form.close_confirmation', '2026-27')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT)
        ->assertSet('showFormModal', false);

    $reloaded = $soleCurrentYear->fresh();
    expect($reloaded->isClosed())->toBeTrue()
        ->and($reloaded->is_current)->toBeFalse()
        ->and($reloaded->status())->toBe(AcademicYearStatus::Closed);
});

it('locks name and enforces dated-record bounds when editing a populated academic year in Livewire', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    Section::factory()->for($school)->create([
        'academic_year_id' => $year->id,
    ]);
    Holiday::factory()->for($school)->create([
        'academic_year_id' => $year->id,
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
    ]);

    actInSchoolForAcademicYears($owner, $school);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $year->id)
        ->assertSet('isNameLocked', true)
        ->assertSee('data-test="name-locked-hint"', false)
        ->set('form.name', '2027-28')
        ->call('save')
        ->assertHasErrors(['form.name'])
        ->set('form.name', '2026-27')
        ->set('form.starts_on', '2026-08-16')
        ->call('save')
        ->assertHasErrors(['form.starts_on'])
        ->set('form.starts_on', '2026-04-01')
        ->set('form.ends_on', '2026-08-14')
        ->call('save')
        ->assertHasErrors(['form.ends_on']);

    expect($year->fresh()->name)->toBe('2026-27')
        ->and($year->fresh()->starts_on->toDateString())->toBe('2026-04-01')
        ->and($year->fresh()->ends_on->toDateString())->toBe('2027-03-31');
});

it('rejects tampered non-string Livewire payloads without TypeError 500s and keeps calendar view markup valid', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    actInSchoolForAcademicYears($owner, $school);

    $tamperedForm = Livewire::test(AcademicYearFormModal::class)
        ->set('form.name', null)
        ->set('form.starts_on', ['2026-04-01'])
        ->set('form.ends_on', ['2027-03-31'])
        ->set('form.status', ['invalid'])
        ->call('save')
        ->assertHasErrors(['form.name', 'form.starts_on', 'form.ends_on', 'form.status']);

    expect($tamperedForm->errors()->get('form.status'))->toHaveCount(1);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', ['bad-id'])
        ->assertNotFound();

    $component = Livewire::test(AcademicYearFormModal::class);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $component->call('openEditModal', 'not-a-valid-ulid')->assertNotFound();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $academicYearQueries = array_filter(
        $queries,
        static fn (array $entry): bool => preg_match('/["`]academic_years["`]/', $entry['query']) === 1,
    );
    expect($academicYearQueries)->toHaveCount(0);

    $view = file_get_contents(resource_path('views/livewire/academics/academic-years/index.blade.php'));
    $modalView = file_get_contents(resource_path('views/livewire/academics/academic-years/academic-year-form-modal.blade.php'));

    expect($view)->toBeString()
        ->and(str_ends_with(rtrim($view), '</div>'))->toBeTrue()
        ->and($view)->toContain('AcademicYearFormModal::OPEN_EDIT_EVENT')
        ->and($view)->toContain('$this->canCreate')
        ->and($view)->toContain('$rowActions = $this->rowActions')
        ->and($view)->toContain('$rowActions[$academicYear->id]')
        ->and($view)->not->toContain('@can(')
        ->and($view)->not->toContain('makeCurrent')
        ->and($view)->not->toContain('Read-only');

    expect($modalView)->toBeString()
        ->and(str_ends_with(rtrim($modalView), '</div>'))->toBeTrue()
        ->and($modalView)->toContain(':disabled="$isNameLocked"')
        ->and($modalView)->toContain('x-bind:disabled="$wire.isNameLocked || isClosing"')
        ->and($modalView)->toContain('wire:model="form.name"')
        ->and($modalView)->toContain('wire:model="form.status"')
        ->and($modalView)->not->toContain('wire:model.live')
        ->and($modalView)->toContain('wire:model="form.close_confirmation"')
        ->and($modalView)->toContain('<flux:error name="form.academic_year" />')
        ->and($modalView)->not->toContain('wire:click="cancel"');
});

it('falls back to the calendar tab when the tab input is not a string', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);
    actInSchoolForAcademicYears($owner, $school);

    $shell = Livewire::test(AcademicsIndex::class)
        ->call('setTab', ' Classes ')
        ->assertSet('activeTab', 'classes')
        ->call('setTab', 'unknown')
        ->assertSet('activeTab', 'academic-years')
        ->call('setTab', ['academic-years']);

    $shell->assertSet('activeTab', 'academic-years');

    expect(AcademicsTab::default())->toBe(AcademicsTab::AcademicYears);

    CurrentSchool::forget();

    $this->actingAs($owner)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => ['classes']]))
        ->assertOk()
        ->assertSeeLivewire(AcademicYears::class);
});

it('always keeps the tab query parameter in the URL including for the default calendar tab', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);
    actInSchoolForAcademicYears($owner, $school);

    $shell = Livewire::test(AcademicsIndex::class)
        ->assertSet('activeTab', 'academic-years');

    expect($shell->effects['url']['activeTab'] ?? null)->toBe([
        'as' => 'tab',
        'use' => 'replace',
        'alwaysShow' => true,
        'except' => null,
    ]);
});

it('locks the activeTab property against client-side tampering', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);
    actInSchoolForAcademicYears($owner, $school);

    expect(fn () => Livewire::test(AcademicsIndex::class)->set('activeTab', 'classes'))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('queries the current academic year once per page load when the school has none', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);
    $url = route('academics.index', ['school' => $school->id]);
    $this->actingAs($owner)->get($url)->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($owner)->get($url)->assertOk();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $currentYearQueries = array_filter(
        $queries,
        static fn (array $entry): bool => preg_match('/["`]current_flag["`] = \?/', $entry['query']) === 1,
    );
    expect($currentYearQueries)->toHaveCount(1);
});

it('refreshes the academic years tab and page header after creating an open or current academic year', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);
    actInSchoolForAcademicYears($owner, $school);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openCreateModal')
        ->set('form.name', '2027-28')
        ->set('form.starts_on', '2027-04-01')
        ->set('form.ends_on', '2028-03-31')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT);

    expect(AcademicYear::query()->where('name', '2027-28')->exists())->toBeTrue();

    Livewire::test(AcademicYearFormModal::class)
        ->call('openCreateModal')
        ->set('form.name', '2028-29')
        ->set('form.starts_on', '2028-04-01')
        ->set('form.ends_on', '2029-03-31')
        ->set('form.status', AcademicYearStatus::Current->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT);

    expect(AcademicYear::query()->where('name', '2028-29')->value('is_current'))->toBeTrue();
});

it('refreshes the academic years tab and page header after renaming or re-dating the current academic year', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);
    CurrentSchool::set($school);
    $currentYear = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    actInSchoolForAcademicYears($owner, $school);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $currentYear->id)
        ->set('form.ends_on', '2027-03-30')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT);

    expect($currentYear->fresh()->ends_on->toDateString())->toBe('2027-03-30');

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $currentYear->id)
        ->set('form.name', '2027-28')
        ->set('form.starts_on', '2027-04-01')
        ->set('form.ends_on', '2028-03-31')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT);

    expect($currentYear->fresh()->name)->toBe('2027-28');
});

it('tells the user when saving the academic year modal changed nothing', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);
    CurrentSchool::set($school);
    $openYear = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    actInSchoolForAcademicYears($owner, $school);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $openYear->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'No changes to save.');

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $openYear->id)
        ->set('form.ends_on', '2027-03-30')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Academic year updated.');
});

it('renders the empty academic years state row inside the table for both owners and read-only viewers', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithAcademicYearRole($school, $role);

    $this->actingAs($user)
        ->get(route('academics.index', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="empty-academic-years-row"', false)
        ->assertSee('No academic year found');
})->with([
    'Owner' => [SchoolRole::Owner],
    'Teacher' => [SchoolRole::Teacher],
]);

it('shows the add academic year button in the empty state only to users who can create academic years', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);
    $teacher = setupUserWithAcademicYearRole($school, SchoolRole::Teacher);
    $url = route('academics.index', ['school' => $school->id]);

    $this->actingAs($owner)
        ->get($url)
        ->assertOk()
        ->assertSee('No academic year found')
        ->assertSee('data-test="add-academic-year-button"', false);

    $this->actingAs($teacher)
        ->get($url)
        ->assertOk()
        ->assertSee('No academic year found')
        ->assertDontSee('data-test="add-academic-year-button"', false);
});

it('renders requested setup tabs cleanly via HTTP GET and switches tabs over Livewire HTTP updates', function (string $tab, string $expectedContent) {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    $initialResponse = $this->actingAs($owner)
        ->get(route('academics.index', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('aria-label="Academics sections"', false)
        ->assertSee('aria-current="page"', false)
        ->assertSee("wire:click=\"setTab('{$tab}')\"", false)
        ->assertDontSee('@js(', false)
        ->assertSee('wire:snapshot=', false);

    preg_match_all('/wire:snapshot="([^"]+)"/', $initialResponse->getContent(), $matches);
    $setupSnapshot = null;

    foreach ($matches[1] as $encoded) {
        $decoded = json_decode(html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5), true);
        if (($decoded['memo']['name'] ?? null) === 'academics') {
            $setupSnapshot = $decoded;
            break;
        }
    }

    expect($setupSnapshot)->not->toBeNull();

    $updateResponse = $this->actingAs($owner)
        ->postJson(
            route('default-livewire.update'),
            [
                '_token' => csrf_token(),
                'components' => [
                    [
                        'snapshot' => json_encode($setupSnapshot),
                        'updates' => [],
                        'calls' => [
                            ['path' => '', 'method' => 'setTab', 'params' => [$tab]],
                        ],
                    ],
                ],
            ],
            headers: ['X-Livewire' => 'true'],
        )
        ->assertOk();

    expect((string) $updateResponse->json('components.0.effects.html'))
        ->toContain($expectedContent)
        ->toContain('aria-current="page"');

    $updatedSnapshot = json_decode((string) $updateResponse->json('components.0.snapshot'), true, 512, JSON_THROW_ON_ERROR);

    $backToCalendarResponse = $this->actingAs($owner)
        ->postJson(
            route('default-livewire.update'),
            [
                '_token' => csrf_token(),
                'components' => [
                    [
                        'snapshot' => json_encode($updatedSnapshot),
                        'updates' => [],
                        'calls' => [
                            ['path' => '', 'method' => 'setTab', 'params' => ['academic-years']],
                        ],
                    ],
                ],
            ],
            headers: ['X-Livewire' => 'true'],
        )
        ->assertOk();

    expect((string) $backToCalendarResponse->json('components.0.effects.html'))
        ->toContain('Add academic year');

    $this->actingAs($owner)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => $tab]))
        ->assertOk()
        ->assertSee($expectedContent);
})->with([
    'classes' => ['classes', 'No class found'],
    'sections' => ['sections', 'No section found'],
    'holidays' => ['holidays', 'No holiday found'],
]);

it('detects stale concurrent edits and handles deleted academic years gracefully in Livewire', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);
    $otherAdmin = setupUserWithAcademicYearRole($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    actInSchoolForAcademicYears($owner, $school);

    expect(fn () => Livewire::test(AcademicYearFormModal::class)->set('editingVersion', 'tampered'))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    $component = Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $year->id);

    $freshYear = $year->fresh();
    app(UpdateAcademicYear::class)->handle($otherAdmin, $freshYear, [
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-30',
        'status' => AcademicYearStatus::Current->value,
        'expected_version' => $freshYear->versionToken(),
    ]);

    $component
        ->set('form.ends_on', '2027-03-29')
        ->call('save')
        ->assertHasErrors(['form.academic_year']);

    expect($year->fresh()->is_current)->toBeTrue()
        ->and($year->fresh()->ends_on->toDateString())->toBe('2027-03-30');

    // Concurrent record creation locks the year name cleanly on the next failed save.
    $concurrentlyLinkedYear = AcademicYear::factory()->for($school)->create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);

    $linkedRaceComponent = Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $concurrentlyLinkedYear->id)
        ->assertSet('isNameLocked', false);

    Section::factory()->for($school)->create([
        'academic_year_id' => $concurrentlyLinkedYear->id,
    ]);

    $linkedRaceComponent
        ->set('form.name', '2028-29')
        ->set('form.ends_on', '2028-04-05')
        ->call('save')
        ->assertHasErrors(['form.name'])
        ->assertSet('isNameLocked', true)
        ->assertSet('form.name', '2027-28')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false);

    expect($concurrentlyLinkedYear->fresh()->name)->toBe('2027-28')
        ->and($concurrentlyLinkedYear->fresh()->ends_on->toDateString())->toBe('2028-04-05');

    // Concurrent deletion of an unlinked open year closes the modal without crashing.
    $openYear = AcademicYear::factory()->for($school)->create([
        'name' => '2029-30',
        'starts_on' => '2029-04-01',
        'ends_on' => '2030-03-31',
    ]);

    $deleteRaceComponent = Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $openYear->id);

    $openYear->delete();

    $deleteRaceComponent
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null);
});

it('omits stat cards above the calendar table while maintaining current-school isolation', function (SchoolRole $role) {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $user = setupUserWithAcademicYearRole($schoolA, $role);

    // Empty state before any academic year exists
    actInSchoolForAcademicYears($user, $schoolA);

    Livewire::test(AcademicYears::class)
        ->assertDontSeeHtml('data-test="academic-years-stats"')
        ->assertDontSeeHtml('data-test="stat-total-academic-years"')
        ->assertDontSeeHtml('data-test="stat-current-academic-year"')
        ->assertDontSeeHtml('data-test="stat-open-academic-years"');

    // Populate School B to ensure foreign school years are never leaked
    CurrentSchool::set($schoolB);
    AcademicYear::factory()->for($schoolB)->current()->create([
        'name' => '2030-31',
        'starts_on' => '2030-04-01',
        'ends_on' => '2031-03-31',
    ]);

    CurrentSchool::set($schoolA);
    AcademicYear::factory()->for($schoolA)->closed()->create([
        'name' => '2024-25',
        'starts_on' => '2024-04-01',
        'ends_on' => '2025-03-31',
    ]);
    AcademicYear::factory()->for($schoolA)->current()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);
    AcademicYear::factory()->for($schoolA)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    actInSchoolForAcademicYears($user, $schoolA);

    Livewire::test(AcademicYears::class)
        ->assertDontSeeHtml('data-test="academic-years-stats"')
        ->assertSee('2025-26')
        ->assertDontSee('2030-31');
})->with([
    'Owner' => [SchoolRole::Owner],
    'Teacher' => [SchoolRole::Teacher],
]);

it('filters academic calendar rows by search text and lifecycle status', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithAcademicYearRole($school, $role);

    CurrentSchool::set($school);
    AcademicYear::factory()->for($school)->closed()->create([
        'name' => '2024-25',
        'starts_on' => '2024-04-01',
        'ends_on' => '2025-03-31',
    ]);
    AcademicYear::factory()->for($school)->current()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);
    AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    actInSchoolForAcademicYears($user, $school);

    $component = Livewire::test(AcademicYears::class)
        ->assertSeeHtml('data-test="academic-years-search"')
        ->assertSeeHtml('data-test="academic-years-status-filter"')
        ->assertDontSeeHtml('data-test="reset-academic-years-filters"')
        ->assertSet('hasActiveFilters', false);

    expect($component->get('filteredAcademicYears')->pluck('name')->all())
        ->toBe(['2026-27', '2025-26', '2024-25']);

    // Partial trimmed search filters table rows cleanly
    $component
        ->set('search', ' 2026 ')
        ->assertSet('hasActiveFilters', true);

    expect($component->get('filteredAcademicYears')->pluck('name')->all())
        ->toBe(['2026-27']);

    // Filter by Closed status only (Clear filters button appears; Closed rows are read-only, so only the Owner, who may
    // reopen them, keeps the Actions column)
    $component
        ->set('search', '')
        ->set('statusFilter', AcademicYearStatus::Closed->value)
        ->assertSeeHtml('data-test="reset-academic-years-filters"')
        ->assertSet('hasActiveFilters', true)
        ->assertSet('canActOnRows', $role === SchoolRole::Owner);

    expect($component->get('filteredAcademicYears')->pluck('name')->all())
        ->toBe(['2024-25']);

    // Filter by Current status only
    $component->set('statusFilter', AcademicYearStatus::Current->value);

    expect($component->get('filteredAcademicYears')->pluck('name')->all())
        ->toBe(['2025-26']);

    // Filter by Open status only
    $component->set('statusFilter', AcademicYearStatus::Open->value);

    expect($component->get('filteredAcademicYears')->pluck('name')->all())
        ->toBe(['2026-27']);

    // Mismatched search + status combination displays filtered empty state with Clear filters action
    $component
        ->set('search', '2026')
        ->set('statusFilter', AcademicYearStatus::Closed->value)
        ->assertSee('No academic year found')
        ->assertSeeHtml('data-test="reset-academic-years-filters"');

    expect($component->get('filteredAcademicYears'))->toHaveCount(0);

    // Reset filters restores all rows cleanly and hides Clear filters button
    $component
        ->call('resetFilters')
        ->assertSet('search', '')
        ->assertSet('statusFilter', '')
        ->assertSet('hasActiveFilters', false)
        ->assertDontSeeHtml('data-test="reset-academic-years-filters"');

    expect($component->get('filteredAcademicYears')->pluck('name')->all())
        ->toBe(['2026-27', '2025-26', '2024-25']);

    // Unknown status filter and non-string payloads fall back safely without throwing TypeError
    $component
        ->set('statusFilter', 'unexpected')
        ->assertSet('statusFilter', '')
        ->assertSet('hasActiveFilters', false);

    $component
        ->set('search', ['unexpected'])
        ->set('statusFilter', null)
        ->assertSet('search', '')
        ->assertSet('statusFilter', '')
        ->assertSet('hasActiveFilters', false);

    expect($component->get('filteredAcademicYears')->pluck('name')->all())
        ->toBe(['2026-27', '2025-26', '2024-25']);
})->with([
    'Owner' => [SchoolRole::Owner],
    'Teacher' => [SchoolRole::Teacher],
]);

it('clamps oversized search queries and cleans up edit state when dismissing or tampering with showFormModal', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);
    $teacher = setupUserWithAcademicYearRole($school, SchoolRole::Teacher);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    actInSchoolForAcademicYears($owner, $school);

    $component = Livewire::test(AcademicYears::class)
        ->set('search', str_repeat('2', 250));

    expect(mb_strlen((string) $component->get('search')))->toBe(100);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $year->id)
        ->set('form.name', 'invalid')
        ->call('save')
        ->assertHasErrors(['form.name'])
        ->set('showFormModal', false)
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('editingOriginalName', null)
        ->assertSet('editingVersion', null)
        ->assertSet('form.name', '');

    actInSchoolForAcademicYears($teacher, $school);

    Livewire::test(AcademicYearFormModal::class)
        ->set('showFormModal', true)
        ->assertSet('showFormModal', false);

    Livewire::test(AcademicYears::class)
        ->assertSet('canManage', false)
        ->assertDontSeeLivewire(AcademicYearFormModal::class);
});

it('skips redundant linked-data queries on non-name edit failures and closes the modal when concurrently closed', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);
    $otherAdmin = setupUserWithAcademicYearRole($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    $linkedYear = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    Section::factory()->for($school)->create([
        'academic_year_id' => $linkedYear->id,
    ]);
    $unlinkedYear = AcademicYear::factory()->for($school)->create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);

    actInSchoolForAcademicYears($owner, $school);

    $linkedComponent = Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $linkedYear->id)
        ->assertSet('isNameLocked', true);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $linkedComponent
        ->set('form.ends_on', '2026-03-01')
        ->call('save')
        ->assertHasErrors(['form.ends_on']);
    $linkedFailureQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(array_filter(
        $linkedFailureQueries,
        static fn (array $entry): bool => str_contains($entry['query'], 'has_linked_data'),
    ))->toHaveCount(1);

    $unlinkedComponent = Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $unlinkedYear->id)
        ->assertSet('isNameLocked', false);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $unlinkedComponent
        ->set('form.ends_on', '2027-03-01')
        ->call('save')
        ->assertHasErrors(['form.ends_on']);
    $unlinkedFailureQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(array_filter(
        $unlinkedFailureQueries,
        static fn (array $entry): bool => str_contains($entry['query'], 'has_linked_data'),
    ))->toHaveCount(1);

    // Concurrent edit version conflicts skip has_linked_data completely and refresh the underlying cache.
    $versionRaceComponent = Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $unlinkedYear->id);

    $freshUnlinked = $unlinkedYear->fresh();
    app(UpdateAcademicYear::class)->handle($otherAdmin, $freshUnlinked, [
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-30',
        'status' => AcademicYearStatus::Open->value,
        'expected_version' => $freshUnlinked->versionToken(),
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $versionRaceComponent
        ->set('form.ends_on', '2028-03-29')
        ->call('save')
        ->assertHasErrors(['form.academic_year']);
    $versionRaceQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(array_filter(
        $versionRaceQueries,
        static fn (array $entry): bool => str_contains($entry['query'], 'has_linked_data'),
    ))->toHaveCount(0);

    // Concurrent close resets the modal cleanly without entering lockSchool() when already closed before save
    $closeRaceComponent = Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $unlinkedYear->id);

    $freshUnlinkedForClose = $unlinkedYear->fresh();
    app(UpdateAcademicYear::class)->handle($otherAdmin, $freshUnlinkedForClose, [
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-30',
        'status' => AcademicYearStatus::Closed->value,
        'close_confirmation' => '2027-28',
        'expected_version' => $freshUnlinkedForClose->versionToken(),
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $closeRaceComponent
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT)
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null);
    $staleCloseQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $lockQueries = array_filter(
        $staleCloseQueries,
        static fn (array $entry): bool => str_contains(strtolower($entry['query']), 'for update'),
    );

    expect($unlinkedYear->fresh()->isClosed())->toBeTrue()
        ->and($lockQueries)->toHaveCount(0);
});

it('keeps form modal available when closed filter hides actions and gates Current status on makeCurrent permission', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    AcademicYear::factory()->for($school)->closed()->create([
        'name' => '2024-25',
        'starts_on' => '2024-04-01',
        'ends_on' => '2025-03-31',
    ]);
    $currentYear = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);
    $openYear = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    actInSchoolForAcademicYears($owner, $school);

    // The Owner keeps an action on closed rows: Reopen.
    Livewire::test(AcademicYears::class)
        ->assertSeeLivewire(AcademicYearFormModal::class)
        ->set('statusFilter', AcademicYearStatus::Closed->value)
        ->assertSet('canActOnRows', true)
        ->assertSet('canManage', true);

    $policyWithoutMakeCurrent = new class extends AcademicYearPolicy
    {
        public function makeCurrent(User $user, ?AcademicYear $academicYear = null): bool
        {
            return false;
        }
    };

    Gate::policy(AcademicYear::class, $policyWithoutMakeCurrent::class);

    try {
        $createOptions = Livewire::test(AcademicYearFormModal::class)
            ->call('openCreateModal')
            ->get('statusOptions');

        $editOpenOptions = Livewire::test(AcademicYearFormModal::class)
            ->call('openEditModal', $openYear->id)
            ->get('statusOptions');

        $editCurrentOptions = Livewire::test(AcademicYearFormModal::class)
            ->call('openEditModal', $currentYear->id)
            ->get('statusOptions');
    } finally {
        Gate::policy(AcademicYear::class, AcademicYearPolicy::class);
    }

    expect($createOptions)->toBe([AcademicYearStatus::Open])
        ->and($editOpenOptions)->toBe([AcademicYearStatus::Open, AcademicYearStatus::Closed])
        ->and($editCurrentOptions)->toBe([
            AcademicYearStatus::Open,
            AcademicYearStatus::Current,
            AcademicYearStatus::Closed,
        ]);
});

it('isolates visible AcademicsTabs per school for the same user and avoids duplicate has_linked_data on name errors', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $user = User::factory()->create();

    setupUserWithAcademicYearRole($schoolA, SchoolRole::Owner, $user);
    setupUserWithAcademicYearRole($schoolB, SchoolRole::Parent, $user);

    actInSchoolForAcademicYears($user, $schoolA);
    expect(AcademicsTab::visibleTo($user))->toBe([
        AcademicsTab::AcademicYears,
        AcademicsTab::Classes,
        AcademicsTab::Sections,
        AcademicsTab::Subjects,
        AcademicsTab::Holidays,
        AcademicsTab::Settings,
    ]);

    actInSchoolForAcademicYears($user, $schoolB);
    expect(AcademicsTab::visibleTo($user))->toBe([]);

    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);

    $year = AcademicYear::factory()->for($schoolA)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $owner = setupUserWithAcademicYearRole($schoolA, SchoolRole::Owner);
    actInSchoolForAcademicYears($owner, $schoolA);

    $component = Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $year->id)
        ->assertSet('isNameLocked', false);

    Section::factory()->for($schoolA)->create([
        'academic_year_id' => $year->id,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $component
        ->set('form.name', '2027-28')
        ->call('save')
        ->assertHasErrors(['form.name'])
        ->assertSet('isNameLocked', true)
        ->assertSet('form.name', '2026-27');
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(array_filter(
        $queries,
        static fn (array $entry): bool => str_contains($entry['query'], 'has_linked_data'),
    ))->toHaveCount(1);
});

it('rejects closing with unsaved edits and routes locked-name start-year tolerance errors to starts_on', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $linkedYear = AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $closableYear = AcademicYear::factory()->for($school)->create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);
    Section::factory()->for($school)->create([
        'academic_year_id' => $linkedYear->id,
    ]);

    actInSchoolForAcademicYears($owner, $school);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $linkedYear->id)
        ->set('form.starts_on', '2024-04-01')
        ->call('save')
        ->assertHasErrors(['form.starts_on'])
        ->assertHasNoErrors(['form.name']);

    // The browser resets name and date edits when Closed is picked; the server still rejects a close that carries them.
    Livewire::test(AcademicYearFormModal::class)
        ->call('openEditModal', $closableYear->id)
        ->assertSeeHtml('x-show="discardedEdits"')
        ->assertSeeHtml('data-test="close-discarded-edits-hint"')
        ->set('form.ends_on', '2028-04-30')
        ->set('form.status', AcademicYearStatus::Closed->value)
        ->set('form.close_confirmation', '2027-28')
        ->call('save')
        ->assertHasErrors(['form.status'])
        ->set('form.ends_on', '2028-03-31')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false);

    expect($closableYear->fresh()->isClosed())->toBeTrue()
        ->and($closableYear->fresh()->ends_on->toDateString())->toBe('2028-03-31');
});

it('falls back to the next visible setup tab during hydrate when active tab permission is revoked mid-session', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    actInSchoolForAcademicYears($owner, $school);

    $component = Livewire::test(AcademicsIndex::class)
        ->assertSet('activeTab', AcademicsTab::AcademicYears->value);

    $switchComponent = Livewire::test(AcademicsIndex::class)
        ->assertSet('activeTab', AcademicsTab::AcademicYears->value);

    $revokedAcademicYearPolicy = new class extends AcademicYearPolicy
    {
        public function viewAny(User $user): bool
        {
            return false;
        }
    };

    Gate::policy(AcademicYear::class, $revokedAcademicYearPolicy::class);

    try {
        $component->call('refreshCurrentAcademicYear')
            ->assertSet('activeTab', AcademicsTab::Classes->value)
            ->assertOk();

        $switchComponent->call('setTab', AcademicsTab::Classes->value)
            ->assertSet('activeTab', AcademicsTab::Classes->value)
            ->assertSeeLivewire(Classes::class)
            ->assertOk();
    } finally {
        Gate::policy(AcademicYear::class, AcademicYearPolicy::class);
    }
});

it('renders the status select test selector and keeps client-side warnings cloaked before Alpine mounts', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    actInSchoolForAcademicYears($owner, $school);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openCreateModal')
        ->assertSeeHtml('data-test="academic-year-status-select"')
        ->assertSeeHtml('<div x-show="willSwitchCurrent" x-cloak data-test="current-year-warning">')
        ->assertSeeHtml('<div x-show="endedOn !== null" x-cloak data-test="ended-year-warning">')
        ->assertDontSeeHtml('data-test="close-year-section"');
});

it('renders compiled JavaScript expressions without raw @js directives on Flux buttons', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);
    $academicYear = AcademicYear::factory()->for($school)->create();

    actInSchoolForAcademicYears($owner, $school);

    Livewire::test(AcademicYears::class)
        ->assertDontSeeHtml('@js(')
        ->assertSeeHtml("data-test=\"edit-academic-year-{$academicYear->id}\"")
        ->assertSeeHtml(AcademicYearFormModal::OPEN_EDIT_EVENT);

    Livewire::test(AcademicYearFormModal::class)
        ->call('openCreateModal')
        ->assertDontSeeHtml('@js(')
        ->assertSeeHtml("closedStatus: 'closed'");
});

it('sorts academic years by name ascending and descending and ignores tampered sort payloads', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithAcademicYearRole($school, SchoolRole::Owner);

    AcademicYear::factory()->for($school)->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);
    AcademicYear::factory()->for($school)->create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);
    AcademicYear::factory()->for($school)->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    actInSchoolForAcademicYears($owner, $school);

    Livewire::test(AcademicYears::class)
        ->assertSet('sortBy', AcademicYears::SORT_NAME)
        ->assertSet('sortDirection', 'desc')
        ->assertSeeHtml('data-test="sort-academic-years-name"')
        ->assertSeeHtml('aria-sort="descending"')
        ->assertSeeInOrder(['2027-28', '2026-27', '2025-26'])
        ->call('sort', 'name')
        ->assertSet('sortDirection', 'asc')
        ->assertSeeHtml('aria-sort="ascending"')
        ->assertSeeInOrder(['2025-26', '2026-27', '2027-28'])
        ->call('sort', 'name')
        ->assertSet('sortDirection', 'desc')
        ->assertSeeInOrder(['2027-28', '2026-27', '2025-26'])
        ->call('sort', 'invalid')
        ->assertSet('sortBy', AcademicYears::SORT_NAME)
        ->assertSet('sortDirection', 'desc')
        ->set('sortBy', ['bad'])
        ->assertSet('sortBy', AcademicYears::SORT_NAME)
        ->set('sortDirection', 'sideways')
        ->assertSet('sortDirection', 'desc')
        ->assertSeeInOrder(['2027-28', '2026-27', '2025-26']);
});
