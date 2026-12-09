<?php

use App\Enums\SchoolRole;
use App\Enums\SubjectKind;
use App\Livewire\Setup\Subjects;
use App\Models\Activity;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

require_once __DIR__.'/Concerns/SubjectTestHelpers.php';

it('redirects guests to login when visiting the subjects setup page', function () {
    $school = School::factory()->active()->create();

    $this->get(route('setup.subjects', ['school' => $school->id]))
        ->assertRedirect(route('login'));
});

it('returns 404 when a non-member visits the subjects setup page', function () {
    $this->seed(PermissionSeeder::class);

    $school = School::factory()->active()->create();
    $outsider = User::factory()->create();

    $this->actingAs($outsider)
        ->get(route('setup.subjects', ['school' => $school->id]))
        ->assertNotFound();
});

it('forbids Parent and Student roles from opening the subjects setup page', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSubjectRole($school, $role);

    $this->actingAs($user)
        ->get(route('setup.subjects', ['school' => $school->id]))
        ->assertForbidden();
})->with([
    'Parent' => [SchoolRole::Parent],
    'Student' => [SchoolRole::Student],
]);

it('allows Teacher and Accountant to view subjects without management controls', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSubjectRole($school, $role);

    CurrentSchool::set($school);
    $subject = Subject::factory()->for($school)->create([
        'name' => 'Mathematics',
        'code' => '041',
        'kind' => SubjectKind::Scholastic,
    ]);
    CurrentSchool::forget();

    $this->actingAs($user)
        ->get(route('setup.subjects', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('Mathematics')
        ->assertSee('041')
        ->assertDontSee('data-test="add-standard-subjects-button"', false)
        ->assertDontSee('data-test="add-subject-button"', false)
        ->assertDontSee('data-test="edit-subject-'.$subject->id.'"', false)
        ->assertDontSee('data-test="archive-subject-'.$subject->id.'"', false);
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
]);

it('forbids Teacher and Accountant from mutating subjects through Livewire actions', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSubjectRole($school, $role);

    CurrentSchool::set($school);
    $activeSubject = Subject::factory()->for($school)->create(['name' => 'English']);
    $archivedSubject = Subject::factory()->for($school)->archived()->create(['name' => 'Old Typing']);

    actInSchoolForSubjects($user, $school);

    Livewire::test(Subjects::class)
        ->call('openCreateModal')
        ->assertForbidden();

    Livewire::test(Subjects::class)
        ->call('openEditModal', $activeSubject->id)
        ->assertForbidden();

    Livewire::test(Subjects::class)
        ->set('name', 'Chemistry')
        ->set('code', '043')
        ->set('kind', SubjectKind::Scholastic->value)
        ->call('save')
        ->assertForbidden();

    Livewire::test(Subjects::class)
        ->call('createStandardSubjects')
        ->assertForbidden();

    Livewire::test(Subjects::class)
        ->call('archive', $activeSubject->id)
        ->assertForbidden();

    Livewire::test(Subjects::class)
        ->call('restore', $archivedSubject->id)
        ->assertForbidden();

    expect($activeSubject->fresh()->isArchived())->toBeFalse()
        ->and($archivedSubject->fresh()->isArchived())->toBeTrue();
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
]);

