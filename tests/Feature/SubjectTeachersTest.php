<?php

use App\Actions\Sections\DeleteSection;
use App\Actions\TeachingAssignments\SaveSectionTeachers;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Enums\SubjectStatus;
use App\Livewire\Academics\SubjectTeachers;
use App\Livewire\Academics\SubjectTeachersModal;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\Subject;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/**
 * Create a user with an active or disabled membership in the school and the given role.
 */
function createSubjectTeacherMember(School $school, SchoolRole $role, string $name, bool $active = true): User
{
    $user = User::factory()->create(['name' => $name]);

    $membership = ($active ? Membership::factory()->active() : Membership::factory()->disabled())
        ->for($user)
        ->for($school)
        ->create();

    if ($role->isStaff()) {
        ($active ? StaffProfile::factory()->active() : StaffProfile::factory()->disabled([$role->value]))
            ->for($school)
            ->for($membership)
            ->create();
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
function actInSchoolForSubjectTeachers(User $user, School $school): void
{
    test()->actingAs($user);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
}

/**
 * Build a school with an open year, one section, three subjects, an owner, and two teachers.
 *
 * @return array{school: School, year: AcademicYear, section: Section, owner: User, teacher: User, otherTeacher: User, english: Subject, maths: Subject, science: Subject}
 */
function subjectTeachersSchool(): array
{
    $school = School::factory()->active()->create();
    $owner = createSubjectTeacherMember($school, SchoolRole::Owner, 'Owner Person');
    $teacher = createSubjectTeacherMember($school, SchoolRole::Teacher, 'Anita Rao');
    $otherTeacher = createSubjectTeacherMember($school, SchoolRole::Teacher, 'Vikram Shah');

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27']);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 5']);
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);
    $english = Subject::factory()->for($school)->create(['name' => 'English']);
    $maths = Subject::factory()->for($school)->create(['name' => 'Mathematics']);
    $science = Subject::factory()->for($school)->create(['name' => 'Science']);
    CurrentSchool::forget();

    return compact('school', 'year', 'section', 'owner', 'teacher', 'otherTeacher', 'english', 'maths', 'science');
}

/**
 * Get the current version token for a section's subject teachers.
 */
function subjectTeachersVersion(Section $section): string
{
    return TeachingAssignment::versionTokenFor(
        TeachingAssignment::query()->where('section_id', $section->id)->get(),
    );
}

test('only managers may change subject teachers and only within their own school', function () {
    $setup = subjectTeachersSchool();
    $otherSchool = School::factory()->active()->create();
    $otherOwner = createSubjectTeacherMember($otherSchool, SchoolRole::Owner, 'Other Owner');
    $action = app(SaveSectionTeachers::class);

    actInSchoolForSubjectTeachers($setup['teacher'], $setup['school']);

    expect(fn () => $action->handle($setup['teacher'], $setup['section'], [$setup['english']->id => $setup['teacher']->id], subjectTeachersVersion($setup['section'])))
        ->toThrow(AuthorizationException::class);

    actInSchoolForSubjectTeachers($otherOwner, $otherSchool);

    expect(fn () => $action->handle($otherOwner, $setup['section'], [$setup['english']->id => $otherOwner->id], 'any-version'))
        ->toThrow(ModelNotFoundException::class);

    expect(TeachingAssignment::withoutGlobalScopes()->count())->toBe(0);
});

test('saving adds, changes, and removes subject teachers, leaves unlisted subjects alone, and logs each change', function () {
    $setup = subjectTeachersSchool();
    $action = app(SaveSectionTeachers::class);
    actInSchoolForSubjectTeachers($setup['owner'], $setup['school']);

    $action->handle($setup['owner'], $setup['section'], [
        $setup['english']->id => $setup['teacher']->id,
        $setup['maths']->id => $setup['teacher']->id,
        $setup['science']->id => '',
    ], subjectTeachersVersion($setup['section']));

    $action->handle($setup['owner'], $setup['section'], [
        $setup['english']->id => $setup['otherTeacher']->id,
        $setup['science']->id => $setup['teacher']->id,
    ], subjectTeachersVersion($setup['section']));

    $action->handle($setup['owner'], $setup['section'], [
        $setup['science']->id => null,
    ], subjectTeachersVersion($setup['section']));

    expect(TeachingAssignment::query()->where('section_id', $setup['section']->id)->pluck('teacher_user_id', 'subject_id')->all())
        ->toEqual([
            $setup['english']->id => $setup['otherTeacher']->id,
            $setup['maths']->id => $setup['teacher']->id,
        ]);

    expect(Activity::query()->where('log_name', 'teaching_assignment')->orderBy('id')->pluck('event')->all())
        ->toBe(['created', 'created', 'updated', 'created', 'deleted']);
});

