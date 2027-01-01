<?php

use App\Enums\AttendanceStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\FeeChargeKind;
use App\Enums\GuardianRelationship;
use App\Enums\MembershipStatus;
use App\Enums\PaymentMode;
use App\Enums\Religion;
use App\Enums\SchoolRole;
use App\Enums\SocialCategory;
use App\Enums\StudentStatus;
use App\Livewire\Dashboards\General;
use App\Livewire\Dashboards\Guardian as GuardianDashboard;
use App\Livewire\Dashboards\Teacher;
use App\Models\AcademicYear;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptAllocation;
use App\Models\Guardian;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Queries\ParentPortalQuery;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Support\Facades\DB;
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
 * Provision an active member in the given school with the specified roles.
 *
 * @param  list<SchoolRole>  $roles
 * @param  array<string, mixed>  $userOverrides
 */
function createPortalMember(
    School $school,
    array $roles,
    array $userOverrides = [],
    ?User $existingUser = null,
): User {
    $user = $existingUser ?? User::factory()->create($userOverrides);

    $hasStaffRole = collect($roles)->contains(static fn (SchoolRole $role): bool => $role->isStaff());

    $membership = Membership::factory()->active()->for($user)->for($school)->create([
        'status' => MembershipStatus::Active,
    ]);

    if ($hasStaffRole) {
        StaffProfile::factory()->active()->for($school)->for($membership)->create();
    }

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');

    foreach ($roles as $role) {
        $user->assignRole($role->value);
    }

    $user->unsetRelation('roles')->unsetRelation('permissions');
    setPermissionsTeamId(null);

    return $user;
}

/**
 * Seed a guardian-linked student with enrollment, attendance records, fee charges, and receipts.
 *
 * @param  array<string, mixed>  $studentOverrides
 * @return array{
 *     student: Student,
 *     enrollment: Enrollment,
 *     section: Section,
 *     schoolClass: SchoolClass,
 *     classTeacher: User,
 * }
 */
function seedPortalChild(
    School $school,
    AcademicYear $year,
    Guardian $guardian,
    User $staffCreator,
    string $className,
    string $sectionName,
    string $teacherName,
    int $rollNumber,
    array $studentOverrides = [],
    EnrollmentStatus $enrollmentStatus = EnrollmentStatus::Active,
): array {
    CurrentSchool::set($school);

    $classTeacher = createPortalMember($school, [SchoolRole::Teacher], ['name' => $teacherName]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => $className]);
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create([
        'name' => $sectionName,
        'class_teacher_user_id' => $classTeacher->id,
    ]);

    $student = Student::factory()->for($school)->create($studentOverrides);

    StudentGuardian::factory()
        ->for($school)
        ->for($student)
        ->for($guardian)
        ->primary()
        ->create(['relationship' => GuardianRelationship::Father]);

    $enrollment = Enrollment::factory()->for($school)->for($student)->forSection($section)->create([
        'roll_number' => $rollNumber,
        'status' => $enrollmentStatus,
        'enrolled_on' => $year->starts_on->toDateString(),
        'left_on' => $enrollmentStatus === EnrollmentStatus::Left ? $year->starts_on->addMonths(2)->toDateString() : null,
    ]);

    CurrentSchool::forget();

    return compact('student', 'enrollment', 'section', 'schoolClass', 'classTeacher');
}

