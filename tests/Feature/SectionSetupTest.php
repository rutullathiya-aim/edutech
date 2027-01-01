<?php

use App\Actions\Sections\UpdateSection;
use App\Enums\EnrollmentStatus;
use App\Enums\SchoolClassStatus;
use App\Enums\SchoolRole;
use App\Livewire\Academics\Sections\Index as Sections;
use App\Livewire\Academics\Sections\SectionFormModal;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\Enrollment;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/**
 * Extract the decoded Livewire snapshot for the Sections component from the Academics HTML response.
 *
 * @return array<string, mixed>
 */
function sectionSnapshotFromHtml(string $html): array
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

    foreach ($matches[1] as $encoded) {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5), true);

        if (($decoded['memo']['name'] ?? null) === 'academics.sections') {
            return $decoded;
        }
    }

    test()->fail('Sections Livewire snapshot not found in response.');
}

/**
 * Create a user with an active membership and the given school role inside the school.
 */
function setupUserWithSectionRole(School $school, SchoolRole $role, ?User $existingUser = null): User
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
 * Enter a school's authorization context for section component testing.
 */
function actInSchoolForSections(User $user, School $school): void
{
    test()->actingAs($user);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
}

it('redirects guests to login when visiting the sections setup page', function () {
    $school = School::factory()->active()->create();

    $this->get(route('academics.index', ['school' => $school->id, 'tab' => 'sections']))
        ->assertRedirect(route('login'));
});

it('returns 404 when a non-member visits the sections setup page', function () {
    $this->seed(PermissionSeeder::class);

    $school = School::factory()->active()->create();
    $outsider = User::factory()->create();

    $this->actingAs($outsider)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'sections']))
        ->assertNotFound();
});

it('forbids Parent and Student roles from opening the sections setup page', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSectionRole($school, $role);

    $this->actingAs($user)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'sections']))
        ->assertForbidden();
})->with([
    'Parent' => [SchoolRole::Parent],
    'Student' => [SchoolRole::Student],
]);

it('allows Teacher and Accountant to view grouped sections without management controls', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSectionRole($school, $role);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27']);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 8]);
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create([
        'name' => 'Rose',
        'room' => 'Room 204',
    ]);
    CurrentSchool::forget();

    $this->actingAs($user)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'sections']))
        ->assertOk()
        ->assertSeeLivewire(Sections::class)
        ->assertSee('Class 5')
        ->assertSee('Rose')
        ->assertSee('Room 204')
        ->assertDontSee('data-test="add-section-button"', false)
        ->assertDontSee('data-test="section-actions-'.$section->id.'"', false)
        ->assertDontSee('data-test="edit-section-'.$section->id.'"', false)
        ->assertDontSee('data-test="delete-section-'.$section->id.'"', false);
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
]);

it('forbids Teacher and Accountant from mutating sections through Livewire actions', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSectionRole($school, $role);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);

    actInSchoolForSections($user, $school);

    Livewire::test(SectionFormModal::class)
        ->call('openCreateModal', $year->id)
        ->assertForbidden();

    Livewire::test(SectionFormModal::class)
        ->call('openEditModal', $section->id)
        ->assertForbidden();

    Livewire::test(SectionFormModal::class)
        ->set('form.class_id', $schoolClass->id)
        ->set('form.name', 'B')
        ->call('save')
        ->assertForbidden();

    Livewire::test(Sections::class)
        ->call('confirmDelete', $section->id)
        ->assertForbidden();

    Livewire::test(Sections::class)
        ->call('delete')
        ->assertForbidden();

    expect(Section::count())->toBe(1);
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
]);

