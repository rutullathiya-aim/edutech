<?php

use App\Actions\Fees\AddManualCharge;
use App\Actions\Fees\ApplyLateFees;
use App\Actions\Fees\AssignEnrollmentConcession;
use App\Actions\Fees\CancelFeeCharge;
use App\Actions\Fees\CancelFeeReceipt;
use App\Actions\Fees\CollectFeePayment;
use App\Actions\Fees\Data\GenerateFeeChargesResult;
use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Fees\SaveFeeStructure;
use App\Actions\Students\MarkStudentLeft;
use App\Enums\ConcessionKind;
use App\Enums\EnrollmentStatus;
use App\Enums\FeeChargeKind;
use App\Enums\FeeHeadAppliesTo;
use App\Enums\FeeHeadCategory;
use App\Enums\LateFeeMode;
use App\Enums\LeavingReason;
use App\Enums\MembershipStatus;
use App\Enums\PaymentMode;
use App\Enums\SchoolPermission;
use App\Enums\SchoolRole;
use App\Enums\StudentStatus;
use App\Livewire\Fees\CancelReceiptModal;
use App\Livewire\Fees\Collect as FeesCollect;
use App\Livewire\Fees\Setup\ApplyLateFeesModal;
use App\Livewire\Fees\Setup\Receipts as FeeReceiptSettings;
use App\Livewire\Students\Edit as StudentEdit;
use App\Livewire\Students\Fees\CancelChargeModal;
use App\Livewire\Students\Fees\ManualChargeModal;
use App\Livewire\Students\Show\Fees as StudentShowFees;
use App\Livewire\Students\Show\Index as StudentShow;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\ConcessionType;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeReceiptAllocation;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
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
 * Provision a user with an active or disabled school membership and role for fee correction tests.
 */
function createFeeCorrectionsMember(School $school, SchoolRole $role, MembershipStatus $status = MembershipStatus::Active): User
{
    $user = User::factory()->create();

    ($status === MembershipStatus::Disabled ? Membership::factory()->disabled() : Membership::factory()->active())
        ->for($user)
        ->for($school)
        ->create();

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');

    return $user;
}

/**
 * Provision a school, year (2026-27), Class 1, Q1-Q3 instalments, Tuition/Late/Bounce heads, and one billed student.
 *
 * @return array{
 *     school: School,
 *     admin: User,
 *     accountant: User,
 *     teacher: User,
 *     year: AcademicYear,
 *     schoolClass: SchoolClass,
 *     section: Section,
 *     q1: FeeInstallment,
 *     q2: FeeInstallment,
 *     q3: FeeInstallment,
 *     tuition: FeeHead,
 *     lateHead: FeeHead,
 *     bounceHead: FeeHead,
 *     student: Student,
 *     enrollment: Enrollment,
 * }
 */
function createFeeCorrectionsFixture(): array
{
    $school = School::factory()->active()->create();
    $admin = createFeeCorrectionsMember($school, SchoolRole::Admin);
    $accountant = createFeeCorrectionsMember($school, SchoolRole::Accountant);
    $teacher = createFeeCorrectionsMember($school, SchoolRole::Teacher);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $section = Section::factory()->for($school)->for($schoolClass)->for($year)->create(['name' => 'A']);

    $q1 = FeeInstallment::factory()->for($school)->for($year)->create([
        'name' => 'Q1',
        'due_date' => '2026-04-10',
        'grace_days' => 5,
        'late_fee_paise' => 50_000,
        'sort_order' => 1,
    ]);
    $q2 = FeeInstallment::factory()->for($school)->for($year)->create([
        'name' => 'Q2',
        'due_date' => '2026-07-10',
        'grace_days' => 0,
        'late_fee_paise' => 0,
        'sort_order' => 2,
    ]);
    $q3 = FeeInstallment::factory()->for($school)->for($year)->create([
        'name' => 'Q3',
        'due_date' => '2026-10-10',
        'grace_days' => 0,
        'late_fee_paise' => 0,
        'sort_order' => 3,
    ]);

    $tuition = FeeHead::factory()->for($school)->create([
        'name' => 'Tuition Fee',
        'code' => 'TUI',
        'applies_to' => FeeHeadAppliesTo::All,
        'is_optional' => false,
        'sort_order' => 1,
    ]);
    $lateHead = FeeHead::factory()->for($school)->create([
        'name' => 'Late Fee',
        'code' => 'LATE',
        'applies_to' => FeeHeadAppliesTo::All,
        'is_optional' => false,
        'sort_order' => 2,
    ]);
    $bounceHead = FeeHead::factory()->for($school)->create([
        'name' => 'Cheque Bounce Fee',
        'code' => 'BNCE',
        'applies_to' => FeeHeadAppliesTo::All,
        'is_optional' => false,
        'sort_order' => 3,
    ]);

    app(SaveFeeStructure::class)->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_000_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_000_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q3->id, 'amount_paise' => 1_000_000],
    ]);

    $student = Student::factory()->for($school)->create([
        'name' => 'Diya Verma',
        'admission_no' => 'ADM-201',
        'admission_date' => '2025-04-01',
    ]);
    $enrollment = Enrollment::factory()->for($school)->for($student)->for($section)->for($year)->create([
        'enrolled_on' => '2026-04-01',
    ]);

    app(GenerateFeeCharges::class)->handle($admin, $year);

    return [
        'school' => $school,
        'admin' => $admin,
        'accountant' => $accountant,
        'teacher' => $teacher,
        'year' => $year,
        'schoolClass' => $schoolClass,
        'section' => $section,
        'q1' => $q1,
        'q2' => $q2,
        'q3' => $q3,
        'tuition' => $tuition,
        'lateHead' => $lateHead,
        'bounceHead' => $bounceHead,
        'student' => $student,
        'enrollment' => $enrollment,
    ];
}

