<?php

use App\Actions\Fees\AssignEnrollmentConcession;
use App\Actions\Fees\CancelFeeCharge;
use App\Actions\Fees\CancelFeeReceipt;
use App\Actions\Fees\CollectFeePayment;
use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Fees\Reports\ExportFeeReportXlsx;
use App\Actions\Fees\Reports\GetClassSummaryReport;
use App\Actions\Fees\Reports\GetDayBookReport;
use App\Actions\Fees\Reports\GetDefaultersReport;
use App\Actions\Fees\SaveFeeStructure;
use App\Enums\ConcessionKind;
use App\Enums\FeeHeadAppliesTo;
use App\Enums\MembershipStatus;
use App\Enums\PaymentMode;
use App\Enums\SchoolRole;
use App\Livewire\Fees\Reports\ClassSummary as FeeClassSummaryReport;
use App\Livewire\Fees\Reports\DayBook as FeeDayBookReport;
use App\Livewire\Fees\Reports\Defaulters as FeeDefaultersReport;
use App\Livewire\Fees\Reports\HeadWise as FeeHeadWiseReport;
use App\Livewire\Fees\Reports\Index as FeesReports;
use App\Models\AcademicYear;
use App\Models\ConcessionType;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\Guardian;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Support\Spreadsheet;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
 * Provision a user with an active or disabled school membership and role for fee report tests.
 */
function createFeeReportsMember(School $school, SchoolRole $role, string $name = 'Staff User', MembershipStatus $status = MembershipStatus::Active): User
{
    $user = User::factory()->create(['name' => $name]);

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
 * Read every cell row from an exported XLSX file for verification.
 *
 * @return list<list<mixed>>
 */
function readFeeReportXlsxRows(string $path): array
{
    $reader = Spreadsheet::openXlsxReader($path);
    $rows = [];

    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }

            break;
        }
    } finally {
        $reader->close();
    }

    return $rows;
}

/**
 * Provision a school with 2 classes, sections, Q1-Q2 instalments, and tuition head for report tests.
 *
 * @return array{
 *     school: School,
 *     owner: User,
 *     admin: User,
 *     accountant: User,
 *     teacher: User,
 *     year: AcademicYear,
 *     class1: SchoolClass,
 *     class2: SchoolClass,
 *     section1A: Section,
 *     section1B: Section,
 *     section2A: Section,
 *     q1: FeeInstallment,
 *     q2: FeeInstallment,
 *     tuition: FeeHead,
 * }
 */
function createFeeReportsFixture(): array
{
    $school = School::factory()->active()->create();
    $owner = createFeeReportsMember($school, SchoolRole::Owner, 'School Owner');
    $admin = createFeeReportsMember($school, SchoolRole::Admin, 'Priya Admin');
    $accountant = createFeeReportsMember($school, SchoolRole::Accountant, 'Ramesh Accountant');
    $teacher = createFeeReportsMember($school, SchoolRole::Teacher, 'Seema Teacher');

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $class1 = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $class2 = SchoolClass::factory()->for($school)->create(['name' => 'Class 2', 'sort_order' => 2]);
    $section1A = Section::factory()->for($school)->for($class1)->for($year)->create(['name' => 'A']);
    $section1B = Section::factory()->for($school)->for($class1)->for($year)->create(['name' => 'B']);
    $section2A = Section::factory()->for($school)->for($class2)->for($year)->create(['name' => 'A']);

    $q1 = FeeInstallment::factory()->for($school)->for($year)->create(['name' => 'Q1', 'due_date' => '2026-04-10', 'sort_order' => 1]);
    $q2 = FeeInstallment::factory()->for($school)->for($year)->create(['name' => 'Q2', 'due_date' => '2026-07-10', 'sort_order' => 2]);

    $tuition = FeeHead::factory()->for($school)->create([
        'name' => 'Tuition Fee',
        'code' => 'TUI',
        'applies_to' => FeeHeadAppliesTo::All,
        'is_optional' => false,
        'sort_order' => 1,
    ]);

    app(SaveFeeStructure::class)->handle($admin, $year, $class1, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_000_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_000_000],
    ]);

    app(SaveFeeStructure::class)->handle($admin, $year, $class2, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_500_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_500_000],
    ]);

    return [
        'school' => $school,
        'owner' => $owner,
        'admin' => $admin,
        'accountant' => $accountant,
        'teacher' => $teacher,
        'year' => $year,
        'class1' => $class1,
        'class2' => $class2,
        'section1A' => $section1A,
        'section1B' => $section1B,
        'section2A' => $section2A,
        'q1' => $q1,
        'q2' => $q2,
        'tuition' => $tuition,
    ];
}