it('allows Owner and Admin to view grouped sections in sort_order and create, edit, and delete with audit logs', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSectionRole($school, $role);

    CurrentSchool::set($school);
    $currentYear = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $classOne = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $classFive = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);
    $inactiveClass = SchoolClass::factory()->for($school)->inactive()->create(['name' => 'Old Class', 'sort_order' => 9]);

    $this->actingAs($user)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'sections']))
        ->assertOk()
        ->assertSeeLivewire(Sections::class)
        ->assertSeeHtml('data-test="school-header"')
        ->assertSee('data-test="add-section-button"', false);

    actInSchoolForSections($user, $school);

    Livewire::test(Sections::class)
        ->assertSet('academic_year_id', $currentYear->id)
        ->assertSeeHtml(SectionFormModal::OPEN_CREATE_EVENT);

    // Class dropdown contains active classes only and omits inactive classes
    Livewire::test(SectionFormModal::class)
        ->call('openCreateModal', $currentYear->id)
        ->assertSet('showFormModal', true)
        ->assertSet('academicYearId', $currentYear->id)
        ->assertSeeInOrder(['Class 1', 'Class 5'])
        ->assertDontSee('Old Class')
        ->set('form.class_id', $classFive->id)
        ->set('form.name', 'A')
        ->set('form.room', 'Room 101')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(SectionFormModal::SECTIONS_CHANGED_EVENT)
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('form.class_id', '')
        ->assertSet('form.name', '')
        ->assertSet('form.room', '');

    $sectionFive = Section::where('class_id', $classFive->id)->where('name', 'A')->first();
    expect($sectionFive)->not->toBeNull()
        ->and($sectionFive->room)->toBe('Room 101');

    // Create section for lower sort_order class and verify table order follows class sort_order
    Livewire::test(SectionFormModal::class)
        ->call('openCreateModal', $currentYear->id)
        ->set('form.class_id', $classOne->id)
        ->set('form.name', 'B')
        ->set('form.room', '')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::test(Sections::class)
        ->assertSeeInOrder(['Class 1', 'B', 'Class 5', 'A']);

    // Edit section
    Livewire::test(SectionFormModal::class)
        ->call('openEditModal', $sectionFive->id)
        ->assertSet('editingId', $sectionFive->id)
        ->set('form.room', 'Lab 2')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editingId', null);

    expect($sectionFive->fresh()->room)->toBe('Lab 2');

    // Audit log check
    $updateAudit = Activity::where('log_name', 'section')
        ->where('subject_id', $sectionFive->id)
        ->where('event', 'updated')
        ->first();

    expect($updateAudit)->not->toBeNull()
        ->and($updateAudit->school_id)->toBe($school->id)
        ->and($updateAudit->causer_id)->toBe($user->id);

    // Delete via confirmation modal in open year
    Livewire::test(Sections::class)
        ->call('confirmDelete', $sectionFive->id)
        ->assertSet('deletingId', $sectionFive->id)
        ->assertSet('showDeleteModal', true)
        ->call('delete')
        ->assertHasNoErrors()
        ->assertSet('deletingId', null)
        ->assertSet('showDeleteModal', false);

    expect(Section::find($sectionFive->id))->toBeNull();
})->with([
    'Owner' => [SchoolRole::Owner],
    'Admin' => [SchoolRole::Admin],
]);

it('only offers the current schools academic years in the year selector', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $ownerA = setupUserWithSectionRole($schoolA, SchoolRole::Owner);

    CurrentSchool::set($schoolA);
    $yearA = AcademicYear::factory()->for($schoolA)->current()->create(['name' => '2026-27']);
    $classA = SchoolClass::factory()->for($schoolA)->create(['name' => 'Class 1']);
    Section::factory()->for($schoolA)->for($yearA)->for($classA)->create(['name' => 'A']);

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->current()->create(['name' => '2099-00']);
    $classB = SchoolClass::factory()->for($schoolB)->create(['name' => 'Foreign Class']);
    Section::factory()->for($schoolB)->for($yearB)->for($classB)->create(['name' => 'ForeignSec']);

    actInSchoolForSections($ownerA, $schoolA);

    Livewire::test(Sections::class)
        ->assertSee('2026-27')
        ->assertDontSee('2099-00')
        ->set('academic_year_id', $yearB->id)
        ->assertSet('selectedAcademicYear', null)
        ->assertDontSee('ForeignSec')
        ->assertDontSeeHtml('data-test="add-section-button"');

    Livewire::test(SectionFormModal::class)
        ->call('openCreateModal', $yearB->id)
        ->assertNotFound();

    Livewire::test(SectionFormModal::class)
        ->set('form.class_id', $classA->id)
        ->set('form.name', 'B')
        ->call('save')
        ->assertHasErrors(['form.academic_year_id']);
});

