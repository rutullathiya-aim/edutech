<?php

use App\Actions\Fees\AddManualCharge;
use App\Actions\Fees\AssignEnrollmentConcession;
use App\Actions\Fees\AssignEnrollmentOptionalHead;
use App\Actions\Fees\CollectFeePayment;
use App\Actions\Fees\SaveConcessionType;
use App\Actions\Fees\SaveFeeHead;
use App\Enums\ConcessionKind;
use App\Enums\EnrollmentStatus;
use App\Enums\FeeHeadAppliesTo;
use App\Enums\Gender;
use App\Enums\GuardianRelationship;
use App\Enums\IndianState;
use App\Enums\LeavingReason;
use App\Enums\MembershipStatus;
use App\Enums\PaymentMode;
use App\Enums\Religion;
use App\Enums\SchoolPermission;
use App\Enums\SchoolRole;
use App\Enums\SocialCategory;
use App\Enums\StudentStatus;
use App\Livewire\Fees\CancelReceiptModal;
use App\Livewire\Students\Create as StudentsCreate;
use App\Livewire\Students\Edit as StudentsEdit;
use App\Livewire\Students\Fees\CancelChargeModal;
use App\Livewire\Students\GuardianFormModal;
use App\Livewire\Students\Index as StudentsIndex;
use App\Livewire\Students\RemovePrimaryGuardianModal;
use App\Livewire\Students\Show\Fees as StudentsShowFees;
use App\Livewire\Students\Show\Guardians as StudentShowGuardians;
use App\Livewire\Students\Show\Index as StudentsShow;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Notifications\ParentInvitationNotification;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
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
 * Provision an active member in the school with the given role.
 */
function createStudentScreenMember(School $school, SchoolRole $role): User
{
    $user = User::factory()->create();

    Membership::factory()->active()->for($user)->for($school)->create([
        'status' => MembershipStatus::Active,
    ]);

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    setPermissionsTeamId(null);

    return $user;
}

/**
 * Create a seeded academic year, class, section, student, guardian, and enrollment for screen tests.
 *
 * @return array{year: AcademicYear, schoolClass: SchoolClass, section: Section, student: Student, guardian: Guardian, enrollment: Enrollment}
 */
function createSeededStudentInSchool(School $school, array $studentOverrides = []): array
{
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 3']);
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);

    $student = Student::factory()->for($school)->create(array_merge([
        'admission_no' => 'SPS-0142',
        'admission_date' => '2026-04-01',
        'name' => 'Aarav Patel',
        'date_of_birth' => '2015-06-05',
        'gender' => Gender::Male,
        'social_category' => SocialCategory::Obc,
        'religion' => Religion::Parsi,
        'apaar_id' => '918273645123',
        'pen' => '55667788991',
        'aadhaar_last4' => '7391',
    ], $studentOverrides));

    $guardian = Guardian::factory()->for($school)->create([
        'name' => 'Ramesh Patel',
        'mobile' => '9876543210',
    ]);

    StudentGuardian::factory()->for($school)->for($student)->for($guardian)->primary()->create([
        'relationship' => GuardianRelationship::Father,
    ]);

    $enrollment = Enrollment::factory()->for($school)->for($student)->forSection($section)->create([
        'roll_number' => 1,
        'enrolled_on' => '2026-04-01',
    ]);

    CurrentSchool::forget();

    return compact('year', 'schoolClass', 'section', 'student', 'guardian', 'enrollment');
}

test('student routes enforce role-based HTTP permissions and non-member isolation', function (
    SchoolRole $role,
    int $listAndShowStatus,
    int $createAndEditStatus,
) {
    $school = School::factory()->active()->create();
    $user = createStudentScreenMember($school, $role);
    $seeded = createSeededStudentInSchool($school);
    $student = $seeded['student'];

    $this->actingAs($user)->get(route('students.index', ['school' => $school->id]))
        ->assertStatus($listAndShowStatus);

    $this->actingAs($user)->get(route('students.show', ['school' => $school->id, 'student' => $student->id]))
        ->assertStatus($listAndShowStatus);

    $this->actingAs($user)->get(route('students.create', ['school' => $school->id]))
        ->assertStatus($createAndEditStatus);

    $this->actingAs($user)->get(route('students.edit', ['school' => $school->id, 'student' => $student->id]))
        ->assertStatus($createAndEditStatus);
})->with([
    'Owner' => [SchoolRole::Owner, 200, 200],
    'Admin' => [SchoolRole::Admin, 200, 200],
    'Teacher' => [SchoolRole::Teacher, 200, 403],
    'Accountant' => [SchoolRole::Accountant, 200, 403],
    'Parent' => [SchoolRole::Parent, 403, 403],
    'Student' => [SchoolRole::Student, 403, 403],
]);

test('guests redirect to login and non-members receive 404 on student routes', function () {
    $school = School::factory()->active()->create();
    $seeded = createSeededStudentInSchool($school);
    $outsider = User::factory()->create();

    $routes = [
        route('students.index', ['school' => $school->id]),
        route('students.create', ['school' => $school->id]),
        route('students.show', ['school' => $school->id, 'student' => $seeded['student']->id]),
        route('students.edit', ['school' => $school->id, 'student' => $seeded['student']->id]),
    ];

    foreach ($routes as $url) {
        $this->get($url)->assertRedirect(route('login'));
    }

    foreach ($routes as $url) {
        $this->actingAs($outsider)->get($url)->assertNotFound();
    }
});

test('teacher and accountant never receive sensitive fields in page HTML or Livewire snapshots while owner and admin see them', function () {
    $school = School::factory()->active()->create();
    $seeded = createSeededStudentInSchool($school, [
        'social_category' => SocialCategory::St,
        'religion' => Religion::Parsi,
        'apaar_id' => '918273645123',
        'pen' => '55667788991',
        'aadhaar_last4' => '7391',
    ]);
    $student = $seeded['student'];

    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $admin = createStudentScreenMember($school, SchoolRole::Admin);
    $teacher = createStudentScreenMember($school, SchoolRole::Teacher);
    $accountant = createStudentScreenMember($school, SchoolRole::Accountant);

    foreach ([$teacher, $accountant] as $restrictedViewer) {
        $listHtml = $this->actingAs($restrictedViewer)
            ->get(route('students.index', ['school' => $school->id]))
            ->assertOk()
            ->getContent();

        $profileResponse = $this->actingAs($restrictedViewer)
            ->get(route('students.show', ['school' => $school->id, 'student' => $student->id]))
            ->assertOk();

        $profileHtml = (string) $profileResponse->getContent();

        expect((string) $listHtml)
            ->toContain('data-test="view-student-'.$student->id.'"')
            ->not->toContain('data-test="student-actions-column"')
            ->not->toContain('data-test="edit-student-'.$student->id.'"');

        foreach (['Parsi', '918273645123', '55667788991', '7391'] as $canary) {
            expect((string) $listHtml)->not->toContain($canary);
            expect($profileHtml)->not->toContain($canary);
        }

        expect($profileHtml)
            ->not->toContain('social_category')
            ->not->toContain('aadhaar_last4')
            ->not->toContain('apaar_id')
            ->not->toContain('data-test="sensitive-student-details"')
            ->not->toContain('data-test="edit-student-profile-button"');

        // Verify the Livewire component snapshot itself contains zero sensitive attributes.
        CurrentSchool::set($school);
        setPermissionsTeamId($school->id);
        $lw = Livewire::actingAs($restrictedViewer)->test(StudentsShow::class, ['student' => $student]);
        $snapshotJson = json_encode($lw->snapshot) ?: '';
        CurrentSchool::forget();
        setPermissionsTeamId(null);

        foreach (['Parsi', 'parsi', '918273645123', '55667788991', '7391', 'social_category', 'aadhaar_last4', 'apaar_id'] as $canary) {
            expect($snapshotJson)->not->toContain($canary);
        }
    }

    foreach ([$owner, $admin] as $privilegedViewer) {
        $this->actingAs($privilegedViewer)
            ->get(route('students.index', ['school' => $school->id]))
            ->assertOk()
            ->assertSee('data-test="student-actions-column"', false)
            ->assertSee('data-test="edit-student-'.$student->id.'"', false);

        $this->actingAs($privilegedViewer)
            ->get(route('students.show', ['school' => $school->id, 'student' => $student->id]))
            ->assertOk()
            ->assertSee('data-test="sensitive-student-details"', false)
            ->assertSee('Parsi')
            ->assertSee('918273645123')
            ->assertSee('55667788991')
            ->assertSee('7391');
    }
});

