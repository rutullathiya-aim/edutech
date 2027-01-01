<?php

use App\Actions\Exams\AddExamClasses;
use App\Actions\Exams\CreateExam;
use App\Actions\Exams\DeleteExam;
use App\Actions\Exams\DeleteExamPaper;
use App\Actions\Exams\RemoveExamClass;
use App\Actions\Exams\SaveExamPaper;
use App\Actions\Exams\UpdateExam;
use App\Enums\ExamTerm;
use App\Enums\SchoolRole;
use App\Livewire\Exams\ExamFormModal;
use App\Livewire\Exams\ExamPaperFormModal;
use App\Livewire\Exams\ExamsList;
use App\Livewire\Exams\Index as ExamsIndex;
use App\Livewire\Exams\Show;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\ExamPaperComponent;
use App\Models\GradeScale;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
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
function createExamSetupMember(School $school, SchoolRole $role): User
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
function actInSchoolForExamSetup(User $user, School $school): void
{
    test()->actingAs($user);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
}

/**
 * Build a school with an open 2026-27 year, the CBSE default scale, classes, and subjects.
 *
 * Class 5 and Class 6 have a section this year; Class 7 has none, and Class 8 is inactive.
 *
 * @return array{school: School, owner: User, teacher: User, year: AcademicYear, scale: GradeScale, class5: SchoolClass, class6: SchoolClass, class7: SchoolClass, class8: SchoolClass, section5: Section, english: Subject, maths: Subject, art: Subject, oldSubject: Subject}
 */
function examSetupSchool(): array
{
    $school = School::factory()->active()->create();
    $owner = createExamSetupMember($school, SchoolRole::Owner);
    $teacher = createExamSetupMember($school, SchoolRole::Teacher);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31']);
    $scale = GradeScale::factory()->for($school)->standard()->create();
    $class5 = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);
    $class6 = SchoolClass::factory()->for($school)->create(['name' => 'Class 6', 'sort_order' => 6]);
    $class7 = SchoolClass::factory()->for($school)->create(['name' => 'Class 7', 'sort_order' => 7]);
    $class8 = SchoolClass::factory()->for($school)->create(['name' => 'Class 8', 'sort_order' => 8]);
    $section5 = Section::factory()->for($school)->for($year)->for($class5)->create(['name' => 'A']);
    Section::factory()->for($school)->for($year)->for($class6)->create(['name' => 'A']);
    Section::factory()->for($school)->for($year)->for($class8)->create(['name' => 'A']);
    $class8->forceFill(['status' => 'inactive'])->save();
    $english = Subject::factory()->for($school)->create(['name' => 'English']);
    $maths = Subject::factory()->for($school)->create(['name' => 'Mathematics']);
    $art = Subject::factory()->for($school)->coScholastic()->create(['name' => 'Art']);
    $oldSubject = Subject::factory()->for($school)->inactive()->create(['name' => 'Old Subject']);
    CurrentSchool::forget();

    return compact('school', 'owner', 'teacher', 'year', 'scale', 'class5', 'class6', 'class7', 'class8', 'section5', 'english', 'maths', 'art', 'oldSubject');
}

/**
 * Create an exam in the setup year covering Class 5, graded on the default scale.
 *
 * @param  array{school: School, owner: User, year: AcademicYear, class5: SchoolClass, scale: GradeScale}  $setup
 * @return array{exam: Exam, examClass: ExamClass}
 */
function examWithClassFive(array $setup): array
{
    $exam = Exam::factory()->forYear($setup['year'])->create(['name' => 'Half-Yearly']);
    $examClass = ExamClass::factory()->forExamAndClass($exam, $setup['class5'])->create(['grade_scale_id' => $setup['scale']->id]);

    return ['exam' => $exam, 'examClass' => $examClass];
}

/**
 * Record a present mark for a new student of the section on a paper part.
 */
function recordExamSetupMark(ExamPaperComponent $component, Section $section, string $marks = '70.00'): ExamMark
{
    $enrollment = Enrollment::factory()->forSection($section)->create();

    return ExamMark::factory()->forComponentAndEnrollment($component, $enrollment)->create(['marks' => $marks]);
}

