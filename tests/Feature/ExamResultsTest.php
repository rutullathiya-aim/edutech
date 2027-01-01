<?php

use App\Actions\Exams\Data\StudentResult;
use App\Actions\Exams\ExportExamResults;
use App\Actions\Exams\LockExam;
use App\Actions\Exams\ResolveSectionResults;
use App\Actions\Exams\SaveExamMarks;
use App\Actions\Exams\UnlockExam;
use App\Enums\EnrollmentStatus;
use App\Enums\ExamResultStatus;
use App\Enums\SchoolRole;
use App\Livewire\Exams\MarksEntry;
use App\Livewire\Exams\Results;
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
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Support\Spreadsheet;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\RateLimiter;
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
function createResultsMember(School $school, SchoolRole $role): User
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
function actInSchoolForResults(User $user, School $school): void
{
    test()->actingAs($user);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
}

/**
 * Enroll a new student in the section with the given name and roll number.
 */
function enrollResultsStudent(Section $section, string $name, int $rollNumber): Enrollment
{
    $student = Student::factory()->create(['school_id' => $section->school_id, 'name' => $name]);

    return Enrollment::factory()->forSection($section)->create(['student_id' => $student->id, 'roll_number' => $rollNumber]);
}

/**
 * Save one student's marks, AB, or EX in the given paper parts.
 *
 * @param  list<array{0: ExamPaperComponent, 1: string}>  $cells
 */
function recordResultsMarks(Enrollment $enrollment, array $cells): void
{
    foreach ($cells as [$component, $cell]) {
        $mark = ExamMark::factory()->forComponentAndEnrollment($component, $enrollment);

        match ($cell) {
            'AB' => $mark->absent()->create(),
            'EX' => $mark->exempt()->create(),
            default => $mark->create(['marks' => $cell]),
        };
    }
}

/**
 * Read the first worksheet of an XLSX file into rows of plain values, filling skipped cells with '', dropping the
 * empty cells the reader pads each row with, and skipping empty rows.
 *
 * @return list<list<mixed>>
 */
function readResultsXlsxRows(string $filePath): array
{
    $reader = Spreadsheet::openXlsxReader($filePath);
    $rows = [];

    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $values = [];

                foreach ($row->cells as $index => $cell) {
                    $values[$index] = $cell->getValue();
                }

                if ($values === []) {
                    continue;
                }

                $values = array_values(array_replace(array_fill(0, max(array_keys($values)) + 1, ''), $values));

                while ($values !== [] && end($values) === '') {
                    array_pop($values);
                }

                if ($values !== []) {
                    $rows[] = $values;
                }
            }

            break;
        }
    } finally {
        $reader->close();
    }

    return $rows;
}

/**
 * Build a school whose Half-Yearly exam covers Class 5 on the CBSE scale: Mathematics in Theory 80 and Internal 20, and
 * English out of 100, both with pass marks 33.
 *
 * Section A's students cover every kind of result, including Farhan, who left after his marks were entered, and Gita,
 * who left before. Section B's only student has no marks yet.
 *
 * @return array{school: School, owner: User, classTeacher: User, otherTeacher: User, year: AcademicYear, exam: Exam, sectionA: Section, sectionB: Section, maths: ExamPaper, english: ExamPaper, theory: ExamPaperComponent, internal: ExamPaperComponent, englishTotal: ExamPaperComponent, esha: Enrollment}
 */
