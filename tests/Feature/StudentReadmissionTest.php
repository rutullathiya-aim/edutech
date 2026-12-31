<?php

use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Fees\SaveFeeStructure;
use App\Actions\Students\MarkStudentLeft;
use App\Actions\Students\ReadmitStudent;
use App\Enums\EnrollmentStatus;
use App\Enums\FeeHeadAppliesTo;
use App\Enums\FeeSyncOutcome;
use App\Enums\LeavingReason;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Enums\StudentStatus;
use App\Livewire\Students\ReadmitCard;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

/**
 * Create an active member of the school with the given role, with the school as the current tenant.
 */
function createReadmissionMember(School $school, SchoolRole $role): User
{
    $user = User::factory()->create();
    Membership::factory()->active()->for($user)->for($school)->create(['status' => MembershipStatus::Active]);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');

    return $user;
}

/**
 * Build a school with a 2025-26 year (closed once a former student is added) and an open, current 2026-27 year billing ₹10,000 tuition each quarter for Class 5.
 *
 * @return array{school: School, admin: User, pastYear: AcademicYear, pastSection: Section, year: AcademicYear, schoolClass: SchoolClass, section: Section}
 */
function createReadmissionFixture(): array
{
    $school = School::factory()->active()->create();
    $admin = createReadmissionMember($school, SchoolRole::Admin);

    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 5']);
    $pastYear = AcademicYear::factory()->for($school)->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);
    $pastSection = Section::factory()->for($school)->for($pastYear)->for($schoolClass)->create(['name' => 'A']);
    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);

    $tuition = FeeHead::factory()->for($school)->create([
        'name' => 'Tuition Fee',
        'code' => 'TUI',
        'applies_to' => FeeHeadAppliesTo::All,
        'is_optional' => false,
    ]);
    $lines = [];

    foreach (['2026-04-10', '2026-07-10', '2026-10-10', '2027-01-10'] as $index => $dueDate) {
        $installment = FeeInstallment::factory()->for($school)->for($year)->create([
            'name' => 'Q'.($index + 1),
            'due_date' => $dueDate,
            'sort_order' => $index + 1,
        ]);
        $lines[] = ['fee_head_id' => $tuition->id, 'fee_installment_id' => $installment->id, 'amount_paise' => 1_000_000];
    }

    app(SaveFeeStructure::class)->handle($admin, $year, $schoolClass, $lines);

    return compact('school', 'admin', 'pastYear', 'pastSection', 'year', 'schoolClass', 'section');
}

/**
 * Create a student who left the school during 2025-26, then close that year.
 *
 * @param  array{school: School, pastYear: AcademicYear, pastSection: Section}  $fixture
 */
function createFormerStudent(array $fixture, string $leftOn = '2025-12-15'): Student
{
    $student = Student::factory()->for($fixture['school'])->create([
        'admission_no' => 'SPS-0420',
        'admission_date' => '2025-04-05',
        'status' => StudentStatus::Left,
    ]);
    Enrollment::factory()->for($fixture['school'])->for($student)->forSection($fixture['pastSection'])->create([
        'enrolled_on' => '2025-04-05',
        'left_on' => $leftOn,
        'status' => EnrollmentStatus::Left,
        'leaving_reason' => LeavingReason::Relocation,
    ]);

    $fixture['pastYear']->forceFill(['closed_at' => now()])->save();

    return $student;
}