it('shows linked active and left children, supports switching children, and hides sensitive or staff-internal fields', function () {
    $school = School::factory()->active()->create(['name' => 'Vidya Niketan']);
    $owner = createPortalMember($school, [SchoolRole::Owner], ['name' => 'Principal Rao']);
    $parent = createPortalMember($school, [SchoolRole::Parent], ['name' => 'Ramesh Patel']);

    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $guardian = Guardian::factory()->for($school)->create([
        'user_id' => $parent->id,
        'name' => 'Ramesh Patel',
        'mobile' => '9876543210',
    ]);

    $childOneData = seedPortalChild(
        school: $school,
        year: $year,
        guardian: $guardian,
        staffCreator: $owner,
        className: 'Class 5',
        sectionName: 'A',
        teacherName: 'Priya Sharma',
        rollNumber: 7,
        studentOverrides: [
            'admission_no' => 'VN-101',
            'name' => 'Aarav Patel',
            'status' => StudentStatus::Active,
            'social_category' => SocialCategory::Obc,
            'religion' => Religion::Parsi,
            'apaar_id' => '918273645123',
            'pen' => '55667788991',
            'aadhaar_last4' => '7391',
        ],
    );

    $childTwoData = seedPortalChild(
        school: $school,
        year: $year,
        guardian: $guardian,
        staffCreator: $owner,
        className: 'Class 2',
        sectionName: 'B',
        teacherName: 'Rahul Verma',
        rollNumber: 14,
        studentOverrides: [
            'admission_no' => 'VN-042',
            'name' => 'Diya Patel',
            'status' => StudentStatus::Left,
        ],
        enrollmentStatus: EnrollmentStatus::Left,
    );

    $childOne = $childOneData['student'];
    $enrollmentOne = $childOneData['enrollment'];
    $sectionOne = $childOneData['section'];

    $childTwo = $childTwoData['student'];
    $enrollmentTwo = $childTwoData['enrollment'];
    $sectionTwo = $childTwoData['section'];

    // Attendance for Child 1: 2 Present, 1 Absent, 1 Late = 4 marked, 75.0%
    $attDatesOne = [
        ['2026-04-06', AttendanceStatus::Present],
        ['2026-04-07', AttendanceStatus::Present],
        ['2026-04-08', AttendanceStatus::Absent],
        ['2026-04-09', AttendanceStatus::Late],
    ];

    foreach ($attDatesOne as [$date, $status]) {
        $session = AttendanceSession::factory()->for($school)->for($year, 'academicYear')->for($sectionOne)->create([
            'date' => $date,
            'taken_by' => $childOneData['classTeacher']->id,
            'updated_by' => $childOneData['classTeacher']->id,
            'present_count' => $status === AttendanceStatus::Present ? 1 : 0,
            'absent_count' => $status === AttendanceStatus::Absent ? 1 : 0,
            'late_count' => $status === AttendanceStatus::Late ? 1 : 0,
        ]);

        AttendanceRecord::factory()->for($school)->for($session, 'session')->for($enrollmentOne)->create([
            'date' => $date,
            'status' => $status,
        ]);
    }

    // Attendance for Child 2: 1 Present, 1 HalfDay = 2 marked, 75.0%
    foreach ([['2026-04-06', AttendanceStatus::Present], ['2026-04-07', AttendanceStatus::HalfDay]] as [$date, $status]) {
        $session = AttendanceSession::factory()->for($school)->for($year, 'academicYear')->for($sectionTwo)->create([
            'date' => $date,
            'taken_by' => $childTwoData['classTeacher']->id,
            'updated_by' => $childTwoData['classTeacher']->id,
            'present_count' => $status === AttendanceStatus::Present ? 1 : 0,
            'half_day_count' => $status === AttendanceStatus::HalfDay ? 1 : 0,
        ]);

        AttendanceRecord::factory()->for($school)->for($session, 'session')->for($enrollmentTwo)->create([
            'date' => $date,
            'status' => $status,
        ]);
    }

    // Fees for Child 1 & Child 2
    $tuitionHead = FeeHead::factory()->for($school)->create(['name' => 'Tuition Fee', 'code' => 'TUI']);
    $transportHead = FeeHead::factory()->for($school)->create(['name' => 'Transport Fee', 'code' => 'TRN']);
    $q1 = FeeInstallment::factory()->for($school)->for($year, 'academicYear')->create([
        'name' => 'Quarter 1',
        'due_date' => '2026-04-10',
        'sort_order' => 1,
    ]);

    FeeCharge::factory()->for($school)->for($year, 'academicYear')->for($enrollmentOne)->for($tuitionHead)->for($q1, 'installment')->create([
        'kind' => FeeChargeKind::Structure,
        'amount_paise' => 500_000,
        'concession_paise' => 50_000,
        'paid_paise' => 200_000,
        'due_date' => '2026-04-10',
        'created_by' => $owner->id,
    ]);

    // Cancelled charge must be excluded from parent portal totals and table.
    FeeCharge::factory()->for($school)->for($year, 'academicYear')->for($enrollmentOne)->for($transportHead)->for($q1, 'installment')->create([
        'kind' => FeeChargeKind::Structure,
        'amount_paise' => 999_900,
        'concession_paise' => 0,
        'paid_paise' => 0,
        'due_date' => '2026-04-10',
        'cancelled_at' => now(),
        'cancelled_by' => $owner->id,
        'cancel_reason' => 'INTERNAL_CHARGE_CANCEL_SECRET',
        'created_by' => $owner->id,
    ]);

    FeeReceipt::factory()->for($school)->for($year, 'academicYear')->for($enrollmentOne)->create([
        'receipt_number' => 1,
        'receipt_number_formatted' => 'REC/2026-27/0001',
        'paid_on' => '2026-04-11',
        'amount_paise' => 200_000,
        'payment_mode' => PaymentMode::Upi,
        'remarks' => 'INTERNAL_STAFF_REMARK_SECRET',
        'collected_by' => $owner->id,
    ]);

    FeeReceipt::factory()->for($school)->for($year, 'academicYear')->for($enrollmentOne)->create([
        'receipt_number' => 2,
        'receipt_number_formatted' => 'REC/2026-27/0002',
        'paid_on' => '2026-04-12',
        'amount_paise' => 100_000,
        'payment_mode' => PaymentMode::Cheque,
        'remarks' => 'INTERNAL_BOUNCE_NOTE',
        'cancelled_at' => now(),
        'cancelled_by' => $owner->id,
        'cancel_reason' => 'Cheque dishonoured internally',
        'collected_by' => $owner->id,
    ]);

    FeeCharge::factory()->for($school)->for($year, 'academicYear')->for($enrollmentTwo)->for($tuitionHead)->for($q1, 'installment')->create([
        'kind' => FeeChargeKind::Structure,
        'amount_paise' => 300_000,
        'concession_paise' => 0,
        'paid_paise' => 300_000,
        'due_date' => '2026-04-10',
        'created_by' => $owner->id,
    ]);

    FeeReceipt::factory()->for($school)->for($year, 'academicYear')->for($enrollmentTwo)->create([
        'receipt_number' => 3,
        'receipt_number_formatted' => 'REC/2026-27/0003',
        'paid_on' => '2026-04-15',
        'amount_paise' => 300_000,
        'payment_mode' => PaymentMode::Cash,
        'collected_by' => $owner->id,
    ]);

    CurrentSchool::forget();

    // Direct query verification
    $query = app(ParentPortalQuery::class);
    $children = $query->childrenForUser($school->id, $parent);

    expect($children)->toHaveCount(2)
        ->and($children->pluck('id')->all())->toBe([$childOne->id, $childTwo->id]);

    expect(fn () => $children->first()->religion)->toThrow(MissingAttributeException::class);

    $snapshot = $query->childPortalSnapshot($school->id, $parent, $childOne->id);
    expect($snapshot)->not->toBeNull()
        ->and($snapshot['class_teacher_name'])->toBe('Priya Sharma')
        ->and($snapshot['roll_number'])->toBe(7)
        ->and($snapshot['attendance']['total_marked'])->toBe(4)
        ->and($snapshot['attendance']['present'])->toBe(2)
        ->and($snapshot['attendance']['absent'])->toBe(1)
        ->and($snapshot['attendance']['late'])->toBe(1)
        ->and($snapshot['attendance']['percentage'])->toBe(75.0)
        ->and($snapshot['fees']['billed_paise'])->toBe(450_000)
        ->and($snapshot['fees']['paid_paise'])->toBe(200_000)
        ->and($snapshot['fees']['due_paise'])->toBe(250_000)
        ->and($snapshot['fees']['charges'])->toHaveCount(1)
        ->and($snapshot['fees']['receipts'])->toHaveCount(2);

    // Dashboard route as Parent shows both Guardian and General + Child 1 details without leaks
    $this->actingAs($parent)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSeeLivewire(GuardianDashboard::class)
        ->assertSeeLivewire(General::class)
        ->assertSee('data-test="welcome-card"', false)
        ->assertSee('Welcome to Vidya Niketan')
        ->assertSee('Aarav Patel')
        ->assertSee('Diya Patel')
        ->assertSee('VN-101')
        ->assertSee('Class 5')
        ->assertSee('Roll 7')
        ->assertSee('Priya Sharma')
        ->assertSee('75.0%')
        ->assertSee('Tuition Fee')
        ->assertSee('₹4,500.00')
        ->assertSee('₹2,000.00')
        ->assertSee('₹2,500.00')
        ->assertSee('REC/2026-27/0001')
        ->assertSee('REC/2026-27/0002')
        ->assertSee('Cancelled')
        ->assertDontSee('Parsi')
        ->assertDontSee('918273645123')
        ->assertDontSee('55667788991')
        ->assertDontSee('7391')
        ->assertDontSee('INTERNAL_STAFF_REMARK_SECRET')
        ->assertDontSee('INTERNAL_CHARGE_CANCEL_SECRET')
        ->assertDontSee('INTERNAL_BOUNCE_NOTE')
        ->assertDontSee('parent.receipts.print');

    // Livewire child switcher to Left child (Diya Patel)
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    Livewire::actingAs($parent)
        ->test(GuardianDashboard::class)
        ->assertSet('selectedStudentId', $childOne->id)
        ->call('selectChild', $childTwo->id)
        ->assertSet('selectedStudentId', $childTwo->id)
        ->assertSee('Diya Patel')
        ->assertSee('VN-042')
        ->assertSee('Left')
        ->assertSee('Class 2')
        ->assertSee('Roll 14')
        ->assertSee('Rahul Verma')
        ->assertSee('₹3,000.00')
        ->assertSee('REC/2026-27/0003');
});

