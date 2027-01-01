<?php

use App\Actions\Fees\DeleteFeeHead;
use App\Actions\Fees\DeleteFeeInstallment;
use App\Actions\Fees\SaveFeeHead;
use App\Actions\Fees\SaveFeeInstallment;
use App\Actions\Fees\SaveFeeStructure;
use App\Actions\Fees\SetFeeHeadActive;
use App\Enums\FeeChargeKind;
use App\Enums\FeeHeadAppliesTo;
use App\Enums\FeeHeadCategory;
use App\Enums\LateFeeMode;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Livewire\Fees\Setup\FeeHeadFormModal;
use App\Livewire\Fees\Setup\Index as FeesSetup;
use App\Livewire\Fees\Setup\InstallmentFormModal;
use App\Livewire\Fees\Setup\Structure;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeStructureLine;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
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
    FeeHead::query();
});

afterEach(function (): void {
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

/**
 * Provision a user with active or disabled school membership and role for fee setup tests.
 */
function createFeeSetupMember(School $school, SchoolRole $role, MembershipStatus $status = MembershipStatus::Active): User
{
    $user = User::factory()->create();

    ($status === MembershipStatus::Disabled ? Membership::factory()->disabled() : Membership::factory()->active())
        ->for($user)
        ->for($school)
        ->create();

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    setPermissionsTeamId(null);

    return $user;
}

test('FeeStructureLine composite foreign keys reject cross-year instalments and cross-school classes or heads at DB level', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    CurrentSchool::set($schoolA);
    $year26 = AcademicYear::factory()->for($schoolA)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $year27 = AcademicYear::factory()->for($schoolA)->create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);
    $classA = SchoolClass::factory()->for($schoolA)->create();
    $headA = FeeHead::factory()->for($schoolA)->create();
    $instYear27 = FeeInstallment::factory()->for($schoolA)->for($year27)->create([
        'due_date' => '2027-04-10',
        'sort_order' => 1,
    ]);

    CurrentSchool::set($schoolB);
    $classB = SchoolClass::factory()->for($schoolB)->create();

    CurrentSchool::set($schoolA);

    // Cross-year instalment on fee_structure_lines violates composite (school_id, academic_year_id, fee_installment_id) FK.
    expect(fn () => DB::table('fee_structure_lines')->insert([
        'id' => '01TESTSTRUCTLINE0000000001',
        'school_id' => $schoolA->id,
        'academic_year_id' => $year26->id,
        'class_id' => $classA->id,
        'fee_head_id' => $headA->id,
        'fee_installment_id' => $instYear27->id,
        'amount_paise' => 100000,
    ]))->toThrow(QueryException::class);

    // Cross-school class on fee_structure_lines violates composite (school_id, class_id) FK.
    $instYear26 = FeeInstallment::factory()->for($schoolA)->for($year26)->create([
        'due_date' => '2026-04-10',
        'sort_order' => 1,
    ]);

    expect(fn () => DB::table('fee_structure_lines')->insert([
        'id' => '01TESTSTRUCTLINE0000000002',
        'school_id' => $schoolA->id,
        'academic_year_id' => $year26->id,
        'class_id' => $classB->id,
        'fee_head_id' => $headA->id,
        'fee_installment_id' => $instYear26->id,
        'amount_paise' => 100000,
    ]))->toThrow(QueryException::class);
});

