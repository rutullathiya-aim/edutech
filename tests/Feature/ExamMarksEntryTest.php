<?php

use App\Actions\Exams\ResolveMarksSheet;
use App\Actions\Exams\SaveExamMarks;
use App\Enums\EnrollmentStatus;
use App\Enums\ExamMarkStatus;
use App\Enums\SchoolRole;
use App\Livewire\Exams\Marks;
use App\Livewire\Exams\MarksEntry;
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
use App\Models\Student;
use App\Models\Subject;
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
 * Create a user with an active membership in the school and the given role.
 */
function createMarksEntryMember(School $school, SchoolRole $role): User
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
function actInSchoolForMarksEntry(User $user, School $school): void
{
    test()->actingAs($user);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
}

/**
 * Enroll a new student in the section with the given name and roll number.
 */
function enrollMarksEntryStudent(Section $section, string $name, int $rollNumber): Enrollment
{
    $student = Student::factory()->create(['school_id' => $section->school_id, 'name' => $name]);

    return Enrollment::factory()->forSection($section)->create(['student_id' => $student->id, 'roll_number' => $rollNumber]);
}

/**
 * Build a school whose Half-Yearly exam covers Class 5: Mathematics in Theory 80 and Internal 20, and English out of 100.
 *
 * Section A has three students and a class teacher; section B has one student. The other teacher has no section.
 *
 * @return array{school: School, owner: User, otherTeacher: User, classTeacher: User, year: AcademicYear, exam: Exam, sectionA: Section, sectionB: Section, maths: ExamPaper, english: ExamPaper, theory: ExamPaperComponent, internal: ExamPaperComponent, englishTotal: ExamPaperComponent, asha: Enrollment, bharat: Enrollment, chitra: Enrollment, dev: Enrollment}
 */
function marksEntrySchool(): array
{
    $school = School::factory()->active()->create();
    $owner = createMarksEntryMember($school, SchoolRole::Owner);
    $otherTeacher = createMarksEntryMember($school, SchoolRole::Teacher);
    $classTeacher = createMarksEntryMember($school, SchoolRole::Teacher);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31']);
    $scale = GradeScale::factory()->for($school)->standard()->create();
    $class5 = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);
    $sectionA = Section::factory()->for($school)->for($year)->for($class5)->create(['name' => 'A', 'class_teacher_user_id' => $classTeacher->id]);
    $sectionB = Section::factory()->for($school)->for($year)->for($class5)->create(['name' => 'B']);
    $mathsSubject = Subject::factory()->for($school)->create(['name' => 'Mathematics']);
    $englishSubject = Subject::factory()->for($school)->create(['name' => 'English']);

    $exam = Exam::factory()->forYear($year)->create(['name' => 'Half-Yearly']);
    $examClass = ExamClass::factory()->forExamAndClass($exam, $class5)->create(['grade_scale_id' => $scale->id]);
    $maths = ExamPaper::factory()
        ->forExamClass($examClass)
        ->withComponents([['name' => 'Theory', 'max_marks' => 80], ['name' => 'Internal', 'max_marks' => 20]])
        ->create(['subject_id' => $mathsSubject->id, 'pass_marks' => 33]);
    $english = ExamPaper::factory()->forExamClass($examClass)->withTotal(100)->create(['subject_id' => $englishSubject->id]);
    [$theory, $internal] = $maths->components()->get()->all();
    $englishTotal = $english->components()->firstOrFail();

    $asha = enrollMarksEntryStudent($sectionA, 'Asha Rao', 1);
    $bharat = enrollMarksEntryStudent($sectionA, 'Bharat Shah', 2);
    $chitra = enrollMarksEntryStudent($sectionA, 'Chitra Iyer', 3);
    $dev = enrollMarksEntryStudent($sectionB, 'Dev Patel', 1);
    CurrentSchool::forget();

    return compact('school', 'owner', 'otherTeacher', 'classTeacher', 'year', 'exam', 'sectionA', 'sectionB', 'maths', 'english', 'theory', 'internal', 'englishTotal', 'asha', 'bharat', 'chitra', 'dev');
}

