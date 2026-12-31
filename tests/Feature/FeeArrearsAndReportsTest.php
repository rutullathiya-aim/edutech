<?php

use App\Actions\Fees\CancelFeeReceipt;
use App\Actions\Fees\CollectFeePayment;
use App\Actions\Fees\RecordFeeRefund;
use App\Actions\Fees\Reports\ExportFeeReportXlsx;
use App\Actions\Fees\Reports\GetClassSummaryReport;
use App\Actions\Fees\Reports\GetDayBookReport;
use App\Actions\Fees\Reports\GetDefaultersReport;
use App\Actions\Fees\Reports\GetHeadWiseCollectionReport;
use App\Enums\FeeChargeKind;
use App\Enums\FeeHeadCategory;
use App\Enums\PaymentMode;
use App\Enums\SchoolRole;
use App\Livewire\Fees\Collect as FeesCollect;
use App\Livewire\Fees\Reports as FeesReports;
use App\Models\AcademicYear;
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
use App\Support\Spreadsheet;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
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
 * Create a user with an active membership and role, leaving the school's tenant and permission context entered.
 */
function createArrearsReportsMember(School $school, SchoolRole $role): User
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
 * Add a charge without an instalment, or under the given instalment, to the enrollment.
 */
function addArrearsCharge(Enrollment $enrollment, FeeHead $feeHead, int $amountPaise, string $dueDate, ?FeeInstallment $installment = null): FeeCharge
{
    return FeeCharge::factory()->create([
        'school_id' => $enrollment->school_id,
        'academic_year_id' => $enrollment->academic_year_id,
        'enrollment_id' => $enrollment->id,
        'fee_head_id' => $feeHead->id,
        'fee_installment_id' => $installment?->id,
        'kind' => $installment !== null ? FeeChargeKind::Structure : FeeChargeKind::Manual,
        'amount_paise' => $amountPaise,
        'due_date' => $dueDate,
    ]);
}

/**
 * Collect a cash payment dated on the given day, with the clock set to that day.
 */
function collectArrearsPayment(User $actor, Enrollment $enrollment, int $amountPaise, string $paidOn): void
{
    CarbonImmutable::setTestNow("{$paidOn} 10:00:00");
    app(CollectFeePayment::class)->handle($actor, $enrollment, $amountPaise, PaymentMode::Cash, $paidOn, strtolower((string) Str::ulid()));
}

/**
 * Read the first sheet of an exported XLSX file.
 *
 * @return list<list<mixed>>
 */
function readArrearsXlsxRows(string $path): array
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
 * Build a school with a closed 2025-26 year and a current 2026-27 year.
 *
 * Asha owes ₹3,000 from 2025-26 and ₹10,000 of 2026-27's Q1. Bharat owes ₹2,000 from 2025-26 and has paid 2026-27.
 * Chitra joined in 2026-27 and owes ₹5,000 of Q1. Dev owes ₹4,000 from 2025-26 but left and has no 2026-27 enrollment.
 *
 * @return array{school: School, admin: User, accountant: User, previousYear: AcademicYear, year: AcademicYear, class5: SchoolClass, q1: FeeInstallment, asha: Enrollment, ashaOld: Enrollment, bharat: Enrollment, chitra: Enrollment}
 */
