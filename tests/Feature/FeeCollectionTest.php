<?php

use App\Actions\Fees\CollectFeePayment;
use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Fees\SaveFeeStructure;
use App\Actions\Fees\UpdateReceiptPrefix;
use App\Enums\FeeChargeKind;
use App\Enums\FeeHeadAppliesTo;
use App\Enums\MembershipStatus;
use App\Enums\PaymentMode;
use App\Enums\SchoolRole;
use App\Events\FeePaymentReceived;
use App\Livewire\Fees\Collect as FeesCollect;
use App\Livewire\Students\Show\Index as StudentShow;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptAllocation;
use App\Models\Guardian;
use App\Models\Membership;
use App\Models\ReceiptSequence;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    FeeReceipt::query();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

/**
 * Provision a user with an active or disabled school membership and role for fee collection tests.
 */
function createFeeCollectMember(School $school, SchoolRole $role, MembershipStatus $status = MembershipStatus::Active): User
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
 * Provision a school, year (2026-27), Class 1, Q1-Q3 instalments, Tuition/Bus heads, and a billed student.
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
 *     student: Student,
 *     enrollment: Enrollment,
 * }
 */
function createFeeCollectionFixture(): array
{
    $school = School::factory()->active()->create();
    $admin = createFeeCollectMember($school, SchoolRole::Admin);
    $accountant = createFeeCollectMember($school, SchoolRole::Accountant);
    $teacher = createFeeCollectMember($school, SchoolRole::Teacher);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $section = Section::factory()->for($school)->for($schoolClass)->for($year)->create(['name' => 'A']);

    $q1 = FeeInstallment::factory()->for($school)->for($year)->create(['name' => 'Q1', 'due_date' => '2026-04-10', 'sort_order' => 1]);
    $q2 = FeeInstallment::factory()->for($school)->for($year)->create(['name' => 'Q2', 'due_date' => '2026-07-10', 'sort_order' => 2]);
    $q3 = FeeInstallment::factory()->for($school)->for($year)->create(['name' => 'Q3', 'due_date' => '2026-10-10', 'sort_order' => 3]);

    $tuition = FeeHead::factory()->for($school)->create([
        'name' => 'Tuition Fee',
        'code' => 'TUI',
        'applies_to' => FeeHeadAppliesTo::All,
        'is_optional' => false,
        'sort_order' => 1,
    ]);

    app(SaveFeeStructure::class)->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_000_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_000_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q3->id, 'amount_paise' => 1_000_000],
    ]);

    $student = Student::factory()->for($school)->create([
        'name' => 'Aarav Sharma',
        'admission_no' => 'ADM-101',
        'admission_date' => '2025-04-01',
    ]);
    $enrollment = Enrollment::factory()->for($school)->for($student)->for($section)->for($year)->create([
        'enrolled_on' => '2026-04-01',
    ]);

    app(GenerateFeeCharges::class)->handle($admin, $year);

    return compact('school', 'admin', 'accountant', 'teacher', 'year', 'schoolClass', 'section', 'q1', 'q2', 'q3', 'tuition', 'student', 'enrollment');
}