/**
 * Save marks as the user through the action, as if their grid loaded the given cells.
 *
 * @param  array{school: School, exam: Exam}  $setup
 * @param  array<string, array<string, string>>  $entries
 * @param  array<string, array<string, string>>  $loadedCells
 */
function saveMarksEntryAs(User $user, array $setup, Section $section, ExamPaper $paper, array $entries, array $loadedCells = []): int
{
    actInSchoolForMarksEntry($user, $setup['school']);

    return app(SaveExamMarks::class)->handle($user, $setup['exam'], $section, $paper, $entries, $loadedCells);
}

/**
 * Get the saved marks keyed by enrollment and part, as status or marks, for easy comparison.
 *
 * @return array<string, string>
 */
function savedMarksEntryCells(): array
{
    return ExamMark::query()
        ->get()
        ->mapWithKeys(fn (ExamMark $mark): array => [
            "{$mark->enrollment_id}:{$mark->exam_paper_component_id}" => $mark->status === ExamMarkStatus::Present ? (string) $mark->marks : $mark->status->value,
        ])
        ->all();
}

test('a class teacher saves marks, absences, and exemptions for a paper of their section, and each save is logged once', function () {
    $setup = marksEntrySchool();
    ['asha' => $asha, 'bharat' => $bharat, 'chitra' => $chitra, 'theory' => $theory, 'internal' => $internal] = $setup;

    $changedCount = saveMarksEntryAs($setup['classTeacher'], $setup, $setup['sectionA'], $setup['maths'], [
        $asha->id => [$theory->id => ' 72.50 ', $internal->id => '18'],
        $bharat->id => [$theory->id => 'ab', $internal->id => 'Ex'],
        $chitra->id => [$theory->id => '', $internal->id => ''],
    ]);

    expect($changedCount)->toBe(4)
        ->and(savedMarksEntryCells())->toEqual([
            "{$asha->id}:{$theory->id}" => '72.50',
            "{$asha->id}:{$internal->id}" => '18.00',
            "{$bharat->id}:{$theory->id}" => 'absent',
            "{$bharat->id}:{$internal->id}" => 'exempt',
        ]);

    $activity = Activity::query()->where('event', 'exam_marks_saved')->sole();

    expect($activity->causer_id)->toBe($setup['classTeacher']->id)
        ->and($activity->subject_id)->toBe($setup['maths']->id)
        ->and($activity->school_id)->toBe($setup['school']->id)
        ->and($activity->properties->get('section_id'))->toBe($setup['sectionA']->id)
        ->and($activity->properties->get('changes'))->toEqual([
            $asha->id => [$theory->id => ['', '72.5'], $internal->id => ['', '18']],
            $bharat->id => [$theory->id => ['', 'AB'], $internal->id => ['', 'EX']],
        ]);
});

test('clearing a box removes its mark, and boxes left as loaded are not written again', function () {
    $setup = marksEntrySchool();
    ['asha' => $asha, 'theory' => $theory, 'internal' => $internal] = $setup;

    saveMarksEntryAs($setup['owner'], $setup, $setup['sectionA'], $setup['maths'], [
        $asha->id => [$theory->id => '60', $internal->id => '15'],
    ]);

    $changedCount = saveMarksEntryAs($setup['classTeacher'], $setup, $setup['sectionA'], $setup['maths'], [
        $asha->id => [$theory->id => '60.0', $internal->id => ''],
    ], [
        $asha->id => [$theory->id => '60', $internal->id => '15'],
    ]);

    $latestSave = Activity::query()->where('event', 'exam_marks_saved')->orderByDesc('id')->firstOrFail();

    expect($changedCount)->toBe(1)
        ->and(savedMarksEntryCells())->toEqual(["{$asha->id}:{$theory->id}" => '60.00'])
        ->and($latestSave->properties->get('changes'))->toEqual([$asha->id => [$internal->id => ['15', '']]]);
});

