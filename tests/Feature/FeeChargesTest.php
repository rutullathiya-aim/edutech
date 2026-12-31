<?php

use App\Actions\Fees\AssignEnrollmentConcession;
use App\Actions\Fees\AssignEnrollmentOptionalHead;
use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Fees\ReapplyConcessions;
use App\Actions\Fees\RemoveEnrollmentConcession;
use App\Actions\Fees\RemoveEnrollmentOptionalHead;
use App\Actions\Fees\SaveConcessionType;
use App\Actions\Fees\SaveFeeStructure;
use App\Actions\Fees\SetConcessionTypeActive;
use App\Actions\Fees\SetNewAdmission;
use App\Actions\Students\AdmitStudent;
use App\Actions\Students\ChangeSection;
use App\Actions\Students\MarkStudentLeft;
use App\Enums\ConcessionKind;
use App\Enums\EnrollmentStatus;
use App\Enums\FeeChargeKind;
use App\Enums\FeeHeadAppliesTo;
use App\Enums\FeeSyncOutcome;
use App\Enums\Gender;
use App\Enums\LeavingReason;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Enums\StudentStatus;
use App\Livewire\Fees\Setup\ConcessionFormModal;
use App\Livewire\Fees\Setup\GenerateChargesModal;
use App\Livewire\Students\Fees\AssignConcessionModal;
use App\Livewire\Students\Fees\OptionalHeadModal;
use App\Livewire\Students\Show\Fees as StudentShowFees;
use App\Livewire\Students\Show\Index as StudentShow;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\ConcessionType;
use App\Models\Enrollment;
use App\Models\EnrollmentConcession;
use App\Models\EnrollmentOptionalHead;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    FeeCharge::query();
});

afterEach(function (): void {
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

/**
 * Provision a user with an active or disabled school membership and role for fee charge tests.
 */
function createFeeChargeMember(School $school, SchoolRole $role, MembershipStatus $status = MembershipStatus::Active): User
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
 * Build a standard school billing fixture with Class 1, Q1-Q4 instalments, Tuition, Admission (new), and Bus (optional).
 *
 * @return array{
 *     school: School,
 *     admin: User,
 *     year: AcademicYear,
 *     schoolClass: SchoolClass,
 *     section: Section,
 *     q1: FeeInstallment,
 *     q2: FeeInstallment,
 *     q3: FeeInstallment,
 *     q4: FeeInstallment,
 *     tuition: FeeHead,
 *     admission: FeeHead,
 *     bus: FeeHead,
 * }
 */
function createFeeBillingFixture(): array
{
    $school = School::factory()->active()->create();
    $admin = createFeeChargeMember($school, SchoolRole::Admin);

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
    $q4 = FeeInstallment::factory()->for($school)->for($year)->create(['name' => 'Q4', 'due_date' => '2027-01-10', 'sort_order' => 4]);

    $tuition = FeeHead::factory()->for($school)->create([
        'name' => 'Tuition Fee',
        'code' => 'TUI',
        'applies_to' => FeeHeadAppliesTo::All,
        'is_optional' => false,
        'sort_order' => 1,
    ]);
    $admission = FeeHead::factory()->for($school)->create([
        'name' => 'Admission Fee',
        'code' => 'ADM',
        'applies_to' => FeeHeadAppliesTo::NewAdmissions,
        'is_optional' => false,
        'sort_order' => 2,
    ]);
    $bus = FeeHead::factory()->for($school)->create([
        'name' => 'Bus Fee',
        'code' => 'BUS',
        'applies_to' => FeeHeadAppliesTo::All,
        'is_optional' => true,
        'sort_order' => 3,
    ]);

    app(SaveFeeStructure::class)->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_000_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_000_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q3->id, 'amount_paise' => 1_000_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q4->id, 'amount_paise' => 1_000_000],
        ['fee_head_id' => $admission->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 500_000],
        ['fee_head_id' => $bus->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 150_000],
        ['fee_head_id' => $bus->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 150_000],
        ['fee_head_id' => $bus->id, 'fee_installment_id' => $q3->id, 'amount_paise' => 150_000],
        ['fee_head_id' => $bus->id, 'fee_installment_id' => $q4->id, 'amount_paise' => 150_000],
    ]);

    return compact('school', 'admin', 'year', 'schoolClass', 'section', 'q1', 'q2', 'q3', 'q4', 'tuition', 'admission', 'bus');
}

