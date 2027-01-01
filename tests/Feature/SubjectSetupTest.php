<?php

use App\Actions\Subjects\UpdateSubject;
use App\Enums\SchoolRole;
use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use App\Livewire\Academics\Subjects\Index as Subjects;
use App\Livewire\Academics\Subjects\SubjectFormModal;
use App\Models\Activity;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

require_once __DIR__.'/Concerns/SubjectTestHelpers.php';

it('redirects guests to login and enforces role & membership permissions on the Subjects academics tab', function () {
    $this->seed(PermissionSeeder::class);

    expect(Route::has('setup.subjects'))->toBeFalse();

    $school = School::factory()->active()->create();
    $subjectsUrl = route('academics.index', ['school' => $school->id, 'tab' => 'subjects']);

    $this->get($subjectsUrl)->assertRedirect(route('login'));

    $outsider = User::factory()->create();
    $this->actingAs($outsider)->get($subjectsUrl)->assertNotFound();

    foreach ([SchoolRole::Parent, SchoolRole::Student] as $role) {
        $deniedUser = setupUserWithSubjectRole($school, $role);
        $this->actingAs($deniedUser)->get($subjectsUrl)->assertForbidden();
    }
});

it('allows Teacher and Accountant to view subjects without management controls or mutations', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSubjectRole($school, $role);

    CurrentSchool::set($school);
    $activeSubject = Subject::factory()->for($school)->create([
        'name' => 'Mathematics',
        'code' => '041',
        'kind' => SubjectKind::Scholastic,
    ]);
    $inactiveSubject = Subject::factory()->for($school)->inactive()->create([
        'name' => 'Old Typing',
        'code' => null,
        'kind' => SubjectKind::CoScholastic,
    ]);
    CurrentSchool::forget();

    $this->actingAs($user)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'subjects']))
        ->assertOk()
        ->assertSeeLivewire(Subjects::class)
        ->assertSeeInOrder(['Subject', 'Code', 'Category', 'Status'])
        ->assertSeeInOrder(['Mathematics', '041', 'Scholastic', 'Active'])
        ->assertSeeInOrder(['Old Typing', '—', 'Co-Scholastic', 'Inactive'])
        ->assertDontSee('data-test="add-subject-button"', false)
        ->assertDontSee('data-test="edit-subject-'.$activeSubject->id.'"', false)
        ->assertDontSee('data-test="edit-subject-'.$inactiveSubject->id.'"', false);

    actInSchoolForSubjects($user, $school);

    Livewire::test(SubjectFormModal::class)
        ->call('openCreateModal')
        ->assertForbidden();

    Livewire::test(SubjectFormModal::class)
        ->call('openEditModal', $activeSubject->id)
        ->assertForbidden();

    Livewire::test(SubjectFormModal::class)
        ->set('form.name', 'Chemistry')
        ->set('form.code', '043')
        ->set('form.kind', SubjectKind::Scholastic->value)
        ->call('save')
        ->assertForbidden();
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
]);