test('reinstating a student who left during an open year reopens that enrollment and restores the charges cancelled at leaving', function () {
    $fx = createReadmissionFixture();
    $student = Student::factory()->for($fx['school'])->create(['admission_date' => '2025-04-05']);
    $enrollment = Enrollment::factory()->for($fx['school'])->for($student)->forSection($fx['section'])->create(['enrolled_on' => '2026-04-01']);
    app(GenerateFeeCharges::class)->handle($fx['admin'], $fx['year']);
    app(MarkStudentLeft::class)->handle($fx['admin'], $enrollment, '2026-08-15', reason: LeavingReason::Relocation);

    $activeCharges = static fn (): int => FeeCharge::query()->where('enrollment_id', $enrollment->id)->notCancelled()->count();

    expect($activeCharges())->toBe(2);

    $result = app(ReadmitStudent::class)->reinstate($fx['admin'], $enrollment->fresh());

    $reopened = $enrollment->fresh();
    $log = Activity::query()->where('event', 'student_readmitted')->sole();

    expect($result->reinstated)->toBeTrue()
        ->and($result->feeSync->outcome)->toBe(FeeSyncOutcome::Synced)
        ->and($reopened?->status)->toBe(EnrollmentStatus::Active)
        ->and($reopened?->left_on)->toBeNull()
        ->and($reopened?->leaving_reason)->toBeNull()
        ->and($student->fresh()?->status)->toBe(StudentStatus::Active)
        ->and($activeCharges())->toBe(4)
        ->and($log->getProperty('mode'))->toBe('reinstated')
        ->and($log->getProperty('previous_left_on'))->toBe('2026-08-15')
        ->and($log->getProperty('previous_leaving_reason'))->toBe(LeavingReason::Relocation->value);
});

test('reinstating is refused in a closed year or for an enrollment that is not marked left', function () {
    $fx = createReadmissionFixture();
    $former = createFormerStudent($fx);
    $closedYearEnrollment = Enrollment::query()->where('student_id', $former->id)->sole();

    $active = Student::factory()->for($fx['school'])->create();
    $activeEnrollment = Enrollment::factory()->for($fx['school'])->for($active)->forSection($fx['section'])->create(['enrolled_on' => '2026-04-01']);

    expect(fn () => app(ReadmitStudent::class)->reinstate($fx['admin'], $closedYearEnrollment))
        ->toThrow(ValidationException::class, 'Cannot reinstate a student in a closed academic year.')
        ->and(fn () => app(ReadmitStudent::class)->reinstate($fx['admin'], $activeEnrollment))
        ->toThrow(ValidationException::class, 'This enrollment is not marked as left.');

    expect($closedYearEnrollment->fresh()?->status)->toBe(EnrollmentStatus::Left)
        ->and($former->fresh()?->status)->toBe(StudentStatus::Left);
});

test('re-admitting a former student into a later year opens a new enrollment under the same admission number and bills it', function () {
    $fx = createReadmissionFixture();
    $student = createFormerStudent($fx);

    $result = app(ReadmitStudent::class)->handle($fx['admin'], $student, [
        'academic_year_id' => $fx['year']->id,
        'class_id' => $fx['schoolClass']->id,
        'section_id' => $fx['section']->id,
        'roll_number' => '12',
        'enrolled_on' => '2026-06-01',
    ]);

    $log = Activity::query()->where('event', 'student_readmitted')->sole();

    expect($result->reinstated)->toBeFalse()
        ->and($result->enrollment->academic_year_id)->toBe($fx['year']->id)
        ->and($result->enrollment->status)->toBe(EnrollmentStatus::Active)
        ->and($result->enrollment->roll_number)->toBe(12)
        ->and($result->enrollment->is_new_admission)->toBeTrue()
        ->and($result->feeSync->outcome)->toBe(FeeSyncOutcome::Synced)
        ->and(FeeCharge::query()->where('enrollment_id', $result->enrollment->id)->notCancelled()->count())->toBe(4)
        ->and($student->fresh()?->status)->toBe(StudentStatus::Active)
        ->and($student->fresh()?->admission_no)->toBe('SPS-0420')
        ->and(Enrollment::query()->where('student_id', $student->id)->count())->toBe(2)
        ->and($log->getProperty('mode'))->toBe('new_enrollment');
});