it('blocks tampered selectedStudentId for unlinked, other-family, and cross-school students and denies staff student routes to parents', function () {
    $schoolA = School::factory()->active()->create(['name' => 'School A']);
    $schoolB = School::factory()->active()->create(['name' => 'School B']);

    $ownerA = createPortalMember($schoolA, [SchoolRole::Owner]);
    $parent = createPortalMember($schoolA, [SchoolRole::Parent]);
    createPortalMember($schoolB, [SchoolRole::Parent], existingUser: $parent);
    $otherParent = createPortalMember($schoolA, [SchoolRole::Parent]);

    CurrentSchool::set($schoolA);
    $yearA = AcademicYear::factory()->for($schoolA)->current()->create();
    $guardianA = Guardian::factory()->for($schoolA)->create(['user_id' => $parent->id]);
    $otherGuardianA = Guardian::factory()->for($schoolA)->create(['user_id' => $otherParent->id]);

    $ownChild = seedPortalChild(
        school: $schoolA,
        year: $yearA,
        guardian: $guardianA,
        staffCreator: $ownerA,
        className: 'Class 4',
        sectionName: 'A',
        teacherName: 'Teacher A',
        rollNumber: 3,
        studentOverrides: ['admission_no' => 'SA-001', 'name' => 'Own Child'],
    )['student'];

    $otherFamilyChild = seedPortalChild(
        school: $schoolA,
        year: $yearA,
        guardian: $otherGuardianA,
        staffCreator: $ownerA,
        className: 'Class 7',
        sectionName: 'B',
        teacherName: 'Teacher B',
        rollNumber: 9,
        studentOverrides: ['admission_no' => 'SA-999', 'name' => 'Secret Neighbor Child'],
    )['student'];

    $unlinkedChild = Student::factory()->for($schoolA)->create([
        'admission_no' => 'SA-888',
        'name' => 'Unlinked Student',
    ]);
    CurrentSchool::forget();

    CurrentSchool::set($schoolB);
    $ownerB = createPortalMember($schoolB, [SchoolRole::Owner]);
    $yearB = AcademicYear::factory()->for($schoolB)->current()->create();
    $guardianB = Guardian::factory()->for($schoolB)->create(['user_id' => $parent->id]);
    $crossSchoolChild = seedPortalChild(
        school: $schoolB,
        year: $yearB,
        guardian: $guardianB,
        staffCreator: $ownerB,
        className: 'Class 6',
        sectionName: 'C',
        teacherName: 'Teacher Cross',
        rollNumber: 5,
        studentOverrides: ['admission_no' => 'SB-777', 'name' => 'Cross School Child'],
    )['student'];
    CurrentSchool::forget();

    $query = app(ParentPortalQuery::class);
    expect($query->childrenForUser($schoolA->id, $parent)->pluck('id')->all())->toBe([$ownChild->id])
        ->and($query->childPortalSnapshot($schoolA->id, $parent, $otherFamilyChild->id))->toBeNull()
        ->and($query->childPortalSnapshot($schoolA->id, $parent, $unlinkedChild->id))->toBeNull()
        ->and($query->childPortalSnapshot($schoolA->id, $parent, $crossSchoolChild->id))->toBeNull()
        ->and($query->childPortalSnapshot($schoolA->id, $parent, 'not-a-ulid'))->toBeNull();

    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);

    Livewire::actingAs($parent)
        ->test(GuardianDashboard::class)
        ->assertSet('selectedStudentId', $ownChild->id)
        ->call('selectChild', $otherFamilyChild->id)
        ->assertSet('selectedStudentId', $ownChild->id)
        ->assertDontSee('Secret Neighbor Child')
        ->assertDontSee('SA-999')
        ->set('selectedStudentId', $unlinkedChild->id)
        ->assertSet('selectedStudentId', $ownChild->id)
        ->assertDontSee('Unlinked Student')
        ->assertDontSee('SA-888')
        ->call('selectChild', $crossSchoolChild->id)
        ->assertSet('selectedStudentId', $ownChild->id)
        ->assertDontSee('Cross School Child')
        ->assertDontSee('SB-777')
        ->set('selectedStudentId', 'invalid-ulid')
        ->assertSet('selectedStudentId', $ownChild->id);

    // Parent without any linked children in school gets empty state when tampering
    $childlessParent = createPortalMember($schoolA, [SchoolRole::Parent]);

    Livewire::actingAs($childlessParent)
        ->test(GuardianDashboard::class)
        ->assertSet('selectedStudentId', '')
        ->call('selectChild', $otherFamilyChild->id)
        ->assertSet('selectedStudentId', '')
        ->assertDontSee('Secret Neighbor Child')
        ->set('selectedStudentId', $otherFamilyChild->id)
        ->assertSet('selectedStudentId', '')
        ->assertDontSee('Secret Neighbor Child')
        ->assertSee('data-test="parent-no-children"', false);

    CurrentSchool::forget();
    setPermissionsTeamId(null);

    // Parent still receives 403 on staff student directory and profile routes
    $this->actingAs($parent)
        ->get(route('students.index', ['school' => $schoolA->id]))
        ->assertForbidden();

    $this->actingAs($parent)
        ->get(route('students.show', ['school' => $schoolA->id, 'student' => $ownChild->id]))
        ->assertForbidden();
});