function arrearsSchool(): array
{
    CarbonImmutable::setTestNow('2026-06-15 10:00:00');
    $school = School::factory()->active()->create();
    $accountant = createArrearsReportsMember($school, SchoolRole::Accountant);
    $admin = createArrearsReportsMember($school, SchoolRole::Admin);

    $previousYear = AcademicYear::factory()->for($school)->create(['name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31']);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31']);
    $class4 = SchoolClass::factory()->for($school)->create(['name' => 'Class 4', 'sort_order' => 4]);
    $class5 = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);
    $oldSection = Section::factory()->for($school)->for($previousYear)->for($class4)->create(['name' => 'A']);
    $section = Section::factory()->for($school)->for($year)->for($class5)->create(['name' => 'A']);
    $q1 = FeeInstallment::factory()->for($school)->for($year)->create(['name' => 'Q1', 'due_date' => '2026-04-10', 'sort_order' => 1]);
    $tuition = FeeHead::factory()->for($school)->create(['name' => 'Tuition fee', 'code' => 'TUI', 'category' => FeeHeadCategory::Tuition, 'sort_order' => 1]);

    $enrollBoth = static function (string $name, int $roll) use ($school, $oldSection, $section): array {
        $student = Student::factory()->for($school)->create(['name' => $name]);

        return [
            Enrollment::factory()->forSection($oldSection)->create(['student_id' => $student->id, 'roll_number' => $roll]),
            Enrollment::factory()->forSection($section)->create(['student_id' => $student->id, 'roll_number' => $roll]),
        ];
    };

    [$ashaOld, $asha] = $enrollBoth('Asha Rao', 1);
    [$bharatOld, $bharat] = $enrollBoth('Bharat Iyer', 2);
    $chitra = Enrollment::factory()->forSection($section)->create(['student_id' => Student::factory()->for($school)->create(['name' => 'Chitra Das'])->id, 'roll_number' => 3]);
    $devOld = Enrollment::factory()->forSection($oldSection)->create(['student_id' => Student::factory()->for($school)->create(['name' => 'Dev Nair'])->id, 'roll_number' => 4]);

    addArrearsCharge($ashaOld, $tuition, 300_000, '2026-01-10');
    addArrearsCharge($bharatOld, $tuition, 200_000, '2026-01-10');
    addArrearsCharge($devOld, $tuition, 400_000, '2026-01-10');
    addArrearsCharge($asha, $tuition, 1_000_000, '2026-04-10', $q1);
    addArrearsCharge($bharat, $tuition, 1_000_000, '2026-04-10', $q1);
    addArrearsCharge($chitra, $tuition, 500_000, '2026-04-10', $q1);
    collectArrearsPayment($accountant, $bharat, 1_000_000, '2026-06-15');

    $previousYear->closed_at = now();
    $previousYear->save();

    return compact('school', 'admin', 'accountant', 'previousYear', 'year', 'class5', 'q1', 'asha', 'ashaOld', 'bharat', 'chitra');
}