test('SaveFeeHead, SetFeeHeadActive, and DeleteFeeHead enforce validation, usage guards, tenant isolation, and single audits', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    $adminA = createFeeSetupMember($schoolA, SchoolRole::Admin);
    $adminB = createFeeSetupMember($schoolB, SchoolRole::Admin);

    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);

    $saveHead = app(SaveFeeHead::class);
    $toggleHead = app(SetFeeHeadActive::class);
    $deleteHead = app(DeleteFeeHead::class);

    // Rejects formula-leading name/code.
    expect(fn () => $saveHead->handle($adminA, '=SUM(1,2)', 'TUI', FeeHeadAppliesTo::All, false, 1))
        ->toThrow(ValidationException::class)
        ->and(fn () => $saveHead->handle($adminA, 'Tuition', '@CMD', FeeHeadAppliesTo::All, false, 1))
        ->toThrow(ValidationException::class);

    $tuition = $saveHead->handle($adminA, '  Tuition Fee ', 'tui', FeeHeadAppliesTo::All, false, 1);

    expect($tuition->name)->toBe('Tuition Fee')
        ->and($tuition->code)->toBe('TUI')
        ->and($tuition->applies_to)->toBe(FeeHeadAppliesTo::All)
        ->and($tuition->is_active)->toBeTrue();

    // Case-insensitive duplicate head name rejected cleanly.
    expect(fn () => $saveHead->handle($adminA, 'tuition fee', 'TU2', FeeHeadAppliesTo::All, false, 2))
        ->toThrow(ValidationException::class);

    // Identical re-save writes zero extra audit logs.
    $logCountBeforeNoOp = Activity::query()->count();
    $saveHead->handle($adminA, 'Tuition Fee', 'TUI', FeeHeadAppliesTo::All, false, 1, true, $tuition, $tuition->versionToken());
    expect(Activity::query()->count())->toBe($logCountBeforeNoOp);

    // Updates without a version token, or with a stale one, are refused.
    expect(fn () => $saveHead->handle($adminA, 'Tuition Fee', 'TUI', FeeHeadAppliesTo::All, false, 1, true, $tuition))
        ->toThrow(ValidationException::class)
        ->and(fn () => $saveHead->handle($adminA, 'Tuition Fee', 'TUI', FeeHeadAppliesTo::All, false, 1, true, $tuition, 'stale-token'))
        ->toThrow(ValidationException::class);

    // Unused head can be deleted cleanly.
    $tempHead = $saveHead->handle($adminA, 'Temp Fee', 'TMP', FeeHeadAppliesTo::NewAdmissions, true, 9);
    $deleteHead->handle($adminA, $tempHead);
    expect(FeeHead::query()->whereKey($tempHead->id)->exists())->toBeFalse();

    // Once used in a structure line, deletion is blocked and deactivation works cleanly.
    $year = AcademicYear::factory()->for($schoolA)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($schoolA)->create();
    $inst = FeeInstallment::factory()->for($schoolA)->for($year)->create([
        'due_date' => '2026-04-10',
        'sort_order' => 1,
    ]);
    FeeStructureLine::factory()->for($schoolA)->create([
        'academic_year_id' => $year->id,
        'class_id' => $schoolClass->id,
        'fee_head_id' => $tuition->id,
        'fee_installment_id' => $inst->id,
        'amount_paise' => 500_000,
    ]);

    expect(fn () => $deleteHead->handle($adminA, $tuition))->toThrow(ValidationException::class);

    $deactivated = $toggleHead->handle($adminA, $tuition, false);
    expect($deactivated->is_active)->toBeFalse();

    // Cross-school actor gets ModelNotFoundException.
    CurrentSchool::set($schoolB);
    setPermissionsTeamId($schoolB->id);
    expect(fn () => $toggleHead->handle($adminB, $tuition, true))
        ->toThrow(ModelNotFoundException::class);
});