test('teacher cannot admit or edit via Livewire actions even when calling components directly', function () {
    $school = School::factory()->active()->create();
    $teacher = createStudentScreenMember($school, SchoolRole::Teacher);
    $seeded = createSeededStudentInSchool($school);

    $this->actingAs($teacher);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    Livewire::test(StudentsCreate::class)->assertForbidden();
    Livewire::test(StudentsEdit::class, ['student' => $seeded['student']])->assertForbidden();
});

test('cross-school student, guardian, and section IDs are rejected across routes and Livewire tampering', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    $ownerA = createStudentScreenMember($schoolA, SchoolRole::Owner);
    $seededA = createSeededStudentInSchool($schoolA);
    $seededB = createSeededStudentInSchool($schoolB, [
        'admission_no' => 'FOREIGN-001',
        'apaar_id' => null,
    ]);

    // Route model binding returns 404 when opening School B's student inside School A.
    $this->actingAs($ownerA)
        ->get(route('students.show', ['school' => $schoolA->id, 'student' => $seededB['student']->id]))
        ->assertNotFound();

    $this->actingAs($ownerA)
        ->get(route('students.edit', ['school' => $schoolA->id, 'student' => $seededB['student']->id]))
        ->assertNotFound();

    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);

    // Locked studentId on Show cannot be forged.
    expect(fn () => Livewire::actingAs($ownerA)
        ->test(StudentsShow::class, ['student' => $seededA['student']])
        ->set('studentId', $seededB['student']->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // Sibling linking rejects School B's guardian ID via school scope (404) and locks linkedGuardianIds.
    Livewire::actingAs($ownerA)
        ->test(StudentsCreate::class)
        ->call('linkSiblingGuardian', 0, $seededB['guardian']->id)
        ->assertNotFound();

    expect(fn () => Livewire::actingAs($ownerA)
        ->test(StudentsCreate::class)
        ->set('linkedGuardianIds', [$seededB['guardian']->id]))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // Forged section_id from School B fails scoped placement validation on Create.
    Livewire::actingAs($ownerA)
        ->test(StudentsCreate::class)
        ->set('form.admission_no', 'SPS-9991')
        ->set('form.admission_date', '2026-04-01')
        ->set('form.name', 'Test Child')
        ->set('form.date_of_birth', '2015-06-05')
        ->set('academic_year_id', $seededA['year']->id)
        ->set('class_id', $seededA['schoolClass']->id)
        ->set('section_id', $seededB['section']->id)
        ->set('guardians.0.name', 'Parent A')
        ->set('guardians.0.mobile', '9876543211')
        ->set('consent_confirmed', true)
        ->call('save')
        ->assertHasErrors(['section_id']);

    // Edit sibling lookup / attach / primary / detach reject School B's guardian ID with 404.
    Livewire::actingAs($ownerA)
        ->test(StudentsEdit::class, ['student' => $seededA['student']])
        ->call('linkExistingGuardian', $seededB['guardian']->id)
        ->assertNotFound();

    Livewire::actingAs($ownerA)
        ->test(StudentsEdit::class, ['student' => $seededA['student']])
        ->call('setPrimaryGuardian', $seededB['guardian']->id)
        ->assertNotFound();

    Livewire::actingAs($ownerA)
        ->test(StudentsEdit::class, ['student' => $seededA['student']])
        ->call('detachGuardian', $seededB['guardian']->id)
        ->assertNotFound();
});

test('admission screen prefills suggestion, rejects impossible calendar dates, links sibling by locked ID, and displays siblings on profile', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    // An impossible calendar date is rejected cleanly.
    Livewire::actingAs($owner)
        ->test(StudentsCreate::class)
        ->assertSet('form.admission_no', 'SPS-0143')
        ->set('form.admission_date', '2026-04-01')
        ->set('form.name', 'Bad Date Child')
        ->set('form.date_of_birth', '2015-02-31')
        ->call('save')
        ->assertHasErrors(['form.date_of_birth']);

    // Admitting a second child stores the picked date of birth and links Ramesh Patel via locked sibling ID.
    $createComponent = Livewire::actingAs($owner)
        ->test(StudentsCreate::class)
        ->set('form.admission_date', '2026-04-01')
        ->set('form.name', 'Diya Patel')
        ->set('form.date_of_birth', '2015-06-05')
        ->set('form.gender', Gender::Female->value)
        ->set('academic_year_id', $seeded['year']->id)
        ->set('class_id', $seeded['schoolClass']->id)
        ->set('section_id', $seeded['section']->id)
        ->set('roll_number', '2')
        ->set('guardians.0.mobile', '98765 43210')
        ->assertSee('Ramesh Patel (Father of Aarav Patel (Class 3 - A))')
        ->call('linkSiblingGuardian', 0, $seeded['guardian']->id)
        ->call('removeGuardian', 1)
        ->set('consent_confirmed', true)
        ->call('save')
        ->assertHasNoErrors();

    $diya = Student::query()->where('admission_no', 'SPS-0143')->firstOrFail();

    expect($diya->date_of_birth->toDateString())->toBe('2015-06-05')
        ->and($diya->guardians->pluck('id')->all())->toBe([$seeded['guardian']->id])
        ->and(Guardian::query()->count())->toBe(1);

    $createComponent->assertRedirect(route('students.show', ['school' => $school->id, 'student' => $diya->id]));

    // Sibling appears cleanly on the Guardians tab of the profile.
    Livewire::actingAs($owner)
        ->test(StudentsShow::class, ['student' => $diya])
        ->call('setTab', 'guardians')
        ->assertSee('Ramesh Patel')
        ->assertSee('Aarav Patel')
        ->assertSee('SPS-0142')
        ->call('setTab', 'history')
        ->assertSee('2026-27')
        ->assertSee('Class 3 - A');
});