test('CancelFeeReceipt reverses paid_paise, preserves allocations, creates optional bounce fee, protects audit privacy, and restores sync editability', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCorrectionsFixture();
    [
        'school' => $school,
        'admin' => $admin,
        'accountant' => $accountant,
        'teacher' => $teacher,
        'year' => $year,
        'schoolClass' => $schoolClass,
        'q1' => $q1,
        'q2' => $q2,
        'q3' => $q3,
        'tuition' => $tuition,
        'bounceHead' => $bounceHead,
        'enrollment' => $enrollment,
    ] = $fx;

    $disabledAdmin = createFeeCorrectionsMember($school, SchoolRole::Admin, MembershipStatus::Disabled);

    $receipt = app(CollectFeePayment::class)->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 1_500_000,
        paymentMode: PaymentMode::Cheque,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
        reference: 'CHQ-778899',
        bankName: 'HDFC Bank',
        chequeDate: '2026-07-14',
    );

    $cancel = app(CancelFeeReceipt::class);

    // 1) Accountant without fees.cancel, Teacher, and Disabled Admin are all refused.
    expect(fn () => $cancel->handle($accountant, $receipt, 'Cheque bounced in clearing'))->toThrow(AuthorizationException::class)
        ->and(fn () => $cancel->handle($teacher, $receipt, 'Cheque bounced in clearing'))->toThrow(AuthorizationException::class)
        ->and(fn () => $cancel->handle($disabledAdmin, $receipt, 'Cheque bounced in clearing'))->toThrow(AuthorizationException::class);

    // 2) Short reason (< 10 chars) and formula-prefixed reason fail validation.
    expect(fn () => $cancel->handle($admin, $receipt, 'Too short'))->toThrow(ValidationException::class)
        ->and(fn () => $cancel->handle($admin, $receipt, '=SUM(A1:A5) bounce'))->toThrow(ValidationException::class);

    // 3) Admin cancels the cheque receipt with a ₹500 bounce fee.
    $result = $cancel->handle(
        actor: $admin,
        receipt: $receipt,
        reason: 'Cheque dishonoured by bank',
        addBounceCharge: true,
        bounceFeeHead: $bounceHead,
        bounceAmountPaise: 50_000,
    );

    $freshReceipt = $result->receipt->fresh();
    expect($freshReceipt->isCancelled())->toBeTrue()
        ->and($freshReceipt->cancelled_by)->toBe($admin->id)
        ->and($freshReceipt->cancel_reason)->toBe('Cheque dishonoured by bank')
        ->and($freshReceipt->receipt_number)->toBe(1)
        ->and($freshReceipt->receipt_number_formatted)->toBe('REC/2026-27/0001');

    // Original allocations stay recorded cleanly on the cancelled receipt.
    expect(FeeReceiptAllocation::query()->where('fee_receipt_id', $receipt->id)->count())->toBe(2);

    // Paid amounts on Q1 & Q2 are reversed back to 0.
    $q1Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q1->id)->firstOrFail();
    $q2Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q2->id)->firstOrFail();
    expect($q1Charge->paid_paise)->toBe(0)
        ->and($q1Charge->owedPaise())->toBe(1_000_000)
        ->and($q2Charge->paid_paise)->toBe(0)
        ->and($q2Charge->owedPaise())->toBe(1_000_000);

    // Bounce charge created as Manual head with null installment.
    expect($result->bounceCharge)->not->toBeNull()
        ->and($result->bounceCharge?->kind)->toBe(FeeChargeKind::Manual)
        ->and($result->bounceCharge?->fee_installment_id)->toBeNull()
        ->and($result->bounceCharge?->amount_paise)->toBe(50_000);

    // Explicit audit log written without sensitive cheque reference or bank name.
    $audit = Activity::query()
        ->where('log_name', 'fee_receipt')
        ->where('event', 'fee_receipt_cancelled')
        ->where('subject_id', $receipt->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->properties->get('amount_paise'))->toBe(1_500_000)
        ->and($audit?->properties->get('cancel_reason'))->toBe('Cheque dishonoured by bank');

    $serializedAudit = json_encode($audit?->properties->toArray() ?? [], JSON_THROW_ON_ERROR);
    expect($serializedAudit)->not->toContain('CHQ-778899')
        ->and($serializedAudit)->not->toContain('HDFC Bank');

    // 4) Already-cancelled receipt cannot be cancelled a second time.
    expect(fn () => $cancel->handle($admin, $freshReceipt, 'Second cancellation attempt'))
        ->toThrow(ValidationException::class);

    // 5) A5 print view displays CANCELLED watermark and reason.
    $this->actingAs($admin)
        ->get(route('fees.receipts.print', ['school' => $school->id, 'receipt' => $receipt->id]))
        ->assertOk()
        ->assertSee('data-test="receipt-cancelled-watermark"', false)
        ->assertSee('CANCELLED')
        ->assertSee('Cheque dishonoured by bank');

    // 6) Restored unpaid charges can now be edited via structure + sync cleanly.
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    app(SaveFeeStructure::class)->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_200_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_000_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q3->id, 'amount_paise' => 1_000_000],
    ]);

    $syncResult = app(GenerateFeeCharges::class)->handle($admin, $year, enrollment: $enrollment);
    expect($syncResult->chargesUpdated)->toBe(1)
        ->and($syncResult->chargesSkippedPaid)->toBe(0)
        ->and($q1Charge->fresh()->amount_paise)->toBe(1_200_000);

    // 7) Closed year blocks cancelling another receipt.
    $receipt2 = app(CollectFeePayment::class)->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 500_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
    );

    $year->is_current = false;
    $year->closed_at = now();
    $year->save();

    expect(fn () => $cancel->handle($admin, $receipt2, 'Year already closed test'))->toThrow(ValidationException::class);
});