test('SaveFeeInstallment and DeleteFeeInstallment enforce year bounds, strictly increasing due dates, period bounds, and closed-year action guards', function () {
    $school = School::factory()->active()->create();
    $owner = createFeeSetupMember($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $openYear = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $closedYear = AcademicYear::factory()->for($school)->closed()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);

    $saveInst = app(SaveFeeInstallment::class);
    $deleteInst = app(DeleteFeeInstallment::class);

    // Due date outside academic year rejected.
    expect(fn () => $saveInst->handle($owner, $openYear, 'Early Q0', '2026-03-31', 0, 0, 1))
        ->toThrow(ValidationException::class)
        ->and(fn () => $saveInst->handle($owner, $openYear, 'Late Q5', '2027-04-01', 0, 0, 1))
        ->toThrow(ValidationException::class);

    // Closed academic year refused in action (not model hook).
    expect(fn () => $saveInst->handle($owner, $closedYear, 'Q1', '2025-04-10', 0, 0, 1))
        ->toThrow(ValidationException::class);

    $q1 = $saveInst->handle($owner, $openYear, 'Q1 Apr–Jun', '2026-04-10', 5, 25_000, 1);
    $q3 = $saveInst->handle($owner, $openYear, 'Q3 Oct–Dec', '2026-10-10', 5, 25_000, 3);

    // Inserting sort_order = 2 must be strictly between 2026-04-10 and 2026-10-10.
    expect(fn () => $saveInst->handle($owner, $openYear, 'Q2 Invalid Same', '2026-04-10', 5, 25_000, 2))
        ->toThrow(ValidationException::class)
        ->and(fn () => $saveInst->handle($owner, $openYear, 'Q2 Invalid Late', '2026-10-10', 5, 25_000, 2))
        ->toThrow(ValidationException::class);

    $q2 = $saveInst->handle($owner, $openYear, 'Q2 Jul–Sep', '2026-07-10', 5, 25_000, 2);
    $sorted = FeeInstallment::query()->where('academic_year_id', $openYear->id)->ordered()->get();

    // Verify billing period ends: Q1 ends on 2026-07-10, Q2 on 2026-10-10, Q3 on 2027-03-31.
    expect($q1->periodEndDate($sorted, $openYear)->toDateString())->toBe('2026-07-10')
        ->and($q2->periodEndDate($sorted, $openYear)->toDateString())->toBe('2026-10-10')
        ->and($q3->periodEndDate($sorted, $openYear)->toDateString())->toBe('2027-03-31');

    // Unused instalment deletes cleanly in open year.
    $deleteInst->handle($owner, $q3);
    expect(FeeInstallment::query()->whereKey($q3->id)->exists())->toBeFalse();

    // Closing the open year blocks modifying or deleting remaining instalments via action.
    $openYear->is_current = false;
    $openYear->closed_at = now();
    $openYear->save();
    expect(fn () => $saveInst->handle($owner, $openYear, 'Q4', '2027-01-10', 0, 0, 4))
        ->toThrow(ValidationException::class)
        ->and(fn () => $deleteInst->handle($owner, $q2))
        ->toThrow(ValidationException::class);
});