test('marks above the part maximum and unreadable values are rejected without saving anything', function () {
    $setup = marksEntrySchool();
    ['asha' => $asha, 'bharat' => $bharat, 'chitra' => $chitra, 'theory' => $theory, 'internal' => $internal] = $setup;

    try {
        saveMarksEntryAs($setup['classTeacher'], $setup, $setup['sectionA'], $setup['maths'], [
            $asha->id => [$theory->id => '81', $internal->id => '20'],
            $bharat->id => [$theory->id => '12.345', $internal->id => '-1'],
            $chitra->id => [$theory->id => 'absent', $internal->id => '7'],
        ]);

        $this->fail('The invalid marks were saved.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toEqual([
            "entries.{$asha->id}.{$theory->id}" => ['Marks cannot be more than 80.'],
            "entries.{$bharat->id}.{$theory->id}" => ['Enter marks, AB, or EX.'],
            "entries.{$bharat->id}.{$internal->id}" => ['Enter marks, AB, or EX.'],
            "entries.{$chitra->id}.{$theory->id}" => ['Enter marks, AB, or EX.'],
        ]);
    }

    expect(ExamMark::query()->count())->toBe(0);
});

test('marks someone else saved in other boxes meanwhile are kept', function () {
    $setup = marksEntrySchool();
    ['asha' => $asha, 'bharat' => $bharat, 'chitra' => $chitra, 'theory' => $theory, 'internal' => $internal] = $setup;

    saveMarksEntryAs($setup['owner'], $setup, $setup['sectionA'], $setup['maths'], [
        $bharat->id => [$theory->id => '55'],
        $chitra->id => [$internal->id => '11'],
    ]);

    // This grid loaded before those saves: Bharat's box is untouched, and Chitra's was typed with the same value.
    $changedCount = saveMarksEntryAs($setup['classTeacher'], $setup, $setup['sectionA'], $setup['maths'], [
        $asha->id => [$theory->id => '70'],
        $bharat->id => [$theory->id => ''],
        $chitra->id => [$internal->id => '11'],
    ]);

    expect($changedCount)->toBe(1)
        ->and(savedMarksEntryCells())->toEqual([
            "{$asha->id}:{$theory->id}" => '70.00',
            "{$bharat->id}:{$theory->id}" => '55.00',
            "{$chitra->id}:{$internal->id}" => '11.00',
        ]);
});

test('a box someone else changed meanwhile is a conflict, and nothing is saved', function () {
    $setup = marksEntrySchool();
    ['asha' => $asha, 'theory' => $theory, 'internal' => $internal] = $setup;

    saveMarksEntryAs($setup['owner'], $setup, $setup['sectionA'], $setup['maths'], [
        $asha->id => [$theory->id => '50'],
    ]);

    try {
        saveMarksEntryAs($setup['classTeacher'], $setup, $setup['sectionA'], $setup['maths'], [
            $asha->id => [$theory->id => '60', $internal->id => '15'],
        ]);

        $this->fail('The conflicting marks were saved.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKeys(['version', "entries.{$asha->id}.{$theory->id}"])
            ->and($exception->errors()["entries.{$asha->id}.{$theory->id}"])->toBe(['Changed to 50 by someone else while you were editing.']);
    }

    expect(savedMarksEntryCells())->toEqual(["{$asha->id}:{$theory->id}" => '50.00']);
});

test('teachers enter marks only in the sections they are class teacher of, while managers enter any paper', function () {
    $setup = marksEntrySchool();
    ['asha' => $asha, 'dev' => $dev, 'theory' => $theory, 'englishTotal' => $englishTotal] = $setup;

    expect(fn () => saveMarksEntryAs($setup['otherTeacher'], $setup, $setup['sectionA'], $setup['maths'], [$asha->id => [$theory->id => '70']]))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => saveMarksEntryAs($setup['classTeacher'], $setup, $setup['sectionB'], $setup['maths'], [$dev->id => [$theory->id => '70']]))
        ->toThrow(AuthorizationException::class)
        ->and(saveMarksEntryAs($setup['classTeacher'], $setup, $setup['sectionA'], $setup['english'], [$asha->id => [$englishTotal->id => '70']]))
        ->toBe(1)
        ->and(saveMarksEntryAs($setup['owner'], $setup, $setup['sectionB'], $setup['maths'], [$dev->id => [$theory->id => '65']]))
        ->toBe(1);
});