function resultsSchool(string $schoolName = 'Sunrise School'): array
{
    $school = School::factory()->active()->create(['name' => $schoolName]);
    $owner = createResultsMember($school, SchoolRole::Owner);
    $classTeacher = createResultsMember($school, SchoolRole::Teacher);
    $otherTeacher = createResultsMember($school, SchoolRole::Teacher);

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
    $english = ExamPaper::factory()->forExamClass($examClass)->withTotal(100)->create(['subject_id' => $englishSubject->id, 'pass_marks' => 33]);
    [$theory, $internal] = $maths->components()->get()->all();
    $englishTotal = $english->components()->firstOrFail();

    $asha = enrollResultsStudent($sectionA, 'Asha Rao', 1);
    $bharat = enrollResultsStudent($sectionA, 'Bharat Shah', 2);
    $chitra = enrollResultsStudent($sectionA, 'Chitra Iyer', 3);
    $dev = enrollResultsStudent($sectionA, 'Dev Patel', 4);
    $esha = enrollResultsStudent($sectionA, 'Esha Khan', 5);
    $farhan = enrollResultsStudent($sectionA, 'Farhan Ali', 6);
    $gita = enrollResultsStudent($sectionA, 'Gita Sen', 7);
    enrollResultsStudent($sectionB, 'Kabir Das', 1);

    recordResultsMarks($asha, [[$theory, '70'], [$internal, '18'], [$englishTotal, '92']]);
    recordResultsMarks($bharat, [[$theory, '20'], [$internal, '5'], [$englishTotal, '60']]);
    recordResultsMarks($chitra, [[$theory, 'AB'], [$internal, 'AB'], [$englishTotal, '75']]);
    recordResultsMarks($dev, [[$theory, '30'], [$internal, 'EX'], [$englishTotal, 'EX']]);
    recordResultsMarks($esha, [[$theory, '40'], [$internal, '10']]);
    recordResultsMarks($farhan, [[$theory, '60'], [$internal, '15'], [$englishTotal, '80']]);

    $farhan->forceFill(['status' => EnrollmentStatus::Left, 'left_on' => '2026-10-15'])->save();
    $gita->forceFill(['status' => EnrollmentStatus::Left, 'left_on' => '2026-10-15'])->save();
    CurrentSchool::forget();

    return compact('school', 'owner', 'classTeacher', 'otherTeacher', 'year', 'exam', 'sectionA', 'sectionB', 'maths', 'english', 'theory', 'internal', 'englishTotal', 'esha');
}

test('results add up and grade each paper, then decide pass, fail, or incomplete for every student on the sheet', function () {
    $setup = resultsSchool();
    ['maths' => $maths, 'english' => $english] = $setup;

    actInSchoolForResults($setup['owner'], $setup['school']);
    $results = app(ResolveSectionResults::class)->handle($setup['exam'], $setup['sectionA']);

    $rows = $results->students->map(fn (StudentResult $student): array => [
        $student->studentName,
        $student->papers[$english->id]->display(),
        $student->papers[$maths->id]->display(),
        $student->papers[$maths->id]->grade,
        $student->totalObtained,
        $student->totalMaxMarks,
        $student->percent,
        $student->grade,
        $student->status,
    ])->all();

    // Bharat is below the Mathematics pass marks, and Chitra was absent from it. Dev is exempt from English and from
    // the Mathematics internal, so his 30 out of 80 clears the pass marks scaled to the parts he wrote (26.4).
    expect($results->papers->map(fn (ExamPaper $paper): string => $paper->subject->name)->all())->toBe(['English', 'Mathematics'])
        ->and($rows)->toBe([
            ['Asha Rao', '92', '88', 'A2', '180', 200, '90', 'A2', ExamResultStatus::Pass],
            ['Bharat Shah', '60', '25', 'E', '85', 200, '42.5', 'C2', ExamResultStatus::Fail],
            ['Chitra Iyer', '75', 'AB', 'E', '75', 200, '37.5', 'D', ExamResultStatus::Fail],
            ['Dev Patel', 'EX', '30', 'D', '30', 80, '37.5', 'D', ExamResultStatus::Pass],
            ['Esha Khan', '', '50', 'C2', null, null, null, null, ExamResultStatus::Incomplete],
            ['Farhan Ali', '80', '75', 'B1', '155', 200, '77.5', 'B1', ExamResultStatus::Pass],
        ])
        ->and($results->students->last()?->hasLeft)->toBeTrue()
        ->and($results->countWithStatus(ExamResultStatus::Pass))->toBe(3)
        ->and($results->countWithStatus(ExamResultStatus::Fail))->toBe(2)
        ->and($results->countWithStatus(ExamResultStatus::Incomplete))->toBe(1);
});