test('CollectFeePayment allocates oldest due first, validates manual allocations, and refuses overpayment', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCollectionFixture();
    ['accountant' => $accountant, 'year' => $year, 'q1' => $q1, 'q2' => $q2, 'q3' => $q3, 'enrollment' => $enrollment] = $fx;

    $collect = app(CollectFeePayment::class);

    // 1) Oldest due first: paying ₹15,000 clears Q1 (₹10,000) completely and puts ₹5,000 on Q2.
    $receipt1 = $collect->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 1_500_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
    );

    $q1Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q1->id)->firstOrFail();
    $q2Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q2->id)->firstOrFail();
    $q3Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q3->id)->firstOrFail();

    expect($receipt1->receipt_number)->toBe(1)
        ->and($receipt1->receipt_number_formatted)->toBe('REC/2026-27/0001')
        ->and($receipt1->academic_year_id)->toBe($year->id)
        ->and($q1Charge->paid_paise)->toBe(1_000_000)
        ->and($q1Charge->owedPaise())->toBe(0)
        ->and($q2Charge->paid_paise)->toBe(500_000)
        ->and($q2Charge->owedPaise())->toBe(500_000)
        ->and($q3Charge->paid_paise)->toBe(0);

    // 2) Manual allocation mismatched sum or overpaying an individual charge is refused.
    expect(fn () => $collect->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 500_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
        manualAllocations: [
            ['fee_charge_id' => $q3Charge->id, 'amount_paise' => 400_000],
        ],
    ))->toThrow(ValidationException::class)
        ->and(fn () => $collect->handle(
            actor: $accountant,
            enrollment: $enrollment,
            amountPaise: 600_000,
            paymentMode: PaymentMode::Cash,
            paidOn: '2026-07-15',
            idempotencyKey: strtolower((string) Str::ulid()),
            manualAllocations: [
                ['fee_charge_id' => $q2Charge->id, 'amount_paise' => 600_000],
            ],
        ))->toThrow(ValidationException::class)
        ->and(fn () => $collect->handle(
            actor: $accountant,
            enrollment: $enrollment,
            amountPaise: 1_600_000,
            paymentMode: PaymentMode::Cash,
            paidOn: '2026-07-15',
            idempotencyKey: strtolower((string) Str::ulid()),
        ))->toThrow(ValidationException::class);

    // 3) Valid manual allocation directly onto Q3 succeeds while skipping Q2 balance.
    $receipt2 = $collect->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 1_000_000,
        paymentMode: PaymentMode::Upi,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
        manualAllocations: [
            ['fee_charge_id' => $q3Charge->id, 'amount_paise' => 1_000_000],
        ],
        reference: 'UTR123456789',
    );

    expect($receipt2->receipt_number)->toBe(2)
        ->and($receipt2->receipt_number_formatted)->toBe('REC/2026-27/0002')
        ->and($q3Charge->fresh()->owedPaise())->toBe(0)
        ->and($q2Charge->fresh()->owedPaise())->toBe(500_000);
});

test('CollectFeePayment idempotency key returns original receipt without double-allocating or firing duplicate events', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCollectionFixture();
    ['accountant' => $accountant, 'year' => $year, 'enrollment' => $enrollment] = $fx;

    Event::fake([FeePaymentReceived::class]);

    $key = strtolower((string) Str::ulid());
    $collect = app(CollectFeePayment::class);

    $first = $collect->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 1_000_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: $key,
    );

    $second = $collect->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 1_000_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: $key,
    );

    expect($second->id)->toBe($first->id)
        ->and(FeeReceipt::query()->count())->toBe(1)
        ->and(FeeReceiptAllocation::query()->count())->toBe(1)
        ->and((int) FeeCharge::query()->where('enrollment_id', $enrollment->id)->sum('paid_paise'))->toBe(1_000_000)
        ->and(ReceiptSequence::query()->where('academic_year_id', $year->id)->value('last_number'))->toBe(1);

    Event::assertDispatchedTimes(FeePaymentReceived::class, 1);
    Event::assertDispatched(FeePaymentReceived::class, static fn (FeePaymentReceived $event): bool => $event->feeReceiptId === $first->id);

    // Reusing the same idempotency key with a different amount or mode must fail loudly.
    expect(fn () => $collect->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 900_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: $key,
    ))->toThrow(ValidationException::class)
        ->and(fn () => $collect->handle(
            actor: $accountant,
            enrollment: $enrollment,
            amountPaise: 1_000_000,
            paymentMode: PaymentMode::Upi,
            paidOn: '2026-07-15',
            idempotencyKey: $key,
            reference: 'UTR999',
        ))->toThrow(ValidationException::class);
});