test('SaveFeeStructure replaces class grid atomically, omits zero-paise rows, refuses closed years, and logs old/new totals once', function () {
    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();
    $admin = createFeeSetupMember($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $otherYear = AcademicYear::factory()->for($school)->create([
        'name' => '2027-28',
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);
    $closedYear = AcademicYear::factory()->for($school)->closed()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 6', 'sort_order' => 6]);
    CurrentSchool::set($otherSchool);
    $otherClass = SchoolClass::factory()->for($otherSchool)->create(['name' => 'Foreign Class']);
    CurrentSchool::set($school);

    $tuition = FeeHead::factory()->for($school)->create(['name' => 'Tuition Fee', 'code' => 'TUI', 'sort_order' => 1]);
    $admission = FeeHead::factory()->for($school)->newAdmissionsOnly()->create(['name' => 'Admission Fee', 'code' => 'ADM', 'sort_order' => 2]);

    $q1 = FeeInstallment::factory()->for($school)->for($year)->create(['name' => 'Q1', 'due_date' => '2026-04-10', 'sort_order' => 1]);
    $q2 = FeeInstallment::factory()->for($school)->for($year)->create(['name' => 'Q2', 'due_date' => '2026-07-10', 'sort_order' => 2]);
    $foreignInst = FeeInstallment::factory()->for($school)->for($otherYear)->create(['name' => 'Next Q1', 'due_date' => '2027-04-10', 'sort_order' => 1]);

    $saveStructure = app(SaveFeeStructure::class);

    // Cross-year instalment & cross-school class refused.
    expect(fn () => $saveStructure->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $foreignInst->id, 'amount_paise' => 100_000],
    ]))->toThrow(ValidationException::class)
        ->and(fn () => $saveStructure->handle($admin, $year, $otherClass, [
            ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 100_000],
        ]))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $saveStructure->handle($admin, $closedYear, $schoolClass, []))
        ->toThrow(ValidationException::class);

    // Save grid with one zero amount: zero row is NOT persisted in fee_structure_lines.
    $result1 = $saveStructure->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_250_050],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_250_050],
        ['fee_head_id' => $admission->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 500_000],
        ['fee_head_id' => $admission->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 0],
    ]);

    expect($result1->changed)->toBeTrue()
        ->and($result1->oldTotalPaise)->toBe(0)
        ->and($result1->newTotalPaise)->toBe(3_000_100)
        ->and($result1->lineCount)->toBe(3)
        ->and(FeeStructureLine::query()->count())->toBe(3);

    $audit1 = Activity::query()->where('event', 'fee_structure_saved')->latest('id')->firstOrFail();
    expect($audit1->properties['old_total_paise'])->toBe(0)
        ->and($audit1->properties['new_total_paise'])->toBe(3_000_100);

    // Saving exact same grid writes zero additional audit entries.
    $logCountBeforeNoOp = Activity::query()->count();
    $resultNoOp = $saveStructure->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_250_050],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_250_050],
        ['fee_head_id' => $admission->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 500_000],
    ]);
    expect($resultNoOp->changed)->toBeFalse()
        ->and(Activity::query()->count())->toBe($logCountBeforeNoOp);

    // Replacing grid with zero for Admission Q1 removes that row and logs old -> new totals.
    $result2 = $saveStructure->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_500_000],
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_500_000],
        ['fee_head_id' => $admission->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 0],
    ]);

    expect($result2->changed)->toBeTrue()
        ->and($result2->oldTotalPaise)->toBe(3_000_100)
        ->and($result2->newTotalPaise)->toBe(3_000_000)
        ->and($result2->lineCount)->toBe(2)
        ->and(FeeStructureLine::query()->count())->toBe(2);
});

test('SaveFeeStructure is refused when paid charges exist and warns when unpaid structure charges exist', function () {
    $school = School::factory()->active()->create();
    $admin = createFeeSetupMember($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $section = Section::factory()->for($school)->for($schoolClass)->for($year)->create(['name' => 'A']);
    $student = Student::factory()->for($school)->create();
    $enrollment = Enrollment::factory()->for($school)->for($student)->for($section)->for($year)->create([
        'enrolled_on' => '2026-04-01',
    ]);

    $tuition = FeeHead::factory()->for($school)->create(['name' => 'Tuition', 'code' => 'TUI']);
    $q1 = FeeInstallment::factory()->for($school)->for($year)->create([
        'name' => 'Q1',
        'due_date' => '2026-04-10',
        'sort_order' => 1,
    ]);

    $saveStructure = app(SaveFeeStructure::class);
    $saveStructure->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_000_000],
    ]);

    $charge = FeeCharge::factory()->for($school)->create([
        'academic_year_id' => $year->id,
        'enrollment_id' => $enrollment->id,
        'fee_head_id' => $tuition->id,
        'fee_installment_id' => $q1->id,
        'kind' => FeeChargeKind::Structure,
        'amount_paise' => 1_000_000,
        'paid_paise' => 0,
        'due_date' => '2026-04-10',
        'created_by' => $admin->id,
    ]);

    // Unpaid charges exist: saving succeeds and returns hasUnpaidStructureCharges = true while snapshot stays intact.
    $unpaidResult = $saveStructure->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_200_000],
    ]);

    expect($unpaidResult->hasUnpaidStructureCharges)->toBeTrue()
        ->and($unpaidResult->newTotalPaise)->toBe(1_200_000)
        ->and($charge->fresh()->amount_paise)->toBe(1_000_000);

    // Once any structure charge for (year, class) has paid_paise > 0, structure edits are refused.
    $charge->update(['paid_paise' => 500_000]);

    expect(fn () => $saveStructure->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_500_000],
    ]))->toThrow(ValidationException::class);

    // Paid charges on a DIFFERENT class do not block saving another class's structure.
    $otherClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 2', 'sort_order' => 2]);
    $otherResult = $saveStructure->handle($admin, $year, $otherClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_100_000],
    ]);
    expect($otherResult->hasUnpaidStructureCharges)->toBeFalse();
});