test('GenerateFeeCharges enforces mid-year enrollment, left_on cutoff, new_admissions, optional overrides, and snapshot immutability', function () {
    $fx = createFeeBillingFixture();
    ['school' => $school, 'admin' => $admin, 'year' => $year, 'schoolClass' => $schoolClass, 'section' => $section, 'q1' => $q1, 'q2' => $q2, 'q3' => $q3, 'q4' => $q4, 'tuition' => $tuition, 'admission' => $admission, 'bus' => $bus] = $fx;

    // 1) Continuing student (admitted last year) without bus gets only 4 Tuition charges (no Admission, no Bus).
    $continuing = Student::factory()->for($school)->create(['admission_date' => '2025-04-05']);
    $continuingEnrollment = Enrollment::factory()->for($school)->for($continuing)->for($section)->for($year)->create([
        'enrolled_on' => '2026-04-01',
    ]);

    // 2) New admission from start + Bus override (₹2,200 instead of class default ₹1,500) gets Q1 Admission + 4 Tuition + 4 Bus at 2,200.
    $newStudent = Student::factory()->for($school)->create(['admission_date' => '2026-04-01']);
    $newEnrollment = Enrollment::factory()->newAdmission()->for($school)->for($newStudent)->for($section)->for($year)->create([
        'enrolled_on' => '2026-04-01',
    ]);
    app(AssignEnrollmentOptionalHead::class)->handle($admin, $newEnrollment, $bus, 220_000);

    // 3) Mid-year new admission on 2026-09-01 (after Q1's period ends at Q2 due 2026-07-10) + Bus using structure default (null override):
    //    gets Q2, Q3, Q4, with the Q1 Admission Fee moved to Q2 and Q2 falling due on the joining date.
    $midYear = Student::factory()->for($school)->create(['admission_date' => '2026-09-01']);
    $midYearEnrollment = Enrollment::factory()->newAdmission()->for($school)->for($midYear)->for($section)->for($year)->create([
        'enrolled_on' => '2026-09-01',
    ]);
    app(AssignEnrollmentOptionalHead::class)->handle($admin, $midYearEnrollment, $bus, null);

    // 4) Student who left on 2026-08-15 gets Q1 & Q2 Tuition, skips Q3 (2026-10-10) and Q4 (2027-01-10).
    $leaver = Student::factory()->for($school)->create(['admission_date' => '2024-04-10']);
    $leaverEnrollment = Enrollment::factory()->for($school)->for($leaver)->for($section)->for($year)->create([
        'enrolled_on' => '2026-04-01',
        'left_on' => '2026-08-15',
        'status' => EnrollmentStatus::Left,
    ]);

    $generate = app(GenerateFeeCharges::class);
    $preview = $generate->preview($admin, $year);
    $result = $generate->handle($admin, $year);

    // Expected counts:
    // continuing: 4 Tuition = 4
    // newStudent: 4 Tuition + 1 Admission + 4 Bus = 9
    // midYear: Q2..Q4 Tuition (3) + Q2..Q4 Bus (3) + Admission moved to Q2 (1) = 7
    // leaver: Q1..Q2 Tuition = 2
    // Total charges = 22, students = 4.
    $midYearAdmissionCharge = fn (): ?FeeCharge => FeeCharge::query()
        ->where('enrollment_id', $midYearEnrollment->id)
        ->where('fee_head_id', $admission->id)
        ->first();

    expect($preview->chargesCreated)->toBe(22)
        ->and($result->chargesCreated)->toBe(22)
        ->and($result->studentsAffected)->toBe(4)
        ->and(FeeCharge::query()->where('enrollment_id', $continuingEnrollment->id)->count())->toBe(4)
        ->and(FeeCharge::query()->where('enrollment_id', $continuingEnrollment->id)->where('fee_head_id', $admission->id)->exists())->toBeFalse()
        ->and(FeeCharge::query()->where('enrollment_id', $newEnrollment->id)->count())->toBe(9)
        ->and((int) FeeCharge::query()->where('enrollment_id', $newEnrollment->id)->where('fee_head_id', $bus->id)->sum('amount_paise'))->toBe(880_000)
        ->and(FeeCharge::query()->where('enrollment_id', $midYearEnrollment->id)->pluck('fee_installment_id')->unique()->sort()->values()->all())->toHaveCount(3)
        ->and((int) FeeCharge::query()->where('enrollment_id', $midYearEnrollment->id)->where('fee_head_id', $bus->id)->sum('amount_paise'))->toBe(450_000)
        ->and(FeeCharge::query()->where('enrollment_id', $midYearEnrollment->id)->where('fee_installment_id', $q1->id)->exists())->toBeFalse()
        ->and($midYearAdmissionCharge()?->fee_installment_id)->toBe($q2->id)
        ->and($midYearAdmissionCharge()?->amount_paise)->toBe(500_000)
        ->and($midYearAdmissionCharge()?->due_date->toDateString())->toBe('2026-09-01')
        ->and(FeeCharge::query()->where('enrollment_id', $midYearEnrollment->id)->where('fee_head_id', $tuition->id)->where('fee_installment_id', $q2->id)->first()?->due_date->toDateString())->toBe('2026-09-01')
        ->and(FeeCharge::query()->where('enrollment_id', $midYearEnrollment->id)->where('fee_head_id', $tuition->id)->where('fee_installment_id', $q3->id)->first()?->due_date->toDateString())->toBe('2026-10-10')
        ->and(FeeCharge::query()->where('enrollment_id', $leaverEnrollment->id)->count())->toBe(2)
        ->and(FeeCharge::query()->where('enrollment_id', $leaverEnrollment->id)->whereIn('fee_installment_id', [$q3->id, $q4->id])->exists())->toBeFalse();

    // Editing the class fee structure afterwards leaves existing generated charges untouched.
    $beforeAmounts = FeeCharge::query()->where('enrollment_id', $continuingEnrollment->id)->pluck('amount_paise')->all();
    app(SaveFeeStructure::class)->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_250_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_250_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q3->id, 'amount_paise' => 1_250_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q4->id, 'amount_paise' => 1_250_000],
    ]);

    expect(FeeCharge::query()->where('enrollment_id', $continuingEnrollment->id)->pluck('amount_paise')->all())
        ->toBe($beforeAmounts);
});