test('saving refuses staff who cannot teach, inactive subjects, stale versions, closed years, and malformed input', function () {
    $setup = subjectTeachersSchool();
    $parent = createSubjectTeacherMember($setup['school'], SchoolRole::Parent, 'A Parent');
    $disabledTeacher = createSubjectTeacherMember($setup['school'], SchoolRole::Teacher, 'Gone Teacher', active: false);
    $foreignSchool = School::factory()->active()->create();
    $foreignTeacher = createSubjectTeacherMember($foreignSchool, SchoolRole::Teacher, 'Foreign Teacher');
    $action = app(SaveSectionTeachers::class);
    actInSchoolForSubjectTeachers($setup['owner'], $setup['school']);

    foreach ([$parent, $disabledTeacher, $foreignTeacher] as $ineligible) {
        expect(fn () => $action->handle($setup['owner'], $setup['section'], [$setup['english']->id => $ineligible->id], subjectTeachersVersion($setup['section'])))
            ->toThrow(ValidationException::class, 'The selected teacher must be an active staff member of this school.');
    }

    $setup['science']->status = SubjectStatus::Inactive;
    $setup['science']->save();

    expect(fn () => $action->handle($setup['owner'], $setup['section'], [$setup['science']->id => $setup['teacher']->id], subjectTeachersVersion($setup['section'])))
        ->toThrow(ValidationException::class, 'Science is inactive, so its teacher can only be removed.');

    expect(fn () => $action->handle($setup['owner'], $setup['section'], [$setup['english']->id => $setup['teacher']->id], 'stale-version'))
        ->toThrow(ValidationException::class, SaveSectionTeachers::STALE_VERSION_MESSAGE);

    expect(fn () => $action->handle($setup['owner'], $setup['section'], 'not-a-map', subjectTeachersVersion($setup['section'])))
        ->toThrow(ValidationException::class);

    expect(fn () => $action->handle($setup['owner'], $setup['section'], [$setup['english']->id => ['nested']], subjectTeachersVersion($setup['section'])))
        ->toThrow(ValidationException::class, 'Select a teacher from the list.');

    $setup['year']->is_current = false;
    $setup['year']->closed_at = now();
    $setup['year']->save();

    expect(fn () => $action->handle($setup['owner'], $setup['section'], [$setup['english']->id => $setup['teacher']->id], subjectTeachersVersion($setup['section'])))
        ->toThrow(ValidationException::class, SaveSectionTeachers::CLOSED_YEAR_MESSAGE);

    expect(TeachingAssignment::withoutGlobalScopes()->count())->toBe(0);
});

test('a teacher disabled since being assigned stays assigned until someone replaces them', function () {
    $setup = subjectTeachersSchool();
    $action = app(SaveSectionTeachers::class);
    actInSchoolForSubjectTeachers($setup['owner'], $setup['school']);

    $action->handle($setup['owner'], $setup['section'], [
        $setup['english']->id => $setup['teacher']->id,
    ], subjectTeachersVersion($setup['section']));

    $teacherProfile = StaffProfile::query()
        ->whereHas('membership', fn ($query) => $query->where('user_id', $setup['teacher']->id))
        ->firstOrFail();
    $teacherProfile->forceFill([
        'status' => MembershipStatus::Disabled,
        'disabled_at' => now(),
        'disabled_roles' => [SchoolRole::Teacher->value],
    ])->save();

    $action->handle($setup['owner'], $setup['section'], [
        $setup['english']->id => $setup['teacher']->id,
        $setup['maths']->id => $setup['otherTeacher']->id,
    ], subjectTeachersVersion($setup['section']));

    expect(TeachingAssignment::query()->where('subject_id', $setup['english']->id)->value('teacher_user_id'))->toBe($setup['teacher']->id)
        ->and(TeachingAssignment::query()->where('subject_id', $setup['maths']->id)->value('teacher_user_id'))->toBe($setup['otherTeacher']->id);
});