test('Step 1 validations enforce unique head codes, strict instalment date format, amount caps, and freeze schedule once charges exist', function () {
    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();
    $admin = createFeeSetupMember($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $saveHead = app(SaveFeeHead::class);
    $tuition = $saveHead->handle($admin, 'Tuition Fee', 'TUI', FeeHeadAppliesTo::All, false, 1);

    // Same school rejects duplicate code (even differently cased); different school allows same code.
    expect(fn () => $saveHead->handle($admin, 'Tuition II', 'tui', FeeHeadAppliesTo::All, false, 2))
        ->toThrow(ValidationException::class);

    $otherAdmin = createFeeSetupMember($otherSchool, SchoolRole::Admin);
    CurrentSchool::set($otherSchool);
    setPermissionsTeamId($otherSchool->id);
    expect($saveHead->handle($otherAdmin, 'Tuition Fee', 'TUI', FeeHeadAppliesTo::All, false, 1)->code)->toBe('TUI');

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $saveInstallment = app(SaveFeeInstallment::class);

    // Strict Y-m-d rejects natural language / loose dates and over-ceiling late fee.
    expect(fn () => $saveInstallment->handle($admin, $year, 'Q1', 'next monday', 5, 100, 1))
        ->toThrow(ValidationException::class)
        ->and(fn () => $saveInstallment->handle($admin, $year, 'Q1', '1 April 2026', 5, 100, 1))
        ->toThrow(ValidationException::class)
        ->and(fn () => $saveInstallment->handle($admin, $year, 'Q1', '2026-04-10', 5, Money::MAX_LINE_PAISE + 1, 1))
        ->toThrow(ValidationException::class);

    $q1 = $saveInstallment->handle($admin, $year, 'Q1', '2026-04-10', 5, 100_00, 1);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $section = Section::factory()->for($school)->for($schoolClass)->for($year)->create(['name' => 'A']);
    $student = Student::factory()->for($school)->create();
    $enrollment = Enrollment::factory()->for($school)->for($student)->for($section)->for($year)->create();

    // Over-ceiling single structure amount is refused.
    expect(fn () => app(SaveFeeStructure::class)->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $tuition->id, 'fee_installment_id' => $q1->id, 'amount_paise' => Money::MAX_LINE_PAISE + 1],
    ]))->toThrow(ValidationException::class);

    // Once charges point at Q1 / TUI, due_date & sort_order are frozen and deletion is refused, while name/grace/late fee stay editable.
    FeeCharge::factory()->for($school)->create([
        'academic_year_id' => $year->id,
        'enrollment_id' => $enrollment->id,
        'fee_head_id' => $tuition->id,
        'fee_installment_id' => $q1->id,
        'kind' => FeeChargeKind::Structure,
        'amount_paise' => 100_000,
        'due_date' => '2026-04-10',
        'created_by' => $admin->id,
    ]);

    expect(fn () => $saveInstallment->handle($admin, $year, 'Q1', '2026-04-12', 5, 100_00, 1, $q1, $q1->versionToken()))
        ->toThrow(ValidationException::class)
        ->and(fn () => $saveInstallment->handle($admin, $year, 'Q1', '2026-04-10', 5, 100_00, 2, $q1, $q1->versionToken()))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(DeleteFeeInstallment::class)->handle($admin, $q1))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(DeleteFeeHead::class)->handle($admin, $tuition))
        ->toThrow(ValidationException::class);

    $updatedQ1 = $saveInstallment->handle($admin, $year, 'Quarter 1', '2026-04-10', 10, 250_00, 1, $q1, $q1->versionToken());
    expect($updatedQ1->name)->toBe('Quarter 1')
        ->and($updatedQ1->grace_days)->toBe(10)
        ->and($updatedQ1->late_fee_paise)->toBe(250_00);
});