test('GenerateFeeCharges is idempotent, generates only newly enrolled students on re-run, and writes one summary audit entry', function () {
    $fx = createFeeBillingFixture();
    ['school' => $school, 'admin' => $admin, 'year' => $year, 'section' => $section] = $fx;

    $s1 = Student::factory()->for($school)->create(['admission_date' => '2025-04-01']);
    Enrollment::factory()->for($school)->for($s1)->for($section)->for($year)->create(['enrolled_on' => '2026-04-01']);

    $generate = app(GenerateFeeCharges::class);
    $first = $generate->handle($admin, $year);

    expect($first->chargesCreated)->toBe(4)
        ->and($first->studentsAffected)->toBe(1)
        ->and($first->netAmountPaise)->toBe(4_000_000);

    $auditAfterFirst = Activity::query()->where('log_name', 'fee_charge')->latest('id')->first();
    expect($auditAfterFirst)->not->toBeNull()
        ->and($auditAfterFirst->event)->toBe('fee_charges_synced')
        ->and($auditAfterFirst->properties['charges_created'])->toBe(4)
        ->and($auditAfterFirst->properties['charges_updated'])->toBe(0)
        ->and($auditAfterFirst->properties['charges_reinstated'])->toBe(0)
        ->and($auditAfterFirst->properties['charges_cancelled'])->toBe(0)
        ->and($auditAfterFirst->properties['charges_skipped_paid'])->toBe(0)
        ->and($auditAfterFirst->description)->toBe('4 created, 0 updated, 0 reinstated, 0 cancelled, 0 skipped (paid), ₹40,000.00, for 1 student');

    // Second run writes zero charges and zero additional audit entries.
    $totalAuditsBefore = Activity::query()->count();
    $second = $generate->handle($admin, $year);

    expect($second->hasChanges())->toBeFalse()
        ->and($second->chargesCreated)->toBe(0)
        ->and($second->studentsAffected)->toBe(0)
        ->and(FeeCharge::query()->count())->toBe(4)
        ->and(Activity::query()->count())->toBe($totalAuditsBefore);

    // Enrolling one new student and re-running adds only the new student's charges.
    $s2 = Student::factory()->for($school)->create(['admission_date' => '2026-04-02']);
    Enrollment::factory()->newAdmission()->for($school)->for($s2)->for($section)->for($year)->create(['enrolled_on' => '2026-04-02']);

    $third = $generate->handle($admin, $year);
    expect($third->chargesCreated)->toBe(5)
        ->and($third->studentsAffected)->toBe(1)
        ->and($third->netAmountPaise)->toBe(4_500_000)
        ->and(FeeCharge::query()->count())->toBe(9);

    $auditAfterThird = Activity::query()->where('log_name', 'fee_charge')->latest('id')->first();
    expect($auditAfterThird->description)->toBe('5 created, 0 updated, 0 reinstated, 0 cancelled, 0 skipped (paid), ₹45,000.00, for 1 student');
});

