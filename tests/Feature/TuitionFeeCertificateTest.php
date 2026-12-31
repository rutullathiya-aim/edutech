<?php

use App\Actions\Fees\CollectFeePayment;
use App\Actions\Fees\RecordFeeRefund;
use App\Actions\Fees\Reports\GetTuitionFeeCertificate;
use App\Enums\FeeChargeKind;
use App\Enums\FeeHeadCategory;
use App\Enums\GuardianRelationship;
use App\Enums\PaymentMode;
use App\Enums\SchoolRole;
use App\Livewire\Students\Show\Fees as StudentShowFees;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\Guardian;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

/**
 * Create a user with an active membership and role, leaving the school's tenant and permission context entered.
 */
function createTuitionCertificateMember(School $school, SchoolRole $role): User
{
    $user = User::factory()->create();
    Membership::factory()->active()->for($user)->for($school)->create();

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');

    return $user;
}

/**
 * Add a charge without an instalment to the enrollment.
 */
function addTuitionCertificateCharge(Enrollment $enrollment, FeeHead $feeHead, int $amountPaise, string $dueDate): FeeCharge
{
    return FeeCharge::factory()->create([
        'school_id' => $enrollment->school_id,
        'academic_year_id' => $enrollment->academic_year_id,
        'enrollment_id' => $enrollment->id,
        'fee_head_id' => $feeHead->id,
        'fee_installment_id' => null,
        'kind' => FeeChargeKind::Manual,
        'amount_paise' => $amountPaise,
        'due_date' => $dueDate,
    ]);
}

/**
 * Collect a cash payment dated on the given day, with the clock set to that day.
 */
function collectTuitionCertificatePayment(User $actor, Enrollment $enrollment, int $amountPaise, string $paidOn): void
{
    CarbonImmutable::setTestNow("{$paidOn} 10:00:00");
    app(CollectFeePayment::class)->handle($actor, $enrollment, $amountPaise, PaymentMode::Cash, $paidOn, strtolower((string) Str::ulid()));
}

/**
 * Build a school where Asha paid tuition across two financial years, with transport and development fees beside it.
 *
 * FY 2025-26: ₹4,000 of 2025-26 tuition on 20/03/2026. FY 2026-27: the remaining ₹2,000 of 2025-26 tuition on 05/04/2026,
 * ₹10,000 of 2026-27 tuition on 15/04/2026, less ₹1,000 tuition refunded on 01/06/2026.
 *
 * @return array{school: School, admin: User, accountant: User, teacher: User, student: Student}
 */
function tuitionCertificateSchool(): array
{
    CarbonImmutable::setTestNow('2026-03-20 10:00:00');
    $school = School::factory()->active()->create(['name' => 'Green Valley School']);
    $teacher = createTuitionCertificateMember($school, SchoolRole::Teacher);
    $accountant = createTuitionCertificateMember($school, SchoolRole::Accountant);
    $admin = createTuitionCertificateMember($school, SchoolRole::Admin);

    $previousYear = AcademicYear::factory()->for($school)->create(['name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31']);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31']);
    $oldSection = Section::factory()->for($school)->for($previousYear)->for(SchoolClass::factory()->for($school)->create(['name' => 'Class 4', 'sort_order' => 4]))->create(['name' => 'A']);
    $section = Section::factory()->for($school)->for($year)->for(SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]))->create(['name' => 'A']);
    $tuition = FeeHead::factory()->for($school)->create(['name' => 'Tuition fee', 'code' => 'TUI', 'category' => FeeHeadCategory::Tuition, 'sort_order' => 1]);
    $transport = FeeHead::factory()->for($school)->create(['name' => 'Transport fee', 'code' => 'TRN', 'category' => FeeHeadCategory::Transport, 'sort_order' => 2]);
    $development = FeeHead::factory()->for($school)->create(['name' => 'Development fee', 'code' => 'DEV', 'category' => FeeHeadCategory::Annual, 'sort_order' => 3]);

    $student = Student::factory()->for($school)->create(['name' => 'Asha Rao', 'admission_no' => 'ADM-701']);
    $guardian = Guardian::factory()->for($school)->create(['name' => 'Suresh Rao']);
    StudentGuardian::factory()->for($school)->for($student)->for($guardian)->create(['is_primary' => true, 'relationship' => GuardianRelationship::Father]);
    $oldEnrollment = Enrollment::factory()->forSection($oldSection)->create(['student_id' => $student->id, 'roll_number' => 1]);
    $enrollment = Enrollment::factory()->forSection($section)->create(['student_id' => $student->id, 'roll_number' => 1]);

    addTuitionCertificateCharge($oldEnrollment, $tuition, 600_000, '2025-04-10');
    addTuitionCertificateCharge($oldEnrollment, $transport, 100_000, '2025-04-10');
    $currentTuition = addTuitionCertificateCharge($enrollment, $tuition, 1_000_000, '2026-04-10');
    addTuitionCertificateCharge($enrollment, $development, 300_000, '2026-04-10');

    collectTuitionCertificatePayment($accountant, $oldEnrollment, 400_000, '2026-03-20');
    collectTuitionCertificatePayment($accountant, $oldEnrollment, 300_000, '2026-04-05');
    collectTuitionCertificatePayment($accountant, $enrollment, 1_300_000, '2026-04-15');
    CarbonImmutable::setTestNow('2026-06-01 10:00:00');
    app(RecordFeeRefund::class)->handle($admin, $enrollment, [['fee_charge_id' => $currentTuition->id, 'amount_paise' => 100_000]], PaymentMode::Cash, '2026-06-01', strtolower((string) Str::ulid()), null, 'Paid twice for April');
    CarbonImmutable::setTestNow('2026-06-15 10:00:00');

    return compact('school', 'admin', 'accountant', 'teacher', 'student');
}