test('the head-wise report splits collections by fee head, nets refunds, and leaves out cancelled and out-of-range money', function () {
    CarbonImmutable::setTestNow('2026-04-15 10:00:00');
    $school = School::factory()->active()->create();
    $admin = createArrearsReportsMember($school, SchoolRole::Admin);
    $teacher = createArrearsReportsMember($school, SchoolRole::Teacher);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31']);
    $section = Section::factory()->for($school)->for($year)->for(SchoolClass::factory()->for($school)->create(['name' => 'Class 6']))->create(['name' => 'A']);
    $tuition = FeeHead::factory()->for($school)->create(['name' => 'Tuition fee', 'code' => 'TUI', 'category' => FeeHeadCategory::Tuition, 'sort_order' => 1]);
    $transport = FeeHead::factory()->for($school)->create(['name' => 'Transport fee', 'code' => 'TRN', 'category' => FeeHeadCategory::Transport, 'sort_order' => 2]);
    FeeHead::factory()->for($school)->create(['name' => 'Old lab fee', 'code' => 'LAB', 'is_active' => false, 'sort_order' => 3]);
    $enrollment = Enrollment::factory()->forSection($section)->create(['roll_number' => 1]);
    $tuitionCharge = addArrearsCharge($enrollment, $tuition, 1_000_000, '2026-04-10');
    addArrearsCharge($enrollment, $transport, 200_000, '2026-04-10');

    collectArrearsPayment($admin, $enrollment, 1_100_000, '2026-04-15');
    collectArrearsPayment($admin, $enrollment, 50_000, '2026-04-20');
    $cancelledReceipt = $enrollment->feeReceipts()->where('paid_on', '2026-04-20')->sole();
    app(CancelFeeReceipt::class)->handle($admin, $cancelledReceipt, 'Cheque bounced at the bank');
    collectArrearsPayment($admin, $enrollment, 100_000, '2026-05-05');
    CarbonImmutable::setTestNow('2026-04-25 10:00:00');
    app(RecordFeeRefund::class)->handle($admin, $enrollment, [['fee_charge_id' => $tuitionCharge->id, 'amount_paise' => 50_000]], PaymentMode::Cash, '2026-04-25', strtolower((string) Str::ulid()), null, 'Paid twice for the same month');
    CarbonImmutable::setTestNow('2026-05-10 10:00:00');

    $report = app(GetHeadWiseCollectionReport::class)->handle($admin, '2026-04-01', '2026-04-30');
    $rowsByCode = collect($report['rows'])->keyBy('fee_head_code');

    expect($rowsByCode->keys()->all())->toBe(['TUI', 'TRN'])
        ->and($rowsByCode['TUI'])->toMatchArray(['category_label' => 'Tuition fee', 'receipts_count' => 1, 'collected_paise' => 1_000_000, 'refunded_paise' => 50_000, 'net_paise' => 950_000])
        ->and($rowsByCode['TRN'])->toMatchArray(['receipts_count' => 1, 'collected_paise' => 100_000, 'refunded_paise' => 0, 'net_paise' => 100_000])
        ->and($report['totals'])->toBe(['collected_paise' => 1_100_000, 'refunded_paise' => 50_000, 'net_paise' => 1_050_000])
        ->and($report['totals']['collected_paise'])->toBe(app(GetDayBookReport::class)->handle($admin, '2026-04-01', '2026-04-30')['total_collected_paise'])
        ->and(fn () => app(GetHeadWiseCollectionReport::class)->handle($admin, '2026-04-01', '2027-04-02'))
        ->toThrow(ValidationException::class, 'The head-wise collection report covers up to 366 days (one year).')
        ->and(fn () => app(GetHeadWiseCollectionReport::class)->handle($teacher, '2026-04-01', '2026-04-30'))
        ->toThrow(AuthorizationException::class);

    $path = app(ExportFeeReportXlsx::class)->buildHeadWiseTempFile($admin, '2026-04-01', '2026-04-30');

    try {
        $sheetRows = readArrearsXlsxRows($path);
    } finally {
        @unlink($path);
    }

    expect($sheetRows[1])->toBe(['Fee Head', 'Code', 'Category', 'Receipts', 'Collected', 'Refunded', 'Net'])
        ->and($sheetRows[2])->toBe(['Tuition fee', 'TUI', 'Tuition fee', 1, '₹10,000.00', '₹500.00', '₹9,500.00'])
        ->and($sheetRows[4])->toBe(['Total', '', '', '', '₹11,000.00', '₹500.00', '₹10,500.00']);

    Livewire::actingAs($admin)
        ->test(FeesReports::class)
        ->call('setTab', 'head-wise')
        ->set('headWiseStart', '2026-04-01')
        ->set('headWiseEnd', '2026-04-30')
        ->assertSee('Tuition fee')
        ->assertSee('₹9,500.00')
        ->set('headWiseEnd', '2027-04-02')
        ->assertHasNoErrors()
        ->assertSee('The head-wise collection report covers up to 366 days (one year).');
});