test('GenerateFeeCharges syncs edited amounts, cancels removed lines or optional heads, reinstates re-added charges, and never touches paid charges', function () {
    $fx = createFeeBillingFixture();
    ['school' => $school, 'admin' => $admin, 'year' => $year, 'schoolClass' => $schoolClass, 'section' => $section, 'q1' => $q1, 'q2' => $q2, 'q3' => $q3, 'q4' => $q4, 'tuition' => $tuition, 'bus' => $bus] = $fx;

    $student = Student::factory()->for($school)->create(['admission_date' => '2025-04-01']);
    $enrollment = Enrollment::factory()->for($school)->for($student)->for($section)->for($year)->create([
        'enrolled_on' => '2026-04-01',
    ]);

    $optBus = app(AssignEnrollmentOptionalHead::class)->handle($admin, $enrollment, $bus, 150_000);
    $sibling = app(SaveConcessionType::class)->handle($admin, 'Sibling 10%', ConcessionKind::Percent, 1_000, [$tuition->id]);
    app(AssignEnrollmentConcession::class)->handle($admin, $enrollment, $sibling, 'Sibling discount');

    $generate = app(GenerateFeeCharges::class);
    $generate->handle($admin, $year);

    // Editing unpaid structure amounts and optional overrides syncs existing unpaid charges.
    app(SaveFeeStructure::class)->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_200_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_200_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q3->id, 'amount_paise' => 1_200_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q4->id, 'amount_paise' => 1_200_000],
        ['fee_head_id' => $bus->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 150_000],
        ['fee_head_id' => $bus->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 150_000],
        ['fee_head_id' => $bus->id, 'fee_installment_id' => $q3->id, 'amount_paise' => 150_000],
        ['fee_head_id' => $bus->id, 'fee_installment_id' => $q4->id, 'amount_paise' => 150_000],
    ]);
    app(AssignEnrollmentOptionalHead::class)->handle($admin, $enrollment, $bus, 200_000);

    // Deactivating the already-assigned concession still preserves its discount on sync.
    app(SetConcessionTypeActive::class)->handle($admin, $sibling, false);

    $previewUpdate = $generate->preview($admin, $year);
    $syncUpdate = $generate->handle($admin, $year);

    expect($previewUpdate->chargesUpdated)->toBe(8)
        ->and($syncUpdate->chargesUpdated)->toBe(8)
        ->and(FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_head_id', $tuition->id)->firstOrFail()->amount_paise)->toBe(1_200_000)
        ->and(FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_head_id', $tuition->id)->firstOrFail()->concession_paise)->toBe(120_000)
        ->and(FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_head_id', $bus->id)->firstOrFail()->amount_paise)->toBe(200_000);

    // Removing optional head cancels all unpaid Bus charges cleanly, leaving Tuition untouched.
    app(RemoveEnrollmentOptionalHead::class)->handle($admin, $optBus);
    $syncRemoveBus = $generate->handle($admin, $year, enrollment: $enrollment);

    expect($syncRemoveBus->chargesCancelled)->toBe(4)
        ->and(FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_head_id', $bus->id)->whereNotNull('cancelled_at')->count())->toBe(4);

    $cancelledBus = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_head_id', $bus->id)->firstOrFail();
    expect($cancelledBus->cancelled_by)->toBe($admin->id)
        ->and($cancelledBus->cancel_reason)->toBe('Fee structure changed')
        ->and($cancelledBus->owedPaise())->toBe(0);

    // Removing Q4 Tuition from class structure cancels Q4 Tuition; re-adding Q4 Tuition & Bus reinstates them cleanly.
    app(SaveFeeStructure::class)->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_200_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_200_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q3->id, 'amount_paise' => 1_200_000],
    ]);

    $syncRemoveQ4 = $generate->handle($admin, $year, schoolClass: $schoolClass);
    expect($syncRemoveQ4->chargesCancelled)->toBe(1)
        ->and(FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_head_id', $tuition->id)->where('fee_installment_id', $q4->id)->firstOrFail()->isCancelled())->toBeTrue();

    // Re-add Q4 Tuition (with new amount) and re-opt Bus -> cancelled rows are reinstated cleanly.
    app(SaveFeeStructure::class)->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_200_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_200_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q3->id, 'amount_paise' => 1_200_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q4->id, 'amount_paise' => 1_300_000],
        ['fee_head_id' => $bus->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 150_000],
        ['fee_head_id' => $bus->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 150_000],
        ['fee_head_id' => $bus->id, 'fee_installment_id' => $q3->id, 'amount_paise' => 150_000],
        ['fee_head_id' => $bus->id, 'fee_installment_id' => $q4->id, 'amount_paise' => 150_000],
    ]);
    $optBus2 = app(AssignEnrollmentOptionalHead::class)->handle($admin, $enrollment, $bus, 210_000);

    $syncReinstate = $generate->handle($admin, $year);
    expect($syncReinstate->chargesReinstated)->toBe(5)
        ->and(FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_head_id', $tuition->id)->where('fee_installment_id', $q4->id)->firstOrFail()->isCancelled())->toBeFalse()
        ->and(FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_head_id', $tuition->id)->where('fee_installment_id', $q4->id)->firstOrFail()->amount_paise)->toBe(1_300_000)
        ->and(FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_head_id', $bus->id)->firstOrFail()->amount_paise)->toBe(210_000);

    // Mark Q1 Bus as paid, then remove Bus: paid Q1 Bus stays intact and is reported in skippedPaidCharges; Q2-Q4 Bus are cancelled.
    $q1Bus = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_head_id', $bus->id)->where('fee_installment_id', $q1->id)->firstOrFail();
    $q1Bus->update(['paid_paise' => 100_000]);

    app(RemoveEnrollmentOptionalHead::class)->handle($admin, $optBus2);
    $syncWithPaid = $generate->handle($admin, $year, enrollment: $enrollment);

    expect($syncWithPaid->chargesCancelled)->toBe(3)
        ->and($syncWithPaid->chargesSkippedPaid)->toBe(1)
        ->and($syncWithPaid->skippedPaidCharges[0]['fee_charge_id'])->toBe($q1Bus->id)
        ->and($q1Bus->fresh()->isCancelled())->toBeFalse()
        ->and($q1Bus->fresh()->paid_paise)->toBe(100_000);

    // Running sync twice does nothing and writes zero additional audit entries.
    $auditsBeforeNoOp = Activity::query()->count();
    $noOp = $generate->handle($admin, $year, enrollment: $enrollment);
    expect($noOp->chargesCreated)->toBe(0)
        ->and($noOp->chargesUpdated)->toBe(0)
        ->and($noOp->chargesReinstated)->toBe(0)
        ->and($noOp->chargesCancelled)->toBe(0)
        ->and($noOp->chargesSkippedPaid)->toBe(1)
        ->and(Activity::query()->count())->toBe($auditsBeforeNoOp);
});

test('Concessions compute RTE 100%, Sibling 10% half-up rupee rounding, and fixed capped discounts without floats', function () {
    $fx = createFeeBillingFixture();
    ['school' => $school, 'admin' => $admin, 'year' => $year, 'schoolClass' => $schoolClass, 'section' => $section, 'q1' => $q1, 'q2' => $q2, 'q3' => $q3, 'q4' => $q4, 'tuition' => $tuition, 'bus' => $bus] = $fx;

    // Set odd tuition amounts: ₹3,333 in Q1, ₹3,335 in Q2; ₹1,500 Bus in Q1, Q2.
    app(SaveFeeStructure::class)->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 333_300],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 333_500],
        ['fee_head_id' => $bus->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 150_000],
    ]);

    $saveConcession = app(SaveConcessionType::class);
    $rte = $saveConcession->handle($admin, 'RTE Exemption', ConcessionKind::Percent, 10_000, [$tuition->id, $bus->id]);
    $sibling = $saveConcession->handle($admin, 'Sibling Discount 10%', ConcessionKind::Percent, 1_000, [$tuition->id]);
    $fixedLarge = $saveConcession->handle($admin, 'Transport Support', ConcessionKind::FixedPaise, 200_000, [$bus->id]);

    // Validation bounds check.
    expect(fn () => $saveConcession->handle($admin, 'Over 100', ConcessionKind::Percent, 10_001, [$tuition->id]))
        ->toThrow(ValidationException::class)
        ->and(fn () => $saveConcession->handle($admin, 'Over cap fixed', ConcessionKind::FixedPaise, Money::MAX_LINE_PAISE + 1, [$tuition->id]))
        ->toThrow(ValidationException::class)
        ->and(fn () => $saveConcession->handle($admin, 'No heads', ConcessionKind::Percent, 1_000, []))
        ->toThrow(ValidationException::class);

    $assignConcession = app(AssignEnrollmentConcession::class);

    // Student A: RTE 100% covers both Tuition and Bus -> owed 0 across all charges.
    $studentA = Student::factory()->for($school)->create(['admission_date' => '2025-04-01']);
    $enrA = Enrollment::factory()->for($school)->for($studentA)->for($section)->for($year)->create(['enrolled_on' => '2026-04-01']);
    app(AssignEnrollmentOptionalHead::class)->handle($admin, $enrA, $bus);
    $assignConcession->handle($admin, $enrA, $rte, 'RTE Quota Approval');

    // Student B: Sibling 10% (only Tuition) + Fixed ₹2,000 on Bus (capped at ₹1,500).
    $studentB = Student::factory()->for($school)->create(['admission_date' => '2025-04-01']);
    $enrB = Enrollment::factory()->for($school)->for($studentB)->for($section)->for($year)->create(['enrolled_on' => '2026-04-01']);
    app(AssignEnrollmentOptionalHead::class)->handle($admin, $enrB, $bus);
    $assignConcession->handle($admin, $enrB, $sibling, 'Older sibling in Class 5');
    $assignConcession->handle($admin, $enrB, $fixedLarge, 'Route waiver');

    app(GenerateFeeCharges::class)->handle($admin, $year);

    $chargesA = FeeCharge::query()->where('enrollment_id', $enrA->id)->get();
    expect($chargesA->sum(fn (FeeCharge $c): int => $c->owedPaise()))->toBe(0);

    $q1TuitionB = FeeCharge::query()->where('enrollment_id', $enrB->id)->where('fee_head_id', $tuition->id)->where('fee_installment_id', $q1->id)->firstOrFail();
    $q2TuitionB = FeeCharge::query()->where('enrollment_id', $enrB->id)->where('fee_head_id', $tuition->id)->where('fee_installment_id', $q2->id)->firstOrFail();
    $q1BusB = FeeCharge::query()->where('enrollment_id', $enrB->id)->where('fee_head_id', $bus->id)->where('fee_installment_id', $q1->id)->firstOrFail();

    // 10% of ₹3,333 = 333.30 -> ₹333 (33,300 paise); 10% of ₹3,335 = 333.50 -> ₹334 (33,400 paise).
    // Fixed ₹2,000 capped at ₹1,500 (150,000 paise).
    expect($q1TuitionB->concession_paise)->toBe(33_300)
        ->and($q2TuitionB->concession_paise)->toBe(33_400)
        ->and($q1BusB->concession_paise)->toBe(150_000)
        ->and($q1BusB->owedPaise())->toBe(0);

    // Formula injection or inactive concession assignment is refused.
    app(SetConcessionTypeActive::class)->handle($admin, $sibling, false);
    $enrC = Enrollment::factory()->for($school)->for(Student::factory()->for($school)->create())->for($section)->for($year)->create();

    expect(fn () => $assignConcession->handle($admin, $enrC, $rte, '=CMD|calc'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $assignConcession->handle($admin, $enrC, $sibling, 'Late request'))
        ->toThrow(ValidationException::class);

    // Deactivating a concession still allows already-assigned students (Student B) to keep their concession when syncing.
    $chargesBeforeSync = (int) FeeCharge::query()->where('enrollment_id', $enrB->id)->where('fee_head_id', $tuition->id)->sum('concession_paise');
    app(GenerateFeeCharges::class)->handle($admin, $year, enrollment: $enrB);
    expect((int) FeeCharge::query()->where('enrollment_id', $enrB->id)->where('fee_head_id', $tuition->id)->sum('concession_paise'))
        ->toBe($chargesBeforeSync);
});