test('students list filters by year, class, section, normalized guardian mobile, and escapes LIKE wildcards', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $class5 = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);
    $section5B = Section::factory()->for($school)->for($seeded['year'])->for($class5)->create(['name' => 'B']);
    $student2 = Student::factory()->for($school)->create([
        'admission_no' => 'SPS-0200',
        'name' => '100%_Match Candidate',
        'status' => StudentStatus::Left,
    ]);
    $guardian2 = Guardian::factory()->for($school)->create([
        'name' => 'Meera Verma',
        'mobile' => '9123456789',
    ]);
    StudentGuardian::factory()->for($school)->for($student2)->for($guardian2)->primary()->create();
    Enrollment::factory()->for($school)->for($student2)->forSection($section5B)->create([
        'status' => EnrollmentStatus::Left,
        'enrolled_on' => '2026-04-01',
    ]);

    // Filter by class -> section
    Livewire::actingAs($owner)
        ->test(StudentsIndex::class)
        ->assertSee('Aarav Patel')
        ->assertSee('100%_Match Candidate')
        ->set('class_id', $class5->id)
        ->assertDontSee('Aarav Patel')
        ->assertSee('100%_Match Candidate')
        ->set('section_id', $section5B->id)
        ->assertSee('100%_Match Candidate');

    // Normalized guardian mobile search ('98765 43210' and '09876543210') finds Aarav Patel.
    Livewire::actingAs($owner)
        ->test(StudentsIndex::class)
        ->set('search', '98765 43210')
        ->assertSee('Aarav Patel')
        ->assertDontSee('100%_Match Candidate')
        ->set('search', '09876543210')
        ->assertSee('Aarav Patel')
        ->assertDontSee('100%_Match Candidate');

    // Escaped LIKE search for '%' matches only the literal '%' student, not Aarav Patel.
    Livewire::actingAs($owner)
        ->test(StudentsIndex::class)
        ->set('search', '100%')
        ->assertSee('100%_Match Candidate')
        ->assertDontSee('Aarav Patel');
});

test('students index executes a constant number of queries for 10 and 200 students', function () {
    $smallSchool = School::factory()->active()->create();
    $largeSchool = School::factory()->active()->create();

    $smallOwner = createStudentScreenMember($smallSchool, SchoolRole::Owner);
    $largeOwner = createStudentScreenMember($largeSchool, SchoolRole::Owner);

    foreach ([[$smallSchool, 10], [$largeSchool, 200]] as [$targetSchool, $studentCount]) {
        CurrentSchool::set($targetSchool);
        $year = AcademicYear::factory()->for($targetSchool)->current()->create([
            'starts_on' => '2026-04-01',
            'ends_on' => '2027-03-31',
        ]);
        $schoolClasses = SchoolClass::factory()->for($targetSchool)->count(4)->create();
        $sections = collect();
        foreach ($schoolClasses as $schoolClass) {
            $sections->push(Section::factory()->for($targetSchool)->for($year)->for($schoolClass)->create(['name' => 'A']));
        }

        for ($i = 0; $i < $studentCount; $i++) {
            $section = $sections[$i % $sections->count()];
            $student = Student::factory()->for($targetSchool)->create(['admission_no' => "ADM-{$i}"]);
            $guardian = Guardian::factory()->for($targetSchool)->create();
            StudentGuardian::factory()->for($targetSchool)->for($student)->for($guardian)->primary()->create();
            Enrollment::factory()->for($targetSchool)->for($student)->forSection($section)->create([
                'enrolled_on' => '2026-04-01',
            ]);
        }

        CurrentSchool::forget();
    }

    // Warm permission caches before measuring steady-state queries.
    $this->actingAs($smallOwner)->get(route('students.index', ['school' => $smallSchool->id]))->assertOk();
    $this->actingAs($largeOwner)->get(route('students.index', ['school' => $largeSchool->id]))->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($smallOwner)->get(route('students.index', ['school' => $smallSchool->id]))->assertOk();
    $smallQueryCount = count(DB::getQueryLog());

    DB::flushQueryLog();
    $this->actingAs($largeOwner)->get(route('students.index', ['school' => $largeSchool->id]))->assertOk();
    $largeQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeQueryCount)
        ->toBe($smallQueryCount)
        ->toBeLessThanOrEqual(20);
});