test('exam pages are open to exam managers and closed to everyone else', function () {
    $setup = examSetupSchool();
    ['exam' => $exam] = examWithClassFive($setup);
    $accountant = createExamSetupMember($setup['school'], SchoolRole::Accountant);
    $otherSchool = School::factory()->active()->create();
    $otherOwner = createExamSetupMember($otherSchool, SchoolRole::Owner);

    $this->actingAs($setup['owner'])
        ->get(route('exams.index', ['school' => $setup['school']->id]))
        ->assertOk()
        ->assertSee('Half-Yearly');

    $this->actingAs($setup['owner'])
        ->get(route('exams.show', ['school' => $setup['school']->id, 'exam' => $exam->id]))
        ->assertOk()
        ->assertSee('Class 5');

    $this->actingAs($accountant)
        ->get(route('exams.index', ['school' => $setup['school']->id]))
        ->assertForbidden();

    $this->actingAs($setup['teacher'])
        ->get(route('exams.show', ['school' => $setup['school']->id, 'exam' => $exam->id]))
        ->assertForbidden();

    $this->actingAs($otherOwner)
        ->get(route('exams.show', ['school' => $otherSchool->id, 'exam' => $exam->id]))
        ->assertNotFound();
});

test('creating an exam adds the picked classes on the default scale and logs it once', function () {
    $setup = examSetupSchool();
    actInSchoolForExamSetup($setup['owner'], $setup['school']);

    $exam = app(CreateExam::class)->handle($setup['owner'], [
        'academic_year_id' => $setup['year']->id,
        'name' => '  Half-Yearly   Exam ',
        'term' => ExamTerm::Term1->value,
        'class_ids' => [$setup['class5']->id, $setup['class6']->id],
    ]);

    expect($exam->name)->toBe('Half-Yearly Exam')
        ->and($exam->term)->toBe(ExamTerm::Term1)
        ->and(ExamClass::query()->where('exam_id', $exam->id)->pluck('grade_scale_id', 'class_id')->all())
        ->toEqual([$setup['class5']->id => $setup['scale']->id, $setup['class6']->id => $setup['scale']->id]);

    $examLogs = Activity::query()->where('log_name', 'exam')->get();

    expect($examLogs)->toHaveCount(1)
        ->and($examLogs->first()?->event)->toBe('created')
        ->and($examLogs->first()?->properties?->get('class_ids'))->toEqualCanonicalizing([$setup['class5']->id, $setup['class6']->id]);
});

test('an exam needs a unique name, eligible classes, an open year, and a grade scale', function () {
    $setup = examSetupSchool();
    actInSchoolForExamSetup($setup['owner'], $setup['school']);
    $action = app(CreateExam::class);
    $input = fn (array $overrides = []): array => [
        'academic_year_id' => $setup['year']->id,
        'name' => 'Unit Test 1',
        'class_ids' => [$setup['class5']->id],
        ...$overrides,
    ];

    $action->handle($setup['owner'], $input());

    $rejections = [
        'name' => $input(['name' => 'unit test 1']),
        'class_ids' => $input(['name' => 'Unit Test 2', 'class_ids' => [$setup['class7']->id]]),
    ];

    foreach ($rejections as $errorKey => $payload) {
        try {
            $action->handle($setup['owner'], $payload);
            $this->fail("The exam should have been rejected on {$errorKey}.");
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey($errorKey);
        }
    }

    expect(fn () => $action->handle($setup['owner'], $input(['name' => 'Unit Test 2', 'class_ids' => [$setup['class8']->id]])))
        ->toThrow(ValidationException::class, 'Select classes from the list.');

    $setup['scale']->forceFill(['is_default' => false])->save();

    expect(fn () => $action->handle($setup['owner'], $input(['name' => 'Unit Test 2'])))
        ->toThrow(ValidationException::class, 'Add a grade scale on the Grade scales tab first.');

    $closedYear = AcademicYear::factory()->for($setup['school'])->closed()->create(['name' => '2024-25', 'starts_on' => '2024-04-01', 'ends_on' => '2025-03-31']);

    expect(fn () => $action->handle($setup['owner'], $input(['academic_year_id' => $closedYear->id, 'name' => 'Old exam'])))
        ->toThrow(ValidationException::class, 'Exams in a closed academic year cannot be changed.');
});