it('shows a validation error rather than a database exception when submitting a duplicate section name on create or edit', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSectionRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27']);
    $classOne = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $classTwo = SchoolClass::factory()->for($school)->create(['name' => 'Class 2', 'sort_order' => 2]);

    Section::factory()->for($school)->for($year)->for($classOne)->create(['name' => 'A']);
    $otherSection = Section::factory()->for($school)->for($year)->for($classTwo)->create(['name' => 'A']);

    actInSchoolForSections($owner, $school);

    // Duplicate on create shows validation error
    Livewire::test(SectionFormModal::class)
        ->call('openCreateModal', $year->id)
        ->set('form.class_id', $classOne->id)
        ->set('form.name', 'A')
        ->call('save')
        ->assertHasErrors(['form.name']);

    // Moving an existing section into another class where that name already exists shows validation error, not 500
    Livewire::test(SectionFormModal::class)
        ->call('openEditModal', $otherSection->id)
        ->set('form.class_id', $classOne->id)
        ->call('save')
        ->assertHasErrors(['form.name']);
});

it('keeps a closed academic year read-only on the sections screen', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSectionRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);

    // Create via un-closed year first, then close it
    $yearToClose = AcademicYear::factory()->for($school)->create([
        'name' => '2024-25',
        'starts_on' => '2024-04-01',
        'ends_on' => '2025-03-31',
    ]);
    $closedSection = Section::factory()->for($school)->for($yearToClose)->for($schoolClass)->create([
        'name' => 'Rose',
        'room' => '101',
    ]);
    $yearToClose->closed_at = now();
    $yearToClose->save();

    actInSchoolForSections($owner, $school);

    Livewire::test(Sections::class)
        ->set('academic_year_id', $yearToClose->id)
        ->assertSee('data-test="closed-year-notice"', false)
        ->assertDontSee('data-test="add-section-button"', false)
        ->assertDontSee('data-test="section-actions-'.$closedSection->id.'"', false)
        ->assertDontSee('data-test="edit-section-'.$closedSection->id.'"', false)
        ->assertDontSee('data-test="delete-section-'.$closedSection->id.'"', false)
        ->assertDontSeeLivewire(SectionFormModal::class)
        ->call('confirmDelete', $closedSection->id)
        ->assertSet('showDeleteModal', false);

    Livewire::test(SectionFormModal::class)
        ->call('openCreateModal', $yearToClose->id)
        ->assertSet('showFormModal', false)
        ->assertDispatched(SectionFormModal::SECTIONS_CHANGED_EVENT)
        ->call('openEditModal', $closedSection->id)
        ->assertSet('showFormModal', false)
        ->set('form.class_id', $schoolClass->id)
        ->set('form.name', 'NewSec')
        ->call('save')
        ->assertHasErrors(['form.academic_year_id']);

    expect($closedSection->fresh())->not->toBeNull()
        ->and(Section::where('academic_year_id', $yearToClose->id)->count())->toBe(1);
});