test('CancelFeeCharge and AddManualCharge enforce permissions, unpaid-only rule, closed year protection, and audit logs', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCorrectionsFixture();
    ['admin' => $admin, 'accountant' => $accountant, 'teacher' => $teacher, 'year' => $year, 'q1' => $q1, 'q2' => $q2, 'tuition' => $tuition, 'enrollment' => $enrollment] = $fx;

    $addManual = app(AddManualCharge::class);
    $cancelCharge = app(CancelFeeCharge::class);

    // 1) A teacher without fees.charges is refused for both actions.
    $q2Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q2->id)->firstOrFail();

    expect(fn () => $addManual->handle($teacher, $enrollment, $tuition, 25_000, '2026-07-20', 'ID Card'))->toThrow(AuthorizationException::class)
        ->and(fn () => $cancelCharge->handle($teacher, $q2Charge, 'Duplicate charge'))->toThrow(AuthorizationException::class);

    // 2) The accountant (fees.charges) adds an ad-hoc manual charge cleanly.
    $manualCharge = $addManual->handle(
        actor: $accountant,
        enrollment: $enrollment,
        feeHead: $tuition,
        amountPaise: 35_000,
        dueDate: '2026-07-25',
        description: 'Replacement smart ID card',
    );

    expect($manualCharge->kind)->toBe(FeeChargeKind::Manual)
        ->and($manualCharge->fee_installment_id)->toBeNull()
        ->and($manualCharge->amount_paise)->toBe(35_000)
        ->and($manualCharge->description)->toBe('Replacement smart ID card')
        ->and(Activity::query()->where('log_name', 'fee_charge')->where('event', 'manual_charge_added')->where('subject_id', $manualCharge->id)->exists())->toBeTrue();

    // 3) Paying part of Q1 blocks cancelling Q1 directly until its receipt is cancelled.
    app(CollectFeePayment::class)->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 500_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
    );

    $q1Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q1->id)->firstOrFail();

    expect(fn () => $cancelCharge->handle($admin, $q1Charge, 'Should fail because partially paid'))
        ->toThrow(ValidationException::class);

    // 4) Unpaid Q2 charge can be cancelled with reason >= 5 chars, refusing repeat or short reasons.
    expect(fn () => $cancelCharge->handle($admin, $q2Charge, 'No'))->toThrow(ValidationException::class);

    $cancelledQ2 = $cancelCharge->handle($accountant, $q2Charge, 'Exempted by committee approval');
    expect($cancelledQ2->isCancelled())->toBeTrue()
        ->and($cancelledQ2->cancelled_by)->toBe($accountant->id)
        ->and($cancelledQ2->cancel_reason)->toBe('Exempted by committee approval')
        ->and(Activity::query()->where('log_name', 'fee_charge')->where('event', 'fee_charge_cancelled')->where('subject_id', $q2Charge->id)->exists())->toBeTrue();

    expect(fn () => $cancelCharge->handle($admin, $cancelledQ2, 'Already cancelled'))
        ->toThrow(ValidationException::class);

    // 5) Closed year blocks both AddManualCharge and CancelFeeCharge.
    $year->is_current = false;
    $year->closed_at = now();
    $year->save();

    expect(fn () => $addManual->handle($admin, $enrollment, $tuition, 25_000, '2026-07-25', 'Closed year charge'))->toThrow(ValidationException::class)
        ->and(fn () => $cancelCharge->handle($admin, $manualCharge, 'Closed year cancel'))->toThrow(ValidationException::class);
});

test('MarkStudentLeft sets Left status, records the reason, and cancels unpaid post-leave charges even for an actor without a fee permission', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCorrectionsFixture();
    ['school' => $school, 'admin' => $admin, 'accountant' => $accountant, 'section' => $section, 'year' => $year, 'q1' => $q1, 'q2' => $q2, 'q3' => $q3, 'enrollment' => $enrollment] = $fx;

    // Collect Q1 fully; Q2 (2026-07-10) and Q3 (2026-10-10) remain unpaid.
    app(CollectFeePayment::class)->handle(
        actor: $admin,
        enrollment: $enrollment,
        amountPaise: 1_000_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-04-12',
        idempotencyKey: strtolower((string) Str::ulid()),
    );

    // 1) A clerk holding students.manage WITHOUT any fee permission marks a student left; leaving still applies the fee structure.
    $clerkRole = Role::firstOrCreate(['name' => 'AdmissionClerk', 'guard_name' => 'web', 'school_id' => null]);
    $clerkRole->syncPermissions([SchoolPermission::StudentsView->value, SchoolPermission::StudentsManage->value]);

    $clerk = User::factory()->create();
    Membership::factory()->state(['status' => MembershipStatus::Active])->for($clerk)->for($school)->create();
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $clerk->assignRole('AdmissionClerk');

    $student2 = Student::factory()->for($school)->create(['admission_no' => 'ADM-202', 'admission_date' => '2025-04-01']);
    $enrollment2 = Enrollment::factory()->for($school)->for($student2)->for($section)->for($year)->create(['enrolled_on' => '2026-04-01']);
    app(GenerateFeeCharges::class)->handle($admin, $year, enrollment: $enrollment2);

    $clerkResult = app(MarkStudentLeft::class)->handle($clerk, $enrollment2, '2026-07-05', reason: LeavingReason::Transfer, remarks: 'Joined Kendriya Vidyalaya');
    expect($clerkResult->enrollment->status)->toBe(EnrollmentStatus::Left)
        ->and($clerkResult->enrollment->left_on?->toDateString())->toBe('2026-07-05')
        ->and($clerkResult->enrollment->leaving_reason)->toBe(LeavingReason::Transfer)
        ->and($clerkResult->enrollment->leaving_remarks)->toBe('Joined Kendriya Vidyalaya')
        ->and($student2->fresh()->status)->toBe(StudentStatus::Left)
        ->and($clerkResult->feeSynced)->toBeTrue()
        ->and($clerkResult->feeSyncResult?->chargesCancelled)->toBe(2)
        ->and(FeeCharge::query()->where('enrollment_id', $enrollment2->id)->whereNull('cancelled_at')->pluck('fee_installment_id')->all())->toBe([$q1->id]);

    // 2) The same applies for an admin: post-leave Q2 & Q3 are cancelled while the paid Q1 is kept.
    $adminResult = app(MarkStudentLeft::class)->handle($admin, $enrollment, '2026-07-05', reason: LeavingReason::Relocation);

    expect($adminResult->feeSynced)->toBeTrue()
        ->and($adminResult->feeSyncResult?->chargesCancelled)->toBe(2)
        ->and($enrollment->fresh()->status)->toBe(EnrollmentStatus::Left)
        ->and($enrollment->fresh()->left_on?->toDateString())->toBe('2026-07-05');

    $q1Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q1->id)->firstOrFail();
    $q2Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q2->id)->firstOrFail();
    $q3Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q3->id)->firstOrFail();

    expect($q1Charge->isCancelled())->toBeFalse()
        ->and($q2Charge->isCancelled())->toBeTrue()
        ->and($q3Charge->isCancelled())->toBeTrue();
});