test('edit screen updates profile, changes section in place, manages guardians, and escapes XSS safely', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $sectionB = Section::factory()->for($school)->for($seeded['year'])->for($seeded['schoolClass'])->create(['name' => 'B']);
    $enrollmentId = $seeded['enrollment']->id;
    $xssName = "O'Connor <script>alert('xss')</script>";

    Livewire::actingAs($owner)
        ->test(StudentsEdit::class, ['student' => $seeded['student']])
        ->set('form.name', $xssName)
        ->set('form.correction_reason', 'Name corrected from the birth certificate.')
        ->set('form.state', IndianState::Maharashtra->value)
        ->call('saveProfile')
        ->assertHasNoErrors()
        ->set('section_id', $sectionB->id)
        ->set('roll_number', '15')
        ->call('saveSection')
        ->assertHasNoErrors()
        ->set('new_guardian_name', 'Meena Patel')
        ->set('new_guardian_mobile', '9876543211')
        ->set('new_guardian_relationship', GuardianRelationship::Mother->value)
        ->call('attachGuardian')
        ->assertHasNoErrors();

    $student = $seeded['student']->fresh();
    expect($student?->name)->toBe($xssName)
        ->and($student?->state)->toBe(IndianState::Maharashtra)
        ->and($seeded['enrollment']->fresh()?->id)->toBe($enrollmentId)
        ->and($seeded['enrollment']->fresh()?->section_id)->toBe($sectionB->id)
        ->and($seeded['enrollment']->fresh()?->roll_number)->toBe(15)
        ->and($student?->studentGuardians()->count())->toBe(2);

    $mother = $student?->guardians()->where('name', 'Meena Patel')->firstOrFail();

    // Replace-and-detach the primary guardian through the shared confirmation modal.
    Livewire::actingAs($owner)
        ->test(RemovePrimaryGuardianModal::class)
        ->call('openModal', $seeded['student']->id, $seeded['guardian']->id)
        ->assertSet('replacementPrimaryGuardianId', $mother->id)
        ->call('confirm')
        ->assertHasNoErrors()
        ->assertDispatched(GuardianFormModal::GUARDIAN_CHANGED_EVENT);

    expect($student?->studentGuardians()->count())->toBe(1)
        ->and($student?->studentGuardians()->first()?->isPrimary())->toBeTrue()
        ->and($student?->studentGuardians()->first()?->guardian_id)->toBe($mother->id);

    // XSS payload renders escaped on Profile and List pages.
    $this->actingAs($owner)
        ->get(route('students.show', ['school' => $school->id, 'student' => $seeded['student']->id]))
        ->assertOk()
        ->assertSee('&lt;script&gt;', false)
        ->assertDontSee("<script>alert('xss')</script>", false);

    $this->actingAs($owner)
        ->get(route('students.index', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('&lt;script&gt;', false)
        ->assertDontSee("<script>alert('xss')</script>", false);
});

test('admitting into a future open academic year uses the academic year start date for enrolled_on and shows validation summaries visibly', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-26 10:00:00', 'Asia/Kolkata'));

    try {
        $school = School::factory()->active()->create();
        $owner = createStudentScreenMember($school, SchoolRole::Owner);
        $seeded = createSeededStudentInSchool($school);

        CurrentSchool::set($school);
        setPermissionsTeamId($school->id);

        $futureYear = AcademicYear::factory()->for($school)->create([
            'name' => '2027-28',
            'starts_on' => '2027-04-01',
            'ends_on' => '2028-03-31',
            'is_current' => false,
            'closed_at' => null,
        ]);
        $futureSection = Section::factory()->for($school)->for($futureYear)->for($seeded['schoolClass'])->create(['name' => 'A']);

        // Validation error renders visibly in the form error summary callout.
        Livewire::actingAs($owner)
            ->test(StudentsCreate::class)
            ->assertSet('form.admission_date', '2026-11-26')
            ->set('form.name', 'Future Student')
            ->set('form.date_of_birth', '2018-06-05')
            ->set('academic_year_id', $futureYear->id)
            ->set('class_id', $seeded['schoolClass']->id)
            ->set('section_id', $futureSection->id)
            ->set('guardians.0.name', 'Suresh Patel')
            ->set('guardians.0.mobile', '9876543219')
            ->call('removeGuardian', 1)
            ->set('consent_confirmed', false)
            ->call('save')
            ->assertHasErrors(['consent_confirmed'])
            ->assertSee('data-test="form-error-summary"', false);

        // Confirming consent succeeds cleanly and sets enrolled_on to 2027-04-01 (starts_on of 2027-28).
        Livewire::actingAs($owner)
            ->test(StudentsCreate::class)
            ->assertSet('form.admission_date', '2026-11-26')
            ->set('form.name', 'Future Student')
            ->set('form.date_of_birth', '2018-06-05')
            ->set('academic_year_id', $futureYear->id)
            ->set('class_id', $seeded['schoolClass']->id)
            ->set('section_id', $futureSection->id)
            ->set('guardians.0.name', 'Suresh Patel')
            ->set('guardians.0.mobile', '9876543219')
            ->call('removeGuardian', 1)
            ->set('consent_confirmed', true)
            ->call('save')
            ->assertHasNoErrors();

        $admittedStudent = Student::query()->where('name', 'Future Student')->firstOrFail();
        $enrollment = $admittedStudent->enrollments()->firstOrFail();

        expect($admittedStudent->admission_date->toDateString())->toBe('2026-11-26')
            ->and($enrollment->academic_year_id)->toBe($futureYear->id)
            ->and($enrollment->enrolled_on->toDateString())->toBe('2027-04-01');
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('StudentsShow rejects cross-student fee record IDOR and renders cancel receipt modal for cancel-only role', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seededA = createSeededStudentInSchool($school);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $studentB = Student::factory()->for($school)->create([
        'admission_no' => 'SPS-0199',
        'name' => 'Rohan Deshmukh',
    ]);
    $enrollmentB = Enrollment::factory()->for($school)->for($studentB)->forSection($seededA['section'])->create([
        'enrolled_on' => '2026-04-01',
    ]);

    $optionalHead = app(SaveFeeHead::class)->handle($owner, 'Science Lab', 'LAB', FeeHeadAppliesTo::All, true, 1);
    $concessionType = app(SaveConcessionType::class)->handle($owner, 'Sibling Discount', ConcessionKind::Percent, 1000, [$optionalHead->id]);

    $concessionB = app(AssignEnrollmentConcession::class)->handle($owner, $enrollmentB, $concessionType, 'Sibling enrolled in same school');
    $optionalAssignmentB = app(AssignEnrollmentOptionalHead::class)->handle($owner, $enrollmentB, $optionalHead, 500_00);
    $paidChargeB = app(AddManualCharge::class)->handle($owner, $enrollmentB, $optionalHead, 200_00, '2026-04-10', 'Lab deposit');
    $unpaidChargeB = app(AddManualCharge::class)->handle($owner, $enrollmentB, $optionalHead, 500_00, '2026-05-10', 'Science kit');

    $receiptB = app(CollectFeePayment::class)->handle(
        actor: $owner,
        enrollment: $enrollmentB,
        amountPaise: 200_00,
        paymentMode: PaymentMode::Cash,
        paidOn: $school->today()->toDateString(),
        idempotencyKey: strtolower((string) Str::ulid()),
        manualAllocations: [['fee_charge_id' => $paidChargeB->id, 'amount_paise' => 200_00]],
    );

    // Cross-student IDOR attempts from studentA's screen fail with 404 without mutating studentB's records.
    Livewire::actingAs($owner)
        ->test(StudentsShowFees::class, ['student' => $seededA['student']])
        ->call('confirmRemove', 'concession', $concessionB->id)
        ->assertNotFound();

    Livewire::actingAs($owner)
        ->test(StudentsShowFees::class, ['student' => $seededA['student']])
        ->call('confirmRemove', 'optional_head', $optionalAssignmentB->id)
        ->assertNotFound();

    Livewire::actingAs($owner)
        ->test(CancelChargeModal::class, ['studentId' => $seededA['student']->id])
        ->call('openModal', $unpaidChargeB->id)
        ->assertNotFound();

    Livewire::actingAs($owner)
        ->test(CancelReceiptModal::class, ['studentId' => $seededA['student']->id])
        ->call('openModal', $receiptB->id)
        ->assertNotFound();

    expect($concessionB->fresh())->not->toBeNull()
        ->and($optionalAssignmentB->fresh())->not->toBeNull()
        ->and($unpaidChargeB->fresh()?->isCancelled())->toBeFalse()
        ->and($receiptB->fresh()?->isCancelled())->toBeFalse();

    // Cancel-only role (without fees.manage) sees cancel receipt button AND cancel-receipt-modal,
    // and receives 403 (not 404 oracle) when probing nonexistent/foreign fee charge mutations.
    $cancelRole = Role::firstOrCreate([
        'name' => 'ReceiptCancelAuditor',
        'guard_name' => 'web',
        'school_id' => null,
    ]);
    $cancelRole->syncPermissions([
        SchoolPermission::StudentsView->value,
        SchoolPermission::FeesView->value,
        SchoolPermission::FeesCancel->value,
    ]);

    $cancelClerk = User::factory()->create();
    Membership::factory()->active()->for($cancelClerk)->for($school)->create([
        'status' => MembershipStatus::Active,
    ]);
    setPermissionsTeamId($school->id);
    $cancelClerk->assignRole($cancelRole);
    $cancelClerk->unsetRelation('roles')->unsetRelation('permissions');

    Livewire::actingAs($cancelClerk)
        ->test(StudentsShow::class, ['student' => $studentB])
        ->call('setTab', 'fees')
        ->assertSee("data-test=\"cancel-receipt-{$receiptB->id}\"", false)
        ->assertSee('data-test="cancel-receipt-modal"', false);

    Livewire::actingAs($cancelClerk)
        ->test(CancelReceiptModal::class, ['studentId' => $studentB->id])
        ->call('openModal', $receiptB->id)
        ->assertSet('showModal', true);

    Livewire::actingAs($cancelClerk)
        ->test(StudentsShowFees::class, ['student' => $studentB])
        ->call('confirmRemove', 'concession', $concessionB->id)
        ->assertForbidden();

    Livewire::actingAs($cancelClerk)
        ->test(StudentsShowFees::class, ['student' => $studentB])
        ->call('confirmRemove', 'optional_head', '01ARZ3NDEKTSV4RRFFQ69G5FAV')
        ->assertForbidden();

    Livewire::actingAs($cancelClerk)
        ->test(CancelChargeModal::class, ['studentId' => $studentB->id])
        ->assertForbidden();

    // A concession removed in another session closes the confirmation with a toast instead of a 404.
    $removal = Livewire::actingAs($owner)
        ->test(StudentsShowFees::class, ['student' => $studentB])
        ->call('confirmRemove', 'concession', $concessionB->id)
        ->assertSet('showRemoveModal', true);

    $concessionB->delete();

    $removal->call('remove')
        ->assertSet('showRemoveModal', false)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'This assignment was already removed in another session. The page has been refreshed.');
});

test('students index displays stats header, paginates with page clamping, sanitizes tampered filters, and resets filters', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school, ['admission_no' => 'ADM-0001', 'name' => 'Aarav Zero']);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    for ($i = 1; $i <= 26; $i++) {
        $label = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        $student = Student::factory()->for($school)->create([
            'admission_no' => "ADM-1{$label}",
            'name' => "Student {$label}",
            'status' => $i === 26 ? StudentStatus::PassedOut : StudentStatus::Active,
        ]);
        Enrollment::factory()->for($school)->for($student)->forSection($seeded['section'])->create([
            'enrolled_on' => '2026-04-01',
        ]);
    }

    $zoya = Student::factory()->for($school)->create([
        'admission_no' => 'ADM-LEFT-1',
        'name' => 'Zoya Left',
        'status' => StudentStatus::Left,
    ]);
    Enrollment::factory()->for($school)->for($zoya)->forSection($seeded['section'])->create([
        'enrolled_on' => '2026-04-01',
    ]);

    Livewire::actingAs($owner)
        ->test(StudentsIndex::class)
        ->assertSeeHtml('data-test="school-header"')
        ->assertSeeHtml('data-test="student-stats"')
        ->assertSee('Aarav Zero')
        ->assertDontSee('Student 26');

    // A shared URL with a page beyond the results shows the last page instead of an empty table.
    $component = Livewire::withQueryParams(['page' => 99])
        ->actingAs($owner)
        ->test(StudentsIndex::class)
        ->assertSee('Zoya Left');

    expect($component->get('stats'))->toBe([
        'total_count' => 28,
        'active_count' => 26,
        'passed_out_count' => 1,
        'left_count' => 1,
    ])->and($component->get('students')->currentPage())->toBe(2);

    // Non-string/malformed filter inputs and oversized search strings are safely normalized.
    $oversizedSearch = str_repeat('a', 150);

    $component->set('academic_year_id', StudentsIndex::ALL_YEARS)
        ->assertSet('academic_year_id', StudentsIndex::ALL_YEARS)
        ->set('academic_year_id', 'not-a-ulid')
        ->assertSet('academic_year_id', $seeded['year']->id)
        ->set('class_id', ['nested'])
        ->assertSet('class_id', '')
        ->set('search', $oversizedSearch);

    expect(mb_strlen((string) $component->get('search')))->toBe(100);

    $component->call('resetFilters')
        ->assertSet('search', '')
        ->assertSet('class_id', '')
        ->assertSet('academic_year_id', $seeded['year']->id)
        ->assertSet('hasActiveFilters', false);
});