test('a paper is failed below the pass marks of one of its parts, even when its total clears the paper pass marks', function () {
    $setup = resultsSchool();
    ['maths' => $maths, 'theory' => $theory, 'internal' => $internal, 'englishTotal' => $englishTotal] = $setup;

    actInSchoolForResults($setup['owner'], $setup['school']);
    $theory->forceFill(['pass_marks' => 27])->save();
    $internal->forceFill(['pass_marks' => 7])->save();
    $hari = enrollResultsStudent($setup['sectionA'], 'Hari Nair', 8);
    recordResultsMarks($hari, [[$theory, '26'], [$internal, '20'], [$englishTotal, '50']]);

    $results = app(ResolveSectionResults::class)->handle($setup['exam'], $setup['sectionA']);
    $byName = $results->students->keyBy(fn (StudentResult $student): string => $student->studentName);

    // Hari's 46 out of 100 clears the paper's 33, but his 26 in Theory is below its own 27. Dev is exempt from the
    // internal, so its pass marks do not apply to him.
    expect($byName['Hari Nair']->papers[$maths->id]->isBelowPassMarks)->toBeTrue()
        ->and($byName['Hari Nair']->status)->toBe(ExamResultStatus::Fail)
        ->and($byName['Asha Rao']->status)->toBe(ExamResultStatus::Pass)
        ->and($byName['Dev Patel']->status)->toBe(ExamResultStatus::Pass);
});

test('the results page is shown to managers and the section\'s class teacher, and is a 404 for other teachers and sections', function () {
    $setup = resultsSchool();
    $resultsUrl = fn (Section $section): string => route('exams.results', [
        'school' => $setup['school']->id,
        'exam' => $setup['exam']->id,
        'section' => $section->id,
    ]);
    $accountant = createResultsMember($setup['school'], SchoolRole::Accountant);

    $this->actingAs($setup['owner'])
        ->get($resultsUrl($setup['sectionA']))
        ->assertOk()
        ->assertSee('Results · Class 5 – A')
        ->assertSee('These results are provisional')
        ->assertSeeInOrder(['Asha Rao', 'Bharat Shah', 'Chitra Iyer', 'Dev Patel', 'Esha Khan', 'Farhan Ali'])
        ->assertDontSee('Gita Sen');

    $this->actingAs($setup['classTeacher'])->get($resultsUrl($setup['sectionA']))->assertOk();
    $this->actingAs($setup['classTeacher'])->get($resultsUrl($setup['sectionB']))->assertNotFound();
    $this->actingAs($setup['otherTeacher'])->get($resultsUrl($setup['sectionA']))->assertNotFound();
    $this->actingAs($accountant)->get($resultsUrl($setup['sectionA']))->assertForbidden();
});

test('results of another school\'s exam, or of a class the exam does not cover, are not found', function () {
    $setup = resultsSchool();
    $otherSchool = resultsSchool('Other School');

    CurrentSchool::set($setup['school']);
    $class6 = SchoolClass::factory()->for($setup['school'])->create(['name' => 'Class 6', 'sort_order' => 6]);
    $section6 = Section::factory()->for($setup['school'])->for($setup['year'])->for($class6)->create(['name' => 'A']);
    CurrentSchool::forget();

    $this->actingAs($setup['owner'])
        ->get(route('exams.results', ['school' => $setup['school']->id, 'exam' => $otherSchool['exam']->id, 'section' => $otherSchool['sectionA']->id]))
        ->assertNotFound();

    $this->actingAs($setup['owner'])
        ->get(route('exams.results', ['school' => $setup['school']->id, 'exam' => $setup['exam']->id, 'section' => $section6->id]))
        ->assertNotFound();
});