test('Payment mode validations, audit log privacy without reference details, and receipt immutability are enforced', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCollectionFixture();
    ['accountant' => $accountant, 'enrollment' => $enrollment] = $fx;

    $collect = app(CollectFeePayment::class);

    // Non-cash requires reference; Cheque requires reference, bank name, and cheque date.
    expect(fn () => $collect->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 500_000,
        paymentMode: PaymentMode::Upi,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
        reference: null,
    ))->toThrow(ValidationException::class)
        ->and(fn () => $collect->handle(
            actor: $accountant,
            enrollment: $enrollment,
            amountPaise: 500_000,
            paymentMode: PaymentMode::Cheque,
            paidOn: '2026-07-15',
            idempotencyKey: strtolower((string) Str::ulid()),
            reference: 'CHQ-001',
            bankName: null,
            chequeDate: '2026-07-15',
        ))->toThrow(ValidationException::class)
        ->and(fn () => $collect->handle(
            actor: $accountant,
            enrollment: $enrollment,
            amountPaise: 500_000,
            paymentMode: PaymentMode::Cheque,
            paidOn: '2026-07-15',
            idempotencyKey: strtolower((string) Str::ulid()),
            reference: '=CMD',
            bankName: 'SBI',
            chequeDate: '2026-07-15',
        ))->toThrow(ValidationException::class);

    $chequeReceipt = $collect->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 500_000,
        paymentMode: PaymentMode::Cheque,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
        reference: 'CHQ-998877',
        bankName: 'State Bank of India',
        chequeDate: '2026-07-14',
        remarks: 'Counter receipt',
    );

    expect($chequeReceipt->reference)->toBe('CHQ-998877')
        ->and($chequeReceipt->bank_name)->toBe('State Bank of India')
        ->and($chequeReceipt->cheque_date?->toDateString())->toBe('2026-07-14');

    // Audit entry must not leak reference, bank name, or cheque date.
    $audit = Activity::query()->where('log_name', 'fee_receipt')->latest('id')->firstOrFail();
    $propsJson = json_encode($audit->properties);

    expect($audit->event)->toBe('fee_receipt_recorded')
        ->and($audit->description)->not->toContain('CHQ-998877')
        ->and($propsJson)->not->toContain('CHQ-998877')
        ->and($propsJson)->not->toContain('State Bank of India')
        ->and($propsJson)->not->toContain('2026-07-14');

    // Receipts and allocations refuse edits/deletions at model level.
    expect(fn () => $chequeReceipt->update(['amount_paise' => 100_000]))->toThrow(LogicException::class)
        ->and(fn () => $chequeReceipt->delete())->toThrow(LogicException::class)
        ->and(fn () => $chequeReceipt->allocations()->firstOrFail()->update(['amount_paise' => 100_000]))->toThrow(LogicException::class)
        ->and(fn () => $chequeReceipt->allocations()->firstOrFail()->delete())->toThrow(LogicException::class);
});

test('paid_on enforces future prohibition, 7-day limit for fees.collect, open-year flexibility for fees.manage, and closed-year block', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCollectionFixture();
    ['school' => $school, 'admin' => $admin, 'accountant' => $accountant, 'enrollment' => $enrollment] = $fx;

    $closedPriorYear = AcademicYear::factory()->for($school)->closed()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);

    $collect = app(CollectFeePayment::class);

    // Future date rejected for both Accountant and Admin.
    expect(fn () => $collect->handle($accountant, $enrollment, 100_000, PaymentMode::Cash, '2026-07-16', strtolower((string) Str::ulid())))
        ->toThrow(ValidationException::class)
        ->and(fn () => $collect->handle($admin, $enrollment, 100_000, PaymentMode::Cash, '2026-07-16', strtolower((string) Str::ulid())))
        ->toThrow(ValidationException::class);

    // Accountant: 8 days back rejected, 7 days back accepted.
    expect(fn () => $collect->handle($accountant, $enrollment, 100_000, PaymentMode::Cash, '2026-07-07', strtolower((string) Str::ulid())))
        ->toThrow(ValidationException::class);

    $accReceipt = $collect->handle($accountant, $enrollment, 100_000, PaymentMode::Cash, '2026-07-08', strtolower((string) Str::ulid()));
    expect($accReceipt->paid_on->toDateString())->toBe('2026-07-08');

    // Admin (fees.manage): > 7 days back in same open year accepted; date in closed prior year refused.
    $adminReceipt = $collect->handle($admin, $enrollment, 100_000, PaymentMode::Cash, '2026-04-05', strtolower((string) Str::ulid()));
    expect($adminReceipt->paid_on->toDateString())->toBe('2026-04-05');

    expect(fn () => $collect->handle($admin, $enrollment, 100_000, PaymentMode::Cash, $closedPriorYear->ends_on->toDateString(), strtolower((string) Str::ulid())))
        ->toThrow(ValidationException::class);
});