test('Fees\Setup enforces permissions across Owner, Admin, Accountant, Teacher, and disabled memberships', function () {
    $school = School::factory()->active()->create();
    $owner = createFeeSetupMember($school, SchoolRole::Owner);
    $admin = createFeeSetupMember($school, SchoolRole::Admin);
    $accountant = createFeeSetupMember($school, SchoolRole::Accountant);
    $teacher = createFeeSetupMember($school, SchoolRole::Teacher);
    $disabledAdmin = createFeeSetupMember($school, SchoolRole::Admin, MembershipStatus::Disabled);

    // Owner and Admin see Fee setup in sidebar and can access fees.setup.
    $this->actingAs($owner)
        ->get(route('fees.setup', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="sidebar-fee-setup"', false)
        ->assertSee('Fee setup');

    $this->actingAs($admin)
        ->get(route('fees.setup', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('Fee setup');

    // Accountant (fees.view + fees.collect, no fees.manage) & Teacher (no fees.*) get 403 on setup route and no sidebar link.
    $this->actingAs($accountant)
        ->get(route('fees.setup', ['school' => $school->id]))
        ->assertForbidden();

    $this->actingAs($teacher)
        ->get(route('fees.setup', ['school' => $school->id]))
        ->assertForbidden();

    $this->actingAs($teacher)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertDontSee('data-test="sidebar-collect-fees"', false)
        ->assertDontSee('data-test="sidebar-fee-reports"', false)
        ->assertDontSee('data-test="sidebar-fee-setup"', false);

    // Disabled staff member is refused even when invoking action directly.
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    expect(fn () => app(SaveFeeHead::class)->handle($accountant, 'Tuition', 'TUI', FeeHeadAppliesTo::All, false, 1))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(SaveFeeHead::class)->handle($teacher, 'Tuition', 'TUI', FeeHeadAppliesTo::All, false, 1))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(SaveFeeStructure::class)->handle($accountant, AcademicYear::factory()->for($school)->create([
            'name' => '2026-27',
            'starts_on' => '2026-04-01',
            'ends_on' => '2027-03-31',
        ]), SchoolClass::factory()->for($school)->create(), []))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(SaveFeeHead::class)->handle($disabledAdmin, 'Tuition', 'TUI', FeeHeadAppliesTo::All, false, 1))
        ->toThrow(AuthorizationException::class);
});

test('Fees\Setup Livewire screen creates heads and instalments, validates grid input, computes row/column totals, and saves structure paise', function () {
    $school = School::factory()->active()->create();
    $admin = createFeeSetupMember($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);

    Livewire::actingAs($admin)
        ->test(FeesSetup::class)
        ->assertOk()
        ->assertSet('activeTab', 'structure')
        ->call('setTab', 'heads')
        ->assertSet('activeTab', 'heads')
        ->call('setTab', 'not-a-tab')
        ->assertSet('activeTab', 'structure');

    // Add Tuition fee head via modal.
    Livewire::actingAs($admin)
        ->test(FeeHeadFormModal::class)
        ->call('openCreateModal')
        ->set('form.name', 'Tuition Fee')
        ->set('form.code', 'tui')
        ->set('form.applies_to', FeeHeadAppliesTo::All->value)
        ->set('form.sort_order', '1')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(FeeHeadFormModal::FEE_HEADS_CHANGED_EVENT);

    $head = FeeHead::query()->where('name', 'Tuition Fee')->firstOrFail();

    // Add Q1 and Q2 instalments via modal (with ₹250.50 late fee).
    foreach ([['Q1 Apr–Jun', '2026-04-10', '1'], ['Q2 Jul–Sep', '2026-07-10', '2']] as [$name, $dueDate, $sortOrder]) {
        Livewire::actingAs($admin)
            ->test(InstallmentFormModal::class)
            ->call('openCreateModal', $year->id)
            ->set('form.name', $name)
            ->set('form.due_date', $dueDate)
            ->set('form.grace_days', '5')
            ->set('form.late_fee', '250.50')
            ->set('form.sort_order', $sortOrder)
            ->call('save')
            ->assertHasNoErrors();
    }

    $q1 = FeeInstallment::query()->where('name', 'Q1 Apr–Jun')->firstOrFail();
    $q2 = FeeInstallment::query()->where('name', 'Q2 Jul–Sep')->firstOrFail();

    // Reject bad decimal precision in structure grid cell.
    $component = Livewire::actingAs($admin)
        ->test(Structure::class)
        ->assertSet('academic_year_id', $year->id)
        ->assertSet('class_id', $schoolClass->id)
        ->set("gridInputs.{$head->id}.{$q1->id}", '12.555')
        ->call('saveStructure')
        ->assertHasErrors(["gridInputs.{$head->id}.{$q1->id}"]);

    // Enter Indian grouped amounts and verify live row/column/grand totals + DB persistence in paise.
    $component->set("gridInputs.{$head->id}.{$q1->id}", '12,500.50')
        ->set("gridInputs.{$head->id}.{$q2->id}", '12,500.50')
        ->assertSee('₹25,001.00')
        ->call('saveStructure')
        ->assertHasNoErrors();

    $savedQ1 = FeeStructureLine::query()
        ->where('academic_year_id', $year->id)
        ->where('class_id', $schoolClass->id)
        ->where('fee_head_id', $head->id)
        ->where('fee_installment_id', $q1->id)
        ->firstOrFail();

    expect($savedQ1->amount_paise)->toBe(Money::toPaise('12,500.50'))
        ->and($q1->late_fee_paise)->toBe(25050);

    // Closed academic year displays read-only notice and omits structure save button.
    $closedYear = AcademicYear::factory()->for($school)->closed()->create([
        'name' => '2025-26',
        'starts_on' => '2025-04-01',
        'ends_on' => '2026-03-31',
    ]);

    $component->set('academic_year_id', $closedYear->id)
        ->assertSee('data-test="closed-year-notice"', false)
        ->assertDontSee('data-test="save-fee-structure-button"', false);

    // Tampered year and class filters fall back to the defaults instead of erroring.
    $component->set('academic_year_id', ['not', 'a', 'string'])
        ->assertSet('academic_year_id', $year->id)
        ->set('class_id', '01ARZ3NDEKTSV4RRFFQ69G5FAV')
        ->assertSet('class_id', $schoolClass->id);
});

test('fee setup modals refresh instead of overwriting a record changed in another session', function () {
    $school = School::factory()->active()->create();
    $admin = createFeeSetupMember($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);
    $head = FeeHead::factory()->for($school)->create(['name' => 'Tuition Fee', 'code' => 'TUI', 'sort_order' => 1]);
    $installment = FeeInstallment::factory()->for($school)->for($year)->create([
        'name' => 'Q1',
        'due_date' => '2026-04-10',
        'sort_order' => 1,
    ]);

    // Fee head edited elsewhere after the modal opened: the save is refused and the tab refreshes.
    $headModal = Livewire::actingAs($admin)
        ->test(FeeHeadFormModal::class)
        ->call('openEditModal', $head->id)
        ->set('form.name', 'Tuition (mine)');

    $this->travel(1)->seconds();
    $head->update(['name' => 'Tuition (theirs)']);

    $headModal->call('save')
        ->assertHasErrors(['form.fee_head'])
        ->assertDispatched(FeeHeadFormModal::FEE_HEADS_CHANGED_EVENT);

    expect($head->fresh()->name)->toBe('Tuition (theirs)');

    // Instalment deleted elsewhere after the modal opened: the modal closes with a toast instead of a 404.
    $installmentModal = Livewire::actingAs($admin)
        ->test(InstallmentFormModal::class)
        ->call('openEditModal', $installment->id)
        ->set('form.name', 'Quarter 1');

    $installment->delete();

    $installmentModal->call('save')
        ->assertSet('showFormModal', false)
        ->assertDispatched(InstallmentFormModal::INSTALLMENTS_CHANGED_EVENT)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'This instalment no longer exists.');

    // Structure grid changed elsewhere after it was loaded: the save is refused and the grid reloads.
    $secondInstallment = FeeInstallment::factory()->for($school)->for($year)->create([
        'name' => 'Q2',
        'due_date' => '2026-07-10',
        'sort_order' => 2,
    ]);

    $grid = Livewire::actingAs($admin)
        ->test(Structure::class)
        ->set("gridInputs.{$head->id}.{$secondInstallment->id}", '500');

    app(SaveFeeStructure::class)->handle($admin, $year, $schoolClass, [
        ['fee_head_id' => $head->id, 'fee_installment_id' => $secondInstallment->id, 'amount_paise' => 900_00],
    ]);

    $grid->call('saveStructure')
        ->assertSet("gridInputs.{$head->id}.{$secondInstallment->id}", '900')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'This fee structure was changed in another session. Review the latest amounts and save again.');

    expect(FeeStructureLine::query()->where('fee_installment_id', $secondInstallment->id)->value('amount_paise'))->toBe(900_00);
});