it('blocks IDOR attempts against another schools section in Livewire and over HTTP', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $ownerA = setupUserWithSectionRole($schoolA, SchoolRole::Owner);

    CurrentSchool::set($schoolB);
    $sectionB = Section::factory()->recycle($schoolB)->create(['name' => 'Foreign']);

    actInSchoolForSections($ownerA, $schoolA);

    Livewire::test(SectionFormModal::class)
        ->call('openEditModal', $sectionB->id)
        ->assertNotFound();

    Livewire::test(Sections::class)
        ->call('confirmDelete', $sectionB->id)
        ->assertNotFound();

    $pageResponse = $this->actingAs($ownerA)
        ->get(route('academics.index', ['school' => $schoolA->id, 'tab' => 'sections']))
        ->assertOk();

    $snapshot = sectionSnapshotFromHtml($pageResponse->getContent());

    $this->actingAs($ownerA)
        ->withHeader('X-Livewire', 'true')
        ->postJson(route('default-livewire.update'), [
            '_token' => csrf_token(),
            'components' => [
                [
                    'snapshot' => json_encode($snapshot),
                    'updates' => [],
                    'calls' => [
                        ['path' => '', 'method' => 'confirmDelete', 'params' => [$sectionB->id]],
                    ],
                ],
            ],
        ])
        ->assertNotFound();

    expect(CurrentSchool::id())->toBeNull()
        ->and(getPermissionsTeamId())->toBeNull();

    CurrentSchool::set($schoolB);
    expect(Section::find($sectionB->id))->not->toBeNull();
});

it('locks editing and deleting state properties against client-side tampering', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSectionRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $section = Section::factory()->recycle($school)->create(['name' => 'A']);

    actInSchoolForSections($owner, $school);

    foreach (['editingId', 'academicYearId', 'academicYearName', 'isIdentityLocked', 'editingOriginalClassId', 'editingOriginalClassName', 'editingOriginalName', 'editingVersion'] as $lockedProperty) {
        expect(fn () => Livewire::test(SectionFormModal::class)->set($lockedProperty, $section->id))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    }

    foreach (['deletingId', 'deletingLabel', 'deletingVersion'] as $lockedProperty) {
        expect(fn () => Livewire::test(Sections::class)->set($lockedProperty, $section->id))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    }
});

it('resets section form fields and validation errors when the modal closes and escapes section output', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSectionRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27']);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create([
        'name' => 'Rose',
        'room' => '<script>alert(1)</script>',
    ]);

    actInSchoolForSections($owner, $school);

    Livewire::test(SectionFormModal::class)
        ->call('openEditModal', $section->id)
        ->set('form.name', 'A-1')
        ->call('save')
        ->assertHasErrors(['form.name'])
        ->set('showFormModal', false)
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertSet('form.class_id', '')
        ->assertSet('form.name', '')
        ->assertSet('form.room', '');

    CurrentSchool::forget();

    $content = $this->actingAs($owner)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'sections']))
        ->assertOk()
        ->getContent();

    expect($content)
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('<script>alert(1)</script>');
});

it('removes standalone Sections menu item from sidebar while gating Academics link by per-school permissions', function () {
    $this->seed(PermissionSeeder::class);

    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    $user = setupUserWithSectionRole($schoolA, SchoolRole::Teacher);
    setupUserWithSectionRole($schoolB, SchoolRole::Parent, $user);

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $schoolA->id]))
        ->assertOk()
        ->assertDontSee(' data-flux-sidebar-group', false)
        ->assertSee('data-test="sidebar-academics"', false)
        ->assertSee(route('academics.index', ['school' => $schoolA->id]), false)
        ->assertDontSee("/{$schoolA->id}/setup/sections", false);

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $schoolB->id]))
        ->assertOk()
        ->assertDontSee('data-test="sidebar-academics"', false)
        ->assertDontSee(route('academics.index', ['school' => $schoolB->id]), false);
});