test('CollectFeePayment collects arrears from a closed prior year using the receipt sequence of the year paid_on falls in', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCollectionFixture();
    ['school' => $school, 'admin' => $admin, 'accountant' => $accountant, 'year' => $year2026, 'schoolClass' => $schoolClass, 'tuition' => $tuition, 'student' => $student] = $fx;

    $year2025 = AcademicYear::factory()->for($school)->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);
    $sec2025 = Section::factory()->for($school)->for($schoolClass)->for($year2025)->create(['name' => 'A']);
    $inst2025 = FeeInstallment::factory()->for($school)->for($year2025)->create(['name' => 'Q4', 'due_date' => '2026-01-10', 'sort_order' => 1]);
    $enr2025 = Enrollment::factory()->for($school)->for($student)->for($sec2025)->for($year2025)->create([
        'enrolled_on' => '2025-04-01',
    ]);

    $arrearCharge = FeeCharge::factory()->for($school)->create([
        'academic_year_id' => $year2025->id,
        'enrollment_id' => $enr2025->id,
        'fee_head_id' => $tuition->id,
        'fee_installment_id' => $inst2025->id,
        'kind' => FeeChargeKind::Structure,
        'amount_paise' => 750_000,
        'paid_paise' => 0,
        'due_date' => '2026-01-10',
        'created_by' => $admin->id,
    ]);

    // Close 2025-26 cleanly before collecting the arrear in 2026-27.
    $year2025->closed_at = now();
    $year2025->save();

    $receipt = app(CollectFeePayment::class)->handle(
        actor: $accountant,
        enrollment: $enr2025,
        amountPaise: 750_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
    );

    expect($receipt->academic_year_id)->toBe($year2026->id)
        ->and($receipt->enrollment_id)->toBe($enr2025->id)
        ->and($receipt->receipt_number_formatted)->toBe('REC/2026-27/0001')
        ->and($arrearCharge->fresh()->owedPaise())->toBe(0);
});