test('the results download lists each part, paper total, and grade, escapes typed names, and is rate limited', function () {
    $setup = resultsSchool('=Sunrise School');
    $rateKey = ExportExamResults::rateLimitKey($setup['school']->id, $setup['owner']->id);
    RateLimiter::clear($rateKey);

    actInSchoolForResults($setup['owner'], $setup['school']);
    $path = app(ExportExamResults::class)->buildTempFile($setup['owner'], $setup['exam'], $setup['sectionA']);
    $rows = readResultsXlsxRows($path);
    @unlink($path);

    expect(array_slice($rows, 0, 9))->toEqual([
        ["'=Sunrise School — Half-Yearly — Class 5 – A"],
        ['2026-27 · Grades: CBSE · Provisional: marks can still change until the exam is locked'],
        ['Roll No', 'Student Name', 'English (100)', 'English Grade', 'Mathematics Theory (80)', 'Mathematics Internal (20)', 'Mathematics Total (100)', 'Mathematics Grade', 'Total', 'Out Of', 'Percentage', 'Grade', 'Result'],
        [1, 'Asha Rao', 92, 'A1', 70, 18, 88, 'A2', 180, 200, 90, 'A2', 'Pass'],
        [2, 'Bharat Shah', 60, 'C1', 20, 5, 25, 'E', 85, 200, 42.5, 'C2', 'Fail'],
        [3, 'Chitra Iyer', 75, 'B1', 'AB', 'AB', 'AB', 'E', 75, 200, 37.5, 'D', 'Fail'],
        [4, 'Dev Patel', 'EX', '', 30, 'EX', 30, 'D', 30, 80, 37.5, 'D', 'Pass'],
        [5, 'Esha Khan', '', '', 40, 10, 50, 'C2', '', '', '', '', 'Incomplete'],
        [6, 'Farhan Ali (Left)', 80, 'B1', 60, 15, 75, 'B1', 155, 200, 77.5, 'B1', 'Pass'],
    ])->and(array_slice($rows, 9, 3))->toEqual([
        ['', 'Pass', 3],
        ['', 'Fail', 2],
        ['', 'Incomplete', 1],
    ]);

    for ($attempt = 1; $attempt < ExportExamResults::HOURLY_LIMIT; $attempt++) {
        RateLimiter::hit($rateKey, 3600);
    }

    expect(fn () => app(ExportExamResults::class)->buildTempFile($setup['owner'], $setup['exam'], $setup['sectionA']))
        ->toThrow(ValidationException::class, 'Too many results downloads.');

    RateLimiter::clear($rateKey);
});

test('the class teacher downloads the results from the results page, which shows them as final once the exam is locked', function () {
    $setup = resultsSchool();
    RateLimiter::clear(ExportExamResults::rateLimitKey($setup['school']->id, $setup['classTeacher']->id));
    $setup['exam']->forceFill(['locked_at' => now(), 'locked_by' => $setup['owner']->id])->save();

    actInSchoolForResults($setup['classTeacher'], $setup['school']);

    Livewire::test(Results::class, ['exam' => $setup['exam']->id, 'section' => $setup['sectionA']->id])
        ->assertSeeHtml('data-test="results-final-badge"')
        ->assertDontSeeHtml('data-test="results-provisional-notice"')
        ->assertSee('Locked by '.$setup['owner']->name)
        ->call('export')
        ->assertFileDownloaded('sunrise-school-half-yearly-results-class-5-a.xlsx');
});

test('a manager locks an exam so its marks are final, and unlocking lets them change again, each logged', function () {
    $setup = resultsSchool();
    $entries = [$setup['esha']->id => [$setup['englishTotal']->id => '66']];

    actInSchoolForResults($setup['owner'], $setup['school']);
    $lockedExam = app(LockExam::class)->handle($setup['owner'], $setup['exam'], $setup['exam']->versionToken());

    expect($lockedExam->locked_by)->toBe($setup['owner']->id)
        ->and($lockedExam->locked_at)->not->toBeNull();

    actInSchoolForResults($setup['classTeacher'], $setup['school']);
    expect(fn () => app(SaveExamMarks::class)->handle($setup['classTeacher'], $lockedExam, $setup['sectionA'], $setup['english'], $entries, []))
        ->toThrow(ValidationException::class, 'This exam is locked, so its marks cannot change.');

    actInSchoolForResults($setup['owner'], $setup['school']);
    $unlockedExam = app(UnlockExam::class)->handle($setup['owner'], $lockedExam, $lockedExam->versionToken());

    actInSchoolForResults($setup['classTeacher'], $setup['school']);
    expect($unlockedExam->isLocked())->toBeFalse()
        ->and(app(SaveExamMarks::class)->handle($setup['classTeacher'], $unlockedExam, $setup['sectionA'], $setup['english'], $entries, []))->toBe(1);

    $lockLogs = Activity::query()->whereIn('event', ['exam_locked', 'exam_unlocked'])->orderBy('id')->get();

    expect($lockLogs->pluck('event')->all())->toBe(['exam_locked', 'exam_unlocked'])
        ->and($lockLogs->pluck('causer_id')->unique()->all())->toBe([$setup['owner']->id])
        ->and($lockLogs->pluck('subject_id')->unique()->all())->toBe([$setup['exam']->id])
        ->and($lockLogs->last()?->properties->get('locked_by'))->toBe($setup['owner']->id);
});