it('omits header stats, filters by search and class, enforces optimistic concurrency and linked-data locks, and uses fixed query count', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSectionRole($school, SchoolRole::Owner);
    $teacher = setupUserWithSectionRole($school, SchoolRole::Teacher);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27']);
    $classOne = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $classTwo = SchoolClass::factory()->for($school)->create(['name' => 'Class 2', 'sort_order' => 2]);

    $sectionOne = Section::factory()->for($school)->for($year)->for($classOne)->create([
        'name' => 'Alpha',
        'room' => 'North 101',
        'class_teacher_user_id' => $teacher->id,
    ]);
    $sectionTwo = Section::factory()->for($school)->for($year)->for($classTwo)->create([
        'name' => 'Beta',
        'room' => 'South 202',
    ]);

    actInSchoolForSections($owner, $school);

    // No header stats, search, class filter, and empty table row.
    $component = Livewire::test(Sections::class)
        ->assertDontSeeHtml('data-test="sections-stats"')
        ->assertDontSeeHtml('data-test="stat-total-sections"')
        ->assertDontSeeHtml('data-test="stat-assigned-teachers"')
        ->assertSee('Alpha')
        ->assertSee('Beta')
        ->set('search', 'North')
        ->assertSee('Alpha')
        ->assertDontSee('Beta')
        ->set('search', '')
        ->set('classFilter', $classTwo->id)
        ->assertSee('Beta')
        ->assertDontSee('Alpha')
        ->set('search', 'NonExistent')
        ->assertSeeHtml('data-test="empty-sections-row"')
        ->assertSee('No section found')
        ->call('resetFilters')
        ->assertSet('search', '')
        ->assertSet('classFilter', '')
        ->assertSee('Alpha')
        ->assertSee('Beta');

    // Optimistic concurrency rejects stale modal saves and stale delete confirmations.
    $editModal = Livewire::test(SectionFormModal::class)->call('openEditModal', $sectionTwo->id);
    $deleteModal = Livewire::test(Sections::class)->call('confirmDelete', $sectionTwo->id);

    DB::table('sections')
        ->where('id', $sectionTwo->id)
        ->update(['updated_at' => now()->addSeconds(5)]);

    $editModal
        ->set('form.room', 'Changed')
        ->call('save')
        ->assertHasErrors(['form.section'])
        ->assertDispatched(SectionFormModal::SECTIONS_CHANGED_EVENT)
        ->assertSet('showFormModal', true);

    $deleteModal->call('delete');
    expect($sectionTwo->fresh())->not->toBeNull();

    // Enrollment links lock section class/name while permitting room updates and blocking delete.
    $student = Student::factory()->for($school)->create();
    Enrollment::factory()->for($school)->for($year)->for($sectionOne)->for($student)->create();
    Enrollment::factory()->for($school)->for($year)->for($sectionOne)->for(Student::factory()->for($school))->create([
        'status' => EnrollmentStatus::Left,
        'left_on' => '2026-07-01',
    ]);

    // The Students column counts only active enrollments.
    $sectionsTable = Livewire::test(Sections::class)
        ->assertSeeHtml('data-test="section-students-'.$sectionOne->id.'"')
        ->assertSeeHtml('data-test="section-students-'.$sectionTwo->id.'"');

    expect($sectionsTable->instance()->sections->firstWhere('id', $sectionOne->id)?->students_count)->toBe(1)
        ->and($sectionsTable->instance()->sections->firstWhere('id', $sectionTwo->id)?->students_count)->toBe(0);

    Livewire::test(SectionFormModal::class)
        ->call('openEditModal', $sectionOne->id)
        ->assertSet('isIdentityLocked', true)
        ->assertSeeHtml('data-test="identity-locked-hint"')
        ->set('form.room', 'North 102')
        ->call('save')
        ->assertHasNoErrors();

    expect($sectionOne->fresh()->room)->toBe('North 102');

    expect(fn () => app(UpdateSection::class)->handle($owner, $sectionOne->fresh(), [
        'class_id' => $classTwo->id,
        'name' => 'Renamed',
        'room' => 'North 102',
    ]))->toThrow(ValidationException::class);

    // Inactive class section remains editable for room without losing its inactive class label.
    $classTwo->status = SchoolClassStatus::Inactive;
    $classTwo->save();

    Livewire::test(SectionFormModal::class)
        ->call('openEditModal', $sectionTwo->id)
        ->assertSee($classTwo->name.' (Inactive)')
        ->set('form.room', 'South 203')
        ->call('save')
        ->assertHasNoErrors();

    expect($sectionTwo->fresh()->room)->toBe('South 203');

    // Query count stays constant between 5 and 50 sections.
    $smallSchool = School::factory()->active()->create();
    $largeSchool = School::factory()->active()->create();
    $smallOwner = setupUserWithSectionRole($smallSchool, SchoolRole::Owner);
    $largeOwner = setupUserWithSectionRole($largeSchool, SchoolRole::Owner);

    CurrentSchool::set($smallSchool);
    $smallYear = AcademicYear::factory()->for($smallSchool)->current()->create();
    $smallClass = SchoolClass::factory()->for($smallSchool)->create();
    for ($index = 1; $index <= 5; $index++) {
        Section::factory()->for($smallSchool)->for($smallYear)->for($smallClass)->create(['name' => "S{$index}"]);
    }

    CurrentSchool::set($largeSchool);
    $largeYear = AcademicYear::factory()->for($largeSchool)->current()->create();
    $largeClass = SchoolClass::factory()->for($largeSchool)->create();
    for ($index = 1; $index <= 50; $index++) {
        Section::factory()->for($largeSchool)->for($largeYear)->for($largeClass)->create(['name' => "L{$index}"]);
    }
    CurrentSchool::forget();

    $this->actingAs($smallOwner)->get(route('academics.index', ['school' => $smallSchool->id, 'tab' => 'sections']))->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($smallOwner)->get(route('academics.index', ['school' => $smallSchool->id, 'tab' => 'sections']))->assertOk();
    $smallQueryCount = count(DB::getQueryLog());

    DB::flushQueryLog();
    $this->actingAs($largeOwner)->get(route('academics.index', ['school' => $largeSchool->id, 'tab' => 'sections']))->assertOk();
    $largeQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeQueryCount)->toBe($smallQueryCount)->toBeLessThanOrEqual(20);
});