test('ReapplyConcessions updates unpaid charges and preserves charges with paid_paise > 0', function () {
    $fx = createFeeBillingFixture();
    ['school' => $school, 'admin' => $admin, 'year' => $year, 'section' => $section, 'q1' => $q1, 'q2' => $q2, 'tuition' => $tuition] = $fx;

    $student = Student::factory()->for($school)->create(['admission_date' => '2025-04-01']);
    $enrollment = Enrollment::factory()->for($school)->for($student)->for($section)->for($year)->create([
        'enrolled_on' => '2026-04-01',
    ]);

    app(GenerateFeeCharges::class)->handle($admin, $year);

    $q1Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q1->id)->firstOrFail();
    $q2Charge = FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q2->id)->firstOrFail();

    // Record a partial payment against Q1 so paid_paise > 0; Q2..Q4 remain unpaid.
    $q1Charge->update(['paid_paise' => 500_000]);

    // Also create a Manual charge to confirm ReapplyConcessions only touches structure charges.
    $manualCharge = FeeCharge::factory()->for($school)->create([
        'academic_year_id' => $year->id,
        'enrollment_id' => $enrollment->id,
        'fee_head_id' => $tuition->id,
        'fee_installment_id' => null,
        'kind' => FeeChargeKind::Manual,
        'amount_paise' => 100_000,
        'concession_paise' => 0,
        'paid_paise' => 0,
        'due_date' => '2026-05-01',
        'created_by' => $admin->id,
    ]);

    $concession = app(SaveConcessionType::class)->handle($admin, 'Sibling 20%', ConcessionKind::Percent, 2_000, [$tuition->id]);
    $assignment = app(AssignEnrollmentConcession::class)->handle($admin, $enrollment, $concession, 'Sibling discount');

    $result = app(ReapplyConcessions::class)->handle($admin, $enrollment);

    expect($result->chargesUpdated)->toBe(3)
        ->and($result->chargesSkippedPaid)->toBe(1)
        ->and($result->skippedPaidCharges[0]['fee_charge_id'])->toBe($q1Charge->id)
        ->and($q1Charge->fresh()->concession_paise)->toBe(0)
        ->and($q2Charge->fresh()->concession_paise)->toBe(200_000)
        ->and($manualCharge->fresh()->concession_paise)->toBe(0);

    // Removing the concession and reapplying resets unpaid charges back to 0 while Q1 remains untouched.
    app(RemoveEnrollmentConcession::class)->handle($admin, $assignment);
    $removeResult = app(ReapplyConcessions::class)->handle($admin, $enrollment);

    expect($removeResult->chargesUpdated)->toBe(3)
        ->and($q2Charge->fresh()->concession_paise)->toBe(0)
        ->and($q1Charge->fresh()->concession_paise)->toBe(0);

    // Closing the academic year refuses assign/remove/optional/reapply/generate actions.
    $year->is_current = false;
    $year->closed_at = now();
    $year->save();

    expect(fn () => app(AssignEnrollmentConcession::class)->handle($admin, $enrollment, $concession, 'Closed check'))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(ReapplyConcessions::class)->handle($admin, $enrollment))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(GenerateFeeCharges::class)->handle($admin, $year))
        ->toThrow(ValidationException::class);
});