test('ApplyLateFees respects grace days, creates idempotent LateFee charges for owing students only, and skips paid or exempt students', function () {
    CarbonImmutable::setTestNow('2026-04-08 12:00:00');
    $fx = createFeeCorrectionsFixture();
    ['school' => $school, 'admin' => $admin, 'accountant' => $accountant, 'teacher' => $teacher, 'year' => $year, 'section' => $section, 'q1' => $q1, 'lateHead' => $lateHead, 'enrollment' => $owingEnrollment] = $fx;

    // Provision two extra students: one paid Q1 in full, one with 100% RTE concession.
    $paidStudent = Student::factory()->for($school)->create(['admission_no' => 'ADM-203', 'admission_date' => '2025-04-01']);
    $paidEnrollment = Enrollment::factory()->for($school)->for($paidStudent)->for($section)->for($year)->create(['enrolled_on' => '2026-04-01']);

    $rteStudent = Student::factory()->for($school)->create(['admission_no' => 'ADM-204', 'admission_date' => '2025-04-01']);
    $rteEnrollment = Enrollment::factory()->for($school)->for($rteStudent)->for($section)->for($year)->create(['enrolled_on' => '2026-04-01']);

    $rteType = ConcessionType::factory()->for($school)->create([
        'name' => 'RTE 100%',
        'kind' => ConcessionKind::Percent,
        'value' => 10_000,
        'fee_head_ids' => [$fx['tuition']->id],
        'is_active' => true,
    ]);
    app(AssignEnrollmentConcession::class)->handle($admin, $rteEnrollment, $rteType, 'RTE full exemption');
    app(GenerateFeeCharges::class)->handle($admin, $year);

    app(CollectFeePayment::class)->handle(
        actor: $accountant,
        enrollment: $paidEnrollment,
        amountPaise: 1_000_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-04-08',
        idempotencyKey: strtolower((string) Str::ulid()),
    );

    $applyLateFees = app(ApplyLateFees::class);

    // Q1 due_date = 2026-04-10, grace_days = 5 -> due + grace = 2026-04-15.
    // 1) On 2026-04-15 (last day of grace period): 0 late fees qualify.
    CarbonImmutable::setTestNow('2026-04-15 12:00:00');
    $gracePreview = $applyLateFees->preview($admin, $year, '2026-04-15', $lateHead, $q1);
    expect($gracePreview->chargesCreated)->toBe(0);

    // 2) On 2026-04-16 (past grace): only the 1 owing student qualifies (paid & RTE-exempt skipped).
    CarbonImmutable::setTestNow('2026-04-16 09:00:00');
    $preview = $applyLateFees->preview($admin, $year, '2026-04-16', $lateHead, $q1);
    expect($preview->chargesCreated)->toBe(1)
        ->and($preview->studentsAffected)->toBe(1)
        ->and($preview->totalAmountPaise)->toBe(50_000)
        ->and(FeeCharge::query()->where('kind', FeeChargeKind::LateFee)->count())->toBe(0);

    // A teacher (no fees.charges) cannot apply late fees; future as_of_date refused.
    expect(fn () => $applyLateFees->handle($teacher, $year, '2026-04-16', $lateHead, $q1))->toThrow(AuthorizationException::class)
        ->and(fn () => $applyLateFees->handle($admin, $year, '2026-04-17', $lateHead, $q1))->toThrow(ValidationException::class);

    // 3) The accountant executes the batch.
    $applied = $applyLateFees->handle($accountant, $year, '2026-04-16', $lateHead, $q1);
    expect($applied->chargesCreated)->toBe(1)
        ->and($applied->studentsAffected)->toBe(1)
        ->and($applied->totalAmountPaise)->toBe(50_000)
        ->and($applied->skippedExistingCount)->toBe(0);

    $lateCharge = FeeCharge::query()->where('kind', FeeChargeKind::LateFee)->firstOrFail();
    expect($lateCharge->enrollment_id)->toBe($owingEnrollment->id)
        ->and($lateCharge->fee_installment_id)->toBe($q1->id)
        ->and($lateCharge->fee_head_id)->toBe($lateHead->id)
        ->and($lateCharge->amount_paise)->toBe(50_000)
        ->and($lateCharge->description)->toBe('Late fee (Q1)')
        ->and(Activity::query()->where('log_name', 'fee_charge')->where('event', 'late_fees_applied')->exists())->toBeTrue();

    // 4) Running again on 2026-04-20 skips existing late fee and creates 0 duplicates.
    CarbonImmutable::setTestNow('2026-04-20 09:00:00');
    $reRun = $applyLateFees->handle($admin, $year, '2026-04-20', $lateHead, $q1);
    expect($reRun->chargesCreated)->toBe(0)
        ->and($reRun->skippedExistingCount)->toBe(1)
        ->and(FeeCharge::query()->where('kind', FeeChargeKind::LateFee)->count())->toBe(1);

    // 5) Closed year refuses ApplyLateFees.
    $year->is_current = false;
    $year->closed_at = now();
    $year->save();
    expect(fn () => $applyLateFees->handle($admin, $year, '2026-04-20', $lateHead, $q1))->toThrow(ValidationException::class);
});