test('students edit rejects stale saves with optimistic concurrency error and malformed ULID inputs fail cleanly', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $editComponent = Livewire::actingAs($owner)
        ->test(StudentsEdit::class, ['student' => $seeded['student']]);

    DB::table('students')
        ->where('id', $seeded['student']->id)
        ->update(['name' => 'Updated Elsewhere', 'updated_at' => now()->addSeconds(5)]);

    $editComponent
        ->set('form.name', 'Stale Overwrite Attempt')
        ->call('saveProfile')
        ->assertHasErrors(['form.student']);

    expect($seeded['student']->fresh()?->name)->toBe('Updated Elsewhere');

    Livewire::actingAs($owner)
        ->test(StudentsShow::class, ['student' => $seeded['student']])
        ->call('setTab', ['bad-array'])
        ->assertSet('activeTab', 'overview');

    $accountant = createStudentScreenMember($school, SchoolRole::Accountant);

    Livewire::actingAs($accountant)
        ->test(CancelReceiptModal::class, ['studentId' => $seeded['student']->id])
        ->assertForbidden();
});

test('students edit updates guardian via modal, shows portal notice, revokes pending invite on contact change, and shows last-student detach warnings', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $owner = createStudentScreenMember($schoolA, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($schoolA);
    $foreignSeeded = createSeededStudentInSchool($schoolB, [
        'admission_no' => 'FOR-EDIT-1',
        'apaar_id' => null,
    ]);

    $parentUser = User::factory()->create([
        'email' => 'portal.parent@example.com',
        'mobile' => '+919999000011',
    ]);
    $parentMembership = Membership::factory()->active()->for($parentUser)->for($schoolA)->create();
    setPermissionsTeamId($schoolA->id);
    $parentUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId(null);

    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);

    // Link primary guardian to parentUser (1 student in school -> should trigger detach warning once 2nd guardian exists).
    $father = $seeded['guardian'];
    $father->user_id = $parentUser->id;
    $father->save();

    $mother = Guardian::factory()->for($schoolA)->create([
        'name' => 'Meena Patel',
        'mobile' => '9876543211',
        'email' => 'meena@example.com',
        'occupation' => 'Designer',
    ]);
    StudentGuardian::factory()->for($schoolA)->for($seeded['student'])->for($mother)->create([
        'relationship' => GuardianRelationship::Mother,
        'is_primary' => false,
    ]);

    [$motherInvite] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $mother->id,
        'name' => $mother->name,
        'mobile' => $mother->mobile,
        'email' => $mother->email,
        'role' => SchoolRole::Parent,
    ]);

    // Link an unlinked guardian in the same school (NOT attached to this student) to verify IDOR rejection.
    $unrelatedGuardian = Guardian::factory()->for($schoolA)->create();

    $editComponent = Livewire::actingAs($owner)
        ->test(StudentsEdit::class, ['student' => $seeded['student']]);

    // Detach warning is shown for both guardians since each is linked to only 1 student and has active portal or open invite.
    $editComponent
        ->assertSee("data-test=\"edit-guardian-{$father->id}\"", false)
        ->assertSee("data-test=\"detach-portal-warning-{$father->id}\"", false)
        ->assertSee("data-test=\"detach-portal-warning-{$mother->id}\"", false);

    // Security checks: locked modal properties, client-side open guard, & foreign/unlinked/invalid opens.
    foreach ([
        'editingId' => $foreignSeeded['guardian']->id,
        'editingVersion' => 'forged-version',
        'editingHasPortalAccount' => true,
        'editingIsPrimary' => true,
    ] as $lockedProperty => $forgedValue) {
        expect(fn () => Livewire::actingAs($owner)
            ->test(GuardianFormModal::class)
            ->set($lockedProperty, $forgedValue))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    }

    Livewire::actingAs($owner)
        ->test(GuardianFormModal::class)
        ->set('showFormModal', true)
        ->assertSet('showFormModal', false);

    foreach ([$foreignSeeded['guardian']->id, $unrelatedGuardian->id, 'not-a-ulid'] as $invalidGuardianId) {
        Livewire::actingAs($owner)
            ->test(GuardianFormModal::class)
            ->call('openEditModal', $seeded['student']->id, $invalidGuardianId)
            ->assertNotFound();
    }

    // Open Edit modal for linked Father -> portal notice MUST be visible; clearing primary mobile fails validation; saving updates directory without changing User login contacts.
    $guardianModal = Livewire::actingAs($owner)->test(GuardianFormModal::class);

    $guardianModal->call('openEditModal', $seeded['student']->id, $father->id)
        ->assertSet('showFormModal', true)
        ->assertSee('data-test="edit-guardian-portal-notice"', false)
        ->set('mobile', '')
        ->call('save')
        ->assertHasErrors(['mobile'])
        ->set('name', 'Rameshbhai Patel')
        ->set('mobile', '9876543290')
        ->set('email', 'ramesh.dir@example.com')
        ->set('occupation', 'Architect')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertDispatched(GuardianFormModal::GUARDIAN_CHANGED_EVENT);

    expect($father->fresh()?->name)->toBe('Rameshbhai Patel')
        ->and($father->fresh()?->mobile)->toBe('+919876543290')
        ->and($father->fresh()?->email)->toBe('ramesh.dir@example.com')
        ->and($father->fresh()?->occupation)->toBe('Architect')
        ->and($father->fresh()?->user_id)->toBe($parentUser->id)
        ->and($parentUser->fresh()?->email)->toBe('portal.parent@example.com')
        ->and($parentUser->fresh()?->mobile)->toBe('+919999000011');

    // Open Edit modal for unlinked Mother -> portal notice is NOT visible; changing mobile revokes pending invite.
    $guardianModal->call('openEditModal', $seeded['student']->id, $mother->id)
        ->assertSet('showFormModal', true)
        ->assertDontSee('data-test="edit-guardian-portal-notice"', false)
        ->set('mobile', '9876543291')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false);

    expect($motherInvite->fresh()?->isRevoked())->toBeTrue();

    // Link Mother to a sibling student -> Mother now has 2 students so Mother's detach warning disappears, while Father's remains.
    $sibling = Student::factory()->for($schoolA)->create(['admission_no' => 'SIB-UI-1']);
    StudentGuardian::factory()->for($schoolA)->for($sibling)->for($mother)->primary()->create();

    [$newMotherInvite] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $mother->id,
        'name' => $mother->name,
        'mobile' => $mother->mobile,
        'role' => SchoolRole::Parent,
    ]);

    Livewire::actingAs($owner)
        ->test(StudentsEdit::class, ['student' => $seeded['student']])
        ->assertSee("data-test=\"detach-portal-warning-{$father->id}\"", false)
        ->assertDontSee("data-test=\"detach-portal-warning-{$mother->id}\"", false);

    // Detaching primary Father (his final student) via modal shows warning and unlinks his portal account.
    Livewire::actingAs($owner)
        ->test(RemovePrimaryGuardianModal::class)
        ->call('openModal', $seeded['student']->id, $father->id)
        ->assertSee('data-test="detach-primary-portal-warning"', false)
        ->set('replacementPrimaryGuardianId', $mother->id)
        ->call('confirm')
        ->assertHasNoErrors();

    expect($father->fresh()?->user_id)->toBeNull()
        ->and($parentMembership->fresh()?->isDisabled())->toBeTrue()
        ->and($newMotherInvite->fresh()?->isPending())->toBeTrue();
});