test('only managers lock an exam, never from a stale page, for another school, or in a closed academic year', function () {
    $setup = resultsSchool();
    $exam = $setup['exam'];

    $otherSchool = School::factory()->active()->create();
    $otherYear = AcademicYear::factory()->for($otherSchool)->current()->create(['name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31']);
    $otherExam = Exam::factory()->forYear($otherYear)->create();

    actInSchoolForResults($setup['classTeacher'], $setup['school']);
    expect(fn () => app(LockExam::class)->handle($setup['classTeacher'], $exam, $exam->versionToken()))
        ->toThrow(AuthorizationException::class);

    actInSchoolForResults($setup['owner'], $setup['school']);
    expect(fn () => app(LockExam::class)->handle($setup['owner'], $exam, 'stale-version'))
        ->toThrow(ValidationException::class, 'This exam was changed in another session. Reload it and try again.')
        ->and(fn () => app(LockExam::class)->handle($setup['owner'], $otherExam, $otherExam->versionToken()))
        ->toThrow(ModelNotFoundException::class);

    $setup['year']->forceFill(['is_current' => false, 'closed_at' => now()])->save();

    expect(fn () => app(LockExam::class)->handle($setup['owner'], $exam, $exam->versionToken()))
        ->toThrow(ValidationException::class, 'Exams in a closed academic year cannot be changed.')
        ->and($exam->fresh()?->isLocked())->toBeFalse();
});

test('on the exam page a manager locks the marks after a warning that some are missing, then unlocks them', function () {
    $setup = resultsSchool();

    actInSchoolForResults($setup['owner'], $setup['school']);

    $page = Livewire::test(Show::class, ['exam' => $setup['exam']->id])
        ->call('confirmLockExam')
        ->assertSet('showLockExamModal', true)
        ->assertSeeHtml('data-test="lock-exam-missing-marks"')
        ->call('lockExam')
        ->assertSet('showLockExamModal', false)
        ->assertSeeHtml('data-test="unlock-exam-button"')
        ->assertDontSeeHtml('data-test="lock-exam-button"')
        ->assertSee('Locked by '.$setup['owner']->name);

    expect($setup['exam']->fresh()?->isLocked())->toBeTrue();

    $page->call('confirmUnlockExam')
        ->assertSet('showUnlockExamModal', true)
        ->call('unlockExam')
        ->assertSet('showUnlockExamModal', false)
        ->assertSeeHtml('data-test="lock-exam-button"');

    expect($setup['exam']->fresh()?->isLocked())->toBeFalse();
});

test('results are linked from the exam page for each section, and from my marks entry for the class teacher only', function () {
    $setup = resultsSchool();
    $resultsUrl = fn (Section $section): string => route('exams.results', [
        'school' => $setup['school']->id,
        'exam' => $setup['exam']->id,
        'section' => $section->id,
    ]);

    $this->actingAs($setup['owner'])
        ->get(route('exams.show', ['school' => $setup['school']->id, 'exam' => $setup['exam']->id]))
        ->assertOk()
        ->assertSee($resultsUrl($setup['sectionA']), false)
        ->assertSee($resultsUrl($setup['sectionB']), false);

    actInSchoolForResults($setup['classTeacher'], $setup['school']);
    Livewire::test(MarksEntry::class)
        ->assertSeeHtml("data-test=\"marks-entry-results-{$setup['exam']->id}-{$setup['sectionA']->id}\"");

    actInSchoolForResults($setup['otherTeacher'], $setup['school']);
    Livewire::test(MarksEntry::class)
        ->assertDontSeeHtml('data-test="marks-entry-results-');
});