test('Step 4 Livewire UI covers receipt prefix, Apply late fees, manual charge, charge cancel, receipt cancel, mark left, and cross-tenant isolation', function () {
    CarbonImmutable::setTestNow('2026-07-20 10:00:00');
    $fx = createFeeCorrectionsFixture();
    [
        'school' => $school,
        'admin' => $admin,
        'accountant' => $accountant,
        'year' => $year,
        'q1' => $q1,
        'q3' => $q3,
        'tuition' => $tuition,
        'lateHead' => $lateHead,
        'bounceHead' => $bounceHead,
        'student' => $student,
        'enrollment' => $enrollment,
    ] = $fx;

    // 1) Fees\Setup: update receipt prefix and apply overdue Q1 late fee from the modal.
    Livewire::actingAs($admin)
        ->test(FeeReceiptSettings::class)
        ->set('receipt_prefix', 'gps')
        ->call('save')
        ->assertHasNoErrors();

    expect($school->fresh()->receiptPrefix())->toBe('GPS');

    Livewire::actingAs($admin)
        ->test(ApplyLateFeesModal::class)
        ->call('openModal', $year->id)
        ->set('feeHeadId', $lateHead->id)
        ->set('installmentId', $q1->id)
        ->set('asOfDate', '2026-07-20')
        ->assertSee('₹500.00')
        ->call('confirm')
        ->assertHasNoErrors()
        ->assertSet('showModal', false);

    expect(FeeCharge::query()->where('kind', FeeChargeKind::LateFee)->count())->toBe(1);

    // 2) Collect payment with new prefix GPS/2026-27/0001, then cancel it from Fees\Collect.
    $receipt = app(CollectFeePayment::class)->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 1_000_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-20',
        idempotencyKey: strtolower((string) Str::ulid()),
    );
    expect($receipt->receipt_number_formatted)->toBe('GPS/2026-27/0001');

    $collect = Livewire::actingAs($admin)
        ->test(FeesCollect::class, ['enrollmentQueryId' => $enrollment->id])
        ->assertSee('GPS/2026-27/0001');

    Livewire::actingAs($admin)
        ->test(CancelReceiptModal::class)
        ->call('openModal', $receipt->id)
        ->set('reason', 'Wrong cash denomination recorded')
        ->call('confirm')
        ->assertHasNoErrors()
        ->assertSet('showModal', false)
        ->assertDispatched(CancelReceiptModal::RECEIPT_CANCELLED_EVENT);

    $collect->dispatch(CancelReceiptModal::RECEIPT_CANCELLED_EVENT)
        ->assertSee('Cancelled')
        ->assertSee('Wrong cash denomination recorded');

    expect($receipt->fresh()->isCancelled())->toBeTrue();

    // Cancelling the same receipt again from a stale screen closes the modal with a toast instead of failing.
    Livewire::actingAs($admin)
        ->test(CancelReceiptModal::class)
        ->call('openModal', $receipt->id)
        ->assertSet('showModal', false)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'This receipt has already been cancelled.');

    // 3) Issue a second receipt, then cancel from Students\Show with bounce fee + add manual charge + cancel unpaid Q3 charge.
    $receipt2 = app(CollectFeePayment::class)->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 1_000_000,
        paymentMode: PaymentMode::Cheque,
        paidOn: '2026-07-20',
        idempotencyKey: strtolower((string) Str::ulid()),
        reference: 'CHQ-112233',
        bankName: 'ICICI',
        chequeDate: '2026-07-19',
    );

    $q3Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q3->id)->firstOrFail();

    Livewire::actingAs($admin)
        ->test(StudentShow::class, ['student' => $student])
        ->call('setTab', 'fees')
        ->assertSee('data-test="fee-ledger-groups"', false);

    Livewire::actingAs($admin)
        ->test(ManualChargeModal::class, ['studentId' => $student->id])
        ->call('openModal', $enrollment->id)
        ->set('feeHeadId', $tuition->id)
        ->set('amount', '250.00')
        ->set('dueDate', '2026-07-28')
        ->set('description', 'Science fair workbook')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(StudentShowFees::LEDGER_CHANGED_EVENT);

    Livewire::actingAs($admin)
        ->test(CancelChargeModal::class, ['studentId' => $student->id])
        ->call('openModal', $q3Charge->id)
        ->set('reason', 'Term fee waived')
        ->call('confirm')
        ->assertHasNoErrors()
        ->assertDispatched(StudentShowFees::LEDGER_CHANGED_EVENT);

    Livewire::actingAs($admin)
        ->test(CancelReceiptModal::class, ['studentId' => $student->id])
        ->call('openModal', $receipt2->id)
        ->set('reason', 'Cheque bounced on clearing')
        ->set('addBounceCharge', true)
        ->set('bounceFeeHeadId', $bounceHead->id)
        ->set('bounceAmount', '300')
        ->call('confirm')
        ->assertHasNoErrors();

    Livewire::actingAs($admin)
        ->test(StudentShowFees::class, ['student' => $student])
        ->assertSee('Science fair workbook')
        ->assertSee('Cancelled: Term fee waived')
        ->assertSee('Bounce charge ('.$receipt2->receipt_number_formatted.')');

    // A receipt of another student cannot be opened from this student's ledger.
    $otherStudent = Student::factory()->for($school)->create(['admission_no' => 'ADM-999', 'admission_date' => '2025-04-01']);

    Livewire::actingAs($admin)
        ->test(CancelReceiptModal::class, ['studentId' => $otherStudent->id])
        ->call('openModal', $receipt2->id)
        ->assertNotFound();

    expect($q3Charge->fresh()->isCancelled())->toBeTrue()
        ->and($receipt2->fresh()->isCancelled())->toBeTrue();

    // 4) Students\Edit: mark student as left on 2026-07-05 and verify unpaid post-leave Q2 is cancelled with explicit UI count notice.
    Livewire::actingAs($admin)
        ->test(StudentEdit::class, ['student' => $student])
        ->set('leaveDate', '2026-07-05')
        ->set('leavingReason', LeavingReason::Transfer->value)
        ->call('markStudentLeft')
        ->assertHasNoErrors()
        ->assertSee('data-test="mark-student-left-sync-notice"', false)
        ->assertSee('1 charge(s) cancelled, 0 paid charge(s) kept.');

    $q2Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $fx['q2']->id)->firstOrFail();

    expect($enrollment->fresh()->status)->toBe(EnrollmentStatus::Left)
        ->and($student->fresh()->status)->toBe(StudentStatus::Left)
        ->and($q2Charge->isCancelled())->toBeTrue();

    // 5) Cross-tenant isolation across Step 4 actions.
    $otherSchool = School::factory()->active()->create();
    $otherAdmin = createFeeCorrectionsMember($otherSchool, SchoolRole::Admin);
    CurrentSchool::set($otherSchool);
    setPermissionsTeamId($otherSchool->id);

    $freshManual = FeeCharge::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)->where('kind', FeeChargeKind::Manual)->firstOrFail();

    expect(fn () => app(CancelFeeReceipt::class)->handle($otherAdmin, $receipt, 'Cross-tenant attempt'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(CancelFeeCharge::class)->handle($otherAdmin, $freshManual, 'Cross-tenant attempt'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(AddManualCharge::class)->handle($otherAdmin, $enrollment, $tuition, 10_000, '2026-07-20', 'Cross-tenant'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(ApplyLateFees::class)->handle($otherAdmin, $year, '2026-07-20', $lateHead))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(MarkStudentLeft::class)->handle($otherAdmin, $enrollment, '2026-07-05', reason: LeavingReason::Transfer))->toThrow(ModelNotFoundException::class);
});