test('student show and edit return 403 before revealing whether a student ID exists', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $parent = createStudentScreenMember($schoolA, SchoolRole::Parent);
    $teacher = createStudentScreenMember($schoolA, SchoolRole::Teacher);
    $seededB = createSeededStudentInSchool($schoolB);

    foreach ([$seededB['student']->id, (string) Str::ulid()] as $hiddenStudentId) {
        $showUrl = route('students.show', ['school' => $schoolA->id, 'student' => $hiddenStudentId]);
        $editUrl = route('students.edit', ['school' => $schoolA->id, 'student' => $hiddenStudentId]);

        $this->actingAs($parent)->get($showUrl)->assertForbidden();
        $this->actingAs($parent)->get($editUrl)->assertForbidden();
        $this->actingAs($teacher)->get($editUrl)->assertForbidden();
        $this->actingAs($teacher)->get($showUrl)->assertNotFound();
    }
});

test('edit page refreshes with a toast when the placement changed elsewhere and shows guardian action failures as toasts', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $sectionB = Section::factory()->for($school)->for($seeded['year'])->for($seeded['schoolClass'])->create(['name' => 'B']);

    $editComponent = Livewire::actingAs($owner)
        ->test(StudentsEdit::class, ['student' => $seeded['student']]);

    DB::table('enrollments')
        ->where('id', $seeded['enrollment']->id)
        ->update(['roll_number' => 9, 'updated_at' => now()->addSeconds(5)]);

    $editComponent->set('section_id', $sectionB->id)
        ->call('saveSection')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'This placement was updated in another session. Reload the page and try again.')
        ->assertSet('section_id', $seeded['section']->id)
        ->assertSet('roll_number', '9');

    expect($seeded['enrollment']->fresh()?->section_id)->toBe($seeded['section']->id);

    // The refreshed version token lets the next save through.
    $editComponent->set('section_id', $sectionB->id)
        ->call('saveSection')
        ->assertHasNoErrors();

    expect($seeded['enrollment']->fresh()?->section_id)->toBe($sectionB->id);

    // A guardian action rejected by the action layer shows a toast instead of a page-level error.
    $editComponent->call('detachGuardian', $seeded['guardian']->id)
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === "Cannot remove the student's last guardian.");
});

test('guardian modal rejects a stale save and closes with a refresh when the guardian was unlinked elsewhere', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $guardianModal = Livewire::actingAs($owner)
        ->test(GuardianFormModal::class)
        ->call('openEditModal', $seeded['student']->id, $seeded['guardian']->id);

    DB::table('guardians')
        ->where('id', $seeded['guardian']->id)
        ->update(['name' => 'Changed Elsewhere', 'updated_at' => now()->addSeconds(5)]);

    $guardianModal->set('name', 'Stale Overwrite')
        ->call('save')
        ->assertHasErrors(['guardian'])
        ->assertDispatched(GuardianFormModal::GUARDIAN_CHANGED_EVENT);

    expect($seeded['guardian']->fresh()?->name)->toBe('Changed Elsewhere');

    $guardianModal->call('openEditModal', $seeded['student']->id, $seeded['guardian']->id);

    StudentGuardian::query()->where('guardian_id', $seeded['guardian']->id)->delete();

    $guardianModal->set('name', 'After Unlink')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertDispatched(GuardianFormModal::GUARDIAN_CHANGED_EVENT)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'This guardian is no longer linked to the student.');

    expect($seeded['guardian']->fresh()?->name)->toBe('Changed Elsewhere');
});