test('a class teacher enters any paper of their section, sees them all in my marks entry, and sees its results', function () {
    $setup = marksEntrySchool();
    ['asha' => $asha, 'dev' => $dev, 'theory' => $theory, 'englishTotal' => $englishTotal] = $setup;
    $classTeacher = $setup['classTeacher'];
    actInSchoolForMarksEntry($classTeacher, $setup['school']);

    expect(saveMarksEntryAs($classTeacher, $setup, $setup['sectionA'], $setup['english'], [$asha->id => [$englishTotal->id => '70']]))
        ->toBe(1)
        ->and(fn () => saveMarksEntryAs($classTeacher, $setup, $setup['sectionB'], $setup['maths'], [$dev->id => [$theory->id => '70']]))
        ->toThrow(AuthorizationException::class)
        ->and($classTeacher->can('viewResults', [$setup['exam'], $setup['sectionA']]))->toBeTrue()
        ->and($classTeacher->can('viewResults', [$setup['exam'], $setup['sectionB']]))->toBeFalse();

    Livewire::test(MarksEntry::class)
        ->assertSeeHtml("data-test=\"marks-entry-row-{$setup['sectionA']->id}-{$setup['maths']->id}\"")
        ->assertSeeHtml("data-test=\"marks-entry-row-{$setup['sectionA']->id}-{$setup['english']->id}\"")
        ->assertDontSeeHtml("data-test=\"marks-entry-row-{$setup['sectionB']->id}-{$setup['maths']->id}\"");
});

test('marks cannot change once the exam is locked or its academic year is closed', function () {
    $setup = marksEntrySchool();
    $entries = [$setup['asha']->id => [$setup['theory']->id => '70']];

    $setup['exam']->forceFill(['locked_at' => now(), 'locked_by' => $setup['owner']->id])->save();

    expect(fn () => saveMarksEntryAs($setup['owner'], $setup, $setup['sectionA'], $setup['maths'], $entries))
        ->toThrow(ValidationException::class, 'This exam is locked, so its marks cannot change.');

    $setup['exam']->forceFill(['locked_at' => null, 'locked_by' => null])->save();
    $setup['year']->forceFill(['is_current' => false, 'closed_at' => now()])->save();

    expect(fn () => saveMarksEntryAs($setup['owner'], $setup, $setup['sectionA'], $setup['maths'], $entries))
        ->toThrow(ValidationException::class, 'This academic year is closed, so its marks cannot change.')
        ->and(ExamMark::query()->count())->toBe(0);
});

test('only students on the section sheet get marks, and students who left stay on it only when they have marks', function () {
    $setup = marksEntrySchool();
    ['bharat' => $bharat, 'chitra' => $chitra, 'dev' => $dev, 'theory' => $theory] = $setup;

    expect(fn () => saveMarksEntryAs($setup['owner'], $setup, $setup['sectionA'], $setup['maths'], [$dev->id => [$theory->id => '70']]))
        ->toThrow(ValidationException::class, 'The class list changed while you were editing. Check the marks, then save again.');

    saveMarksEntryAs($setup['owner'], $setup, $setup['sectionA'], $setup['maths'], [$chitra->id => [$theory->id => '40']]);
    $chitra->forceFill(['status' => EnrollmentStatus::Left, 'left_on' => '2026-10-15'])->save();
    $bharat->forceFill(['status' => EnrollmentStatus::Left, 'left_on' => '2026-10-15'])->save();

    $sheet = app(ResolveMarksSheet::class)->handle($setup['sectionA'], $setup['maths']->load('components'));

    expect($sheet->rows->map(fn ($row): array => [$row->studentName, $row->hasLeft])->all())->toBe([
        ['Asha Rao', false],
        ['Chitra Iyer', true],
    ]);
});