test('CancelFeeReceipt throws LogicException without partial cancel on corrupted totals, and MarkStudentLeft reports sync skipped or failed clearly', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCorrectionsFixture();
    ['school' => $school, 'admin' => $admin, 'accountant' => $accountant, 'section' => $section, 'year' => $year, 'q1' => $q1, 'q2' => $q2, 'enrollment' => $enrollment] = $fx;

    // 1) Corrupted charge paid_paise < allocation fails loudly via LogicException without rolling out partial changes on Q1.
    $receipt = app(CollectFeePayment::class)->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 1_500_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
    );

    $q1Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q1->id)->firstOrFail();
    $q2Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q2->id)->firstOrFail();

    DB::table('fee_charges')->where('id', $q2Charge->id)->update(['paid_paise' => 100_000]);

    expect(fn () => app(CancelFeeReceipt::class)->handle($admin, $receipt, 'Corrupted paid invariant test'))
        ->toThrow(LogicException::class)
        ->and($receipt->fresh()->isCancelled())->toBeFalse()
        ->and($q1Charge->fresh()->paid_paise)->toBe(1_000_000)
        ->and($q2Charge->fresh()->paid_paise)->toBe(100_000);

    // 2) A class with no fee structure: Students\Edit says there were no fee charges to update.
    $clerkRole = Role::firstOrCreate(['name' => 'LeaveClerkOnly', 'guard_name' => 'web', 'school_id' => null]);
    $clerkRole->syncPermissions([SchoolPermission::StudentsView->value, SchoolPermission::StudentsManage->value]);
    $clerk = User::factory()->create();
    Membership::factory()->state(['status' => MembershipStatus::Active])->for($clerk)->for($school)->create();
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $clerk->assignRole('LeaveClerkOnly');

    $unbilledClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 2', 'sort_order' => 2]);
    $unbilledSection = Section::factory()->for($school)->for($unbilledClass)->for($year)->create(['name' => 'A']);
    $student2 = Student::factory()->for($school)->create(['admission_no' => 'ADM-301', 'admission_date' => '2025-04-01']);
    Enrollment::factory()->for($school)->for($student2)->for($unbilledSection)->for($year)->create(['enrolled_on' => '2026-04-01']);

    Livewire::actingAs($clerk)
        ->test(StudentEdit::class, ['student' => $student2])
        ->set('leaveDate', '2026-07-05')
        ->set('leavingReason', LeavingReason::Relocation->value)
        ->call('markStudentLeft')
        ->assertHasNoErrors()
        ->assertSee('data-test="mark-student-left-sync-notice"', false)
        ->assertSee('Student marked as left. No fee structure is set up for this class, so there were no fee charges to update.');

    // 3) When fee sync fails after leave commits, student stays Left and UI displays exact failure notice.
    $student3 = Student::factory()->for($school)->create(['admission_no' => 'ADM-302', 'admission_date' => '2025-04-01']);
    $enrollment3 = Enrollment::factory()->for($school)->for($student3)->for($section)->for($year)->create(['enrolled_on' => '2026-04-01']);

    $failingSync = new class extends GenerateFeeCharges
    {
        public function syncEnrollment(User $actor, Enrollment $enrollment): ?GenerateFeeChargesResult
        {
            throw new RuntimeException('Simulated post-leave sync timeout');
        }
    };

    $failedResult = app(MarkStudentLeft::class)->handle($admin, $enrollment3, '2026-07-05', $failingSync, LeavingReason::Transfer);
    expect($failedResult->feeSynced)->toBeFalse()
        ->and($failedResult->feeSyncSkipped)->toBeFalse()
        ->and($failedResult->feeSyncFailed)->toBeTrue()
        ->and($enrollment3->fresh()->status)->toBe(EnrollmentStatus::Left);

    app()->bind(GenerateFeeCharges::class, static fn () => $failingSync);

    $student4 = Student::factory()->for($school)->create(['admission_no' => 'ADM-303', 'admission_date' => '2025-04-01']);
    $enrollment4 = Enrollment::factory()->for($school)->for($student4)->for($section)->for($year)->create(['enrolled_on' => '2026-04-01']);

    Livewire::actingAs($admin)
        ->test(StudentEdit::class, ['student' => $student4])
        ->set('leaveDate', '2026-07-05')
        ->set('leavingReason', LeavingReason::Transfer->value)
        ->call('markStudentLeft')
        ->assertHasNoErrors()
        ->assertSee('data-test="mark-student-left-sync-notice"', false)
        ->assertSee("Student marked as left, but the fee sync failed and was logged. Ask an admin to sync this student's charges.")
        ->assertDontSee('Simulated post-leave sync timeout');

    expect($enrollment4->fresh()->status)->toBe(EnrollmentStatus::Left);
});

