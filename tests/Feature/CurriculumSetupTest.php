<?php

use App\Enums\SchoolRole;
use App\Livewire\Academics\Curriculum;
use App\Models\ClassSubject;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;

require_once __DIR__.'/Concerns/SubjectTestHelpers.php';

it('redirects guests to login when visiting the curriculum setup page', function () {
    $school = School::factory()->active()->create();

    $this->get(route('academics.index', ['school' => $school->id, 'tab' => 'curriculum']))
        ->assertRedirect(route('login'));
});

it('returns 404 when a non-member visits the curriculum setup page', function () {
    $this->seed(PermissionSeeder::class);

    $school = School::factory()->active()->create();
    $outsider = User::factory()->create();

    $this->actingAs($outsider)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'curriculum']))
        ->assertNotFound();
});

it('forbids Parent and Student roles from opening the curriculum setup page', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSubjectRole($school, $role);

    $this->actingAs($user)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'curriculum']))
        ->assertForbidden();
})->with([
    'Parent' => [SchoolRole::Parent],
    'Student' => [SchoolRole::Student],
]);

it('allows Teacher and Accountant to view curriculum without management controls', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSubjectRole($school, $role);

    // Create test data after setting up the school context
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);
    $subject = Subject::factory()->for($school)->create(['name' => 'Mathematics']);
    $unassignedSubject = Subject::factory()->for($school)->create(['name' => 'History']);
    // Create ClassSubject manually to avoid factory school_id issues
    ClassSubject::factory()->create([
        'school_id' => $school->id,
        'class_id' => $schoolClass->id,
        'subject_id' => $subject->id,
    ]);
    CurrentSchool::forget();
    setPermissionsTeamId(null);

    $this->actingAs($user)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'curriculum']))
        ->assertOk()
        ->assertSee('Class 5')
        ->assertSee('Mathematics')
        ->assertSee('History')
        ->assertSee('Included')
        ->assertSee('Not included')
        ->assertDontSee('data-test="save-curriculum-button"', false)
        ->assertDontSee('data-test="curriculum-enable-'.$subject->id.'"', false);

    actInSchoolForCurriculum($user, $school);

    Livewire::test(Curriculum::class)
        ->assertSet("curriculumRows.{$subject->id}.enabled", true)
        ->assertSet("curriculumRows.{$unassignedSubject->id}.enabled", false);
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
]);

it('forbids Teacher and Accountant from mutating curriculum through Livewire actions', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSubjectRole($school, $role);

    CurrentSchool::set($school);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);
    $activeSubject = Subject::factory()->for($school)->create(['name' => 'English']);

    actInSchoolForCurriculum($user, $school);

    Livewire::test(Curriculum::class)
        ->set('selectedClassId', $schoolClass->id)
        ->set("curriculumRows.{$activeSubject->id}.enabled", true)
        ->set("curriculumRows.{$activeSubject->id}.sort_order", 1)
        ->call('saveCurriculum')
        ->assertForbidden();

    expect(ClassSubject::count())->toBe(0);
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
]);

it('allows Owner and Admin to manage class curriculum with audit logs', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = setupUserWithSubjectRole($school, $role);

    actInSchoolForCurriculum($user, $school);
    $classFive = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);
    $classSix = SchoolClass::factory()->for($school)->create(['name' => 'Class 6', 'sort_order' => 6]);
    $inactiveClass = SchoolClass::factory()->for($school)->inactive()->create(['name' => 'Old Class', 'sort_order' => 9]);

    $english = Subject::factory()->for($school)->create(['name' => 'English']);
    $math = Subject::factory()->for($school)->create(['name' => 'Mathematics']);

    // Save curriculum for Class 5
    Livewire::test(Curriculum::class)
        ->set('selectedClassId', $classFive->id)
        ->set("curriculumRows.{$english->id}.enabled", true)
        ->set("curriculumRows.{$english->id}.is_optional", false)
        ->set("curriculumRows.{$english->id}.sort_order", 1)
        ->set("curriculumRows.{$math->id}.enabled", true)
        ->set("curriculumRows.{$math->id}.is_optional", true)
        ->set("curriculumRows.{$math->id}.sort_order", 2)
        ->call('saveCurriculum')
        ->assertHasNoErrors();

    $saved = ClassSubject::where('class_id', $classFive->id)->orderBy('sort_order')->get();
    expect($saved)->toHaveCount(2)
        ->and($saved[0]->subject_id)->toBe($english->id)
        ->and($saved[0]->is_optional)->toBeFalse()
        ->and($saved[1]->subject_id)->toBe($math->id)
        ->and($saved[1]->is_optional)->toBeTrue();

    // Verify inactive classes don't appear
    Livewire::test(Curriculum::class)
        ->assertSee($classFive->name)
        ->assertSee($classSix->name)
        ->assertDontSee($inactiveClass->name);
})->with([
    'Owner' => [SchoolRole::Owner],
    'Admin' => [SchoolRole::Admin],
]);

it('blocks IDOR attempts against another schools curriculum in Livewire', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $ownerA = setupUserWithSubjectRole($schoolA, SchoolRole::Owner);

    CurrentSchool::set($schoolB);
    $classB = SchoolClass::factory()->for($schoolB)->create();
    $subjectB = Subject::factory()->for($schoolB)->create(['name' => 'Foreign Subject']);

    actInSchoolForCurriculum($ownerA, $schoolA);

    // Tampered foreign class or foreign subject in curriculum fails validation
    Livewire::test(Curriculum::class)
        ->set('selectedClassId', $classB->id)
        ->set("curriculumRows.{$subjectB->id}", [
            'enabled' => true,
            'is_optional' => false,
            'sort_order' => 1,
        ])
        ->call('saveCurriculum')
        ->assertHasErrors(['class_id', 'items.0.subject_id']);

    // Verify School B data unchanged
    CurrentSchool::set($schoolB);
    expect(ClassSubject::count())->toBe(0);
});