test('copying an exam brings over papers, parts, pass marks, and grade scales but not dates', function () {
    $setup = examSetupSchool();
    actInSchoolForExamSetup($setup['owner'], $setup['school']);

    $primaryScale = GradeScale::factory()->for($setup['school'])->withStandardBands()->create(['name' => 'Primary']);
    ['exam' => $sourceExam, 'examClass' => $sourceClass] = examWithClassFive($setup);
    $sourceClass->forceFill(['grade_scale_id' => $primaryScale->id])->save();
    ExamPaper::factory()->forExamClass($sourceClass)
        ->withComponents([['name' => 'Theory', 'max_marks' => 80, 'pass_marks' => 27], ['name' => 'Internal', 'max_marks' => 20]])
        ->create(['subject_id' => $setup['english']->id, 'pass_marks' => 33, 'exam_date' => '2026-09-15']);
    ExamPaper::factory()->forExamClass($sourceClass)->withTotal(50)->create(['subject_id' => $setup['art']->id]);
    ExamPaper::factory()->forExamClass($sourceClass)->withTotal(50)->create(['subject_id' => $setup['oldSubject']->id]);

    $exam = app(CreateExam::class)->handle($setup['owner'], [
        'academic_year_id' => $setup['year']->id,
        'name' => 'Annual',
        'class_ids' => [$setup['class5']->id, $setup['class6']->id],
        'copy_from_exam_id' => $sourceExam->id,
    ]);

    $copiedClass = ExamClass::query()->where('exam_id', $exam->id)->where('class_id', $setup['class5']->id)->sole();
    $newClass = ExamClass::query()->where('exam_id', $exam->id)->where('class_id', $setup['class6']->id)->sole();
    $copiedPapers = ExamPaper::query()->where('exam_class_id', $copiedClass->id)->with('components')->get();

    expect($copiedClass->grade_scale_id)->toBe($primaryScale->id)
        ->and($newClass->grade_scale_id)->toBe($setup['scale']->id)
        ->and($copiedPapers)->toHaveCount(1)
        ->and($copiedPapers->first()?->subject_id)->toBe($setup['english']->id)
        ->and($copiedPapers->first()?->pass_marks)->toBe(33)
        ->and($copiedPapers->first()?->exam_date)->toBeNull()
        ->and($copiedPapers->first()?->components->map(fn ($component) => [$component->name, $component->max_marks, $component->pass_marks])->all())
        ->toBe([['Theory', 80, 27], ['Internal', 20, null]])
        ->and(ExamPaper::query()->where('exam_class_id', $newClass->id)->count())->toBe(0);
});

test('exam details change only while the exam is unlocked and current', function () {
    $setup = examSetupSchool();
    actInSchoolForExamSetup($setup['owner'], $setup['school']);
    ['exam' => $exam] = examWithClassFive($setup);
    $action = app(UpdateExam::class);

    $updated = $action->handle($setup['owner'], $exam, ['name' => 'Half-Yearly Exam', 'term' => ExamTerm::Term2->value, 'expected_version' => $exam->versionToken()]);

    expect($updated->name)->toBe('Half-Yearly Exam')
        ->and($updated->term)->toBe(ExamTerm::Term2);

    expect(fn () => $action->handle($setup['owner'], $updated, ['name' => 'Again', 'expected_version' => $exam->versionToken()]))
        ->toThrow(ValidationException::class, 'This exam was changed in another session.');

    $updated->forceFill(['locked_at' => now(), 'locked_by' => $setup['owner']->id])->save();

    expect(fn () => $action->handle($setup['owner'], $updated, ['name' => 'Again', 'expected_version' => $updated->refresh()->versionToken()]))
        ->toThrow(ValidationException::class, 'This exam is locked.');
});