test('the leaving and withdrawal confirmations show fees still owed on due instalments and amounts already paid', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCorrectionsFixture();
    ['admin' => $admin, 'student' => $student, 'enrollment' => $enrollment] = $fx;

    app(CollectFeePayment::class)->handle(
        actor: $admin,
        enrollment: $enrollment,
        amountPaise: 400_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-01',
        idempotencyKey: strtolower((string) Str::ulid()),
    );
    $enrollment->forceFill(['is_new_admission' => true])->save();

    // Q1 and Q2 (due 10 July) are due at ₹10,000 each and ₹4,000 is paid, so ₹16,000 is owed; Q3 is not due yet.
    Livewire::actingAs($admin)
        ->test(StudentEdit::class, ['student' => $student])
        ->assertSee('data-test="mark-left-dues-warning"', false)
        ->assertSee('₹16,000.00 is still owed for fees already due.')
        ->assertSee('data-test="withdraw-paid-warning"', false)
        ->assertSee('₹4,000.00 has already been paid.');
});

test('late fees grow by the day or by the month up to a cap from each student\'s own due date, and only an unpaid late fee is raised', function () {
    CarbonImmutable::setTestNow('2026-04-20 10:00:00');
    $fx = createFeeCorrectionsFixture();
    ['school' => $school, 'admin' => $admin, 'year' => $year, 'section' => $section, 'q1' => $q1, 'q2' => $q2, 'lateHead' => $lateHead, 'enrollment' => $enrollment] = $fx;

    // A student who joined on 14 April owes Q1 from that day, so the grace period runs from then.
    $lateJoiner = Enrollment::factory()->for($school)->for(Student::factory()->for($school)->create(['admission_no' => 'ADM-205']))->for($section)->for($year)->create(['enrolled_on' => '2026-04-14']);
    app(GenerateFeeCharges::class)->handle($admin, $year, enrollment: $lateJoiner);

    $applyLateFees = app(ApplyLateFees::class);
    $lateFeeOf = fn (Enrollment $owner, FeeInstallment $installment): ?FeeCharge => FeeCharge::query()
        ->where('enrollment_id', $owner->id)
        ->where('kind', FeeChargeKind::LateFee)
        ->where('fee_installment_id', $installment->id)
        ->first();

    // Q1 is due on 10 April with 5 grace days: ₹50 for each day after the grace period, capped at ₹300.
    $q1->forceFill(['late_fee_mode' => LateFeeMode::PerDay, 'late_fee_paise' => 5_000, 'late_fee_cap_paise' => 30_000])->save();

    $first = $applyLateFees->handle($admin, $year, '2026-04-20', $lateHead, $q1);

    expect($first->chargesCreated)->toBe(2)
        ->and($lateFeeOf($enrollment, $q1)?->amount_paise)->toBe(25_000)
        ->and($lateFeeOf($lateJoiner, $q1)?->amount_paise)->toBe(5_000);

    // Five days later both unpaid late fees are raised, and they stop at the cap.
    CarbonImmutable::setTestNow('2026-04-25 10:00:00');
    $raised = $applyLateFees->handle($admin, $year, '2026-04-25', $lateHead, $q1);

    expect($raised->chargesCreated)->toBe(0)
        ->and($raised->chargesUpdated)->toBe(2)
        ->and($raised->totalAmountPaise)->toBe(30_000)
        ->and($lateFeeOf($enrollment, $q1)?->amount_paise)->toBe(30_000)
        ->and($lateFeeOf($lateJoiner, $q1)?->amount_paise)->toBe(30_000)
        ->and($lateFeeOf($enrollment, $q1)?->due_date->toDateString())->toBe('2026-04-25');

    // A waived (cancelled) late fee is not raised or charged again once the cap is lifted.
    app(CancelFeeCharge::class)->handle($admin, $lateFeeOf($lateJoiner, $q1) ?? throw new RuntimeException('Missing late fee'), 'Waived by the principal');
    $q1->forceFill(['late_fee_cap_paise' => null])->save();
    CarbonImmutable::setTestNow('2026-04-30 10:00:00');
    $afterWaiver = $applyLateFees->handle($admin, $year, '2026-04-30', $lateHead, $q1);

    expect($afterWaiver->chargesCreated)->toBe(0)
        ->and($afterWaiver->chargesUpdated)->toBe(1)
        ->and($afterWaiver->skippedExistingCount)->toBe(1)
        ->and($lateFeeOf($enrollment, $q1)?->amount_paise)->toBe(75_000)
        ->and($lateFeeOf($lateJoiner, $q1)?->isCancelled())->toBeTrue();

    // Q2 is due on 10 July with no grace: ₹200 for each month or part month after that.
    $q2->forceFill(['late_fee_mode' => LateFeeMode::PerMonth, 'late_fee_paise' => 20_000, 'grace_days' => 0])->save();
    CarbonImmutable::setTestNow('2026-09-20 10:00:00');

    expect($applyLateFees->preview($admin, $year, '2026-07-10', $lateHead, $q2)->chargesCreated)->toBe(0)
        ->and($applyLateFees->preview($admin, $year, '2026-08-10', $lateHead, $q2)->totalAmountPaise)->toBe(40_000)
        ->and($applyLateFees->preview($admin, $year, '2026-08-11', $lateHead, $q2)->totalAmountPaise)->toBe(80_000);

    $applyLateFees->handle($admin, $year, '2026-08-11', $lateHead, $q2);

    // A paid late fee is left alone even though it would now be higher.
    $lateFeeOf($enrollment, $q2)?->update(['paid_paise' => 40_000]);
    $afterPayment = $applyLateFees->handle($admin, $year, '2026-09-20', $lateHead, $q2);

    expect($afterPayment->chargesUpdated)->toBe(1)
        ->and($afterPayment->skippedExistingCount)->toBe(1)
        ->and($lateFeeOf($enrollment, $q2)?->amount_paise)->toBe(40_000)
        ->and($lateFeeOf($lateJoiner, $q2)?->amount_paise)->toBe(60_000);
});