it('allows Owner and Admin to manage subjects, standard subjects, archive/restore with audit logs', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSubjectRole($school, $role);

    CurrentSchool::set($school);

    $this->actingAs($user)
        ->get(route('setup.subjects', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="add-standard-subjects-button"', false)
        ->assertSee('data-test="add-subject-button"', false);

    actInSchoolForSubjects($user, $school);

    Livewire::test(Subjects::class)
        ->call('createStandardSubjects')
        ->assertHasNoErrors();
    expect(Subject::count())->toBe(17);

    Livewire::test(Subjects::class)
        ->call('createStandardSubjects')
        ->assertHasNoErrors();
    expect(Subject::count())->toBe(17);

    Livewire::test(Subjects::class)
        ->call('openCreateModal')
        ->assertSet('showFormModal', true)
        ->set('name', 'Robotics Lab')
        ->set('code', 'ROB-101')
        ->set('kind', SubjectKind::CoScholastic->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('name', '')
        ->assertSet('code', '');

    $custom = Subject::where('name', 'Robotics Lab')->first();
    expect($custom)->not->toBeNull()
        ->and($custom->code)->toBe('ROB-101')
        ->and($custom->kind)->toBe(SubjectKind::CoScholastic);

    Livewire::test(Subjects::class)
        ->call('openEditModal', $custom->id)
        ->assertSet('editingId', $custom->id)
        ->set('name', 'Applied Robotics')
        ->set('code', '')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editingId', null);

    expect($custom->fresh()->name)->toBe('Applied Robotics')
        ->and($custom->fresh()->code)->toBeNull();

    // Archive and restore
    Livewire::test(Subjects::class)
        ->call('archive', $custom->id)
        ->assertHasNoErrors();
    expect($custom->fresh()->isArchived())->toBeTrue();

    Livewire::test(Subjects::class)
        ->call('restore', $custom->id)
        ->assertHasNoErrors();
    expect($custom->fresh()->isArchived())->toBeFalse();

    $archiveAudit = Activity::where('log_name', 'subject')
        ->where('subject_id', $custom->id)
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($archiveAudit)->not->toBeNull()
        ->and($archiveAudit->school_id)->toBe($school->id)
        ->and($archiveAudit->causer_id)->toBe($user->id);
})->with([
    'Owner' => [SchoolRole::Owner],
    'Admin' => [SchoolRole::Admin],
]);

it('blocks IDOR attempts against another schools subjects in Livewire and over HTTP', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $ownerA = setupUserWithSubjectRole($schoolA, SchoolRole::Owner);

    CurrentSchool::set($schoolB);
    $subjectB = Subject::factory()->for($schoolB)->create(['name' => 'Foreign Subject']);

    actInSchoolForSubjects($ownerA, $schoolA);

    Livewire::test(Subjects::class)
        ->call('openEditModal', $subjectB->id)
        ->assertNotFound();

    Livewire::test(Subjects::class)
        ->call('archive', $subjectB->id)
        ->assertNotFound();

    Livewire::test(Subjects::class)
        ->call('restore', $subjectB->id)
        ->assertNotFound();

    $pageResponse = $this->actingAs($ownerA)
        ->get(route('setup.subjects', ['school' => $schoolA->id]))
        ->assertOk();

    preg_match('/wire:snapshot="([^"]+)"/', $pageResponse->getContent(), $matches);
    expect($matches)->toHaveKey(1);

    $snapshot = json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5), true);

    $this->actingAs($ownerA)
        ->withHeader('X-Livewire', 'true')
        ->postJson(route('default-livewire.update'), [
            '_token' => csrf_token(),
            'components' => [
                [
                    'snapshot' => json_encode($snapshot),
                    'updates' => [],
                    'calls' => [
                        ['path' => '', 'method' => 'archive', 'params' => [$subjectB->id]],
                    ],
                ],
            ],
        ])
        ->assertNotFound();

    expect(CurrentSchool::id())->toBeNull()
        ->and(getPermissionsTeamId())->toBeNull();

    CurrentSchool::set($schoolB);
    expect($subjectB->fresh()->isArchived())->toBeFalse();
});

it('locks editingId against client-side tampering on Subjects', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSubjectRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $subject = Subject::factory()->for($school)->create();

    actInSchoolForSubjects($owner, $school);

    expect(fn () => Livewire::test(Subjects::class)->set('editingId', $subject->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('validates duplicate subject names/codes, resets form state on cancel, and escapes output', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSubjectRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $existing = Subject::factory()->for($school)->create([
        'name' => '<script>alert(1)</script>',
        'code' => '041',
    ]);

    actInSchoolForSubjects($owner, $school);

    Livewire::test(Subjects::class)
        ->set('name', '<script>alert(1)</script>')
        ->set('code', '041')
        ->set('kind', SubjectKind::Scholastic->value)
        ->call('save')
        ->assertHasErrors(['name', 'code']);

    Livewire::test(Subjects::class)
        ->call('openEditModal', $existing->id)
        ->set('name', '')
        ->call('save')
        ->assertHasErrors(['name'])
        ->call('cancel')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('name', '')
        ->assertSet('code', '');

    CurrentSchool::forget();

    $content = $this->actingAs($owner)
        ->get(route('setup.subjects', ['school' => $school->id]))
        ->assertOk()
        ->getContent();

    expect($content)
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('<script>alert(1)</script>');
});

it('shows the Academic Setup sidebar group according to per-school permissions', function () {
    $this->seed(PermissionSeeder::class);

    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    $user = setupUserWithSubjectRole($schoolA, SchoolRole::Teacher);
    setupUserWithSubjectRole($schoolB, SchoolRole::Parent, $user);

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $schoolA->id]))
        ->assertOk()
        ->assertDontSee(' data-flux-sidebar-group', false)
        ->assertSee('data-test="sidebar-academics"', false)
        ->assertSee(route('setup.academic-setup', ['school' => $schoolA->id]), false);

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $schoolB->id]))
        ->assertOk()
        ->assertDontSee('data-test="sidebar-academics"', false)
        ->assertDontSee(route('setup.academic-setup', ['school' => $schoolB->id]), false);
});