it('supports dual-role teacher and parent navigation and forbids non-parent staff from family portal', function () {
    $schoolA = School::factory()->active()->create(['name' => 'Sunrise School']);
    $schoolB = School::factory()->active()->create(['name' => 'Other School']);

    $owner = createPortalMember($schoolA, [SchoolRole::Owner]);
    $dualRole = createPortalMember($schoolA, [SchoolRole::Teacher, SchoolRole::Parent], ['name' => 'Ananya Joshi']);
    $pureTeacher = createPortalMember($schoolA, [SchoolRole::Teacher], ['name' => 'Vikram Nair']);
    $pureAccountant = createPortalMember($schoolA, [SchoolRole::Accountant]);
    $crossSchoolParent = createPortalMember($schoolB, [SchoolRole::Parent]);
    createPortalMember($schoolA, [SchoolRole::Teacher], existingUser: $crossSchoolParent);

    CurrentSchool::set($schoolA);
    $year = AcademicYear::factory()->for($schoolA)->current()->create(['name' => '2026-27']);
    $class = SchoolClass::factory()->for($schoolA)->create(['name' => 'Class 3']);
    Section::factory()->for($schoolA)->for($year)->for($class)->create([
        'name' => 'A',
        'class_teacher_user_id' => $dualRole->id,
    ]);

    $guardian = Guardian::factory()->for($schoolA)->create(['user_id' => $dualRole->id]);
    seedPortalChild(
        school: $schoolA,
        year: $year,
        guardian: $guardian,
        staffCreator: $owner,
        className: 'Class 1',
        sectionName: 'A',
        teacherName: 'Meera Iyer',
        rollNumber: 4,
        studentOverrides: ['admission_no' => 'SS-205', 'name' => 'Kabir Joshi'],
    );
    CurrentSchool::forget();

    // Dual-role Teacher+Parent stays on Teacher dashboard on /dashboard and sees Family portal sidebar link
    $this->actingAs($dualRole)
        ->get(route('dashboard', ['school' => $schoolA->id]))
        ->assertOk()
        ->assertSeeLivewire(Teacher::class)
        ->assertSeeLivewire(General::class)
        ->assertDontSeeLivewire(GuardianDashboard::class)
        ->assertSee('data-test="teacher-mark-today-card"', false)
        ->assertSee('data-test="sidebar-family-portal"', false)
        ->assertSee('Family portal')
        ->assertSee(route('parent.portal', ['school' => $schoolA->id]), false);

    // Dual-role accessing {school}/family sees standalone Family portal without Teacher Mark today or Staff setup stats
    $this->actingAs($dualRole)
        ->get(route('parent.portal', ['school' => $schoolA->id]))
        ->assertOk()
        ->assertSeeLivewire(GuardianDashboard::class)
        ->assertDontSeeLivewire(General::class)
        ->assertDontSee('data-test="teacher-mark-today-card"', false)
        ->assertDontSee('data-test="setup-stats"', false)
        ->assertSee('data-test="sidebar-family-portal"', false)
        ->assertSee('Kabir Joshi')
        ->assertSee('SS-205')
        ->assertSee('Meera Iyer');

    // Pure non-Parent staff do not see sidebar link and get 403 on {school}/family
    foreach ([$pureTeacher, $pureAccountant, $owner, $crossSchoolParent] as $nonParent) {
        $this->actingAs($nonParent)
            ->get(route('dashboard', ['school' => $schoolA->id]))
            ->assertOk()
            ->assertDontSee('data-test="sidebar-family-portal"', false);

        $this->actingAs($nonParent)
            ->get(route('parent.portal', ['school' => $schoolA->id]))
            ->assertForbidden();
    }
});