it('allows Owner and Admin to filter, create/edit/inactivate/reactivate subjects, and record audit logs', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSubjectRole($school, $role);

    CurrentSchool::set($school);

    $this->actingAs($user)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'subjects']))
        ->assertOk()
        ->assertSeeLivewire(Subjects::class)
        ->assertSee('No subject found')
        ->assertSee('data-test="add-subject-button"', false);

    Subject::factory()->for($school)->create([
        'name' => 'Mathematics',
        'code' => '041',
        'kind' => SubjectKind::Scholastic,
    ]);
    Subject::factory()->for($school)->coScholastic()->create([
        'name' => 'Art Education',
    ]);

    actInSchoolForSubjects($user, $school);

    // Search, kind filter, status filter, and tampered filter reset on the tab.
    Livewire::test(Subjects::class)
        ->assertSeeLivewire(SubjectFormModal::class)
        ->assertSeeHtml(SubjectFormModal::OPEN_CREATE_EVENT)
        ->set('search', 'Math')
        ->assertSee('Mathematics')
        ->assertDontSee('Art Education')
        ->set('search', '')
        ->set('kindFilter', SubjectKind::CoScholastic->value)
        ->assertSee('Art Education')
        ->assertDontSee('Mathematics')
        ->set('kindFilter', 'bogus')
        ->assertSet('kindFilter', '')
        ->set('statusFilter', SubjectStatus::Inactive->value)
        ->assertSeeHtml('data-test="empty-subjects-row"')
        ->assertSee('No subject found')
        ->call('resetFilters')
        ->assertSet('search', '')
        ->assertSet('kindFilter', '')
        ->assertSet('statusFilter', '');

    // Create from the modal component, which Livewire's wire:submit guards against double submits.
    Livewire::test(SubjectFormModal::class)
        ->call('openCreateModal')
        ->assertSet('showFormModal', true)
        ->assertSeeHtml('wire:submit="save"')
        ->assertSeeHtml('data-test="save-subject-button"')
        ->assertDontSee('data-test="subject-status-select"', false)
        ->set('form.name', 'Robotics Lab')
        ->set('form.code', 'ROB-101')
        ->set('form.kind', SubjectKind::CoScholastic->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(SubjectFormModal::SUBJECTS_CHANGED_EVENT)
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('form.name', '')
        ->assertSet('form.code', '');

    $custom = Subject::where('name', 'Robotics Lab')->firstOrFail();
    expect($custom->code)->toBe('ROB-101')
        ->and($custom->kind)->toBe(SubjectKind::CoScholastic)
        ->and($custom->isActive())->toBeTrue();

    // Edit details + mark inactive (the warning callout toggles client-side) + reactivate via status selector.
    Livewire::test(SubjectFormModal::class)
        ->call('openEditModal', $custom->id)
        ->assertSet('editingId', $custom->id)
        ->assertSeeHtml('data-test="subject-status-select"')
        ->assertSeeHtml('x-show="willInactivate"')
        ->assertSeeHtml('data-test="inactivate-subject-warning"')
        ->set('form.name', 'Applied Robotics')
        ->set('form.code', '')
        ->set('form.status', SubjectStatus::Inactive->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editingId', null);

    expect($custom->fresh()->name)->toBe('Applied Robotics')
        ->and($custom->fresh()->code)->toBeNull()
        ->and($custom->fresh()->isInactive())->toBeTrue();

    Livewire::test(SubjectFormModal::class)
        ->call('openEditModal', $custom->id)
        ->assertSet('form.status', SubjectStatus::Inactive->value)
        ->assertDontSeeHtml('data-test="inactivate-subject-warning"')
        ->set('form.status', SubjectStatus::Active->value)
        ->call('save')
        ->assertHasNoErrors();

    expect($custom->fresh()->isActive())->toBeTrue();

    $activeAudit = Activity::where('log_name', 'subject')
        ->where('subject_id', $custom->id)
        ->where('event', 'subject_activated')
        ->latest('id')
        ->first();

    expect($activeAudit)->not->toBeNull()
        ->and($activeAudit->school_id)->toBe($school->id)
        ->and($activeAudit->causer_id)->toBe($user->id);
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

    Livewire::test(SubjectFormModal::class)
        ->call('openEditModal', $subjectB->id)
        ->assertNotFound();

    $pageResponse = $this->actingAs($ownerA)
        ->get(route('academics.index', ['school' => $schoolA->id, 'tab' => 'subjects']))
        ->assertOk();

    preg_match_all('/wire:snapshot="([^"]+)"/', $pageResponse->getContent(), $matches);
    $subjectSnapshot = null;

    foreach ($matches[1] ?? [] as $rawSnapshot) {
        $decoded = json_decode(html_entity_decode($rawSnapshot, ENT_QUOTES | ENT_HTML5), true);

        if (($decoded['memo']['name'] ?? null) === 'academics.subjects.subject-form-modal') {
            $subjectSnapshot = $decoded;
            break;
        }
    }

    expect($subjectSnapshot)->not->toBeNull();

    $this->actingAs($ownerA)
        ->withHeader('X-Livewire', 'true')
        ->postJson(route('default-livewire.update'), [
            '_token' => csrf_token(),
            'components' => [
                [
                    'snapshot' => json_encode($subjectSnapshot),
                    'updates' => [],
                    'calls' => [
                        ['path' => '', 'method' => 'openEditModal', 'params' => [$subjectB->id]],
                    ],
                ],
            ],
        ])
        ->assertNotFound();

    expect(CurrentSchool::id())->toBeNull()
        ->and(getPermissionsTeamId())->toBeNull();

    CurrentSchool::set($schoolB);
    expect($subjectB->fresh()->isInactive())->toBeFalse();
});