test('Day book totals receipts by mode and collector in constant queries, excludes cancelled receipts, and exports formula-safe XLSX', function () {
    CarbonImmutable::setTestNow('2026-07-16 11:00:00');
    $fx = createFeeReportsFixture();
    ['school' => $school, 'admin' => $admin, 'accountant' => $accountant, 'teacher' => $teacher, 'year' => $year, 'section1A' => $section1A] = $fx;

    $enrollments = [];
    for ($i = 1; $i <= 5; $i++) {
        $student = Student::factory()->for($school)->create([
            'name' => $i === 1 ? '=SUM(A1:A5) Aarav' : "Student {$i}",
            'admission_no' => "ADM-{$i}",
            'admission_date' => '2025-04-01',
        ]);
        $enrollments[] = Enrollment::factory()->for($school)->for($student)->for($section1A)->for($year)->create([
            'enrolled_on' => '2026-04-01',
        ]);
    }

    app(GenerateFeeCharges::class)->handle($admin, $year);

    $collect = app(CollectFeePayment::class);

    // In-range active receipts: Cash by Accountant (₹10,000), UPI by Admin (₹5,000), Cheque by Admin (₹7,500).
    $r1 = $collect->handle($accountant, $enrollments[0], 1_000_000, PaymentMode::Cash, '2026-07-12', strtolower((string) Str::ulid()));
    $r2 = $collect->handle($admin, $enrollments[1], 500_000, PaymentMode::Upi, '2026-07-14', strtolower((string) Str::ulid()), reference: 'UTR100');
    $r3 = $collect->handle($admin, $enrollments[2], 750_000, PaymentMode::Cheque, '2026-07-15', strtolower((string) Str::ulid()), reference: 'CHQ100', bankName: 'SBI', chequeDate: '2026-07-14');

    // In-range receipt later cancelled: must appear separately and stay out of active totals.
    $rCancelled = $collect->handle($accountant, $enrollments[3], 800_000, PaymentMode::Cash, '2026-07-13', strtolower((string) Str::ulid()));
    app(CancelFeeReceipt::class)->handle($admin, $rCancelled, 'Duplicate receipt entry cancelled');

    // Out-of-range active receipt (2026-07-22): must be excluded from 2026-07-10..2026-07-16 range.
    CarbonImmutable::setTestNow('2026-07-22 11:00:00');
    $collect->handle($accountant, $enrollments[4], 400_000, PaymentMode::Cash, '2026-07-22', strtolower((string) Str::ulid()));

    $dayBookAction = app(GetDayBookReport::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $smallRangeReport = $dayBookAction->handle($accountant, '2026-07-12', '2026-07-13');
    $smallQueryCount = count(DB::getQueryLog());

    DB::flushQueryLog();
    $rangeReport = $dayBookAction->handle($accountant, '2026-07-10', '2026-07-16');
    $largeQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($smallQueryCount)->toBe($largeQueryCount)->toBeLessThanOrEqual(6)
        ->and($smallRangeReport['active_count'])->toBe(1)
        ->and($rangeReport['active_count'])->toBe(3)
        ->and($rangeReport['total_collected_paise'])->toBe(2_250_000)
        ->and($rangeReport['cancelled_count'])->toBe(1)
        ->and($rangeReport['cancelled_total_paise'])->toBe(800_000)
        ->and(collect($rangeReport['by_mode'])->sum('total_paise'))->toBe(2_250_000)
        ->and(collect($rangeReport['by_collector'])->sum('total_paise'))->toBe(2_250_000)
        ->and(collect($rangeReport['by_mode'])->firstWhere('mode', PaymentMode::Cash->value)['total_paise'])->toBe(1_000_000)
        ->and(collect($rangeReport['by_collector'])->firstWhere('collector_id', $admin->id)['total_paise'])->toBe(1_250_000)
        ->and(collect($rangeReport['cancelled_receipts'])->pluck('id')->all())->toBe([$rCancelled->id])
        ->and(collect($rangeReport['active_receipts'])->pluck('id')->all())->toContain($r1->id, $r2->id, $r3->id);

    // Date order validation, 31-day screen limit vs 366-day export allowance, and role authorization.
    expect(fn () => $dayBookAction->handle($accountant, '2026-07-20', '2026-07-10'))->toThrow(ValidationException::class)
        ->and(fn () => $dayBookAction->handle($accountant, '2026-07-01', '2026-08-05'))->toThrow(ValidationException::class)
        ->and(fn () => $dayBookAction->handle($teacher, '2026-07-10', '2026-07-16'))->toThrow(AuthorizationException::class);

    // Full-range pagination (50 per page on screen) still sums SQL totals across all pages cleanly.
    $bulkRows = [];
    for ($n = 1; $n <= 52; $n++) {
        $bulkRows[] = [
            'id' => strtolower((string) Str::ulid()),
            'school_id' => $school->id,
            'academic_year_id' => $year->id,
            'enrollment_id' => $enrollments[4]->id,
            'receipt_number' => 100 + $n,
            'receipt_number_formatted' => sprintf('REC/2026-27/%04d', 100 + $n),
            'idempotency_key' => strtolower((string) Str::ulid()),
            'paid_on' => '2026-08-10',
            'amount_paise' => 10_000,
            'payment_mode' => PaymentMode::Cash->value,
            'collected_by' => $accountant->id,
            'print_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
    DB::table('fee_receipts')->insert($bulkRows);

    $page1 = $dayBookAction->handle($accountant, '2026-08-01', '2026-08-15', activePage: 1);
    $page2 = $dayBookAction->handle($accountant, '2026-08-01', '2026-08-15', activePage: 2);

    expect($page1['active_count'])->toBe(52)
        ->and($page1['total_collected_paise'])->toBe(520_000)
        ->and($page1['active_receipts'])->toHaveCount(50)
        ->and($page2['active_receipts'])->toHaveCount(2);

    // Full academic year export (up to 366 days) works even when on-screen view blocks > 31 days.
    $exporter = app(ExportFeeReportXlsx::class);
    $annualPath = $exporter->buildDayBookTempFile($accountant, '2026-04-01', '2027-03-31');
    $annualRows = readFeeReportXlsxRows($annualPath);
    @unlink($annualPath);
    expect(count($annualRows))->toBeGreaterThan(55);
    expect(fn () => $exporter->buildDayBookTempFile($accountant, '2026-04-01', '2027-04-05'))->toThrow(ValidationException::class);

    // Day book XLSX export escapes formula-prefixed student names, totals active modes/collectors cleanly, and strips temp file.
    $tempPath = $exporter->buildDayBookTempFile($accountant, '2026-07-10', '2026-07-16');
    expect(file_exists($tempPath))->toBeTrue();

    $rows = readFeeReportXlsxRows($tempPath);
    @unlink($tempPath);

    $flattened = json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($flattened)->toContain("'=SUM(A1:A5) Aarav")
        ->and($flattened)->toContain('₹22,500.00')
        ->and($flattened)->toContain('Cancelled Receipts (Excluded from Totals — 1)')
        ->and($flattened)->toContain('Duplicate receipt entry cancelled');

    // Rate limit protection checks hourly cap cleanly.
    $rateKey = ExportFeeReportXlsx::rateLimitKey($school->id, $accountant->id);
    for ($hit = 0; $hit < ExportFeeReportXlsx::HOURLY_LIMIT; $hit++) {
        RateLimiter::hit($rateKey, 3600);
    }

    expect(fn () => $exporter->buildDayBookTempFile($accountant, '2026-07-10', '2026-07-16'))
        ->toThrow(ValidationException::class);

    RateLimiter::clear($rateKey);
});

test('Defaulters report filters by date, class, section, and instalment, and gates guardian mobile numbers by students.view_sensitive in UI and XLSX', function () {
    CarbonImmutable::setTestNow('2026-07-20 10:00:00');
    $fx = createFeeReportsFixture();
    [
        'school' => $school,
        'admin' => $admin,
        'accountant' => $accountant,
        'teacher' => $teacher,
        'year' => $year,
        'class1' => $class1,
        'class2' => $class2,
        'section1A' => $section1A,
        'section1B' => $section1B,
        'section2A' => $section2A,
        'q1' => $q1,
        'q2' => $q2,
    ] = $fx;

    // Student 1 (Class 1-A): primary guardian mobile + formula-prefixed guardian name, owes Q1 + Q2.
    $s1 = Student::factory()->for($school)->create(['name' => 'Rohan Mehta', 'admission_no' => 'ADM-401', 'admission_date' => '2025-04-01']);
    $e1 = Enrollment::factory()->for($school)->for($s1)->for($section1A)->for($year)->create(['enrolled_on' => '2026-04-01']);
    $g1 = Guardian::factory()->for($school)->create(['name' => '+CMD|Guardian', 'mobile' => '+919876543210']);
    StudentGuardian::factory()->for($school)->for($s1)->for($g1)->create(['is_primary' => true]);

    // Student 2 (Class 1-B): paid Q1, owes only Q2.
    $s2 = Student::factory()->for($school)->create(['name' => 'Meera Nair', 'admission_no' => 'ADM-402', 'admission_date' => '2025-04-01']);
    $e2 = Enrollment::factory()->for($school)->for($s2)->for($section1B)->for($year)->create(['enrolled_on' => '2026-04-01']);

    // Student 3 (Class 2-A): fully paid, never appears in defaulters.
    $s3 = Student::factory()->for($school)->create(['name' => 'Kabir Joshi', 'admission_no' => 'ADM-403', 'admission_date' => '2025-04-01']);
    $e3 = Enrollment::factory()->for($school)->for($s3)->for($section2A)->for($year)->create(['enrolled_on' => '2026-04-01']);

    app(GenerateFeeCharges::class)->handle($admin, $year);

    $collect = app(CollectFeePayment::class);
    $collect->handle($admin, $e2, 1_000_000, PaymentMode::Cash, '2026-04-12', strtolower((string) Str::ulid()));
    $collect->handle($admin, $e3, 3_000_000, PaymentMode::Cash, '2026-04-12', strtolower((string) Str::ulid()));

    $defaultersAction = app(GetDefaultersReport::class);

    // As of 2026-05-01: only Student 1 owes Q1 (Student 2 already paid Q1; Q2 not due until 2026-07-10).
    $mayReport = $defaultersAction->handle($admin, $year, '2026-05-01');
    expect($mayReport['defaulters_count'])->toBe(1)
        ->and($mayReport['total_outstanding_paise'])->toBe(1_000_000)
        ->and($mayReport['rows'][0]['student_name'])->toBe('Rohan Mehta')
        ->and($mayReport['rows'][0]['days_overdue'])->toBe(21)
        ->and($mayReport['rows'][0]['guardian_mobile'])->toBe('+919876543210');

    // As of 2026-07-20: both Student 1 (₹20,000) and Student 2 (₹10,000) owe, filterable by section & instalment.
    $julyAll = $defaultersAction->handle($admin, $year, '2026-07-20');
    expect($julyAll['defaulters_count'])->toBe(2)
        ->and($julyAll['total_outstanding_paise'])->toBe(3_000_000);

    $section1BOnly = $defaultersAction->handle($admin, $year, '2026-07-20', $class1, $section1B);
    expect($section1BOnly['defaulters_count'])->toBe(1)
        ->and($section1BOnly['rows'][0]['student_name'])->toBe('Meera Nair');

    $q2Only = $defaultersAction->handle($admin, $year, '2026-07-20', null, null, $q2);
    expect($q2Only['defaulters_count'])->toBe(2)
        ->and($q2Only['total_outstanding_paise'])->toBe(2_000_000);

    expect($defaultersAction->handle($admin, $year, '2026-07-20', $class2)['defaulters_count'])->toBe(0);

    // Accountant (has fees.view, lacks students.view_sensitive) NEVER receives guardian phone in report data, UI, or XLSX.
    $accountantReport = $defaultersAction->handle($accountant, $year, '2026-07-20');
    expect($accountantReport['can_view_guardian_phone'])->toBeFalse()
        ->and($accountantReport['rows'][0]['guardian_mobile'])->toBeNull();

    Livewire::actingAs($admin)
        ->test(FeeDefaultersReport::class)
        ->set('defaultersAsOfDate', '2026-07-20')
        ->assertSee('Due by 20/07/2026, still unpaid')
        ->assertSee('+919876543210')
        ->assertSee('Rohan Mehta');

    // Defaulters pagination shows 50 rows per page on screen while XLSX exports all rows.
    for ($extra = 1; $extra <= 52; $extra++) {
        $extraStudent = Student::factory()->for($school)->create([
            'name' => sprintf('Defaulter %02d', $extra),
            'admission_no' => sprintf('DEF-%03d', $extra),
            'admission_date' => '2025-04-01',
        ]);
        $extraEnrollment = Enrollment::factory()->for($school)->for($extraStudent)->for($section2A)->for($year)->create([
            'enrolled_on' => '2026-04-01',
        ]);
        FeeCharge::factory()->for($school)->for($year)->for($extraEnrollment)->for($fx['tuition'])->create([
            'amount_paise' => 10_000,
            'due_date' => '2026-04-10',
            'created_by' => $admin->id,
        ]);
    }

    $defaultersPage1 = $defaultersAction->handle($admin, $year, '2026-07-20', page: 1);
    $defaultersPage2 = $defaultersAction->handle($admin, $year, '2026-07-20', page: 2);
    expect($defaultersPage1['defaulters_count'])->toBe(54)
        ->and($defaultersPage1['rows'])->toHaveCount(50)
        ->and($defaultersPage2['rows'])->toHaveCount(4);

    $exporter = app(ExportFeeReportXlsx::class);
    $fullDefaultersXlsx = $exporter->buildDefaultersTempFile($admin, $year, '2026-07-20');
    $fullDefaultersRows = readFeeReportXlsxRows($fullDefaultersXlsx);
    @unlink($fullDefaultersXlsx);
    // Banner + Header + 54 students + Footer = 57 rows.
    expect($fullDefaultersRows)->toHaveCount(57);

    Livewire::actingAs($accountant)
        ->test(FeeDefaultersReport::class)
        ->set('defaultersAsOfDate', '2026-07-20')
        ->assertSee('Rohan Mehta')
        ->assertDontSee('+919876543210');

    $exporter = app(ExportFeeReportXlsx::class);
    $adminXlsx = $exporter->buildDefaultersTempFile($admin, $year, '2026-07-20');
    $acctXlsx = $exporter->buildDefaultersTempFile($accountant, $year, '2026-07-20');

    $adminRows = json_encode(readFeeReportXlsxRows($adminXlsx), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $acctRows = json_encode(readFeeReportXlsxRows($acctXlsx), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    @unlink($adminXlsx);
    @unlink($acctXlsx);

    expect($adminRows)->toContain('+919876543210')
        ->and($adminRows)->toContain("'+CMD|Guardian")
        ->and($acctRows)->not->toContain('+919876543210')
        ->and($acctRows)->not->toContain('Guardian Phone');

    expect(fn () => $defaultersAction->handle($teacher, $year, '2026-07-20'))->toThrow(AuthorizationException::class);
});

test('Class-wise summary computes demanded, concession, collected, outstanding, percentage collected, and XLSX export cleanly', function () {
    CarbonImmutable::setTestNow('2026-07-20 10:00:00');
    $fx = createFeeReportsFixture();
    ['admin' => $admin, 'accountant' => $accountant, 'school' => $school, 'year' => $year, 'class1' => $class1, 'class2' => $class2, 'section1A' => $section1A, 'section2A' => $section2A, 'q1' => $q1, 'tuition' => $tuition] = $fx;

    // Class 1: 2 students (Student A gets ₹5,000 fixed concession per instalment? Actually Percent 25% = ₹2,500 on Q1+Q2 = ₹5,000 total concession, pays ₹10,000 -> ₹5,000 owed).
    $sA = Student::factory()->for($school)->create(['admission_no' => 'ADM-501', 'admission_date' => '2025-04-01']);
    $eA = Enrollment::factory()->for($school)->for($sA)->for($section1A)->for($year)->create(['enrolled_on' => '2026-04-01']);
    $sB = Student::factory()->for($school)->create(['admission_no' => 'ADM-502', 'admission_date' => '2025-04-01']);
    $eB = Enrollment::factory()->for($school)->for($sB)->for($section1A)->for($year)->create(['enrolled_on' => '2026-04-01']);

    $disc25 = ConcessionType::factory()->for($school)->create([
        'name' => '25% Staff Discount',
        'kind' => ConcessionKind::Percent,
        'value' => 2500,
        'fee_head_ids' => [$tuition->id],
        'is_active' => true,
    ]);
    app(AssignEnrollmentConcession::class)->handle($admin, $eA, $disc25, 'Staff child discount');

    // Class 2: 1 student with 100% RTE concession (Demanded ₹30,000, Concession ₹30,000, Net ₹0, % Collected null).
    $sC = Student::factory()->for($school)->create(['admission_no' => 'ADM-503', 'admission_date' => '2025-04-01']);
    $eC = Enrollment::factory()->for($school)->for($sC)->for($section2A)->for($year)->create(['enrolled_on' => '2026-04-01']);
    $rte = ConcessionType::factory()->for($school)->create([
        'name' => 'RTE 100%',
        'kind' => ConcessionKind::Percent,
        'value' => 10_000,
        'fee_head_ids' => [$tuition->id],
        'is_active' => true,
    ]);
    app(AssignEnrollmentConcession::class)->handle($admin, $eC, $rte, 'RTE statutory seat');

    app(GenerateFeeCharges::class)->handle($admin, $year);

    // Add an unpaid manual/cancelled charge on Class 1 and cancel it so cancelled charges are excluded.
    $q1ChargeB = FeeCharge::query()->where('enrollment_id', $eB->id)->where('fee_installment_id', $q1->id)->firstOrFail();
    $extraCharge = FeeCharge::factory()->for($school)->for($year)->for($eA)->for($tuition)->create([
        'amount_paise' => 500_000,
        'due_date' => '2026-07-15',
        'created_by' => $admin->id,
    ]);
    app(CancelFeeCharge::class)->handle($admin, $extraCharge, 'Cancelled test charge');

    // Collect ₹10,000 from sA and ₹20,000 (full) from sB => Class 1 Net = ₹40,000 - ₹5,000 = ₹35,000; Collected = ₹30,000; % = 85.7%.
    app(CollectFeePayment::class)->handle($accountant, $eA, 1_000_000, PaymentMode::Cash, '2026-07-15', strtolower((string) Str::ulid()));
    app(CollectFeePayment::class)->handle($accountant, $eB, 2_000_000, PaymentMode::Upi, '2026-07-15', strtolower((string) Str::ulid()), reference: 'UTR200');
    expect($q1ChargeB)->not->toBeNull();

    $summary = app(GetClassSummaryReport::class)->handle($accountant, $year);

    $row1 = collect($summary['rows'])->firstWhere('class_id', $class1->id);
    $row2 = collect($summary['rows'])->firstWhere('class_id', $class2->id);

    expect($row1['students_count'])->toBe(2)
        ->and($row1['demanded_paise'])->toBe(4_000_000)
        ->and($row1['concession_paise'])->toBe(500_000)
        ->and($row1['net_demanded_paise'])->toBe(3_500_000)
        ->and($row1['collected_paise'])->toBe(3_000_000)
        ->and($row1['outstanding_paise'])->toBe(500_000)
        ->and($row1['collection_percentage'])->toBe(85.7)
        ->and($row2['demanded_paise'])->toBe(3_000_000)
        ->and($row2['concession_paise'])->toBe(3_000_000)
        ->and($row2['outstanding_paise'])->toBe(0)
        ->and($row2['collection_percentage'])->toBeNull()
        ->and($summary['totals']['demanded_paise'])->toBe(7_000_000)
        ->and($summary['totals']['concession_paise'])->toBe(3_500_000)
        ->and($summary['totals']['collected_paise'])->toBe(3_000_000)
        ->and($summary['totals']['outstanding_paise'])->toBe(500_000)
        ->and($summary['totals']['collection_percentage'])->toBe(85.7);

    // Export Class Summary XLSX writes numeric % collected (85.7) and formats totals properly.
    $tempPath = app(ExportFeeReportXlsx::class)->buildClassSummaryTempFile($accountant, $year);
    $xlsxRows = readFeeReportXlsxRows($tempPath);
    @unlink($tempPath);

    expect($xlsxRows[2])->toContain(85.7)
        ->and(json_encode($xlsxRows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->toContain('₹70,000.00');
});

test('Dashboard displays fee tiles to fee viewers, reports route enforces RBAC and tenant isolation', function () {
    CarbonImmutable::setTestNow('2026-07-20 10:00:00');
    $fx = createFeeReportsFixture();
    ['school' => $school, 'owner' => $owner, 'admin' => $admin, 'accountant' => $accountant, 'teacher' => $teacher, 'year' => $year, 'section1A' => $section1A] = $fx;

    $student = Student::factory()->for($school)->create(['admission_no' => 'ADM-601', 'admission_date' => '2025-04-01']);
    $enrollment = Enrollment::factory()->for($school)->for($student)->for($section1A)->for($year)->create(['enrolled_on' => '2026-04-01']);
    app(GenerateFeeCharges::class)->handle($admin, $year);

    // Collect ₹5,000 earlier this month (2026-07-10), ₹4,000 today (2026-07-20), plus ₹3,000 cancelled today.
    app(CollectFeePayment::class)->handle($admin, $enrollment, 500_000, PaymentMode::Cash, '2026-07-10', strtolower((string) Str::ulid()));
    app(CollectFeePayment::class)->handle($accountant, $enrollment, 400_000, PaymentMode::Cash, '2026-07-20', strtolower((string) Str::ulid()));
    $cancelledToday = app(CollectFeePayment::class)->handle($accountant, $enrollment, 300_000, PaymentMode::Cash, '2026-07-20', strtolower((string) Str::ulid()));
    app(CancelFeeReceipt::class)->handle($admin, $cancelledToday, 'Cancelled receipt excluded from tiles');

    // Outstanding = ₹20,000 - ₹9,000 = ₹11,000; Today = ₹4,000; This Month = ₹9,000; Both Q1 (10 Apr) and Q2 (10 Jul) are past due < 20 Jul => 2 overdue instalments!
    $reportsUrl = route('fees.reports', ['school' => $school->id]);

    $this->actingAs($owner)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="dashboard-fee-tiles"', false)
        ->assertSee("Today's collection")
        ->assertSee('₹4,000.00')
        ->assertSee("This month's collection")
        ->assertSee('₹9,000.00')
        ->assertSee('Total outstanding')
        ->assertSee('₹11,000.00')
        ->assertSee('Overdue instalments')
        ->assertSee($reportsUrl, false);

    // Accountant also sees Fee tiles + Fee reports sidebar link + renders Fees\Reports cleanly.
    $this->actingAs($accountant)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="dashboard-fee-tiles"', false)
        ->assertSee('Fee reports')
        ->assertDontSee('Fee setup');

    $this->actingAs($accountant)->get($reportsUrl)->assertOk()->assertSee('Fee reports');

    // Teacher & disabled Accountant cannot see fee tiles or open fee reports.
    $this->actingAs($teacher)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertDontSee('data-test="dashboard-fee-tiles"', false)
        ->assertDontSee('data-test="sidebar-collect-fees"', false)
        ->assertDontSee('data-test="sidebar-fee-reports"', false)
        ->assertDontSee('data-test="sidebar-fee-setup"', false);

    $this->actingAs($teacher)->get($reportsUrl)->assertForbidden();

    $disabledAccountant = createFeeReportsMember($school, SchoolRole::Accountant, 'Disabled Accountant', MembershipStatus::Disabled);
    $this->actingAs($disabledAccountant)->get($reportsUrl)->assertNotFound();

    // Cross-school admin gets 404 on routes and ModelNotFoundException on direct report calls.
    $otherSchool = School::factory()->active()->create();
    $otherAdmin = createFeeReportsMember($otherSchool, SchoolRole::Admin, 'Other Admin');

    $this->actingAs($otherAdmin)->get($reportsUrl)->assertNotFound();

    CurrentSchool::set($otherSchool);
    setPermissionsTeamId($otherSchool->id);
    expect(fn () => app(GetDefaultersReport::class)->handle($otherAdmin, $year, '2026-07-20'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(GetClassSummaryReport::class)->handle($otherAdmin, $year))->toThrow(ModelNotFoundException::class);
});

test('fee reports normalize tampered filters and show range errors without touching the error bag', function () {
    CarbonImmutable::setTestNow('2026-07-20 10:00:00');
    $fx = createFeeReportsFixture();
    ['admin' => $admin, 'year' => $year, 'class1' => $class1] = $fx;

    // The tab is locked: it only changes through setTab, which rejects unknown values.
    Livewire::withQueryParams(['tab' => 'not-a-tab'])
        ->actingAs($admin)
        ->test(FeesReports::class)
        ->assertOk()
        ->assertSet('activeTab', 'day-book')
        ->assertSee('data-test="tab-day-book"', false)
        ->call('setTab', ['defaulters'])
        ->assertSet('activeTab', 'day-book')
        ->call('setTab', 'class-summary')
        ->assertSet('activeTab', 'class-summary')
        ->call('setTab', 'not-a-tab')
        ->assertSet('activeTab', 'day-book');

    $dayBook = Livewire::withQueryParams(['dayBookStart' => ['2026-07-01']])
        ->actingAs($admin)
        ->test(FeeDayBookReport::class)
        ->assertSet('dayBookStart', '2026-07-20')
        ->assertSee('Day book');

    foreach ([['nested'], null, 42] as $tampered) {
        $dayBook->set('dayBookEnd', $tampered)->assertSet('dayBookEnd', '');
    }

    $dayBook->set('dayBookStart', '2026-07-20')
        ->set('dayBookEnd', '2026-07-01')
        ->assertHasNoErrors();

    $dayBookErrors = $dayBook->get('dayBookReport')['errors'];

    expect($dayBookErrors)->not->toBe([]);
    $dayBook->assertSee(array_values($dayBookErrors)[0]);

    $defaulters = Livewire::withQueryParams([
        'defaultersYearId' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
        'defaultersClassId' => 'not-a-ulid',
        'defaultersSectionId' => ['nested'],
    ])
        ->actingAs($admin)
        ->test(FeeDefaultersReport::class)
        ->assertSet('defaultersYearId', $year->id)
        ->assertSet('defaultersClassId', '')
        ->assertSet('defaultersSectionId', '');

    foreach ([['nested'], null, 'not-a-ulid'] as $tampered) {
        $defaulters->set('defaultersClassId', $tampered)->assertSet('defaultersClassId', '')
            ->set('defaultersSectionId', $tampered)->assertSet('defaultersSectionId', '')
            ->set('defaultersInstallmentId', $tampered)->assertSet('defaultersInstallmentId', '')
            ->set('defaultersAsOfDate', $tampered);
    }

    $defaulters->set('defaultersYearId', '01ARZ3NDEKTSV4RRFFQ69G5FAV')
        ->assertSet('defaultersYearId', '')
        ->assertOk()
        ->set('defaultersClassId', $class1->id)
        ->assertSet('defaultersClassId', $class1->id);

    Livewire::withQueryParams(['summaryYearId' => 'not-a-ulid'])
        ->actingAs($admin)
        ->test(FeeClassSummaryReport::class)
        ->assertSet('summaryYearId', $year->id)
        ->set('summaryYearId', ['nested'])
        ->assertSet('summaryYearId', '')
        ->assertSee('No classes found for the selected school year.')
        ->call('exportClassSummary')
        ->assertNoFileDownloaded();

    $headWise = Livewire::withQueryParams(['headWiseStart' => ['2026-07-01'], 'headWiseEnd' => 42])
        ->actingAs($admin)
        ->test(FeeHeadWiseReport::class)
        ->assertSet('headWiseStart', '2026-07-01')
        ->assertSet('headWiseEnd', '2026-07-20')
        ->assertSee('Head-wise collection')
        ->set('headWiseEnd', ['nested'])
        ->assertSet('headWiseEnd', '')
        ->assertHasNoErrors();

    expect($headWise->get('headWiseReport')['errors'])->toHaveKey('headWiseEnd')
        ->and($headWise->get('headWiseReport')['rows'])->toBe([]);

    $headWise->call('exportHeadWise')->assertNoFileDownloaded();
});

test('fee reports let staff choose rows per page for the day book and defaulters and ignore sizes they do not offer', function () {
    CarbonImmutable::setTestNow('2026-07-20 10:00:00');
    $fx = createFeeReportsFixture();

    $dayBook = Livewire::withQueryParams(['dayBookPerPage' => '5000'])
        ->actingAs($fx['admin'])
        ->test(FeeDayBookReport::class)
        ->assertSet('dayBookPerPage', GetDayBookReport::DEFAULT_PER_PAGE);

    $defaulters = Livewire::withQueryParams(['defaultersPerPage' => '10'])
        ->actingAs($fx['admin'])
        ->test(FeeDefaultersReport::class)
        ->assertSet('defaultersPerPage', 10);

    expect($dayBook->get('dayBookReport')['active_paginator']?->perPage())->toBe(GetDayBookReport::DEFAULT_PER_PAGE)
        ->and($defaulters->get('defaultersReport')['paginator']?->perPage())->toBe(10);

    $dayBook->call('gotoPage', 3, 'activePage')
        ->set('dayBookPerPage', '25')
        ->assertSet('dayBookPerPage', 25)
        ->assertSet('paginators.activePage', 1);

    $defaulters->call('gotoPage', 2, 'defaultersPage')
        ->set('defaultersPerPage', 'all')
        ->assertSet('defaultersPerPage', GetDefaultersReport::DEFAULT_PER_PAGE)
        ->assertSet('paginators.defaultersPage', 1);

    expect($dayBook->get('dayBookReport')['active_paginator']?->perPage())->toBe(25)
        ->and($defaulters->get('defaultersReport')['paginator']?->perPage())->toBe(GetDefaultersReport::DEFAULT_PER_PAGE);

    // Only the Day Book size was picked from an offered choice, so only it is remembered.
    Livewire::withQueryParams([])
        ->actingAs($fx['admin'])
        ->test(FeeDayBookReport::class)
        ->assertSet('dayBookPerPage', 25);

    Livewire::withQueryParams([])
        ->actingAs($fx['admin'])
        ->test(FeeDefaultersReport::class)
        ->assertSet('defaultersPerPage', GetDefaultersReport::DEFAULT_PER_PAGE);

    expect($fx['admin']->fresh()?->table_page_sizes)->toBe(['fees.day_book' => 25]);
});