it('normalizes invalid classFilter values, renders row actions in order, and closes the modal cleanly on mid-session year close', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSectionRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27']);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);

    actInSchoolForSections($owner, $school);

    Livewire::test(Sections::class)
        ->assertSeeHtml('data-test="section-year-selector"')
        ->assertSeeInOrder([
            'data-test="section-actions-'.$section->id.'"',
            'data-test="edit-section-'.$section->id.'"',
            'data-test="delete-section-'.$section->id.'"',
        ], false)
        ->set('classFilter', 'not-a-ulid')
        ->assertSet('classFilter', '');

    Livewire::test(SectionFormModal::class)
        ->call('openCreateModal', $year->id)
        ->assertSeeHtml('wire:submit="save"')
        ->assertSeeHtml('data-test="save-section-button"');

    // Concurrent academic year close between openEditModal and save closes the modal cleanly with danger toast
    $raceComponent = Livewire::test(SectionFormModal::class)
        ->call('openEditModal', $section->id);

    $year->is_current = false;
    $year->closed_at = now();
    $year->save();

    $raceComponent
        ->set('form.room', 'Lab 9')
        ->call('save')
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertDispatched(SectionFormModal::SECTIONS_CHANGED_EVENT)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Sections in a closed academic year cannot be edited.');
});

it('closes the add modal cleanly when the academic year is closed after it opens', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSectionRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27']);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);

    actInSchoolForSections($owner, $school);

    $raceComponent = Livewire::test(SectionFormModal::class)
        ->call('openCreateModal', $year->id);

    $year->is_current = false;
    $year->closed_at = now();
    $year->save();

    $raceComponent
        ->set('form.class_id', $schoolClass->id)
        ->set('form.name', 'A')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertSet('academicYearId', null)
        ->assertDispatched(SectionFormModal::SECTIONS_CHANGED_EVENT)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Sections in a closed academic year cannot be added.');

    expect(Section::query()->count())->toBe(0);
});