test('defaulters carry each student\'s unpaid dues from earlier years, shown apart, unless the list is narrowed to an instalment', function () {
    $setup = arrearsSchool();
    ['accountant' => $accountant, 'year' => $year, 'asha' => $asha, 'bharat' => $bharat, 'chitra' => $chitra] = $setup;

    $report = app(GetDefaultersReport::class)->handle($accountant, $year, '2026-06-15');
    $rowsByEnrollment = collect($report['rows'])->keyBy('enrollment_id');

    expect($report['defaulters_count'])->toBe(3)
        ->and($report['total_outstanding_paise'])->toBe(2_000_000)
        ->and($report['total_previous_years_paise'])->toBe(500_000)
        ->and($rowsByEnrollment->keys()->all())->toBe([$asha->id, $chitra->id, $bharat->id])
        ->and($rowsByEnrollment[$asha->id])->toMatchArray(['outstanding_paise' => 1_300_000, 'previous_years_paise' => 300_000, 'class_name' => 'Class 5', 'earliest_due_date' => '2026-01-10', 'due_items_label' => '2025-26 dues, Q1'])
        ->and($rowsByEnrollment[$bharat->id])->toMatchArray(['outstanding_paise' => 200_000, 'previous_years_paise' => 200_000, 'due_items_label' => '2025-26 dues'])
        ->and($rowsByEnrollment[$chitra->id])->toMatchArray(['outstanding_paise' => 500_000, 'previous_years_paise' => 0]);

    $q1Only = app(GetDefaultersReport::class)->handle($accountant, $year, '2026-06-15', installment: $setup['q1']);
    $previousYearReport = app(GetDefaultersReport::class)->handle($accountant, $setup['previousYear'], '2026-06-15');

    expect($q1Only['defaulters_count'])->toBe(2)
        ->and($q1Only['total_outstanding_paise'])->toBe(1_500_000)
        ->and($q1Only['total_previous_years_paise'])->toBe(0)
        ->and($previousYearReport['total_outstanding_paise'])->toBe(900_000)
        ->and($previousYearReport['total_previous_years_paise'])->toBe(0);

    $path = app(ExportFeeReportXlsx::class)->buildDefaultersTempFile($accountant, $year, '2026-06-15');

    try {
        $sheetRows = readArrearsXlsxRows($path);
    } finally {
        @unlink($path);
    }

    expect(end($sheetRows[1]))->toBe('Of Which Previous Years')
        ->and(end($sheetRows[2]))->toBe('₹3,000.00')
        ->and(end($sheetRows[4]))->toBe('₹2,000.00')
        ->and(array_slice(end($sheetRows), -2))->toBe(['₹20,000.00', '₹5,000.00']);
});

test('the class-wise summary shows each class\'s dues from earlier years apart from this year\'s figures', function () {
    $setup = arrearsSchool();

    $report = app(GetClassSummaryReport::class)->handle($setup['accountant'], $setup['year']);
    $class5Row = collect($report['rows'])->firstWhere('class_id', $setup['class5']->id);

    expect($class5Row)->toMatchArray(['outstanding_paise' => 1_500_000, 'previous_years_paise' => 500_000, 'collected_paise' => 1_000_000])
        ->and($report['totals']['previous_years_paise'])->toBe(500_000)
        ->and(app(GetClassSummaryReport::class)->handle($setup['accountant'], $setup['previousYear'])['totals']['previous_years_paise'])->toBe(0);
});

test('the collect screen points the counter to a student\'s dues from another year and switches to them', function () {
    $setup = arrearsSchool();
    ['accountant' => $accountant, 'asha' => $asha, 'ashaOld' => $ashaOld] = $setup;

    Livewire::actingAs($accountant)
        ->test(FeesCollect::class)
        ->call('selectEnrollment', $asha->id)
        ->assertSee('This student also owes fees for another academic year')
        ->assertSee('2025-26: ₹3,000.00 still due')
        ->call('selectEnrollment', $ashaOld->id)
        ->assertSet('selectedEnrollmentId', $ashaOld->id)
        ->assertSee('2026-27: ₹10,000.00 still due')
        ->call('selectEnrollment', $setup['chitra']->id)
        ->assertDontSee('This student also owes fees for another academic year');
});