test('exams, sections, and papers of another school or another class are not found, after the marks permission check', function () {
    $setup = marksEntrySchool();
    $otherSchool = marksEntrySchool();
    $accountant = createMarksEntryMember($setup['school'], SchoolRole::Accountant);

    actInSchoolForMarksEntry($accountant, $setup['school']);
    expect(fn () => app(SaveExamMarks::class)->handle($accountant, $otherSchool['exam'], $otherSchool['sectionA'], $otherSchool['maths'], [], []))
        ->toThrow(AuthorizationException::class);

    actInSchoolForMarksEntry($setup['owner'], $setup['school']);
    expect(fn () => app(SaveExamMarks::class)->handle($setup['owner'], $otherSchool['exam'], $otherSchool['sectionA'], $otherSchool['maths'], [], []))
        ->toThrow(ModelNotFoundException::class);

    $class6 = SchoolClass::factory()->for($setup['school'])->create(['name' => 'Class 6', 'sort_order' => 6]);
    $section6 = Section::factory()->for($setup['school'])->for($setup['year'])->for($class6)->create(['name' => 'A']);

    expect(fn () => app(SaveExamMarks::class)->handle($setup['owner'], $setup['exam'], $section6, $setup['maths'], [], []))
        ->toThrow(ModelNotFoundException::class);
});

test('the marks page lists the section in roll order with saved marks, only for those who may see it', function () {
    $setup = marksEntrySchool();
    ['asha' => $asha, 'bharat' => $bharat, 'theory' => $theory, 'internal' => $internal] = $setup;

    saveMarksEntryAs($setup['owner'], $setup, $setup['sectionA'], $setup['maths'], [
        $asha->id => [$theory->id => '72.5', $internal->id => '18'],
        $bharat->id => [$theory->id => 'AB'],
    ]);

    $marksUrl = fn (Section $section, ExamPaper $paper): string => route('exams.marks', [
        'school' => $setup['school']->id,
        'exam' => $setup['exam']->id,
        'section' => $section->id,
        'paper' => $paper->id,
    ]);
    $accountant = createMarksEntryMember($setup['school'], SchoolRole::Accountant);

    $this->actingAs($setup['classTeacher'])
        ->get($marksUrl($setup['sectionA'], $setup['maths']))
        ->assertOk()
        ->assertSee('Mathematics · Class 5 – A')
        ->assertSeeInOrder(['Asha Rao', 'Bharat Shah', 'Chitra Iyer'])
        ->assertSee('value="72.5"', false)
        ->assertSee('value="AB"', false)
        ->assertSee('Last saved by');

    $this->actingAs($setup['otherTeacher'])->get($marksUrl($setup['sectionA'], $setup['maths']))->assertNotFound();
    $this->actingAs($setup['classTeacher'])->get($marksUrl($setup['sectionB'], $setup['maths']))->assertNotFound();
    $this->actingAs($setup['classTeacher'])->get($marksUrl($setup['sectionA'], $setup['english']))->assertOk();
    $this->actingAs($accountant)->get($marksUrl($setup['sectionA'], $setup['maths']))->assertForbidden();
});

test('saving on the marks page keeps a conflicting box as typed, so saving again keeps it on purpose', function () {
    $setup = marksEntrySchool();
    ['asha' => $asha, 'bharat' => $bharat, 'chitra' => $chitra, 'theory' => $theory, 'internal' => $internal] = $setup;

    actInSchoolForMarksEntry($setup['classTeacher'], $setup['school']);
    $page = Livewire::test(Marks::class, ['exam' => $setup['exam']->id, 'section' => $setup['sectionA']->id, 'paper' => $setup['maths']->id])
        ->assertSet("entries.{$asha->id}.{$theory->id}", '');

    saveMarksEntryAs($setup['owner'], $setup, $setup['sectionA'], $setup['maths'], [
        $asha->id => [$theory->id => '50'],
        $bharat->id => [$internal->id => '12'],
    ]);
    actInSchoolForMarksEntry($setup['classTeacher'], $setup['school']);

    $page->set("entries.{$asha->id}.{$theory->id}", '60')
        ->set("entries.{$chitra->id}.{$theory->id}", '45')
        ->call('save')
        ->assertHasErrors(['version', "entries.{$asha->id}.{$theory->id}"])
        ->assertSet("entries.{$asha->id}.{$theory->id}", '60')
        ->assertSet("entries.{$chitra->id}.{$theory->id}", '45')
        ->assertSet("entries.{$bharat->id}.{$internal->id}", '12')
        ->assertSet("loadedCells.{$asha->id}.{$theory->id}", '50')
        ->assertDispatched(Marks::SHEET_LOADED_EVENT);

    $page->call('save')
        ->assertHasNoErrors()
        ->assertSet("loadedCells.{$asha->id}.{$theory->id}", '60');

    expect(savedMarksEntryCells())->toEqual([
        "{$asha->id}:{$theory->id}" => '60.00',
        "{$bharat->id}:{$internal->id}" => '12.00',
        "{$chitra->id}:{$theory->id}" => '45.00',
    ]);
});