it('locks server properties, enforces optimistic concurrency, validates errors, escapes output, and scales queries constantly', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSubjectRole($school, SchoolRole::Owner);
    $admin = setupUserWithSubjectRole($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    $existing = Subject::factory()->for($school)->create([
        'name' => '<script>alert(1)</script>',
        'code' => '041',
    ]);

    actInSchoolForSubjects($owner, $school);

    expect(fn () => Livewire::test(SubjectFormModal::class)->set('editingId', $existing->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    expect(fn () => Livewire::test(SubjectFormModal::class)->set('editingVersion', 'tampered'))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // Duplicate name & code errors, validation reset on close, and HTML escaping.
    Livewire::test(SubjectFormModal::class)
        ->call('openCreateModal')
        ->set('form.name', '<script>alert(1)</script>')
        ->set('form.code', '041')
        ->set('form.kind', SubjectKind::Scholastic->value)
        ->call('save')
        ->assertHasErrors(['form.name', 'form.code']);

    Livewire::test(SubjectFormModal::class)
        ->call('openEditModal', $existing->id)
        ->set('form.name', '')
        ->call('save')
        ->assertHasErrors(['form.name'])
        ->set('showFormModal', false)
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('form.name', '')
        ->assertSet('form.code', '');

    // Optimistic concurrency rejects stale modal saves cleanly.
    $staleModal = Livewire::test(SubjectFormModal::class)->call('openEditModal', $existing->id);

    app(UpdateSubject::class)->handle($admin, $existing->fresh(), [
        'code' => '042',
        'expected_version' => $existing->fresh()->versionToken(),
    ]);

    $staleModal
        ->set('form.code', '043')
        ->call('save')
        ->assertHasErrors(['form.subject'])
        ->assertDispatched(SubjectFormModal::SUBJECTS_CHANGED_EVENT);

    CurrentSchool::forget();

    $content = $this->actingAs($owner)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'subjects']))
        ->assertOk()
        ->getContent();

    expect($content)
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('<script>alert(1)</script>');

    // Query count stays constant between 5 and 50 subjects.
    $smallSchool = School::factory()->active()->create();
    $largeSchool = School::factory()->active()->create();
    $smallOwner = setupUserWithSubjectRole($smallSchool, SchoolRole::Owner);
    $largeOwner = setupUserWithSubjectRole($largeSchool, SchoolRole::Owner);

    CurrentSchool::set($smallSchool);
    Subject::factory()->for($smallSchool)->count(5)->create();

    CurrentSchool::set($largeSchool);
    Subject::factory()->for($largeSchool)->count(50)->create();
    CurrentSchool::forget();

    $this->actingAs($smallOwner)->get(route('academics.index', ['school' => $smallSchool->id, 'tab' => 'subjects']))->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($smallOwner)->get(route('academics.index', ['school' => $smallSchool->id, 'tab' => 'subjects']))->assertOk();
    $smallQueryCount = count(DB::getQueryLog());

    DB::flushQueryLog();
    $this->actingAs($largeOwner)->get(route('academics.index', ['school' => $largeSchool->id, 'tab' => 'subjects']))->assertOk();
    $largeQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeQueryCount)->toBe($smallQueryCount);
});

it('shows the Academics sidebar item according to per-school permissions', function () {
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
        ->assertSee(route('academics.index', ['school' => $schoolA->id]), false);

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $schoolB->id]))
        ->assertOk()
        ->assertDontSee('data-test="sidebar-academics"', false)
        ->assertDontSee(route('academics.index', ['school' => $schoolB->id]), false);
});

it('rejects hidden characters in name and code, reports a tampered status once, and tells the user when nothing changed', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSubjectRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $subject = Subject::factory()->for($school)->create(['name' => 'Mathematics', 'code' => '041']);

    actInSchoolForSubjects($owner, $school);

    // Control and bidirectional-override characters are rejected, like staff and class names.
    Livewire::test(SubjectFormModal::class)
        ->call('openCreateModal')
        ->set('form.name', "Science \u{202E}lab")
        ->set('form.code', "0\u{0007}86")
        ->set('form.kind', SubjectKind::Scholastic->value)
        ->call('save')
        ->assertHasErrors([
            'form.name' => 'The subject name contains characters that are not allowed.',
            'form.code' => 'The subject code contains characters that are not allowed.',
        ]);

    expect(Subject::query()->count())->toBe(1);

    $tamperedStatus = Livewire::test(SubjectFormModal::class)
        ->call('openEditModal', $subject->id)
        ->set('form.status', ['invalid'])
        ->call('save')
        ->assertHasErrors(['form.status']);

    expect($tamperedStatus->errors()->get('form.status'))->toHaveCount(1);

    Livewire::test(SubjectFormModal::class)
        ->call('openEditModal', $subject->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'No changes to save.');

    Livewire::test(SubjectFormModal::class)
        ->call('openEditModal', $subject->id)
        ->set('form.code', '042')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Subject updated.');
});