test('edit screen warns about a class correction and needs it confirmed before moving the student to another class', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $otherClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 4']);
    $otherSection = Section::factory()->for($school)->for($seeded['year'])->for($otherClass)->create(['name' => 'B']);

    $component = Livewire::actingAs($owner)
        ->test(StudentsEdit::class, ['student' => $seeded['student']])
        ->assertDontSee('data-test="class-change-warning"', false)
        ->set('class_id', $otherClass->id)
        ->assertSee('data-test="class-change-warning"', false)
        ->set('section_id', $otherSection->id)
        ->call('saveSection')
        ->assertHasErrors(['section_id']);

    expect($seeded['enrollment']->fresh()?->section_id)->toBe($seeded['section']->id);

    $component->set('confirmClassChange', true)
        ->call('saveSection')
        ->assertHasNoErrors()
        ->assertSet('confirmClassChange', false)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Class corrected. No fee structure is set up for the new class, so no fees were billed for it yet.');

    expect($seeded['enrollment']->fresh()?->section_id)->toBe($otherSection->id);
});

test('edit screen withdraws a new admission and offers withdrawal only for new admissions', function () {
    CarbonImmutable::setTestNow('2026-05-20 10:00:00');
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    Livewire::actingAs($owner)
        ->test(StudentsEdit::class, ['student' => $seeded['student']])
        ->assertDontSee('data-test="withdraw-admission-card"', false);

    $seeded['enrollment']->forceFill(['is_new_admission' => true])->save();

    Livewire::actingAs($owner)
        ->test(StudentsEdit::class, ['student' => $seeded['student']])
        ->assertSee('data-test="withdraw-admission-card"', false)
        ->set('withdrawalDate', '2026-05-21')
        ->call('withdrawAdmission')
        ->assertHasErrors(['withdrawalDate'])
        ->set('withdrawalDate', '2026-05-12')
        ->set('withdrawalRemarks', 'Parents chose a school nearer home')
        ->call('withdrawAdmission')
        ->assertHasNoErrors()
        ->assertSee('data-test="mark-student-left-sync-notice"', false)
        ->assertSee('Admission withdrawn. No fee structure is set up for this class, so there were no fee charges to cancel.');

    $enrollment = $seeded['enrollment']->fresh();

    expect($enrollment?->status)->toBe(EnrollmentStatus::Left)
        ->and($enrollment?->left_on?->toDateString())->toBe('2026-05-12')
        ->and($enrollment?->leaving_reason)->toBe(LeavingReason::AdmissionWithdrawn)
        ->and($enrollment?->leaving_remarks)->toBe('Parents chose a school nearer home')
        ->and($seeded['student']->fresh()?->status)->toBe(StudentStatus::Left);
});

test('admission form starts with father and mother rows, asks to fill or remove a blank row, and adds a guardian row after both', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $component = Livewire::actingAs($owner)
        ->test(StudentsCreate::class)
        ->assertSet('guardians.0.relationship', GuardianRelationship::Father->value)
        ->assertSet('guardians.0.is_primary', true)
        ->assertSet('guardians.1.relationship', GuardianRelationship::Mother->value)
        ->assertSet('guardians.1.is_primary', false)
        ->call('addGuardian')
        ->assertSet('guardians.2.relationship', GuardianRelationship::Guardian->value)
        ->call('removeGuardian', 2)
        ->set('form.admission_date', '2026-04-01')
        ->set('form.name', 'Kabir Mehta')
        ->set('form.date_of_birth', '2016-02-10')
        ->set('form.gender', Gender::Male->value)
        ->set('academic_year_id', $seeded['year']->id)
        ->set('class_id', $seeded['schoolClass']->id)
        ->set('section_id', $seeded['section']->id)
        ->set('guardians.0.name', 'Sandeep Mehta')
        ->set('guardians.0.mobile', '9876500011')
        ->set('consent_confirmed', true)
        ->call('save')
        ->assertHasErrors(['guardians.1.name']);

    expect($component->errors()->first('guardians.1.name'))->toBe("Enter this guardian's name, or remove the row if it does not apply.");

    $component->set('guardians.1.name', 'Pooja Mehta')
        ->set('guardians.1.mobile', '9876500012')
        ->call('save');

    $admitted = Student::query()->where('name', 'Kabir Mehta')->firstOrFail();

    $component->assertRedirect(route('students.show', ['school' => $school->id, 'student' => $admitted->id, 'tab' => 'guardians']));

    expect($admitted->studentGuardians()->count())->toBe(2);
});

test('student and guardian names reject hidden characters and saving without edits tells the user nothing changed', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $toastText = static fn (string $text): Closure => static fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === $text;
    $studentUpdatedAt = $seeded['student']->fresh()?->updated_at?->format('U.u');

    // Control and bidirectional-override characters are rejected, like staff names.
    Livewire::actingAs($owner)
        ->test(StudentsEdit::class, ['student' => $seeded['student']])
        ->set('form.name', "Aarav \u{202E}Patel")
        ->set('form.correction_reason', 'Spelling fix')
        ->call('saveProfile')
        ->assertHasErrors(['form.name' => 'The student name contains characters that are not allowed.']);

    Livewire::actingAs($owner)
        ->test(StudentsEdit::class, ['student' => $seeded['student']])
        ->call('saveProfile')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', $toastText('No changes to save.'));

    expect($seeded['student']->fresh()?->name)->toBe('Aarav Patel')
        ->and($seeded['student']->fresh()?->updated_at?->format('U.u'))->toBe($studentUpdatedAt);

    Livewire::actingAs($owner)
        ->test(StudentsEdit::class, ['student' => $seeded['student']])
        ->set('form.city', 'Surat')
        ->call('saveProfile')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', $toastText('Student profile updated.'));

    $guardianUpdatedAt = $seeded['guardian']->fresh()?->updated_at?->format('U.u');

    Livewire::actingAs($owner)
        ->test(GuardianFormModal::class)
        ->call('openEditModal', $seeded['student']->id, $seeded['guardian']->id)
        ->set('name', "Ramesh\u{200B} Patel")
        ->call('save')
        ->assertHasErrors(['name' => 'The guardian name contains characters that are not allowed.']);

    Livewire::actingAs($owner)
        ->test(GuardianFormModal::class)
        ->call('openEditModal', $seeded['student']->id, $seeded['guardian']->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertNotDispatched(GuardianFormModal::GUARDIAN_CHANGED_EVENT)
        ->assertDispatched('toast-show', $toastText('No changes to save.'));

    expect($seeded['guardian']->fresh()?->name)->toBe('Ramesh Patel')
        ->and($seeded['guardian']->fresh()?->updated_at?->format('U.u'))->toBe($guardianUpdatedAt);
});