test('the certificate counts tuition only, by receipt date within the April to March year, across enrollments and less refunds', function () {
    $setup = tuitionCertificateSchool();
    ['accountant' => $accountant, 'student' => $student] = $setup;

    $current = app(GetTuitionFeeCertificate::class)->handle($accountant, $student, 2026);
    $previous = app(GetTuitionFeeCertificate::class)->handle($accountant, $student, 2025);

    expect($current)->toMatchArray([
        'financial_year_label' => '2026-27',
        'period_start' => '2026-04-01',
        'period_end' => '2027-03-31',
        'guardian_name' => 'Suresh Rao',
        'classes' => ['Class 4 - A (2025-26)', 'Class 5 - A (2026-27)'],
        'total_paid_paise' => 1_200_000,
        'total_refunded_paise' => 100_000,
        'net_paise' => 1_100_000,
    ])
        ->and(array_column($current['receipts'], 'tuition_paise'))->toBe([200_000, 1_000_000])
        ->and(array_column($current['receipts'], 'paid_on'))->toBe(['2026-04-05', '2026-04-15'])
        ->and($previous)->toMatchArray(['classes' => ['Class 4 - A (2025-26)'], 'net_paise' => 400_000])
        ->and(GetTuitionFeeCertificate::financialYearsWithTuition($setup['school']->id, $student->id))->toBe([2026, 2025]);
});

test('fee staff print the certificate from the student fees tab, and others or other schools cannot', function () {
    $setup = tuitionCertificateSchool();
    ['school' => $school, 'accountant' => $accountant, 'student' => $student] = $setup;
    $url = route('fees.tuition-certificate', ['school' => $school->id, 'student' => $student->id, 'financialYear' => 2026]);

    Livewire::actingAs($accountant)
        ->test(StudentShowFees::class, ['student' => $student->load(['enrollments.academicYear', 'enrollments.section.schoolClass'])])
        ->assertSee('Financial year 2026-27')
        ->assertSee('Financial year 2025-26');

    $this->actingAs($accountant)->get($url)
        ->assertOk()
        ->assertSee('Tuition Fee Certificate')
        ->assertSee('Asha Rao')
        ->assertSee('Suresh Rao')
        ->assertSee('₹11,000.00')
        ->assertSee('Eleven Thousand')
        ->assertDontSee('Development fee');

    $this->actingAs($accountant)
        ->get(route('fees.tuition-certificate', ['school' => $school->id, 'student' => $student->id, 'financialYear' => 2027]))
        ->assertNotFound();

    $this->actingAs($setup['teacher'])->get($url)->assertForbidden();

    $otherSchool = School::factory()->active()->create();
    $otherAccountant = createTuitionCertificateMember($otherSchool, SchoolRole::Accountant);

    $this->actingAs($otherAccountant)
        ->get(route('fees.tuition-certificate', ['school' => $otherSchool->id, 'student' => $student->id, 'financialYear' => 2026]))
        ->assertNotFound();
});