it('rejects control and bidirectional-override characters in the room name', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSectionRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27']);
    $classOne = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);

    actInSchoolForSections($owner, $school);

    Livewire::test(SectionFormModal::class)
        ->call('openCreateModal', $year->id)
        ->set('form.class_id', $classOne->id)
        ->set('form.name', 'A')
        ->set('form.room', "Room \u{202E}101")
        ->call('save')
        ->assertHasErrors(['form.room' => 'The room name contains characters that are not allowed.']);

    expect(Section::query()->count())->toBe(0);
});

it('tells the user when a section is saved without changes', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSectionRole($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27']);
    $classOne = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $section = Section::factory()->for($school)->for($year)->for($classOne)->create(['name' => 'A', 'room' => 'Room 101']);

    actInSchoolForSections($owner, $school);

    Livewire::test(SectionFormModal::class)
        ->call('openEditModal', $section->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'No changes to save.');

    Livewire::test(SectionFormModal::class)
        ->call('openEditModal', $section->id)
        ->set('form.room', 'Lab 2')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Section updated.');
});

it('links class teachers to their staff profile only for viewers with StaffView and a staff profile', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserWithSectionRole($school, SchoolRole::Owner);
    $viewerTeacher = setupUserWithSectionRole($school, SchoolRole::Teacher);

    $activeTeacher = User::factory()->create(['name' => 'Meera Joshi']);
    $activeMembership = Membership::factory()->active()->for($activeTeacher)->for($school)->create();
    StaffProfile::factory()->active()->for($activeMembership)->for($school)->create();

    $disabledTeacher = User::factory()->create(['name' => 'Suresh Malhotra']);
    $disabledMembership = Membership::factory()->disabled()->for($disabledTeacher)->for($school)->create();
    StaffProfile::factory()->disabled()->for($disabledMembership)->for($school)->create();

    $nonStaffUser = User::factory()->create(['name' => 'Guest Mentor']);
    Membership::factory()->active()->for($nonStaffUser)->for($school)->create();

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27']);
    $classOne = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);

    $activeSection = Section::factory()->for($school)->for($year)->for($classOne)->create([
        'name' => 'A',
        'class_teacher_user_id' => $activeTeacher->id,
    ]);
    $disabledSection = Section::factory()->for($school)->for($year)->for($classOne)->create([
        'name' => 'B',
        'class_teacher_user_id' => $disabledTeacher->id,
    ]);
    $nonStaffSection = Section::factory()->for($school)->for($year)->for($classOne)->create([
        'name' => 'C',
        'class_teacher_user_id' => $nonStaffUser->id,
    ]);

    $activeProfileUrl = route('staff.show', ['school' => $school->id, 'membership' => $activeMembership->id]);
    $disabledProfileUrl = route('staff.show', ['school' => $school->id, 'membership' => $disabledMembership->id]);

    actInSchoolForSections($owner, $school);

    Livewire::test(Sections::class)
        ->assertSee('data-test="view-section-teacher-'.$activeSection->id.'"', false)
        ->assertSee('href="'.$activeProfileUrl.'"', false)
        ->assertSee('data-test="view-section-teacher-'.$disabledSection->id.'"', false)
        ->assertSee('href="'.$disabledProfileUrl.'"', false)
        ->assertSee('data-test="teacher-disabled-badge-'.$disabledSection->id.'"', false)
        ->assertSee('Guest Mentor')
        ->assertDontSee('data-test="view-section-teacher-'.$nonStaffSection->id.'"', false);

    actInSchoolForSections($viewerTeacher, $school);

    Livewire::test(Sections::class)
        ->assertSee('Meera Joshi')
        ->assertSee('Suresh Malhotra')
        ->assertDontSee('data-test="view-section-teacher-'.$activeSection->id.'"', false)
        ->assertDontSee('data-test="view-section-teacher-'.$disabledSection->id.'"', false)
        ->assertDontSee($activeProfileUrl, false);
});