test('classes can be added, and removed until marks exist, but an exam keeps at least one', function () {
    $setup = examSetupSchool();
    actInSchoolForExamSetup($setup['owner'], $setup['school']);
    ['exam' => $exam, 'examClass' => $classFive] = examWithClassFive($setup);

    expect(fn () => app(RemoveExamClass::class)->handle($setup['owner'], $exam, $classFive))
        ->toThrow(ValidationException::class, 'An exam needs at least one class.');

    [$classSix] = app(AddExamClasses::class)->handle($setup['owner'], $exam, [$setup['class6']->id]);

    expect(fn () => app(AddExamClasses::class)->handle($setup['owner'], $exam, [$setup['class6']->id]))
        ->toThrow(ValidationException::class, 'One of these classes is already in the exam.');

    $paper = ExamPaper::factory()->forExamClass($classFive)->withTotal()->create(['subject_id' => $setup['english']->id]);
    recordExamSetupMark($paper->components()->sole(), $setup['section5']);

    expect(fn () => app(RemoveExamClass::class)->handle($setup['owner'], $exam, $classFive))
        ->toThrow(ValidationException::class, 'Marks have been entered for this class');

    app(RemoveExamClass::class)->handle($setup['owner'], $exam, $classSix);

    expect(ExamClass::query()->where('exam_id', $exam->id)->pluck('id')->all())->toBe([$classFive->id]);
});

test('an exam with marks cannot be deleted, and one without marks goes with its papers', function () {
    $setup = examSetupSchool();
    actInSchoolForExamSetup($setup['owner'], $setup['school']);
    ['exam' => $exam, 'examClass' => $examClass] = examWithClassFive($setup);
    $paper = ExamPaper::factory()->forExamClass($examClass)->withTotal()->create(['subject_id' => $setup['english']->id]);
    $mark = recordExamSetupMark($paper->components()->sole(), $setup['section5']);

    expect(fn () => app(DeleteExam::class)->handle($setup['owner'], $exam, $exam->versionToken()))
        ->toThrow(ValidationException::class, 'Marks have been entered for this exam');

    $mark->delete();
    app(DeleteExam::class)->handle($setup['owner'], $exam, $exam->versionToken());

    expect(Exam::query()->whereKey($exam->id)->exists())->toBeFalse()
        ->and(ExamPaper::query()->whereKey($paper->id)->exists())->toBeFalse()
        ->and(ExamPaperComponent::query()->where('exam_paper_id', $paper->id)->count())->toBe(0);
});