it('executes bounded constant queries regardless of receipt and charge count', function () {
    $school = School::factory()->active()->create();
    $owner = createPortalMember($school, [SchoolRole::Owner]);
    $parent = createPortalMember($school, [SchoolRole::Parent]);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create();
    $guardian = Guardian::factory()->for($school)->create(['user_id' => $parent->id]);
    $childData = seedPortalChild(
        school: $school,
        year: $year,
        guardian: $guardian,
        staffCreator: $owner,
        className: 'Class 5',
        sectionName: 'A',
        teacherName: 'Priya Sharma',
        rollNumber: 1,
    );

    $enrollment = $childData['enrollment'];

    // Seed 1 charge, 1 receipt, and 1 attendance record as the baseline, then expand to 10.
    $headOne = FeeHead::factory()->for($school)->create(['name' => 'Head 1', 'code' => 'H1']);
    $installmentOne = FeeInstallment::factory()->for($school)->for($year, 'academicYear')->create([
        'name' => 'Inst 1',
        'sort_order' => 1,
    ]);
    FeeCharge::factory()->for($school)->for($year, 'academicYear')->for($enrollment)->for($headOne)->for($installmentOne, 'installment')->create([
        'amount_paise' => 100_000,
        'paid_paise' => 50_000,
        'created_by' => $owner->id,
    ]);
    FeeReceipt::factory()->for($school)->for($year, 'academicYear')->for($enrollment)->create([
        'receipt_number' => 1,
        'receipt_number_formatted' => 'REC/2026-27/0001',
        'amount_paise' => 50_000,
        'collected_by' => $owner->id,
    ]);
    $sessionOne = AttendanceSession::factory()->for($school)->for($year, 'academicYear')->for($childData['section'])->create([
        'date' => '2026-05-01',
        'taken_by' => $childData['classTeacher']->id,
        'updated_by' => $childData['classTeacher']->id,
        'present_count' => 1,
    ]);
    AttendanceRecord::factory()->for($school)->for($sessionOne, 'session')->for($enrollment)->create([
        'date' => '2026-05-01',
        'status' => AttendanceStatus::Present,
    ]);
    CurrentSchool::forget();

    // Warm caches
    $this->actingAs($parent)->get(route('parent.portal', ['school' => $school->id]))->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($parent)->get(route('parent.portal', ['school' => $school->id]))->assertOk();
    $smallQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    CurrentSchool::set($school);
    for ($i = 2; $i <= 10; $i++) {
        $head = FeeHead::factory()->for($school)->create(['name' => 'Head '.$i, 'code' => 'H'.$i]);
        $installment = FeeInstallment::factory()->for($school)->for($year, 'academicYear')->create([
            'name' => 'Inst '.$i,
            'sort_order' => $i,
        ]);

        FeeCharge::factory()->for($school)->for($year, 'academicYear')->for($enrollment)->for($head)->for($installment, 'installment')->create([
            'amount_paise' => 100_000,
            'paid_paise' => 50_000,
            'created_by' => $owner->id,
        ]);

        FeeReceipt::factory()->for($school)->for($year, 'academicYear')->for($enrollment)->create([
            'receipt_number' => $i,
            'receipt_number_formatted' => sprintf('REC/2026-27/%04d', $i),
            'amount_paise' => 50_000,
            'collected_by' => $owner->id,
        ]);

        $session = AttendanceSession::factory()->for($school)->for($year, 'academicYear')->for($childData['section'])->create([
            'date' => sprintf('2026-05-%02d', $i),
            'taken_by' => $childData['classTeacher']->id,
            'updated_by' => $childData['classTeacher']->id,
            'present_count' => 1,
        ]);

        AttendanceRecord::factory()->for($school)->for($session, 'session')->for($enrollment)->create([
            'date' => sprintf('2026-05-%02d', $i),
            'status' => AttendanceStatus::Present,
        ]);
    }
    CurrentSchool::forget();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($parent)->get(route('parent.portal', ['school' => $school->id]))->assertOk();
    $largeQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeQueries)
        ->toBe($smallQueries)
        ->toBeLessThanOrEqual(30);
});