test('adding a student invites the primary guardian to the parent portal by email or with a one-time link, and skips a guardian who already has a login', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $admit = static fn (string $name, callable $guardianRow): Testable => $guardianRow(
        Livewire::actingAs($owner)
            ->test(StudentsCreate::class)
            ->set('form.admission_date', '2026-04-01')
            ->set('form.name', $name)
            ->set('form.date_of_birth', '2016-01-10')
            ->set('form.gender', Gender::Female->value)
            ->set('academic_year_id', $seeded['year']->id)
            ->set('class_id', $seeded['schoolClass']->id)
            ->set('section_id', $seeded['section']->id),
    )
        ->call('removeGuardian', 1)
        ->set('consent_confirmed', true)
        ->call('save')
        ->assertHasNoErrors();

    // A guardian with an email gets the invitation by email.
    $admit('Kavya Shah', static fn (Testable $component): Testable => $component
        ->set('guardians.0.name', 'Nikhil Shah')
        ->set('guardians.0.mobile', '9123456780')
        ->set('guardians.0.email', 'nikhil.shah@example.com'));

    $emailGuardian = Guardian::query()->where('name', 'Nikhil Shah')->firstOrFail();
    $emailInvitation = Invitation::query()->where('guardian_id', $emailGuardian->id)->sole();

    expect($emailInvitation->email)->toBe('nikhil.shah@example.com')
        ->and($emailInvitation->isPending())->toBeTrue()
        ->and(session()->has(StudentShowGuardians::ADMISSION_ACTIVATION_LINK_SESSION_KEY))->toBeFalse();

    Notification::assertSentOnDemandTimes(ParentInvitationNotification::class, 1);

    // A mobile-only guardian gets a one-time link, shown once on the Guardians tab.
    $mobileComponent = $admit('Ira Menon', static fn (Testable $component): Testable => $component
        ->set('guardians.0.name', 'Lata Menon')
        ->set('guardians.0.mobile', '9123456781'));

    $ira = Student::query()->where('name', 'Ira Menon')->firstOrFail();
    $mobileComponent->assertRedirect(route('students.show', ['school' => $school->id, 'student' => $ira->id, 'tab' => 'guardians']));

    $mobileGuardian = Guardian::query()->where('name', 'Lata Menon')->firstOrFail();
    $mobileInvitation = Invitation::query()->where('guardian_id', $mobileGuardian->id)->sole();

    expect($mobileInvitation->email)->toBeNull()
        ->and(session()->get(StudentShowGuardians::ADMISSION_ACTIVATION_LINK_SESSION_KEY)['invitation_id'] ?? null)->toBe($mobileInvitation->id);

    Livewire::actingAs($owner)
        ->test(StudentShowGuardians::class, ['student' => $ira])
        ->assertSet('showActivationLinkModal', true)
        ->assertSet('activationLinkGuardianName', 'Lata Menon');

    expect(session()->has(StudentShowGuardians::ADMISSION_ACTIVATION_LINK_SESSION_KEY))->toBeFalse();

    Livewire::actingAs($owner)
        ->test(StudentShowGuardians::class, ['student' => $ira])
        ->assertSet('showActivationLinkModal', false);

    // A sibling's guardian who already has a portal login is not invited again.
    $seeded['guardian']->forceFill(['user_id' => User::factory()->create()->id])->save();

    $admit('Diya Patel', static fn (Testable $component): Testable => $component
        ->call('linkSiblingGuardian', 0, $seeded['guardian']->id));

    expect(Invitation::query()->where('guardian_id', $seeded['guardian']->id)->exists())->toBeFalse();

    Notification::assertSentOnDemandTimes(ParentInvitationNotification::class, 1);
});

test('students list shows a student photo when one is saved and initials otherwise', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school);

    $photoPath = "schools/{$school->id}/students/{$seeded['student']->id}/aarav-photo.jpg";
    $seeded['student']->photo_path = $photoPath;
    $seeded['student']->save();

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $withoutPhoto = Student::factory()->for($school)->create(['name' => 'Kabir Shah']);
    Enrollment::factory()->for($school)->for($withoutPhoto)->forSection($seeded['section'])->create([
        'roll_number' => 2,
        'enrolled_on' => '2026-04-01',
    ]);

    Livewire::actingAs($owner)
        ->test(StudentsIndex::class)
        ->assertSeeHtml('aarav-photo.jpg')
        ->assertSee('Kabir Shah')
        ->assertSeeHtml('>KS<');
});

test('students index lets staff choose how many rows a page shows and ignores sizes it does not offer', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $seeded = createSeededStudentInSchool($school, ['admission_no' => 'ADM-0001', 'name' => 'Aarav Zero']);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    for ($i = 1; $i <= 26; $i++) {
        $label = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        $student = Student::factory()->for($school)->create(['admission_no' => "ADM-1{$label}", 'name' => "Student {$label}"]);
        Enrollment::factory()->for($school)->for($student)->forSection($seeded['section'])->create(['enrolled_on' => '2026-04-01']);
    }

    $component = Livewire::actingAs($owner)
        ->test(StudentsIndex::class)
        ->assertSeeHtml('data-test="perPage-select"')
        ->assertSeeHtml('nextPage(')
        ->call('gotoPage', 2)
        ->set('perPage', '50')
        ->assertSet('perPage', 50)
        ->assertSet('paginators.page', 1)
        ->assertSee('Aarav Zero')
        ->assertSee('Student 26');

    expect($component->get('students')->count())->toBe(27);

    $component->set('perPage', '100000')->assertSet('perPage', 25);

    expect($component->get('students')->count())->toBe(25);

    $shared = Livewire::withQueryParams(['perPage' => '10'])
        ->actingAs($owner)
        ->test(StudentsIndex::class)
        ->assertSet('perPage', 10);

    expect($shared->get('students')->count())->toBe(10);
});

test('students index remembers each user\'s rows-per-page choice apart from other users, while a size in the link still wins', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentScreenMember($school, SchoolRole::Owner);
    $admin = createStudentScreenMember($school, SchoolRole::Admin);
    createSeededStudentInSchool($school);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    Livewire::actingAs($owner)->test(StudentsIndex::class)->set('perPage', '100');

    expect($owner->fresh()?->table_page_sizes)->toBe(['students' => 100]);

    Livewire::actingAs($owner)->test(StudentsIndex::class)->assertSet('perPage', 100);
    Livewire::actingAs($admin)->test(StudentsIndex::class)->assertSet('perPage', 25);

    // A shared link opens at its own size without replacing the saved choice.
    Livewire::withQueryParams(['perPage' => '10'])->actingAs($owner)->test(StudentsIndex::class)->assertSet('perPage', 10);

    // A size that is not offered is neither shown nor saved.
    Livewire::withQueryParams([])->actingAs($owner)->test(StudentsIndex::class)->set('perPage', '7')->assertSet('perPage', 25);

    expect($owner->fresh()?->savedTablePageSize('students'))->toBe(100);

    $owner->forceFill(['table_page_sizes' => ['students' => 7]])->save();

    Livewire::actingAs($owner->fresh())->test(StudentsIndex::class)->assertSet('perPage', 25);
});