test('Receipt A5 print view displays amount in words, DUPLICATE watermark on reprint, CANCELLED watermark, and enforces RBAC and tenant isolation', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCollectionFixture();
    ['school' => $school, 'admin' => $admin, 'accountant' => $accountant, 'teacher' => $teacher, 'student' => $student, 'enrollment' => $enrollment] = $fx;

    $disabledAccountant = createFeeCollectMember($school, SchoolRole::Accountant, MembershipStatus::Disabled);

    $receipt = app(CollectFeePayment::class)->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 1_250_050,
        paymentMode: PaymentMode::Upi,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
        reference: 'UTR999111',
    );

    $printUrl = route('fees.receipts.print', ['school' => $school->id, 'receipt' => $receipt->id]);
    $recordPrintUrl = route('fees.receipts.record-print', ['school' => $school->id, 'receipt' => $receipt->id]);

    // 1) Initial GET print view is strictly read-only: renders ORIGINAL without mutating print_count.
    $this->actingAs($accountant)
        ->get($printUrl)
        ->assertOk()
        ->assertSee($receipt->receipt_number_formatted)
        ->assertSee(Money::inWords(1_250_050))
        ->assertSee('UTR999111')
        ->assertSee('ORIGINAL')
        ->assertDontSee('<div class="watermark watermark-duplicate"', false)
        ->assertDontSee('<div class="watermark watermark-cancelled"', false);

    expect($receipt->fresh()->print_count)->toBe(0);

    // Explicitly passing ?duplicate=1 renders DUPLICATE without mutating print_count.
    $this->actingAs($accountant)
        ->get($printUrl.'?duplicate=1')
        ->assertOk()
        ->assertSee('<div class="watermark watermark-duplicate" data-test="receipt-duplicate-watermark">DUPLICATE</div>', false)
        ->assertSee('(DUPLICATE)');

    expect($receipt->fresh()->print_count)->toBe(0);

    // 2) POST record-print increments print_count to 1, after which subsequent GETs show DUPLICATE.
    $this->actingAs($accountant)
        ->postJson($recordPrintUrl)
        ->assertOk()
        ->assertJson([
            'print_count' => 1,
            'was_already_printed' => false,
        ]);

    expect($receipt->fresh()->print_count)->toBe(1);

    $this->actingAs($accountant)
        ->get($printUrl)
        ->assertOk()
        ->assertSee('<div class="watermark watermark-duplicate" data-test="receipt-duplicate-watermark">DUPLICATE</div>', false)
        ->assertSee('(DUPLICATE)');

    $this->actingAs($accountant)
        ->postJson($recordPrintUrl)
        ->assertOk()
        ->assertJson([
            'print_count' => 2,
            'was_already_printed' => true,
        ]);

    expect($receipt->fresh()->print_count)->toBe(2);

    // 3) Cancelled receipt displays CANCELLED watermark (ready for Step 4).
    $receipt->cancelled_at = now();
    $receipt->cancelled_by = $admin->id;
    $receipt->cancel_reason = 'Cheque bounced';
    $receipt->save();

    $this->actingAs($admin)
        ->get($printUrl)
        ->assertOk()
        ->assertSee('data-test="receipt-cancelled-watermark"', false)
        ->assertSee('CANCELLED')
        ->assertSee('Cheque bounced');

    // 4) Teacher and disabled Accountant are refused on collect & print (both GET and POST); Accountant sees Collect in sidebar without Fee setup.
    $this->actingAs($teacher)->get($printUrl)->assertForbidden();
    $this->actingAs($teacher)->postJson($recordPrintUrl)->assertForbidden();
    $this->actingAs($teacher)->get(route('fees.collect', ['school' => $school->id]))->assertForbidden();
    $this->actingAs($teacher)->get(route('dashboard', ['school' => $school->id]))
        ->assertDontSee('data-test="sidebar-collect-fees"', false)
        ->assertDontSee('data-test="sidebar-fee-reports"', false)
        ->assertDontSee('data-test="sidebar-fee-setup"', false);

    $this->actingAs($disabledAccountant)->get($printUrl)->assertNotFound();
    $this->actingAs($disabledAccountant)->postJson($recordPrintUrl)->assertNotFound();
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    expect(fn () => app(CollectFeePayment::class)->handle($disabledAccountant, $enrollment, 100_000, PaymentMode::Cash, '2026-07-15', strtolower((string) Str::ulid())))
        ->toThrow(AuthorizationException::class);

    $this->actingAs($accountant)
        ->get(route('fees.collect', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="sidebar-collect-fees"', false)
        ->assertSee('Collect fees')
        ->assertDontSee('data-test="sidebar-fee-setup"', false)
        ->assertDontSee('Fee setup');

    // 5) Cross-school user gets 404 on another school's receipt print & record-print routes and cross-school Collect action throws ModelNotFoundException.
    $otherSchool = School::factory()->active()->create();
    $otherAdmin = createFeeCollectMember($otherSchool, SchoolRole::Admin);

    $this->actingAs($otherAdmin)->get($printUrl)->assertNotFound();
    $this->actingAs($otherAdmin)->postJson($recordPrintUrl)->assertNotFound();

    // Verify receipt rows also reject empty allocation at DB constraint level cleanly when enforced.
    $otherReceiptUrl = route('fees.receipts.print', ['school' => $otherSchool->id, 'receipt' => $receipt->id]);
    $this->actingAs($otherAdmin)->get($otherReceiptUrl)->assertNotFound();

    CurrentSchool::set($otherSchool);
    setPermissionsTeamId($otherSchool->id);
    expect(fn () => app(CollectFeePayment::class)->handle($otherAdmin, $enrollment, 100_000, PaymentMode::Cash, '2026-07-15', strtolower((string) Str::ulid())))
        ->toThrow(ModelNotFoundException::class);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    // Unique idempotency key constraint also protects directly at DB level.
    expect(fn () => DB::table('fee_receipts')->insert([
        'id' => strtolower((string) Str::ulid()),
        'school_id' => $school->id,
        'academic_year_id' => $fx['year']->id,
        'enrollment_id' => $enrollment->id,
        'receipt_number' => 999,
        'receipt_number_formatted' => 'REC/2026-27/0999',
        'idempotency_key' => $receipt->idempotency_key,
        'paid_on' => '2026-07-15',
        'amount_paise' => 100_000,
        'payment_mode' => PaymentMode::Cash->value,
        'collected_by' => $accountant->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

test('Fees\Collect keyboard-first UI and Students\Show Receipts ledger integrate seamlessly', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCollectionFixture();
    ['school' => $school, 'accountant' => $accountant, 'student' => $student, 'enrollment' => $enrollment] = $fx;

    $collectComponent = Livewire::actingAs($accountant)
        ->test(FeesCollect::class)
        ->assertOk();

    $initialKey = $collectComponent->get('idempotencyKey');
    expect($initialKey)->not->toBe('');

    $collectComponent->set('search', 'ADM-101')
        ->call('selectFirstSearchResult')
        ->assertSet('selectedEnrollmentId', $enrollment->id)
        ->assertSee('₹30,000.00')
        ->set('amountInput', '10,000')
        ->set('paymentMode', PaymentMode::Cash->value)
        ->call('collectPayment')
        ->assertHasNoErrors()
        ->assertSee('REC/2026-27/0001')
        ->assertSee('data-test="print-last-receipt-link"', false);

    // Submitting refreshed idempotencyKey and remaining balance updated live.
    expect($collectComponent->get('idempotencyKey'))->not->toBe($initialKey)
        ->and($collectComponent->get('lastReceiptNumber'))->toBe('REC/2026-27/0001')
        ->and($collectComponent->get('amountInput'))->toBe('20000');

    // Students\Show Fees tab lists the recorded receipt and Print A5 link (plus Collect fee button for remaining balance).
    Livewire::actingAs($accountant)
        ->test(StudentShow::class, ['student' => $student])
        ->call('setTab', 'fees')
        ->assertSee('data-test="student-receipts-section"', false)
        ->assertSee('data-test="ledger-collect-fee-button"', false)
        ->assertSee('REC/2026-27/0001')
        ->assertSee('₹10,000.00');
});

test('Receipt numbering rolls back gaplessly on failure, runs independently across schools, and respects custom prefix updates', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx1 = createFeeCollectionFixture();
    ['school' => $school1, 'admin' => $admin1, 'accountant' => $accountant1, 'year' => $year1, 'enrollment' => $enrollment1] = $fx1;

    $collect = app(CollectFeePayment::class);

    // 1) Simulate a transaction failure right after ReceiptSequence increments inside CollectFeePayment.
    $shouldFailOnce = true;
    FeeReceipt::creating(static function () use (&$shouldFailOnce): void {
        if ($shouldFailOnce) {
            $shouldFailOnce = false;
            throw new RuntimeException('Simulated post-sequence failure');
        }
    });

    expect(fn () => $collect->handle(
        actor: $accountant1,
        enrollment: $enrollment1,
        amountPaise: 500_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
    ))->toThrow(RuntimeException::class);

    // Sequence rolled back cleanly to 0, so the next receipt is still 0001 with zero gap.
    expect((int) ReceiptSequence::query()->where('academic_year_id', $year1->id)->value('last_number'))->toBe(0);

    $receipt1 = $collect->handle(
        actor: $accountant1,
        enrollment: $enrollment1,
        amountPaise: 500_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
    );

    expect($receipt1->receipt_number)->toBe(1)
        ->and($receipt1->receipt_number_formatted)->toBe('REC/2026-27/0001');

    // 2) Updating receipt prefix affects only newly issued receipts and validates format cleanly.
    expect(fn () => app(UpdateReceiptPrefix::class)->handle($accountant1, 'NEW'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(UpdateReceiptPrefix::class)->handle($admin1, 'INVALID PREFIX'))->toThrow(ValidationException::class)
        ->and(fn () => app(UpdateReceiptPrefix::class)->handle($admin1, 'TOO_LONG_PREFIX_123'))->toThrow(ValidationException::class);

    app(UpdateReceiptPrefix::class)->handle($admin1, 'vps');

    $receipt2 = $collect->handle(
        actor: $accountant1,
        enrollment: $enrollment1,
        amountPaise: 500_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
    );

    expect($receipt1->fresh()->receipt_number_formatted)->toBe('REC/2026-27/0001')
        ->and($receipt2->receipt_number)->toBe(2)
        ->and($receipt2->receipt_number_formatted)->toBe('VPS/2026-27/0002');

    // 3) Policy backdatePayment distinguishes Accountant (false) from Admin (true).
    expect($accountant1->can('backdatePayment', FeeReceipt::class))->toBeFalse()
        ->and($admin1->can('backdatePayment', FeeReceipt::class))->toBeTrue();

    // 4) Independent second school gets its own sequence starting at 0001.
    $fx2 = createFeeCollectionFixture();
    $school2Receipt = app(CollectFeePayment::class)->handle(
        actor: $fx2['accountant'],
        enrollment: $fx2['enrollment'],
        amountPaise: 500_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
    );

    expect($school2Receipt->receipt_number)->toBe(1)
        ->and($school2Receipt->receipt_number_formatted)->toBe('REC/2026-27/0001');
});

test('CollectFeePayment records a payment dated on the first day of the academic year', function () {
    CarbonImmutable::setTestNow('2026-04-01 10:00:00');
    ['accountant' => $accountant, 'year' => $year, 'enrollment' => $enrollment] = createFeeCollectionFixture();

    $receipt = app(CollectFeePayment::class)->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 1_000_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-04-01',
        idempotencyKey: strtolower((string) Str::ulid()),
    );

    expect($receipt->academic_year_id)->toBe($year->id)
        ->and($receipt->paid_on->toDateString())->toBe('2026-04-01');
});

test('Parent receipt print view preserves office counter ORIGINAL status while denying parent access to staff receipt routes', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCollectionFixture();
    ['school' => $school, 'accountant' => $accountant, 'student' => $student, 'enrollment' => $enrollment] = $fx;

    $parent = createFeeCollectMember($school, SchoolRole::Parent);

    CurrentSchool::set($school);
    $guardian = Guardian::factory()->for($school)->create(['user_id' => $parent->id]);
    StudentGuardian::factory()->for($school)->for($student)->for($guardian)->primary()->create();

    $receipt = app(CollectFeePayment::class)->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 1_000_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
        remarks: 'COUNTER_ONLY_INTERNAL_NOTE',
    );
    CurrentSchool::forget();

    // Parent prints via parent.receipts.print without incrementing print_count or exposing remarks/recordPrint.
    $this->actingAs($parent)
        ->get(route('parent.receipts.print', ['school' => $school->id, 'receipt' => $receipt->id]))
        ->assertOk()
        ->assertSee($receipt->receipt_number_formatted)
        ->assertSee('(PARENT COPY)')
        ->assertDontSee('COUNTER_ONLY_INTERNAL_NOTE')
        ->assertDontSee('record-and-print-btn');

    expect($receipt->fresh()->print_count)->toBe(0);

    // Parent is denied access to staff print and record-print endpoints.
    $this->actingAs($parent)
        ->get(route('fees.receipts.print', ['school' => $school->id, 'receipt' => $receipt->id]))
        ->assertForbidden();
    $this->actingAs($parent)
        ->postJson(route('fees.receipts.record-print', ['school' => $school->id, 'receipt' => $receipt->id]))
        ->assertForbidden();

    expect($receipt->fresh()->print_count)->toBe(0);

    // Office counter still gets ORIGINAL and was_already_printed = false on first staff print.
    $this->actingAs($accountant)
        ->get(route('fees.receipts.print', ['school' => $school->id, 'receipt' => $receipt->id]))
        ->assertOk()
        ->assertSee('(ORIGINAL)');

    $this->actingAs($accountant)
        ->postJson(route('fees.receipts.record-print', ['school' => $school->id, 'receipt' => $receipt->id]))
        ->assertOk()
        ->assertJson([
            'print_count' => 1,
            'was_already_printed' => false,
        ]);
});

test('receipt print pages are not cached and check fee access before looking up the receipt', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCollectionFixture();
    ['school' => $school, 'accountant' => $accountant, 'teacher' => $teacher, 'enrollment' => $enrollment] = $fx;

    $receipt = app(CollectFeePayment::class)->handle(
        actor: $accountant,
        enrollment: $enrollment,
        amountPaise: 500_000,
        paymentMode: PaymentMode::Cash,
        paidOn: '2026-07-15',
        idempotencyKey: strtolower((string) Str::ulid()),
    );

    $response = $this->actingAs($accountant)
        ->get(route('fees.receipts.print', ['school' => $school->id, 'receipt' => $receipt->id]))
        ->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    // Staff without fees.view get 403 for real and unknown receipt IDs alike, so IDs cannot be probed.
    $this->actingAs($teacher)
        ->get(route('fees.receipts.print', ['school' => $school->id, 'receipt' => $receipt->id]))
        ->assertForbidden();

    $this->actingAs($teacher)
        ->get(route('fees.receipts.print', ['school' => $school->id, 'receipt' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']))
        ->assertForbidden();
});

test('collect screen ignores tampered input and runs no search until text is typed', function () {
    CarbonImmutable::setTestNow('2026-07-15 10:00:00');
    $fx = createFeeCollectionFixture();
    ['accountant' => $accountant, 'enrollment' => $enrollment] = $fx;

    $component = Livewire::withQueryParams(['enrollment' => ['not-a-ulid']])
        ->actingAs($accountant)
        ->test(FeesCollect::class)
        ->assertOk()
        ->assertSet('enrollmentQueryId', '')
        ->assertSet('selectedEnrollmentId', '')
        ->assertSee('data-test="collect-search-empty"', false);

    expect($component->get('searchEnrollments'))->toHaveCount(0);

    $component->set('search', ['ADM-101'])
        ->assertSet('search', '')
        ->set('search', 'ADM-101');

    expect($component->get('searchEnrollments')->pluck('id')->all())->toBe([$enrollment->id]);

    $component->call('selectEnrollment', $enrollment->id)
        ->set('paymentMode', ['cash'])
        ->assertSet('paymentMode', PaymentMode::Cash->value)
        ->set('allocationMode', 'bogus')
        ->assertSet('allocationMode', 'auto')
        ->set('manualInputs', 'not-an-array')
        ->assertSet('manualInputs', [])
        ->set('amountInput', ['10000'])
        ->call('collectPayment')
        ->assertHasErrors(['amountInput']);
});
