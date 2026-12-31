<?php

use App\Actions\Fees\CancelFeeReceipt;
use App\Actions\Fees\CancelFeeRefund;
use App\Actions\Fees\CollectFeePayment;
use App\Actions\Fees\RecordFeeRefund;
use App\Actions\Fees\Reports\GetDayBookReport;
use App\Enums\EnrollmentStatus;
use App\Enums\FeeChargeKind;
use App\Enums\FeeHeadCategory;
use App\Enums\PaymentMode;
use App\Enums\SchoolRole;
use App\Livewire\Students\Fees\CancelRefundModal;
use App\Livewire\Students\Fees\RefundModal;
use App\Livewire\Students\Show\Fees as StudentShowFees;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeReceipt;
use App\Models\FeeRefund;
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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    CarbonImmutable::setTestNow('2026-06-15 10:00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

/**
 * Create a user with an active membership in the school and the given role.
 */
function createFeeRefundsMember(School $school, SchoolRole $role): User
{
    $user = User::factory()->create();
    Membership::factory()->active()->for($user)->for($school)->create();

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
function actInSchoolForFeeRefunds(User $user, School $school): void
{
    test()->actingAs($user);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
}

/**
 * Add a charge without an instalment to the enrollment.
 */
function addFeeRefundsCharge(Enrollment $enrollment, FeeHead $feeHead, int $amountPaise, User $createdBy): FeeCharge
{
    return FeeCharge::factory()->create([
        'school_id' => $enrollment->school_id,
        'academic_year_id' => $enrollment->academic_year_id,
        'enrollment_id' => $enrollment->id,
        'fee_head_id' => $feeHead->id,
        'fee_installment_id' => null,
        'kind' => FeeChargeKind::Manual,
        'amount_paise' => $amountPaise,
        'due_date' => '2026-04-10',
        'created_by' => $createdBy->id,
    ]);
}

/**
 * Build a school whose student Kabir paid a ₹5,000 caution deposit and ₹10,000 tuition in one receipt.
 *
 * @return array{school: School, admin: User, accountant: User, teacher: User, year: AcademicYear, student: Student, enrollment: Enrollment, deposit: FeeCharge, tuition: FeeCharge, receipt: FeeReceipt}
 */
function feeRefundsSchool(): array
{
    $school = School::factory()->active()->create();
    $admin = createFeeRefundsMember($school, SchoolRole::Admin);
    $accountant = createFeeRefundsMember($school, SchoolRole::Accountant);
    $teacher = createFeeRefundsMember($school, SchoolRole::Teacher);

    actInSchoolForFeeRefunds($accountant, $school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31']);
    $class5 = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);
    $section = Section::factory()->for($school)->for($year)->for($class5)->create(['name' => 'A']);
    $depositHead = FeeHead::factory()->for($school)->create(['name' => 'Caution deposit', 'code' => 'DEP', 'category' => FeeHeadCategory::Deposit, 'is_refundable' => true, 'sort_order' => 2]);
    $tuitionHead = FeeHead::factory()->for($school)->create(['name' => 'Tuition fee', 'code' => 'TUI', 'category' => FeeHeadCategory::Tuition, 'sort_order' => 1]);
    $student = Student::factory()->for($school)->create(['name' => 'Kabir Das', 'admission_no' => 'ADM-501']);
    $enrollment = Enrollment::factory()->forSection($section)->create(['student_id' => $student->id, 'roll_number' => 1]);
    $deposit = addFeeRefundsCharge($enrollment, $depositHead, 500_000, $accountant);
    $tuition = addFeeRefundsCharge($enrollment, $tuitionHead, 1_000_000, $accountant);
    CarbonImmutable::setTestNow('2026-04-15 10:00:00');
    $receipt = app(CollectFeePayment::class)->handle($accountant, $enrollment, 1_500_000, PaymentMode::Cash, '2026-04-15', strtolower((string) Str::ulid()));
    CarbonImmutable::setTestNow('2026-06-15 10:00:00');

    return compact('school', 'admin', 'accountant', 'teacher', 'year', 'student', 'enrollment', 'deposit', 'tuition', 'receipt');
}

/**
 * Refund the given paise against each charge in cash on the given date.
 *
 * @param  array<string, int>  $paiseByCharge
 */
function refundFeeCharges(User $actor, Enrollment $enrollment, array $paiseByCharge, string $refundedOn = '2026-06-15', ?string $idempotencyKey = null): FeeRefund
{
    $lines = [];

    foreach ($paiseByCharge as $chargeId => $amountPaise) {
        $lines[] = ['fee_charge_id' => $chargeId, 'amount_paise' => $amountPaise];
    }

    return app(RecordFeeRefund::class)->handle($actor, $enrollment, $lines, PaymentMode::Cash, $refundedOn, $idempotencyKey ?? strtolower((string) Str::ulid()), null, 'Caution deposit returned on leaving');
}

test('only staff allowed to refund record refunds, in their own school, while fee viewers can print the voucher', function () {
    $setup = feeRefundsSchool();
    $otherSchool = School::factory()->active()->create();
    $otherAdmin = createFeeRefundsMember($otherSchool, SchoolRole::Admin);

    actInSchoolForFeeRefunds($setup['accountant'], $setup['school']);

    expect(fn () => refundFeeCharges($setup['accountant'], $setup['enrollment'], [$setup['deposit']->id => 500_000]))
        ->toThrow(AuthorizationException::class);

    actInSchoolForFeeRefunds($otherAdmin, $otherSchool);

    expect(fn () => refundFeeCharges($otherAdmin, $setup['enrollment'], [$setup['deposit']->id => 500_000]))
        ->toThrow(ModelNotFoundException::class);

    actInSchoolForFeeRefunds($setup['admin'], $setup['school']);
    $refund = refundFeeCharges($setup['admin'], $setup['enrollment'], [$setup['deposit']->id => 450_000]);

    actInSchoolForFeeRefunds($setup['accountant'], $setup['school']);
    $this->get(route('fees.refunds.print', ['school' => $setup['school']->id, 'refund' => $refund->id]))
        ->assertOk()
        ->assertSee('Fee Refund Voucher')
        ->assertSee('REC/RF/2026-27/0001')
        ->assertSee('Four Thousand Five Hundred');

    actInSchoolForFeeRefunds($setup['teacher'], $setup['school']);
    $this->get(route('fees.refunds.print', ['school' => $setup['school']->id, 'refund' => $refund->id]))->assertForbidden();
});

test('a refund pays money back without reopening the charge, numbers vouchers per year, and logs each voucher once', function () {
    $setup = feeRefundsSchool();
    ['admin' => $admin, 'enrollment' => $enrollment, 'deposit' => $deposit, 'tuition' => $tuition] = $setup;
    actInSchoolForFeeRefunds($admin, $setup['school']);
    $idempotencyKey = strtolower((string) Str::ulid());

    $first = refundFeeCharges($admin, $enrollment, [$deposit->id => 450_000], idempotencyKey: $idempotencyKey);
    $repeat = refundFeeCharges($admin, $enrollment, [$deposit->id => 450_000], idempotencyKey: $idempotencyKey);
    $second = refundFeeCharges($admin, $enrollment, [$deposit->id => 50_000, $tuition->id => 200_000]);

    expect($repeat->id)->toBe($first->id)
        ->and($first->refund_number_formatted)->toBe('REC/RF/2026-27/0001')
        ->and($second->refund_number_formatted)->toBe('REC/RF/2026-27/0002')
        ->and($second->amount_paise)->toBe(250_000)
        ->and($second->lines)->toHaveCount(2)
        ->and($deposit->refresh()->refunded_paise)->toBe(500_000)
        ->and($deposit->paid_paise)->toBe(500_000)
        ->and($deposit->owedPaise())->toBe(0)
        ->and($tuition->refresh()->refundablePaise())->toBe(800_000)
        ->and(Activity::query()->where('event', 'fee_refund_recorded')->count())->toBe(2)
        ->and(fn () => refundFeeCharges($admin, $enrollment, [$deposit->id => 100_000], idempotencyKey: $idempotencyKey))
        ->toThrow(ValidationException::class, 'This refund was already recorded as REC/RF/2026-27/0001');
});

test('a refund is refused beyond what was paid, against other students\' or cancelled charges, and with unusable details', function () {
    $setup = feeRefundsSchool();
    ['admin' => $admin, 'enrollment' => $enrollment, 'deposit' => $deposit] = $setup;
    actInSchoolForFeeRefunds($admin, $setup['school']);
    $otherEnrollment = Enrollment::factory()->forSection($enrollment->section)->create(['roll_number' => 2]);
    $otherCharge = addFeeRefundsCharge($otherEnrollment, $deposit->feeHead, 500_000, $admin);
    $unpaidCharge = addFeeRefundsCharge($enrollment, $deposit->feeHead, 300_000, $admin);
    $unpaidCharge->forceFill(['cancelled_at' => now(), 'cancelled_by' => $admin->id, 'cancel_reason' => 'Billed twice'])->save();
    $refund = static fn (array $lines, PaymentMode $mode = PaymentMode::Cash, string $date = '2026-06-15', ?string $reference = null, string $reason = 'Caution deposit returned') => app(RecordFeeRefund::class)
        ->handle($admin, $enrollment, $lines, $mode, $date, strtolower((string) Str::ulid()), $reference, $reason);

    expect(fn () => $refund([['fee_charge_id' => $deposit->id, 'amount_paise' => 500_001]]))->toThrow(ValidationException::class, 'At most ₹5,000.00 of Caution deposit can be refunded.')
        ->and(fn () => $refund([['fee_charge_id' => $otherCharge->id, 'amount_paise' => 1_000]]))->toThrow(ValidationException::class, 'it was cancelled or belongs to another student')
        ->and(fn () => $refund([['fee_charge_id' => $unpaidCharge->id, 'amount_paise' => 1_000]]))->toThrow(ValidationException::class, 'it was cancelled or belongs to another student')
        ->and(fn () => $refund([['fee_charge_id' => $deposit->id, 'amount_paise' => 0]]))->toThrow(ValidationException::class, 'Enter the amount to refund against at least one charge.')
        ->and(fn () => $refund([['fee_charge_id' => $deposit->id, 'amount_paise' => 100], ['fee_charge_id' => $deposit->id, 'amount_paise' => 100]]))->toThrow(ValidationException::class, 'The refund lines could not be read.')
        ->and(fn () => $refund([['fee_charge_id' => $deposit->id, 'amount_paise' => 100]], PaymentMode::Cheque))->toThrow(ValidationException::class, 'Please enter the Cheque number.')
        ->and(fn () => $refund([['fee_charge_id' => $deposit->id, 'amount_paise' => 100]], date: '2026-06-16'))->toThrow(ValidationException::class, 'Refund date cannot be in the future.')
        ->and(fn () => $refund([['fee_charge_id' => $deposit->id, 'amount_paise' => 100]], date: '2026-03-31'))->toThrow(ValidationException::class, 'The refund date must fall within an academic year.')
        ->and(fn () => $refund([['fee_charge_id' => $deposit->id, 'amount_paise' => 100]], reason: 'No'))->toThrow(ValidationException::class, 'The reason must be at least 5 characters.')
        ->and($deposit->refresh()->refunded_paise)->toBe(0);

    $setup['year']->is_current = false;
    $setup['year']->closed_at = now();
    $setup['year']->save();

    expect(fn () => $refund([['fee_charge_id' => $deposit->id, 'amount_paise' => 100]]))->toThrow(ValidationException::class, 'Refunds cannot be recorded in a closed academic year.');
});

test('a receipt whose money was refunded cannot be cancelled until the refund is cancelled', function () {
    $setup = feeRefundsSchool();
    ['admin' => $admin, 'enrollment' => $enrollment, 'deposit' => $deposit, 'receipt' => $receipt] = $setup;
    actInSchoolForFeeRefunds($admin, $setup['school']);
    $refund = refundFeeCharges($admin, $enrollment, [$deposit->id => 500_000]);

    expect(fn () => app(CancelFeeReceipt::class)->handle($admin, $receipt, 'Cheque bounced at the bank'))
        ->toThrow(ValidationException::class, 'Part of what this receipt paid towards Caution deposit was refunded later. Cancel that refund first.')
        ->and($receipt->refresh()->isCancelled())->toBeFalse();

    app(CancelFeeRefund::class)->handle($admin, $refund, 'Recorded against the wrong student');

    expect($deposit->refresh()->refunded_paise)->toBe(0)
        ->and($refund->refresh()->isCancelled())->toBeTrue()
        ->and(fn () => app(CancelFeeRefund::class)->handle($admin, $refund, 'Recorded against the wrong student'))
        ->toThrow(ValidationException::class, 'This refund has already been cancelled.')
        ->and(fn () => app(CancelFeeRefund::class)->handle($admin, $refund, 'Too short'))
        ->toThrow(ValidationException::class);

    app(CancelFeeReceipt::class)->handle($admin, $receipt, 'Cheque bounced at the bank');

    expect($deposit->refresh()->paid_paise)->toBe(0);
});

test('the day book lists refunds paid in the range and nets them off the collection', function () {
    $setup = feeRefundsSchool();
    actInSchoolForFeeRefunds($setup['admin'], $setup['school']);
    refundFeeCharges($setup['admin'], $setup['enrollment'], [$setup['deposit']->id => 500_000], '2026-04-20');
    $cancelled = refundFeeCharges($setup['admin'], $setup['enrollment'], [$setup['tuition']->id => 100_000], '2026-04-21');
    app(CancelFeeRefund::class)->handle($setup['admin'], $cancelled, 'Recorded against the wrong student');

    $report = app(GetDayBookReport::class)->handle($setup['admin'], '2026-04-01', '2026-04-30');

    expect($report['total_collected_paise'])->toBe(1_500_000)
        ->and($report['refund_count'])->toBe(1)
        ->and($report['total_refunded_paise'])->toBe(500_000)
        ->and($report['net_collected_paise'])->toBe(1_000_000)
        ->and($report['refunds'][0]['refund_number_formatted'])->toBe('REC/RF/2026-27/0001')
        ->and($report['refunds'][0]['student_name'])->toBe('Kabir Das');
});

test('fee staff record and cancel refunds from the student fees tab, which flags deposits held for a student who left', function () {
    $setup = feeRefundsSchool();
    ['admin' => $admin, 'enrollment' => $enrollment, 'deposit' => $deposit, 'student' => $student] = $setup;
    $enrollment->update(['status' => EnrollmentStatus::Left, 'left_on' => '2026-06-10']);
    actInSchoolForFeeRefunds($admin, $setup['school']);

    Livewire::test(StudentShowFees::class, ['student' => $student])
        ->assertSee('This student has left, and ₹5,000.00 of refundable deposits is still held')
        ->assertSee('Record refund');

    Livewire::test(RefundModal::class, ['studentId' => $student->id])
        ->call('openModal', $enrollment->id)
        ->assertSet('showModal', true)
        ->assertSee('Refundable deposit')
        ->call('refundInFull', $deposit->id)
        ->assertSet("amounts.{$deposit->id}", '5000')
        ->set('reason', 'No')
        ->call('save')
        ->assertHasErrors(['reason'])
        ->set("amounts.{$deposit->id}", '6000')
        ->set('reason', 'Caution deposit returned on leaving')
        ->call('save')
        ->assertHasErrors(["amounts.{$deposit->id}"])
        ->set("amounts.{$deposit->id}", '5000')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showModal', false)
        ->assertDispatched(StudentShowFees::LEDGER_CHANGED_EVENT);

    $refund = FeeRefund::query()->sole();

    Livewire::test(StudentShowFees::class, ['student' => $student])
        ->assertDontSee('of refundable deposits is still held')
        ->assertSee('REC/RF/2026-27/0001')
        ->assertSee('₹5,000.00 refunded');

    Livewire::test(CancelRefundModal::class, ['studentId' => $student->id])
        ->call('openModal', $refund->id)
        ->set('reason', 'Recorded against the wrong student')
        ->call('confirm')
        ->assertHasNoErrors()
        ->assertSet('showModal', false);

    expect($deposit->refresh()->refunded_paise)->toBe(0);

    actInSchoolForFeeRefunds($setup['accountant'], $setup['school']);

    Livewire::test(StudentShowFees::class, ['student' => $student])
        ->assertDontSee('Record refund');
});