test('fee setup modals return 403 before resolving IDs for staff without fees.manage', function () {
    $school = School::factory()->active()->create();
    $accountant = createFeeSetupMember($school, SchoolRole::Accountant);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    Livewire::actingAs($accountant)
        ->test(FeeHeadFormModal::class)
        ->assertForbidden();
});

test('SaveFeeInstallment rejects nonexistent calendar overflow dates', function () {
    $school = School::factory()->active()->create();
    $admin = createFeeSetupMember($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $saveInstallment = app(SaveFeeInstallment::class);

    expect(fn () => $saveInstallment->handle($admin, $year, 'Overflow Leap', '2027-02-29', 0, 0, 1))
        ->toThrow(ValidationException::class)
        ->and(FeeInstallment::query()->count())->toBe(0);
});

test('fee heads record their kind and refundability, and instalments validate a growing late fee and its cap', function () {
    $school = School::factory()->active()->create();
    $admin = createFeeSetupMember($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $deposit = app(SaveFeeHead::class)->handle($admin, 'Caution Deposit', 'DEP', FeeHeadAppliesTo::NewAdmissions, false, 1, category: FeeHeadCategory::Deposit, isRefundable: true);
    $lateHead = app(SaveFeeHead::class)->handle($admin, 'Late Fee', 'LATE', FeeHeadAppliesTo::All, false, 2, category: FeeHeadCategory::LateFee);

    expect($deposit->category)->toBe(FeeHeadCategory::Deposit)
        ->and($deposit->is_refundable)->toBeTrue()
        ->and($lateHead->is_refundable)->toBeFalse()
        ->and(FeeHead::defaultLateFeeHead()?->id)->toBe($lateHead->id);

    $save = app(SaveFeeInstallment::class);

    expect(fn () => $save->handle($admin, $year, 'Q1', '2026-04-10', 5, 5_000, 1, lateFeeMode: LateFeeMode::PerDay, lateFeeCapPaise: 4_000))
        ->toThrow(ValidationException::class, "The late fee cap cannot be less than one day's or one month's late fee.")
        ->and(fn () => $save->handle($admin, $year, 'Q1', '2026-04-10', 5, 5_000, 1, lateFeeMode: LateFeeMode::PerDay, lateFeeCapPaise: 0))
        ->toThrow(ValidationException::class, 'The late fee cap must be more than zero, or left empty for no cap.');

    $perDay = $save->handle($admin, $year, 'Q1', '2026-04-10', 5, 5_000, 1, lateFeeMode: LateFeeMode::PerDay, lateFeeCapPaise: 30_000);
    $flat = $save->handle($admin, $year, 'Q2', '2026-07-10', 5, 25_000, 2, lateFeeMode: LateFeeMode::Flat, lateFeeCapPaise: 30_000);

    expect($perDay->late_fee_mode)->toBe(LateFeeMode::PerDay)
        ->and($perDay->late_fee_cap_paise)->toBe(30_000)
        ->and($flat->late_fee_mode)->toBe(LateFeeMode::Flat)
        ->and($flat->late_fee_cap_paise)->toBeNull();
});