test('the fee counter shows a late fee that is due but not billed and adds it under the late fee head', function () {
    CarbonImmutable::setTestNow('2026-04-20 10:00:00');
    $fx = createFeeCorrectionsFixture();
    ['school' => $school, 'accountant' => $accountant, 'lateHead' => $lateHead, 'enrollment' => $enrollment] = $fx;

    // Without a fee head of the "Late fee" kind the counter has nothing to bill late fees under.
    Livewire::actingAs($accountant)
        ->test(FeesCollect::class, ['enrollmentQueryId' => $enrollment->id])
        ->assertDontSee('data-test="pending-late-fee-notice"', false);

    $lateHead->forceFill(['category' => FeeHeadCategory::LateFee])->save();

    // A cashier who may collect fees but not add charges sees no late fee button and cannot add one.
    $cashierRole = Role::firstOrCreate(['name' => 'CashierOnly', 'guard_name' => 'web', 'school_id' => null]);
    $cashierRole->syncPermissions([SchoolPermission::StudentsView->value, SchoolPermission::FeesView->value, SchoolPermission::FeesCollect->value]);
    $cashier = User::factory()->create();
    Membership::factory()->state(['status' => MembershipStatus::Active])->for($cashier)->for($school)->create();
    setPermissionsTeamId($school->id);
    $cashier->assignRole('CashierOnly');

    Livewire::actingAs($cashier)
        ->test(FeesCollect::class, ['enrollmentQueryId' => $enrollment->id])
        ->assertDontSee('data-test="add-late-fee-button"', false)
        ->call('addLateFee')
        ->assertForbidden();

    expect(FeeCharge::query()->where('kind', FeeChargeKind::LateFee)->exists())->toBeFalse();

    // Q1 (due 10 April, 5 grace days, ₹500 flat) is not late yet for a payment dated within the grace period.
    $counter = Livewire::actingAs($accountant)
        ->test(FeesCollect::class, ['enrollmentQueryId' => $enrollment->id])
        ->set('paidOn', '2026-04-14')
        ->assertDontSee('data-test="pending-late-fee-notice"', false)
        ->set('paidOn', '2026-04-20')
        ->assertSee('data-test="pending-late-fee-notice"', false)
        ->assertSee('Late fee of ₹500.00 is due as of 20/04/2026')
        ->call('addLateFee')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Late fee of ₹500.00 added.')
        ->assertDontSee('data-test="pending-late-fee-notice"', false);

    $lateCharge = FeeCharge::query()->where('kind', FeeChargeKind::LateFee)->sole();

    expect($lateCharge->fee_head_id)->toBe($lateHead->id)
        ->and($lateCharge->enrollment_id)->toBe($enrollment->id)
        ->and($lateCharge->amount_paise)->toBe(50_000)
        ->and(Activity::query()->where('event', 'late_fees_applied')->where('subject_id', $enrollment->id)->exists())->toBeTrue();

    $counter->call('addLateFee')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'No late fee is due for this student.');
});