test('the marks page is read-only once the exam is locked', function () {
    $setup = marksEntrySchool();
    $setup['exam']->forceFill(['locked_at' => now(), 'locked_by' => $setup['owner']->id])->save();

    actInSchoolForMarksEntry($setup['owner'], $setup['school']);

    Livewire::test(Marks::class, ['exam' => $setup['exam']->id, 'section' => $setup['sectionA']->id, 'paper' => $setup['maths']->id])
        ->assertSee('This exam is locked. Its marks are final and read-only.')
        ->assertDontSeeHtml('data-test="save-marks-button"')
        ->assertDontSeeHtml("data-test=\"marks-input-{$setup['asha']->id}-{$setup['theory']->id}\"");
});

test('my marks entry lists every paper of the class teacher\'s sections with how many students are done', function () {
    $setup = marksEntrySchool();
    ['asha' => $asha, 'bharat' => $bharat, 'theory' => $theory, 'internal' => $internal] = $setup;
    $sectionA = $setup['sectionA']->id;

    saveMarksEntryAs($setup['owner'], $setup, $setup['sectionA'], $setup['maths'], [
        $asha->id => [$theory->id => '70', $internal->id => '15'],
        $bharat->id => [$theory->id => '40'],
    ]);

    actInSchoolForMarksEntry($setup['classTeacher'], $setup['school']);
    Livewire::test(MarksEntry::class)
        ->assertSee('Half-Yearly')
        ->assertSeeHtml("data-test=\"marks-entry-row-{$sectionA}-{$setup['maths']->id}\"")
        ->assertSeeHtml("data-test=\"marks-entry-row-{$sectionA}-{$setup['english']->id}\"")
        ->assertDontSeeHtml("data-test=\"marks-entry-row-{$setup['sectionB']->id}-{$setup['maths']->id}\"")
        ->assertSee('1 of 3');

    actInSchoolForMarksEntry($setup['otherTeacher'], $setup['school']);
    Livewire::test(MarksEntry::class)
        ->assertDontSeeHtml('data-test="marks-entry-row-');

    actInSchoolForMarksEntry($setup['owner'], $setup['school']);
    Livewire::test(MarksEntry::class)
        ->assertSee('No marks to enter')
        ->assertSee('To enter marks for any class, open the exam from the Exams tab.');
});