test('re-admission refuses a student who is still enrolled, a year they already have an enrollment in, and a re-joining date before they left', function () {
    $fx = createReadmissionFixture();
    $placement = [
        'academic_year_id' => $fx['year']->id,
        'class_id' => $fx['schoolClass']->id,
        'section_id' => $fx['section']->id,
        'enrolled_on' => '2026-06-01',
    ];

    $enrolled = Student::factory()->for($fx['school'])->create();
    Enrollment::factory()->for($fx['school'])->for($enrolled)->forSection($fx['section'])->create(['enrolled_on' => '2026-04-01']);

    $leftThisYear = Student::factory()->for($fx['school'])->create(['status' => StudentStatus::Left]);
    Enrollment::factory()->for($fx['school'])->for($leftThisYear)->forSection($fx['section'])->create([
        'enrolled_on' => '2026-04-01',
        'left_on' => '2026-05-01',
        'status' => EnrollmentStatus::Left,
    ]);

    // Admitted for next year and withdrawn: re-admitting into this earlier year would backdate the record.
    $nextYear = AcademicYear::factory()->for($fx['school'])->create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);
    $nextYearSection = Section::factory()->for($fx['school'])->for($nextYear)->for($fx['schoolClass'])->create(['name' => 'A']);
    $withdrawnFromNextYear = Student::factory()->for($fx['school'])->create(['status' => StudentStatus::Left]);
    Enrollment::factory()->for($fx['school'])->for($withdrawnFromNextYear)->forSection($nextYearSection)->create([
        'enrolled_on' => '2027-04-01',
        'left_on' => '2027-04-05',
        'status' => EnrollmentStatus::Left,
    ]);

    $errorsFor = static function (Student $student) use ($fx, $placement): array {
        try {
            app(ReadmitStudent::class)->handle($fx['admin'], $student, $placement);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        return [];
    };

    expect($errorsFor($enrolled)['student'][0] ?? '')->toBe('This student is still enrolled, so there is nothing to re-admit.')
        ->and($errorsFor($leftThisYear)['academic_year_id'][0] ?? '')->toBe('The student already has an enrollment in this academic year. Reinstate it instead.')
        ->and($errorsFor($withdrawnFromNextYear)['enrolled_on'][0] ?? '')->toBe('The re-joining date must be after the student left on 05/04/2027.')
        ->and(Enrollment::query()->count())->toBe(3);
});

test('readmit card reinstates a student who left this year and re-admits a former student into a later year', function () {
    $fx = createReadmissionFixture();
    $editUrl = static fn (Student $student): string => route('students.edit', ['school' => $fx['school']->id, 'student' => $student->id]);

    $leftThisYear = Student::factory()->for($fx['school'])->create(['status' => StudentStatus::Left]);
    $leftEnrollment = Enrollment::factory()->for($fx['school'])->for($leftThisYear)->forSection($fx['section'])->create([
        'enrolled_on' => '2026-04-01',
        'left_on' => '2026-05-01',
        'status' => EnrollmentStatus::Left,
    ]);

    Livewire::actingAs($fx['admin'])
        ->test(ReadmitCard::class, ['studentId' => $leftThisYear->id])
        ->assertSee('data-test="reinstate-callout"', false)
        ->call('reinstate')
        ->assertRedirect($editUrl($leftThisYear));

    expect($leftEnrollment->fresh()?->status)->toBe(EnrollmentStatus::Active);

    $former = createFormerStudent($fx);

    Livewire::actingAs($fx['admin'])
        ->test(ReadmitCard::class, ['studentId' => $former->id])
        ->assertDontSee('data-test="reinstate-callout"', false)
        ->assertSet('academic_year_id', $fx['year']->id)
        ->set('class_id', $fx['schoolClass']->id)
        ->set('section_id', $fx['section']->id)
        ->set('enrolled_on', '2026-06-01')
        ->call('readmit')
        ->assertHasNoErrors()
        ->assertRedirect($editUrl($former));

    expect(Enrollment::query()->where('student_id', $former->id)->where('academic_year_id', $fx['year']->id)->exists())->toBeTrue();
});

test('staff who cannot edit students cannot re-admit or reinstate them', function () {
    $fx = createReadmissionFixture();
    $teacher = createReadmissionMember($fx['school'], SchoolRole::Teacher);
    $former = createFormerStudent($fx);

    expect(fn () => app(ReadmitStudent::class)->handle($teacher, $former, [
        'academic_year_id' => $fx['year']->id,
        'class_id' => $fx['schoolClass']->id,
        'section_id' => $fx['section']->id,
        'enrolled_on' => '2026-06-01',
    ]))->toThrow(AuthorizationException::class);

    Livewire::actingAs($teacher)
        ->test(ReadmitCard::class, ['studentId' => $former->id])
        ->assertForbidden();

    expect(Enrollment::query()->where('student_id', $former->id)->count())->toBe(1);
});