test('Fees\Setup manages concessions and generates charges via preview modal; Students\Show Fee Ledger respects roles and tenant isolation', function () {
    $fx = createFeeBillingFixture();
    ['school' => $school, 'admin' => $admin, 'year' => $year, 'section' => $section, 'tuition' => $tuition, 'bus' => $bus] = $fx;

    $owner = createFeeChargeMember($school, SchoolRole::Owner);
    $accountant = createFeeChargeMember($school, SchoolRole::Accountant);
    $teacher = createFeeChargeMember($school, SchoolRole::Teacher);
    $disabledAdmin = createFeeChargeMember($school, SchoolRole::Admin, MembershipStatus::Disabled);

    $student = Student::factory()->for($school)->create(['admission_date' => '2025-04-01']);
    $enrollment = Enrollment::factory()->for($school)->for($student)->for($section)->for($year)->create([
        'enrolled_on' => '2026-04-01',
    ]);

    // 1) Admin uses Fees\Setup Livewire UI to create a 10% Tuition concession, preview, and generate charges.
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    Livewire::actingAs($admin)
        ->test(ConcessionFormModal::class)
        ->call('openCreateModal')
        ->set('form.name', 'Staff Child')
        ->set('form.kind', ConcessionKind::Percent->value)
        ->set('form.value', '10')
        ->set('form.fee_head_ids', [$tuition->id])
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(ConcessionFormModal::CONCESSIONS_CHANGED_EVENT);

    $concession = ConcessionType::query()->where('name', 'Staff Child')->firstOrFail();
    expect($concession->value)->toBe(1_000);

    $generate = Livewire::actingAs($admin)
        ->test(GenerateChargesModal::class)
        ->call('openModal', $year->id);

    expect($generate->instance()->preview?->chargesCreated)->toBe(4)
        ->and($generate->instance()->preview?->studentsAffected)->toBe(1)
        ->and($generate->instance()->preview?->netAmountPaise)->toBe(4_000_000);

    $generate->call('confirm')
        ->assertSet('showModal', false);

    expect(FeeCharge::query()->where('enrollment_id', $enrollment->id)->count())->toBe(4);

    // 2) Teacher cannot see Fees tab or open Fees tab via Livewire.
    Livewire::actingAs($teacher)
        ->test(StudentShow::class, ['student' => $student])
        ->assertDontSee('data-test="tab-fees"', false)
        ->call('setTab', 'fees')
        ->assertForbidden();

    // 3) Accountant sees the Fees tab and can sync and adjust charges, but concessions and optional heads stay with fees.manage.
    Livewire::actingAs($accountant)
        ->test(StudentShow::class, ['student' => $student])
        ->assertSee('data-test="tab-fees"', false)
        ->call('setTab', 'fees')
        ->assertSee('data-test="fee-ledger-groups"', false)
        ->assertSee('data-test="student-receipts-section"', false)
        ->assertSee('₹40,000.00')
        ->assertSee('data-test="sync-student-charges-button"', false)
        ->assertSee('data-test="add-manual-charge-button"', false)
        ->assertDontSee('data-test="assign-concession-button"', false)
        ->assertDontSee('data-test="assign-optional-head-button"', false);

    Livewire::actingAs($accountant)
        ->test(AssignConcessionModal::class, ['studentId' => $student->id])
        ->assertForbidden();

    // 4) Owner sees yearly preview when setting optional override, assigns concession & optional head, and syncs charges.
    Livewire::actingAs($owner)
        ->test(AssignConcessionModal::class, ['studentId' => $student->id])
        ->call('openModal', $enrollment->id)
        ->set('concessionTypeId', $concession->id)
        ->set('reason', 'Staff child approval')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showModal', false)
        ->assertDispatched(StudentShowFees::LEDGER_CHANGED_EVENT);

    Livewire::actingAs($owner)
        ->test(OptionalHeadModal::class, ['studentId' => $student->id])
        ->call('openModal', $enrollment->id)
        ->set('feeHeadId', $bus->id)
        ->set('overrideAmount', '1,800')
        ->assertSee('₹1,800.00 per instalment × 4 instalments = ₹7,200.00 yearly total')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(StudentShowFees::LEDGER_CHANGED_EVENT);

    $showOwner = Livewire::actingAs($owner)
        ->test(StudentShowFees::class, ['student' => $student])
        ->call('syncStudentCharges')
        ->assertSee('₹43,200.00');

    expect(EnrollmentConcession::query()->where('enrollment_id', $enrollment->id)->count())->toBe(1)
        ->and(EnrollmentOptionalHead::query()->where('enrollment_id', $enrollment->id)->firstOrFail()->amount_paise)->toBe(180_000)
        ->and((int) FeeCharge::query()->where('enrollment_id', $enrollment->id)->sum('concession_paise'))->toBe(400_000)
        ->and((int) FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_head_id', $bus->id)->sum('amount_paise'))->toBe(720_000);

    // Removing optional head + syncing cancels the unpaid Bus charges cleanly on the ledger.
    $optAssignment = EnrollmentOptionalHead::query()->where('enrollment_id', $enrollment->id)->firstOrFail();
    $showOwner->call('confirmRemove', 'optional_head', $optAssignment->id)
        ->assertSet('showRemoveModal', true)
        ->call('remove')
        ->assertSet('showRemoveModal', false)
        ->call('syncStudentCharges')
        ->assertSee('₹36,000.00');
    expect(EnrollmentOptionalHead::query()->where('enrollment_id', $enrollment->id)->count())->toBe(0)
        ->and(FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_head_id', $bus->id)->whereNull('cancelled_at')->count())->toBe(0);

    // 5) Composite FK prevents inserting a FeeCharge whose academic_year_id differs from its enrollment's academic_year_id.
    $otherYearInSameSchool = AcademicYear::factory()->for($school)->create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);

    expect(fn () => DB::table('fee_charges')->insert([
        'id' => '01m8nytestcrossyear00000001',
        'school_id' => $school->id,
        'academic_year_id' => $otherYearInSameSchool->id,
        'enrollment_id' => $enrollment->id,
        'fee_head_id' => $tuition->id,
        'fee_installment_id' => null,
        'kind' => FeeChargeKind::Manual->value,
        'amount_paise' => 100_000,
        'concession_paise' => 0,
        'paid_paise' => 0,
        'due_date' => '2027-05-01',
        'created_by' => $admin->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // 5) Disabled staff and cross-school records are blocked.
    expect(fn () => app(GenerateFeeCharges::class)->handle($disabledAdmin, $year))
        ->toThrow(AuthorizationException::class);

    $otherSchool = School::factory()->active()->create();
    CurrentSchool::set($otherSchool);
    $otherYear = AcademicYear::factory()->for($otherSchool)->current()->create();
    CurrentSchool::set($school);

    expect(fn () => app(GenerateFeeCharges::class)->handle($admin, $otherYear))
        ->toThrow(ModelNotFoundException::class);
});

test('Deactivated concession types continue applying to students who already have them assigned', function () {
    $fx = createFeeBillingFixture();
    ['school' => $school, 'admin' => $admin, 'year' => $year, 'section' => $section, 'tuition' => $tuition] = $fx;

    $earlyBird = app(SaveConcessionType::class)->handle($admin, 'Early Bird 15%', ConcessionKind::Percent, 1_500, [$tuition->id]);

    $existingRecipient = Student::factory()->for($school)->create(['admission_date' => '2025-04-01']);
    $existingEnrollment = Enrollment::factory()->for($school)->for($existingRecipient)->for($section)->for($year)->create([
        'enrolled_on' => '2026-04-01',
    ]);
    app(AssignEnrollmentConcession::class)->handle($admin, $existingEnrollment, $earlyBird, 'Approved before cutoff');

    // Deactivating the concession stops new student assignments without stripping existing recipients.
    app(SetConcessionTypeActive::class)->handle($admin, $earlyBird, false);

    $result = app(GenerateFeeCharges::class)->handle($admin, $year, enrollment: $existingEnrollment);

    expect($result->chargesCreated)->toBe(4)
        ->and($result->concessionAmountPaise)->toBe(600_000)
        ->and((int) FeeCharge::query()->where('enrollment_id', $existingEnrollment->id)->sum('concession_paise'))->toBe(600_000);

    $otherStudent = Student::factory()->for($school)->create(['admission_date' => '2025-04-01']);
    $otherEnrollment = Enrollment::factory()->for($school)->for($otherStudent)->for($section)->for($year)->create([
        'enrolled_on' => '2026-04-01',
    ]);

    expect(fn () => app(AssignEnrollmentConcession::class)->handle($admin, $otherEnrollment, $earlyBird, 'After cutoff'))
        ->toThrow(ValidationException::class);
});

test('admitting a student bills the fee structure at once and takes the new-admission flag from the admission date unless it is given', function () {
    CarbonImmutable::setTestNow('2026-04-20 10:00:00');
    $fx = createFeeBillingFixture();
    ['school' => $school, 'admin' => $admin, 'year' => $year, 'section' => $section, 'q1' => $q1, 'admission' => $admission] = $fx;

    $admitted = 0;
    $admit = function (string $admissionNo, string $admissionDate, array $enrollment = []) use ($admin, $year, $section, &$admitted): Student {
        $admitted++;

        return app(AdmitStudent::class)->handle(
            $admin,
            [
                'admission_no' => $admissionNo,
                'admission_date' => $admissionDate,
                'name' => "Kavya Joshi {$admitted}",
                'date_of_birth' => '2019-05-10',
                'gender' => Gender::Female->value,
            ],
            [['name' => "Mahesh Joshi {$admitted}", 'mobile' => '987654321'.$admitted, 'relationship' => 'father', 'is_primary' => true]],
            ['academic_year_id' => $year->id, 'section_id' => $section->id, ...$enrollment],
            true,
        );
    };
    $chargesOf = fn (Student $student) => FeeCharge::query()->where('enrollment_id', $student->enrollments()->value('id'));

    // Admitted for this session (or up to 6 months before it): a new admission billed the Admission Fee on its first instalment.
    $freshAdmission = $admit('ADM-NEW-1', '2026-01-15');
    $earlyBird = $admit('ADM-NEW-2', '2025-10-05');

    // Admitted in an earlier session: a continuing student, unless the admission says otherwise.
    $continuing = $admit('ADM-OLD-1', '2023-06-01');
    $correctedToNew = $admit('ADM-OLD-2', '2023-06-01', ['is_new_admission' => true]);
    $correctedToContinuing = $admit('ADM-NEW-3', '2026-04-02', ['is_new_admission' => false]);

    expect($freshAdmission->enrollments()->value('is_new_admission'))->toBeTruthy()
        ->and($earlyBird->enrollments()->value('is_new_admission'))->toBeTruthy()
        ->and($continuing->enrollments()->value('is_new_admission'))->toBeFalsy()
        ->and($correctedToNew->enrollments()->value('is_new_admission'))->toBeTruthy()
        ->and($correctedToContinuing->enrollments()->value('is_new_admission'))->toBeFalsy()
        ->and($chargesOf($freshAdmission)->count())->toBe(5)
        ->and($chargesOf($freshAdmission)->where('fee_head_id', $admission->id)->value('fee_installment_id'))->toBe($q1->id)
        ->and($chargesOf($earlyBird)->where('fee_head_id', $admission->id)->exists())->toBeTrue()
        ->and($chargesOf($continuing)->count())->toBe(4)
        ->and($chargesOf($continuing)->where('fee_head_id', $admission->id)->exists())->toBeFalse()
        ->and($chargesOf($correctedToNew)->where('fee_head_id', $admission->id)->exists())->toBeTrue()
        ->and($chargesOf($correctedToContinuing)->where('fee_head_id', $admission->id)->exists())->toBeFalse();
});

test('a confirmed class correction bills unpaid charges at the new class fees and keeps paid charges', function () {
    $fx = createFeeBillingFixture();
    ['school' => $school, 'admin' => $admin, 'year' => $year, 'section' => $section, 'q1' => $q1, 'q2' => $q2, 'q3' => $q3, 'q4' => $q4, 'tuition' => $tuition] = $fx;

    $classTwo = SchoolClass::factory()->for($school)->create(['name' => 'Class 2', 'sort_order' => 2]);
    $sectionTwo = Section::factory()->for($school)->for($classTwo)->for($year)->create(['name' => 'A']);
    app(SaveFeeStructure::class)->handle($admin, $year, $classTwo, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_200_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_200_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q3->id, 'amount_paise' => 1_200_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q4->id, 'amount_paise' => 1_200_000],
    ]);

    $student = Student::factory()->for($school)->create(['admission_date' => '2025-04-01']);
    $enrollment = Enrollment::factory()->for($school)->for($student)->for($section)->for($year)->create(['enrolled_on' => '2026-04-01']);
    app(GenerateFeeCharges::class)->handle($admin, $year, enrollment: $enrollment);
    FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_installment_id', $q1->id)->firstOrFail()->update(['paid_paise' => 1_000_000]);

    $enrollment = $enrollment->fresh() ?? $enrollment;
    $moved = app(ChangeSection::class)->handle($admin, $enrollment, $sectionTwo, null, $enrollment->versionToken(), allowClassChange: true);
    $amountFor = fn (FeeInstallment $installment): int => (int) FeeCharge::query()
        ->where('enrollment_id', $enrollment->id)
        ->where('fee_installment_id', $installment->id)
        ->value('amount_paise');

    expect($moved->classChanged)->toBeTrue()
        ->and($moved->feeSync?->outcome)->toBe(FeeSyncOutcome::Synced)
        ->and($moved->feeSync?->result?->chargesUpdated)->toBe(3)
        ->and($moved->feeSync?->result?->chargesSkippedPaid)->toBe(1)
        ->and($amountFor($q1))->toBe(1_000_000)
        ->and($amountFor($q2))->toBe(1_200_000)
        ->and($amountFor($q4))->toBe(1_200_000);
});

test('withdrawing a new admission cancels every unpaid charge, keeps paid ones, and is refused for continuing students', function () {
    CarbonImmutable::setTestNow('2026-05-20 10:00:00');
    $fx = createFeeBillingFixture();
    ['school' => $school, 'admin' => $admin, 'year' => $year, 'section' => $section, 'q1' => $q1, 'admission' => $admission] = $fx;

    $newStudent = Student::factory()->for($school)->create(['admission_date' => '2026-03-15']);
    $newEnrollment = Enrollment::factory()->newAdmission()->for($school)->for($newStudent)->for($section)->for($year)->create(['enrolled_on' => '2026-04-01']);
    $continuingStudent = Student::factory()->for($school)->create(['admission_date' => '2024-04-01']);
    $continuingEnrollment = Enrollment::factory()->for($school)->for($continuingStudent)->for($section)->for($year)->create(['enrolled_on' => '2026-04-01']);
    app(GenerateFeeCharges::class)->handle($admin, $year);

    // The Admission Fee was paid; the Q1 tuition (already due) and the later instalments were not.
    FeeCharge::query()->where('enrollment_id', $newEnrollment->id)->where('fee_head_id', $admission->id)->firstOrFail()->update(['paid_paise' => 500_000]);

    expect(fn () => app(MarkStudentLeft::class)->withdrawAdmission($admin, $continuingEnrollment, '2026-05-10'))
        ->toThrow(ValidationException::class, 'Only a new admission can be withdrawn.');

    $result = app(MarkStudentLeft::class)->withdrawAdmission($admin, $newEnrollment, '2026-05-10', remarks: 'Family moved to Pune');
    $open = FeeCharge::query()->where('enrollment_id', $newEnrollment->id)->whereNull('cancelled_at')->get();

    expect($result->enrollment->status)->toBe(EnrollmentStatus::Left)
        ->and($result->enrollment->left_on?->toDateString())->toBe('2026-05-10')
        ->and($result->enrollment->leaving_reason)->toBe(LeavingReason::AdmissionWithdrawn)
        ->and($result->enrollment->leaving_remarks)->toBe('Family moved to Pune')
        ->and($result->feeSyncResult?->chargesCancelled)->toBe(4)
        ->and($result->feeSyncResult?->chargesSkippedPaid)->toBe(1)
        ->and($open)->toHaveCount(1)
        ->and($open->first()?->fee_head_id)->toBe($admission->id)
        ->and($newStudent->fresh()?->status)->toBe(StudentStatus::Left)
        ->and(Activity::query()->where('event', 'admission_withdrawn')->exists())->toBeTrue()
        ->and(FeeCharge::query()->where('enrollment_id', $continuingEnrollment->id)->whereNull('cancelled_at')->count())->toBe(4)
        ->and(FeeCharge::query()->where('enrollment_id', $newEnrollment->id)->where('fee_installment_id', $q1->id)->where('fee_head_id', '!=', $admission->id)->whereNull('cancelled_at')->exists())->toBeFalse();
});

test('correcting the new-admission flag adds or cancels the unpaid admission fee and needs the charges permission', function () {
    $fx = createFeeBillingFixture();
    ['school' => $school, 'admin' => $admin, 'year' => $year, 'section' => $section, 'admission' => $admission] = $fx;
    $teacher = createFeeChargeMember($school, SchoolRole::Teacher);

    $student = Student::factory()->for($school)->create(['admission_date' => '2024-04-01']);
    $enrollment = Enrollment::factory()->for($school)->for($student)->for($section)->for($year)->create(['enrolled_on' => '2026-04-01']);
    app(GenerateFeeCharges::class)->handle($admin, $year, enrollment: $enrollment);
    $admissionCharge = fn (): ?FeeCharge => FeeCharge::query()->where('enrollment_id', $enrollment->id)->where('fee_head_id', $admission->id)->first();

    expect(fn () => app(SetNewAdmission::class)->handle($teacher, $enrollment, true))->toThrow(AuthorizationException::class)
        ->and($admissionCharge())->toBeNull();

    Livewire::actingAs($admin)
        ->test(StudentShowFees::class, ['student' => $student])
        ->assertSee('data-test="fee-continuing-badge"', false)
        ->call('setNewAdmission', true)
        ->assertSee('data-test="fee-new-admission-badge"', false)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Marked as a new admission. Charges synced (1 created).');

    expect($enrollment->fresh()?->is_new_admission)->toBeTrue()
        ->and($admissionCharge()?->isCancelled())->toBeFalse()
        ->and(Activity::query()->where('event', 'new_admission_changed')->exists())->toBeTrue();

    $result = app(SetNewAdmission::class)->handle($admin, $enrollment->fresh() ?? $enrollment, false);

    expect($result?->chargesCancelled)->toBe(1)
        ->and($enrollment->fresh()?->is_new_admission)->toBeFalse()
        ->and($admissionCharge()?->isCancelled())->toBeTrue();

    Livewire::actingAs($teacher)
        ->test(StudentShowFees::class, ['student' => $student])
        ->assertForbidden();
});