it('allows a parent to open a read-only fee receipt print view without mutating office print counters or exposing staff details', function () {
    $school = School::factory()->active()->create(['name' => 'Vidya Niketan']);
    $owner = createPortalMember($school, [SchoolRole::Owner], ['name' => 'Counter Clerk Collector']);
    $accountant = createPortalMember($school, [SchoolRole::Accountant], ['name' => 'Accountant Meera']);
    $parent = createPortalMember($school, [SchoolRole::Parent], ['name' => 'Ramesh Patel']);

    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $guardian = Guardian::factory()->for($school)->create([
        'user_id' => $parent->id,
        'name' => 'Ramesh Patel',
    ]);

    $childData = seedPortalChild(
        school: $school,
        year: $year,
        guardian: $guardian,
        staffCreator: $owner,
        className: 'Class 5',
        sectionName: 'A',
        teacherName: 'Priya Sharma',
        rollNumber: 7,
        studentOverrides: [
            'admission_no' => 'VN-101',
            'name' => 'Aarav Patel',
            'status' => StudentStatus::Active,
        ],
    );

    $enrollment = $childData['enrollment'];

    $tuitionHead = FeeHead::factory()->for($school)->create(['name' => 'Tuition Fee', 'code' => 'TUI']);
    $q1 = FeeInstallment::factory()->for($school)->for($year, 'academicYear')->create([
        'name' => 'Quarter 1',
        'due_date' => '2026-04-10',
        'sort_order' => 1,
    ]);

    $charge = FeeCharge::factory()->for($school)->for($year, 'academicYear')->for($enrollment)->for($tuitionHead)->for($q1, 'installment')->create([
        'kind' => FeeChargeKind::Structure,
        'amount_paise' => 500_000,
        'concession_paise' => 0,
        'paid_paise' => 200_000,
        'due_date' => '2026-04-10',
        'created_by' => $owner->id,
    ]);

    $paidReceipt = FeeReceipt::factory()->for($school)->for($year, 'academicYear')->for($enrollment)->create([
        'receipt_number' => 1,
        'receipt_number_formatted' => 'REC/2026-27/0001',
        'paid_on' => '2026-04-11',
        'amount_paise' => 200_000,
        'payment_mode' => PaymentMode::Upi,
        'reference' => 'UTR778899',
        'remarks' => 'INTERNAL_STAFF_REMARK_SECRET',
        'collected_by' => $owner->id,
        'print_count' => 0,
    ]);

    FeeReceiptAllocation::factory()->for($school)->for($paidReceipt, 'receipt')->for($charge, 'feeCharge')->create([
        'amount_paise' => 200_000,
    ]);

    $alreadyPrintedReceipt = FeeReceipt::factory()->for($school)->for($year, 'academicYear')->for($enrollment)->create([
        'receipt_number' => 2,
        'receipt_number_formatted' => 'REC/2026-27/0002',
        'paid_on' => '2026-04-12',
        'amount_paise' => 100_000,
        'payment_mode' => PaymentMode::Cash,
        'remarks' => 'INTERNAL_OFFICE_NOTE',
        'collected_by' => $owner->id,
        'print_count' => 2,
        'first_printed_at' => now()->subDay(),
    ]);

    FeeReceiptAllocation::factory()->for($school)->for($alreadyPrintedReceipt, 'receipt')->for($charge, 'feeCharge')->create([
        'amount_paise' => 100_000,
    ]);

    $cancelledReceipt = FeeReceipt::factory()->for($school)->for($year, 'academicYear')->for($enrollment)->create([
        'receipt_number' => 3,
        'receipt_number_formatted' => 'REC/2026-27/0003',
        'paid_on' => '2026-04-13',
        'amount_paise' => 100_000,
        'payment_mode' => PaymentMode::Cheque,
        'remarks' => 'INTERNAL_BOUNCE_NOTE',
        'cancelled_at' => now(),
        'cancelled_by' => $owner->id,
        'cancel_reason' => 'Cheque returned unpaid',
        'collected_by' => $owner->id,
    ]);

    CurrentSchool::forget();

    $parentPrintUrl = route('parent.receipts.print', ['school' => $school->id, 'receipt' => $paidReceipt->id]);
    $staffRecordPrintUrl = route('fees.receipts.record-print', ['school' => $school->id, 'receipt' => $paidReceipt->id]);

    // Portal receipts table links directly to the read-only parent receipt print route.
    $this->actingAs($parent)
        ->get(route('parent.portal', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="parent-print-receipt-'.$paidReceipt->id.'"', false)
        ->assertSee($parentPrintUrl, false)
        ->assertSee('Print receipt');

    // Parent opens read-only print view: sees receipt details & allocations without remarks, staff collector, or recordPrint.
    $this->actingAs($parent)
        ->get($parentPrintUrl)
        ->assertOk()
        ->assertSee('REC/2026-27/0001')
        ->assertSee('Aarav Patel')
        ->assertSee('VN-101')
        ->assertSee('Class 5 - A')
        ->assertSee('2026-27')
        ->assertSee('Tuition Fee')
        ->assertSee('Quarter 1')
        ->assertSee('₹2,000.00')
        ->assertSee(Money::inWords(200_000))
        ->assertSee('UTR778899')
        ->assertSee('(PARENT COPY)')
        ->assertSee('data-test="parent-print-receipt-button"', false)
        ->assertSee('onclick="window.print()"', false)
        ->assertDontSee('INTERNAL_STAFF_REMARK_SECRET')
        ->assertDontSee('Remarks:')
        ->assertDontSee('Collected by')
        ->assertDontSee('Counter Clerk Collector')
        ->assertDontSee('record-and-print-btn')
        ->assertDontSee('data-print-url')
        ->assertDontSee('receipt-reprint-link')
        ->assertDontSee($staffRecordPrintUrl, false)
        ->assertDontSee('fetch(')
        ->assertDontSee('receipt-duplicate-watermark')
        ->assertDontSee('DUPLICATE')
        ->assertDontSee('ORIGINAL');

    expect($paidReceipt->fresh()->print_count)->toBe(0)
        ->and($paidReceipt->fresh()->first_printed_at)->toBeNull();

    // Even when the office counter has already printed a receipt (print_count > 0), parent copy never shows DUPLICATE.
    $this->actingAs($parent)
        ->get(route('parent.receipts.print', ['school' => $school->id, 'receipt' => $alreadyPrintedReceipt->id]))
        ->assertOk()
        ->assertSee('REC/2026-27/0002')
        ->assertSee('(PARENT COPY)')
        ->assertDontSee('DUPLICATE')
        ->assertDontSee('receipt-duplicate-watermark')
        ->assertDontSee('INTERNAL_OFFICE_NOTE')
        ->assertDontSee('Counter Clerk Collector');

    expect($alreadyPrintedReceipt->fresh()->print_count)->toBe(2);

    // Cancelled receipt retains CANCELLED watermark & banner without staff remarks or collector name.
    $this->actingAs($parent)
        ->get(route('parent.receipts.print', ['school' => $school->id, 'receipt' => $cancelledReceipt->id]))
        ->assertOk()
        ->assertSee('data-test="receipt-cancelled-watermark"', false)
        ->assertSee('CANCELLED')
        ->assertSee('data-test="receipt-cancelled-banner"', false)
        ->assertSee('Cheque returned unpaid')
        ->assertDontSee('(PARENT COPY)')
        ->assertDontSee('INTERNAL_BOUNCE_NOTE')
        ->assertDontSee('Collected by')
        ->assertDontSee('Counter Clerk Collector')
        ->assertDontSee('record-and-print-btn');

    // Calling staff receipt routes as Parent still returns 403 and leaves print_count at 0.
    $this->actingAs($parent)
        ->get(route('fees.receipts.print', ['school' => $school->id, 'receipt' => $paidReceipt->id]))
        ->assertForbidden();

    $this->actingAs($parent)
        ->postJson($staffRecordPrintUrl)
        ->assertForbidden();

    expect($paidReceipt->fresh()->print_count)->toBe(0);

    // Accountant still sees ORIGINAL and the office print counter trigger on fees.receipts.print.
    $this->actingAs($accountant)
        ->get(route('fees.receipts.print', ['school' => $school->id, 'receipt' => $paidReceipt->id]))
        ->assertOk()
        ->assertSee('(ORIGINAL)')
        ->assertSee('id="record-and-print-btn"', false)
        ->assertSee('Counter Clerk Collector');
});

it('forbids non-parents, other-family parents, unlinked guardians, and cross-school access on parent receipt print', function () {
    $schoolA = School::factory()->active()->create(['name' => 'School A']);
    $schoolB = School::factory()->active()->create(['name' => 'School B']);

    $ownerA = createPortalMember($schoolA, [SchoolRole::Owner]);
    $adminA = createPortalMember($schoolA, [SchoolRole::Admin]);
    $accountantA = createPortalMember($schoolA, [SchoolRole::Accountant]);
    $teacherA = createPortalMember($schoolA, [SchoolRole::Teacher]);
    $dualRoleTeacherParentA = createPortalMember($schoolA, [SchoolRole::Teacher, SchoolRole::Parent]);

    $parentA = createPortalMember($schoolA, [SchoolRole::Parent]);
    createPortalMember($schoolB, [SchoolRole::Parent], existingUser: $parentA);
    $otherParentA = createPortalMember($schoolA, [SchoolRole::Parent]);
    $childlessParentA = createPortalMember($schoolA, [SchoolRole::Parent]);

    $disabledParentA = User::factory()->create();
    Membership::factory()->disabled()->for($disabledParentA)->for($schoolA)->create();
    setPermissionsTeamId($schoolA->id);
    $disabledParentA->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId(null);

    CurrentSchool::set($schoolA);
    $yearA = AcademicYear::factory()->for($schoolA)->current()->create(['name' => '2026-27']);
    $guardianA = Guardian::factory()->for($schoolA)->create(['user_id' => $parentA->id]);
    $dualGuardianA = Guardian::factory()->for($schoolA)->create(['user_id' => $dualRoleTeacherParentA->id]);
    $otherGuardianA = Guardian::factory()->for($schoolA)->create(['user_id' => $otherParentA->id]);

    $childA = seedPortalChild(
        school: $schoolA,
        year: $yearA,
        guardian: $guardianA,
        staffCreator: $ownerA,
        className: 'Class 4',
        sectionName: 'A',
        teacherName: 'Teacher One',
        rollNumber: 1,
    );
    $dualChildA = seedPortalChild(
        school: $schoolA,
        year: $yearA,
        guardian: $dualGuardianA,
        staffCreator: $ownerA,
        className: 'Class 3',
        sectionName: 'A',
        teacherName: 'Teacher Two',
        rollNumber: 2,
    );
    $otherChildA = seedPortalChild(
        school: $schoolA,
        year: $yearA,
        guardian: $otherGuardianA,
        staffCreator: $ownerA,
        className: 'Class 5',
        sectionName: 'B',
        teacherName: 'Teacher Three',
        rollNumber: 3,
    );

    $unlinkedStudent = Student::factory()->for($schoolA)->create(['admission_no' => 'SA-888', 'name' => 'Unlinked Student']);
    $unlinkedSection = $childA['section'];
    $unlinkedEnrollment = Enrollment::factory()->for($schoolA)->for($unlinkedStudent)->forSection($unlinkedSection)->create([
        'roll_number' => 99,
        'enrolled_on' => $yearA->starts_on->toDateString(),
    ]);

    $receiptOwnA = FeeReceipt::factory()->for($schoolA)->for($yearA, 'academicYear')->for($childA['enrollment'])->create([
        'receipt_number' => 1,
        'receipt_number_formatted' => 'REC/2026-27/0001',
        'collected_by' => $ownerA->id,
    ]);
    $receiptDualA = FeeReceipt::factory()->for($schoolA)->for($yearA, 'academicYear')->for($dualChildA['enrollment'])->create([
        'receipt_number' => 2,
        'receipt_number_formatted' => 'REC/2026-27/0002',
        'collected_by' => $ownerA->id,
    ]);
    $receiptOtherA = FeeReceipt::factory()->for($schoolA)->for($yearA, 'academicYear')->for($otherChildA['enrollment'])->create([
        'receipt_number' => 3,
        'receipt_number_formatted' => 'REC/2026-27/0003',
        'collected_by' => $ownerA->id,
    ]);
    $receiptUnlinkedA = FeeReceipt::factory()->for($schoolA)->for($yearA, 'academicYear')->for($unlinkedEnrollment)->create([
        'receipt_number' => 4,
        'receipt_number_formatted' => 'REC/2026-27/0004',
        'collected_by' => $ownerA->id,
    ]);
    CurrentSchool::forget();

    CurrentSchool::set($schoolB);
    $ownerB = createPortalMember($schoolB, [SchoolRole::Owner]);
    $yearB = AcademicYear::factory()->for($schoolB)->current()->create(['name' => '2026-27']);
    $otherGuardianB = Guardian::factory()->for($schoolB)->create();
    $otherChildB = seedPortalChild(
        school: $schoolB,
        year: $yearB,
        guardian: $otherGuardianB,
        staffCreator: $ownerB,
        className: 'Class 6',
        sectionName: 'A',
        teacherName: 'Teacher Four',
        rollNumber: 4,
    );
    $receiptB = FeeReceipt::factory()->for($schoolB)->for($yearB, 'academicYear')->for($otherChildB['enrollment'])->create([
        'receipt_number' => 1,
        'receipt_number_formatted' => 'REC/2026-27/0001',
        'collected_by' => $ownerB->id,
    ]);
    CurrentSchool::forget();

    $ownUrlA = route('parent.receipts.print', ['school' => $schoolA->id, 'receipt' => $receiptOwnA->id]);

    // Guest is redirected to login.
    $this->get($ownUrlA)->assertRedirect(route('login'));

    // Pure staff without SchoolRole::Parent receive 403 Forbidden.
    foreach ([$ownerA, $adminA, $accountantA, $teacherA] as $staffWithoutParentRole) {
        $this->actingAs($staffWithoutParentRole)->get($ownUrlA)->assertForbidden();
    }

    // Dual-role Teacher+Parent can print own child's receipt, but gets 403 for another family's receipt.
    $this->actingAs($dualRoleTeacherParentA)
        ->get(route('parent.receipts.print', ['school' => $schoolA->id, 'receipt' => $receiptDualA->id]))
        ->assertOk()
        ->assertSee('REC/2026-27/0002');
    $this->actingAs($dualRoleTeacherParentA)->get($ownUrlA)->assertForbidden();

    // Parent A cannot view Parent B's child receipt, unlinked student's receipt, or childless parent access.
    $this->actingAs($parentA)
        ->get(route('parent.receipts.print', ['school' => $schoolA->id, 'receipt' => $receiptOtherA->id]))
        ->assertForbidden();
    $this->actingAs($parentA)
        ->get(route('parent.receipts.print', ['school' => $schoolA->id, 'receipt' => $receiptUnlinkedA->id]))
        ->assertForbidden();
    $this->actingAs($childlessParentA)->get($ownUrlA)->assertForbidden();

    // Disabled Parent gets 404 from tenant middleware.
    $this->actingAs($disabledParentA)->get($ownUrlA)->assertNotFound();

    // Cross-school receipt under School A URL or School B URL returns 404.
    $this->actingAs($parentA)
        ->get(route('parent.receipts.print', ['school' => $schoolA->id, 'receipt' => $receiptB->id]))
        ->assertNotFound();
    $this->actingAs($otherParentA)
        ->get(route('parent.receipts.print', ['school' => $schoolB->id, 'receipt' => $receiptB->id]))
        ->assertNotFound();

    // Direct query ownership check coverage.
    $portalQuery = app(ParentPortalQuery::class);
    expect($portalQuery->receiptBelongsToUser($schoolA->id, $parentA, $receiptOwnA))->toBeTrue()
        ->and($portalQuery->receiptBelongsToUser($schoolA->id, $parentA, $receiptOtherA))->toBeFalse()
        ->and($portalQuery->receiptBelongsToUser($schoolA->id, $parentA, $receiptB))->toBeFalse()
        ->and($portalQuery->receiptBelongsToUser('not-a-ulid', $parentA, $receiptOwnA))->toBeFalse();
});