test('the exam page shows each section\'s marks progress, counting students who left only when they have marks', function () {
    $setup = marksEntrySchool();
    ['asha' => $asha, 'bharat' => $bharat, 'chitra' => $chitra, 'theory' => $theory, 'internal' => $internal] = $setup;

    saveMarksEntryAs($setup['owner'], $setup, $setup['sectionA'], $setup['maths'], [
        $asha->id => [$theory->id => '70', $internal->id => '15'],
        $chitra->id => [$theory->id => 'AB', $internal->id => '9'],
    ]);
    $chitra->forceFill(['status' => EnrollmentStatus::Left, 'left_on' => '2026-10-15'])->save();
    $bharat->forceFill(['status' => EnrollmentStatus::Left, 'left_on' => '2026-10-15'])->save();

    $progressChip = fn (Section $section, ExamPaper $paper): string => "data-test=\"marks-progress-{$section->id}-{$paper->id}\"";

    $response = $this->actingAs($setup['owner'])
        ->get(route('exams.show', ['school' => $setup['school']->id, 'exam' => $setup['exam']->id]))
        ->assertOk()
        ->assertSee(route('exams.marks', ['school' => $setup['school']->id, 'exam' => $setup['exam']->id, 'section' => $setup['sectionA']->id, 'paper' => $setup['maths']->id]), false);

    $html = $response->getContent();

    expect($html)->toMatch('/'.preg_quote($progressChip($setup['sectionA'], $setup['maths']), '/').'\s*>\s*<span class="font-semibold">A<\/span>\s*<span>2\/2<\/span>/')
        ->and($html)->toMatch('/'.preg_quote($progressChip($setup['sectionA'], $setup['english']), '/').'\s*>\s*<span class="font-semibold">A<\/span>\s*<span>0\/1<\/span>/')
        ->and($html)->toMatch('/'.preg_quote($progressChip($setup['sectionB'], $setup['maths']), '/').'\s*>\s*<span class="font-semibold">B<\/span>\s*<span>0\/1<\/span>/');
});

test('my marks entry lists nothing for a tampered or another school\'s year', function () {
    $setup = marksEntrySchool();
    $otherYear = AcademicYear::factory()->for(School::factory()->active()->create())->current()->create();
    actInSchoolForMarksEntry($setup['classTeacher'], $setup['school']);

    $tab = Livewire::test(MarksEntry::class)
        ->assertSeeHtml("data-test=\"marks-entry-row-{$setup['sectionA']->id}-{$setup['maths']->id}\"");

    foreach (['not-a-ulid', ['array'], $otherYear->id] as $tamperedYear) {
        $tab->set('academic_year_id', $tamperedYear)
            ->assertSeeHtml('data-test="marks-entry-empty"')
            ->assertDontSeeHtml("data-test=\"marks-entry-row-{$setup['sectionA']->id}-{$setup['maths']->id}\"");
    }
});

test('the marks page drops badly shaped marks, refuses boxes outside its sheet, and asks before leaving', function () {
    $setup = marksEntrySchool();
    ['asha' => $asha, 'bharat' => $bharat, 'dev' => $dev, 'theory' => $theory, 'internal' => $internal, 'englishTotal' => $englishTotal] = $setup;
    actInSchoolForMarksEntry($setup['classTeacher'], $setup['school']);

    $page = Livewire::test(Marks::class, ['exam' => $setup['exam']->id, 'section' => $setup['sectionA']->id, 'paper' => $setup['maths']->id])
        ->assertSeeHtml('data-test="marks-table"')
        ->assertSeeHtml('data-test="leave-page-modal"')
        ->assertDontSeeHtml('window.confirm');

    $page->set('entries', 'not-an-array')
        ->assertSet('entries', [])
        ->call('save')
        ->assertHasNoErrors();

    expect(savedMarksEntryCells())->toBe([]);

    $page->set('entries', [
        $asha->id => [$theory->id => '70', $internal->id => ['nested']],
        $bharat->id => 'not-an-array',
        $dev->id => [$theory->id => '40'],
        'not-a-ulid' => [$theory->id => '40'],
    ])
        ->assertSet('entries', [
            $asha->id => [$theory->id => '70'],
            $dev->id => [$theory->id => '40'],
            'not-a-ulid' => [$theory->id => '40'],
        ])
        ->set("entries.{$bharat->id}.{$englishTotal->id}", '50')
        ->call('save')
        ->assertHasErrors(['version']);

    expect(savedMarksEntryCells())->toBe([]);

    $page->assertSet("entries.{$asha->id}.{$theory->id}", '70')
        ->assertSet("entries.{$dev->id}", null)
        ->call('save')
        ->assertHasNoErrors();

    expect(savedMarksEntryCells())->toEqual([
        "{$asha->id}:{$theory->id}" => '70.00',
    ]);
});