test('deleting a section also removes its subject teachers', function () {
    $setup = subjectTeachersSchool();
    actInSchoolForSubjectTeachers($setup['owner'], $setup['school']);

    app(SaveSectionTeachers::class)->handle($setup['owner'], $setup['section'], [
        $setup['english']->id => $setup['teacher']->id,
    ], subjectTeachersVersion($setup['section']));

    expect($setup['section']->fresh()->hasLinkedData())->toBeFalse();

    app(DeleteSection::class)->handle($setup['owner'], $setup['section']->fresh(), $setup['section']->fresh()->versionToken());

    expect(TeachingAssignment::withoutGlobalScopes()->count())->toBe(0);
});

test('managers assign subject teachers from the tab and modal', function () {
    $setup = subjectTeachersSchool();
    actInSchoolForSubjectTeachers($setup['owner'], $setup['school']);

    $this->get(route('academics.index', ['school' => $setup['school']->id, 'tab' => 'subject-teachers']))
        ->assertOk()
        ->assertSee('Subject teachers')
        ->assertSee('0 of 3 subjects');

    actInSchoolForSubjectTeachers($setup['owner'], $setup['school']);

    Livewire::test(SubjectTeachersModal::class)
        ->call('open', $setup['section']->id)
        ->assertSet('isReadOnly', false)
        ->assertSee('Subject teachers: Class 5 - A')
        ->assertSeeHtml('data-test="subject-teacher-select-'.$setup['english']->id.'"')
        ->set("teachers.{$setup['english']->id}", $setup['teacher']->id)
        ->set("teachers.{$setup['maths']->id}", $setup['otherTeacher']->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showModal', false)
        ->assertDispatched(SubjectTeachersModal::CHANGED_EVENT);

    expect(TeachingAssignment::query()->where('section_id', $setup['section']->id)->count())->toBe(2);

    Livewire::test(SubjectTeachers::class)
        ->assertSee('2 of 3 subjects')
        ->assertSee('Anita Rao, Vikram Shah');
});

test('the modal shows an ineligible pick as a field error and keeps the modal open', function () {
    $setup = subjectTeachersSchool();
    $parent = createSubjectTeacherMember($setup['school'], SchoolRole::Parent, 'A Parent');
    actInSchoolForSubjectTeachers($setup['owner'], $setup['school']);

    Livewire::test(SubjectTeachersModal::class)
        ->call('open', $setup['section']->id)
        ->set("teachers.{$setup['english']->id}", $parent->id)
        ->call('save')
        ->assertHasErrors(["teachers.{$setup['english']->id}"])
        ->assertSet('showModal', true);

    expect(TeachingAssignment::withoutGlobalScopes()->count())->toBe(0);
});

test('teachers see subject teachers read-only and parents cannot open the tab', function () {
    $setup = subjectTeachersSchool();
    $parent = createSubjectTeacherMember($setup['school'], SchoolRole::Parent, 'A Parent');
    actInSchoolForSubjectTeachers($setup['owner'], $setup['school']);
    app(SaveSectionTeachers::class)->handle($setup['owner'], $setup['section'], [
        $setup['english']->id => $setup['teacher']->id,
    ], subjectTeachersVersion($setup['section']));

    actInSchoolForSubjectTeachers($setup['teacher'], $setup['school']);

    Livewire::test(SubjectTeachersModal::class)
        ->call('open', $setup['section']->id)
        ->assertSet('isReadOnly', true)
        ->assertSee('Anita Rao')
        ->assertDontSeeHtml('data-test="save-subject-teachers-button"')
        ->call('save')
        ->assertForbidden();

    actInSchoolForSubjectTeachers($parent, $setup['school']);

    $this->get(route('academics.index', ['school' => $setup['school']->id, 'tab' => 'subject-teachers']))
        ->assertForbidden();
});