test('a paper needs a free scholastic subject, a date in the year, and sensible marks', function (string $subjectKey, array $overrides, string $errorKey) {
    $setup = examSetupSchool();
    actInSchoolForExamSetup($setup['owner'], $setup['school']);
    ['exam' => $exam, 'examClass' => $examClass] = examWithClassFive($setup);

    $input = [
        'subject_id' => $setup[$subjectKey]->id,
        'exam_date' => '2026-09-15',
        'pass_marks' => '33',
        'components' => [['id' => null, 'name' => 'Total', 'max_marks' => '100']],
        ...$overrides,
    ];

    try {
        app(SaveExamPaper::class)->handle($setup['owner'], $exam, $examClass, null, $input);
        $this->fail('The paper should have been rejected.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($errorKey);
    }

    expect(ExamPaper::query()->count())->toBe(0);
})->with([
    'co-scholastic subject' => ['art', [], 'subject_id'],
    'inactive subject' => ['oldSubject', [], 'subject_id'],
    'date before the year' => ['english', ['exam_date' => '2026-03-31'], 'exam_date'],
    'pass marks above the total' => ['english', ['pass_marks' => '101'], 'pass_marks'],
    'six parts' => ['english', ['components' => array_map(fn (int $part): array => ['id' => null, 'name' => "Part {$part}", 'max_marks' => '10'], range(1, 6))], 'components'],
    'repeated part name' => ['english', ['components' => [['id' => null, 'name' => 'Theory', 'max_marks' => '80'], ['id' => null, 'name' => 'theory', 'max_marks' => '20']]], 'components.1.name'],
    'part out of zero' => ['english', ['components' => [['id' => null, 'name' => 'Total', 'max_marks' => '0']]], 'components.0.max_marks'],
    'part pass marks above the part' => ['english', ['components' => [['id' => null, 'name' => 'Theory', 'max_marks' => '70', 'pass_marks' => '71'], ['id' => null, 'name' => 'Practical', 'max_marks' => '30']]], 'components.0.pass_marks'],
    'part pass marks of zero' => ['english', ['components' => [['id' => null, 'name' => 'Theory', 'max_marks' => '70'], ['id' => null, 'name' => 'Practical', 'max_marks' => '30', 'pass_marks' => '0']]], 'components.1.pass_marks'],
]);

test('adding a paper saves its parts, logs them once, and refuses a second paper for the subject', function () {
    $setup = examSetupSchool();
    actInSchoolForExamSetup($setup['owner'], $setup['school']);
    ['exam' => $exam, 'examClass' => $examClass] = examWithClassFive($setup);
    $action = app(SaveExamPaper::class);
    $input = [
        'subject_id' => $setup['english']->id,
        'exam_date' => '2026-09-15',
        'pass_marks' => '33',
        'components' => [['id' => null, 'name' => 'Theory', 'max_marks' => '80'], ['id' => null, 'name' => 'Internal', 'max_marks' => '20']],
    ];

    $paper = $action->handle($setup['owner'], $exam, $examClass, null, $input);

    expect($paper->exam_date?->toDateString())->toBe('2026-09-15')
        ->and($paper->pass_marks)->toBe(33)
        ->and($paper->maxMarks())->toBe(100)
        ->and($paper->components->pluck('name')->all())->toBe(['Theory', 'Internal']);

    $paperLog = Activity::query()->where('subject_id', $paper->id)->sole();
    expect($paperLog->event)->toBe('created')
        ->and($paperLog->properties?->get('components'))->toBe([['name' => 'Theory', 'max_marks' => 80, 'pass_marks' => null], ['name' => 'Internal', 'max_marks' => 20, 'pass_marks' => null]]);

    expect(fn () => $action->handle($setup['owner'], $exam, $examClass, null, $input))
        ->toThrow(ValidationException::class, 'This class already has a paper for this subject.');
});

test('once marks exist a part keeps its marks and its maximum cannot drop below them', function () {
    $setup = examSetupSchool();
    actInSchoolForExamSetup($setup['owner'], $setup['school']);
    ['exam' => $exam, 'examClass' => $examClass] = examWithClassFive($setup);
    $action = app(SaveExamPaper::class);

    $paper = ExamPaper::factory()->forExamClass($examClass)
        ->withComponents([['name' => 'Theory', 'max_marks' => 80], ['name' => 'Internal', 'max_marks' => 20]])
        ->create(['subject_id' => $setup['english']->id]);
    [$theory, $internal] = $paper->components()->get()->all();
    recordExamSetupMark($theory, $setup['section5'], '70.00');
    ExamMark::factory()->forComponentAndEnrollment($internal, Enrollment::factory()->forSection($setup['section5'])->create())->absent()->create();

    $save = fn (array $components) => $action->handle($setup['owner'], $exam, $examClass, $paper, [
        'components' => $components,
        'expected_version' => $paper->refresh()->load('components')->versionToken(),
    ]);

    expect(fn () => $save([['id' => $theory->id, 'name' => 'Theory', 'max_marks' => '80']]))
        ->toThrow(ValidationException::class, 'Marks have been entered for Internal, so it cannot be removed.')
        ->and(fn () => $save([['id' => $theory->id, 'name' => 'Theory', 'max_marks' => '60'], ['id' => $internal->id, 'name' => 'Internal', 'max_marks' => '20']]))
        ->toThrow(ValidationException::class, 'A student already has 70 marks here');

    $save([
        ['id' => $theory->id, 'name' => 'Internal', 'max_marks' => '90'],
        ['id' => $internal->id, 'name' => 'Theory', 'max_marks' => '20'],
    ]);

    expect($theory->refresh()->name)->toBe('Internal')
        ->and($theory->max_marks)->toBe(90)
        ->and($internal->refresh()->name)->toBe('Theory')
        ->and(Activity::query()->where('subject_id', $paper->id)->where('event', 'exam_paper_components_changed')->count())->toBe(1);
});

test('a paper with marks cannot be deleted', function () {
    $setup = examSetupSchool();
    actInSchoolForExamSetup($setup['owner'], $setup['school']);
    ['exam' => $exam, 'examClass' => $examClass] = examWithClassFive($setup);
    $paper = ExamPaper::factory()->forExamClass($examClass)->withTotal()->create(['subject_id' => $setup['english']->id]);
    $mark = recordExamSetupMark($paper->components()->sole(), $setup['section5']);

    expect(fn () => app(DeleteExamPaper::class)->handle($setup['owner'], $exam, $paper, $paper->load('components')->versionToken()))
        ->toThrow(ValidationException::class, 'Marks have been entered for this paper');

    $mark->delete();
    app(DeleteExamPaper::class)->handle($setup['owner'], $exam, $paper, $paper->versionToken());

    expect(ExamPaper::query()->whereKey($paper->id)->exists())->toBeFalse();
});

test('managers create an exam and set up its papers from the exam pages', function () {
    $setup = examSetupSchool();
    actInSchoolForExamSetup($setup['owner'], $setup['school']);
    $primaryScale = GradeScale::factory()->for($setup['school'])->withStandardBands()->create(['name' => 'Primary']);

    Livewire::test(ExamFormModal::class)
        ->call('openCreateModal', $setup['year']->id)
        ->assertSee('Class 5')
        ->assertDontSee('Class 7')
        ->set('name', 'Half-Yearly')
        ->set('classIds', [$setup['class5']->id])
        ->call('save')
        ->assertHasNoErrors();

    $exam = Exam::query()->where('name', 'Half-Yearly')->sole();
    $examClass = ExamClass::query()->where('exam_id', $exam->id)->sole();

    $paperModal = Livewire::test(ExamPaperFormModal::class, ['examId' => $exam->id])
        ->call('openCreateModal', $examClass->id);

    expect($paperModal->instance()->subjectOptions->pluck('name')->all())->toBe(['English', 'Mathematics']);

    $paperModal
        ->set('subject_id', $setup['english']->id)
        ->call('useTheoryAndInternalSplit')
        ->set('exam_date', '2026-09-15')
        ->set('pass_marks', '120')
        ->call('save')
        ->assertHasErrors(['pass_marks'])
        ->set('pass_marks', '33')
        ->set('components.0.pass_marks', '27')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(ExamPaperFormModal::CHANGED_EVENT);

    expect(ExamPaper::query()->where('exam_class_id', $examClass->id)->sole()->components()->pluck('pass_marks')->all())->toBe([27, null]);

    $page = Livewire::test(Show::class, ['exam' => $exam->id])
        ->assertSee('English')
        ->assertSee('Theory 80 + Internal assessment 20')
        ->assertSeeHtml('data-test="exam-paper-part-pass-marks-')
        ->assertSee('(Theory 27)')
        ->call('updateClassScale', $examClass->id, $primaryScale->id);

    expect($examClass->refresh()->grade_scale_id)->toBe($primaryScale->id);

    $paper = ExamPaper::query()->where('exam_class_id', $examClass->id)->sole();

    $page->call('confirmDeletePaper', $paper->id)
        ->assertSet('showDeletePaperModal', true)
        ->call('deletePaper')
        ->assertSet('showDeletePaperModal', false)
        ->assertDontSee('Theory 80 + Internal assessment 20');

    expect(ExamPaper::query()->whereKey($paper->id)->exists())->toBeFalse();
});

test('the exams tabs fall back to a tab the user may open for unknown, tampered, or forbidden tabs', function () {
    $setup = examSetupSchool();

    actInSchoolForExamSetup($setup['owner'], $setup['school']);

    Livewire::withQueryParams(['tab' => 'not-a-tab'])
        ->test(ExamsIndex::class)
        ->assertSet('activeTab', 'exams')
        ->call('setTab', ['grade-scales'])
        ->assertSet('activeTab', 'exams')
        ->call('setTab', ' Grade-Scales ')
        ->assertSet('activeTab', 'grade-scales');

    actInSchoolForExamSetup($setup['teacher'], $setup['school']);

    Livewire::withQueryParams(['tab' => 'grade-scales'])
        ->test(ExamsIndex::class)
        ->assertSet('activeTab', 'marks-entry')
        ->call('setTab', 'exams')
        ->assertSet('activeTab', 'marks-entry')
        ->assertDontSeeHtml('data-test="tab-exams"');
});

test('the exams tab lists nothing and offers no add button for a tampered or another school\'s year', function () {
    $setup = examSetupSchool();
    examWithClassFive($setup);
    $otherSchool = School::factory()->active()->create();
    $otherYear = AcademicYear::factory()->for($otherSchool)->current()->create();
    actInSchoolForExamSetup($setup['owner'], $setup['school']);

    $tab = Livewire::test(ExamsList::class)
        ->assertSee('Half-Yearly')
        ->assertSeeHtml('data-test="add-exam-button"');

    foreach (['not-a-ulid', ['array'], $otherYear->id] as $tamperedYear) {
        $tab->set('academic_year_id', $tamperedYear)
            ->assertDontSee('Half-Yearly')
            ->assertDontSeeHtml('data-test="add-exam-button"')
            ->assertSeeHtml('data-test="empty-exams-row"');
    }

    $tab->set('academic_year_id', $setup['year']->id)
        ->assertSee('Half-Yearly');
});

test('the exam page rejects tampered or foreign classes, scales, and papers without changing anything', function () {
    $setup = examSetupSchool();
    $otherSchoolScale = GradeScale::factory()->for(School::factory()->active()->create())->standard()->create();
    actInSchoolForExamSetup($setup['owner'], $setup['school']);
    ['exam' => $exam, 'examClass' => $examClass] = examWithClassFive($setup);
    ExamPaper::factory()->forExamClass($examClass)->withTotal()->create(['subject_id' => $setup['english']->id]);
    $otherExam = Exam::factory()->forYear($setup['year'])->create(['name' => 'Annual']);
    $otherExamClass = ExamClass::factory()->forExamAndClass($otherExam, $setup['class6'])->create(['grade_scale_id' => $setup['scale']->id]);
    $otherPaper = ExamPaper::factory()->forExamClass($otherExamClass)->withTotal()->create(['subject_id' => $setup['maths']->id]);
    $page = fn () => Livewire::test(Show::class, ['exam' => $exam->id]);

    foreach (['not-a-ulid', ['array'], null] as $tamperedId) {
        $page()->call('updateClassScale', $tamperedId, $setup['scale']->id)->assertNotFound();
        $page()->call('confirmRemoveClass', $tamperedId)->assertNotFound();
        $page()->call('confirmDeletePaper', $tamperedId)->assertNotFound();
    }

    $page()->call('confirmRemoveClass', $otherExamClass->id)->assertNotFound();
    $page()->call('confirmDeletePaper', $otherPaper->id)->assertNotFound();

    $page()
        ->call('updateClassScale', $otherExamClass->id, $setup['scale']->id)
        ->call('updateClassScale', $examClass->id, 'not-a-ulid')
        ->call('updateClassScale', $examClass->id, $otherSchoolScale->id)
        ->set('showRemoveClassModal', true)
        ->assertSet('showRemoveClassModal', false)
        ->set('showDeletePaperModal', true)
        ->assertSet('showDeletePaperModal', false);

    expect($examClass->refresh()->grade_scale_id)->toBe($setup['scale']->id)
        ->and(ExamClass::query()->whereKey($otherExamClass->id)->exists())->toBeTrue()
        ->and(ExamPaper::query()->whereKey($otherPaper->id)->exists())->toBeTrue();
});
