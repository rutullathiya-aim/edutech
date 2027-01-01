<?php

use App\Enums\SchoolPermission;
use App\Enums\SchoolRole;
use App\Models\AcademicYear;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    setPermissionsTeamId(null);
});

test('roles seeder creates all six school roles globally with school_id null', function () {
    $this->seed(RoleSeeder::class);

    $roles = Role::whereNull('school_id')->get();

    expect($roles)->toHaveCount(6);

    foreach (SchoolRole::cases() as $roleEnum) {
        $found = $roles->firstWhere('name', $roleEnum->value);
        expect($found)->not->toBeNull()
            ->and($found->school_id)->toBeNull()
            ->and($found->guard_name)->toBe('web');
    }
});

test('a user is Teacher in School A and Parent in School B, and each school sees only its own role', function () {
    $this->seed(RoleSeeder::class);

    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $user = User::factory()->create();

    // Assign Teacher role in School A
    setPermissionsTeamId($schoolA->id);
    $user->unsetRelation('roles');
    $user->assignRole(SchoolRole::Teacher);

    // Assign Parent role in School B
    setPermissionsTeamId($schoolB->id);
    $user->unsetRelation('roles');
    $user->assignRole(SchoolRole::Parent);

    // Verify roles within School A
    setPermissionsTeamId($schoolA->id);
    $user->unsetRelation('roles');
    expect($user->hasRole(SchoolRole::Teacher))->toBeTrue()
        ->and($user->hasRole(SchoolRole::Parent))->toBeFalse();

    // Verify roles within School B
    setPermissionsTeamId($schoolB->id);
    $user->unsetRelation('roles');
    expect($user->hasRole(SchoolRole::Parent))->toBeTrue()
        ->and($user->hasRole(SchoolRole::Teacher))->toBeFalse();
});

test('rolesForSchool lists only that school\'s roles, highest first, and keeps the current team', function () {
    // Lowest rank first, so the database's natural order is the opposite of the expected one.
    foreach (array_reverse(SchoolRole::cases()) as $role) {
        Role::create(['name' => $role->value, 'guard_name' => 'web', 'school_id' => null]);
    }

    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $user = User::factory()->create();

    setPermissionsTeamId($schoolA->id);
    $user->unsetRelation('roles');
    $user->assignRole(SchoolRole::Teacher, SchoolRole::Owner, SchoolRole::Parent);

    setPermissionsTeamId($schoolB->id);
    $user->unsetRelation('roles');
    $user->assignRole(SchoolRole::Accountant);
    $user->unsetRelation('roles');

    expect($user->rolesForSchool($schoolA->id))->toBe([SchoolRole::Owner, SchoolRole::Teacher, SchoolRole::Parent])
        ->and($user->rolesForSchool($schoolB->id))->toBe([SchoolRole::Accountant])
        ->and($user->rolesForSchool(School::factory()->create()->id))->toBe([])
        ->and(getPermissionsTeamId())->toBe($schoolB->id);
});

test('removing a role in School A leaves School B untouched', function () {
    $this->seed(RoleSeeder::class);

    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $user = User::factory()->create();

    // Assign roles in School A and School B
    setPermissionsTeamId($schoolA->id);
    $user->unsetRelation('roles');
    $user->assignRole(SchoolRole::Teacher);

    setPermissionsTeamId($schoolB->id);
    $user->unsetRelation('roles');
    $user->assignRole(SchoolRole::Parent);

    // Remove role in School A
    setPermissionsTeamId($schoolA->id);
    $user->unsetRelation('roles');
    $user->removeRole(SchoolRole::Teacher);
    $user->unsetRelation('roles');

    expect($user->hasRole(SchoolRole::Teacher))->toBeFalse();

    // Verify School B is unaffected
    setPermissionsTeamId($schoolB->id);
    $user->unsetRelation('roles');
    expect($user->hasRole(SchoolRole::Parent))->toBeTrue();
});

test('running the roles seeder multiple times is idempotent and still gives exactly six roles', function () {
    $this->seed(RoleSeeder::class);
    expect(Role::count())->toBe(6);

    $this->seed(RoleSeeder::class);
    expect(Role::count())->toBe(6)
        ->and(Role::whereNull('school_id')->count())->toBe(6);
});

test('deleting a user removes their role assignments in every school', function () {
    $this->seed(RoleSeeder::class);

    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $user = User::factory()->create();

    // Assign roles in School A and School B
    setPermissionsTeamId($schoolA->id);
    $user->unsetRelation('roles');
    $user->assignRole(SchoolRole::Teacher);

    setPermissionsTeamId($schoolB->id);
    $user->unsetRelation('roles');
    $user->assignRole(SchoolRole::Parent);

    expect(DB::table('model_has_roles')->where('model_id', $user->id)->count())->toBe(2);

    $user->delete();

    expect(DB::table('model_has_roles')->where('model_id', $user->id)->count())->toBe(0);
});

test('permission seeder creates all setup permissions idempotently', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(PermissionSeeder::class);

    expect(Role::count())->toBe(6)
        ->and(Permission::count())->toBe(28)
        ->and(Permission::pluck('name')->sort()->values()->all())->toBe([
            'academic_years.manage',
            'academic_years.reopen',
            'academic_years.view',
            'academics.view',
            'attendance.manage',
            'attendance.mark',
            'attendance.view',
            'classes.manage',
            'classes.view',
            'exams.enter_marks',
            'exams.manage',
            'exams.view',
            'fees.cancel',
            'fees.charges',
            'fees.collect',
            'fees.manage',
            'fees.refund',
            'fees.view',
            'sections.manage',
            'sections.view',
            'staff.manage',
            'staff.view',
            'students.correct_identity',
            'students.manage',
            'students.view',
            'students.view_sensitive',
            'subjects.manage',
            'subjects.view',
        ]);
});

test('permission seeder assigns the expected permissions to each school role', function (
    SchoolRole $role,
    array $allowedPermissions,
    array $deniedPermissions,
) {
    $this->seed(PermissionSeeder::class);

    $school = School::factory()->create();
    $user = User::factory()->create();

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles');
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');

    foreach ($allowedPermissions as $permission) {
        expect($user->hasPermissionTo($permission->value))->toBeTrue();
    }

    foreach ($deniedPermissions as $permission) {
        expect($user->hasPermissionTo($permission->value))->toBeFalse();
    }
})->with([
    'Owner' => [
        SchoolRole::Owner,
        [
            SchoolPermission::AcademicsView,
            SchoolPermission::AcademicYearsView,
            SchoolPermission::AcademicYearsManage,
            SchoolPermission::AcademicYearsReopen,
            SchoolPermission::ClassesView,
            SchoolPermission::ClassesManage,
            SchoolPermission::SectionsView,
            SchoolPermission::SectionsManage,
            SchoolPermission::SubjectsView,
            SchoolPermission::SubjectsManage,
            SchoolPermission::StaffView,
            SchoolPermission::StaffManage,
            SchoolPermission::StudentsView,
            SchoolPermission::StudentsManage,
            SchoolPermission::StudentsViewSensitive,
            SchoolPermission::StudentsCorrectIdentity,
            SchoolPermission::AttendanceView,
            SchoolPermission::AttendanceMark,
            SchoolPermission::AttendanceManage,
            SchoolPermission::FeesView,
            SchoolPermission::FeesCollect,
            SchoolPermission::FeesManage,
            SchoolPermission::FeesCancel,
            SchoolPermission::FeesCharges,
            SchoolPermission::FeesRefund,
            SchoolPermission::ExamsView,
            SchoolPermission::ExamsManage,
            SchoolPermission::ExamsEnterMarks,
        ],
        [],
    ],
    'Admin' => [
        SchoolRole::Admin,
        [
            SchoolPermission::AcademicsView,
            SchoolPermission::AcademicYearsView,
            SchoolPermission::AcademicYearsManage,
            SchoolPermission::ClassesView,
            SchoolPermission::ClassesManage,
            SchoolPermission::SectionsView,
            SchoolPermission::SectionsManage,
            SchoolPermission::SubjectsView,
            SchoolPermission::SubjectsManage,
            SchoolPermission::StaffView,
            SchoolPermission::StaffManage,
            SchoolPermission::StudentsView,
            SchoolPermission::StudentsManage,
            SchoolPermission::StudentsViewSensitive,
            SchoolPermission::StudentsCorrectIdentity,
            SchoolPermission::AttendanceView,
            SchoolPermission::AttendanceMark,
            SchoolPermission::AttendanceManage,
            SchoolPermission::FeesView,
            SchoolPermission::FeesCollect,
            SchoolPermission::FeesManage,
            SchoolPermission::FeesCancel,
            SchoolPermission::FeesCharges,
            SchoolPermission::FeesRefund,
            SchoolPermission::ExamsView,
            SchoolPermission::ExamsManage,
            SchoolPermission::ExamsEnterMarks,
        ],
        [
            SchoolPermission::AcademicYearsReopen,
        ],
    ],
    'Accountant' => [
        SchoolRole::Accountant,
        [
            SchoolPermission::AcademicsView,
            SchoolPermission::AcademicYearsView,
            SchoolPermission::ClassesView,
            SchoolPermission::SectionsView,
            SchoolPermission::SubjectsView,
            SchoolPermission::StudentsView,
            SchoolPermission::FeesView,
            SchoolPermission::FeesCollect,
            SchoolPermission::FeesCharges,
        ],
        [
            SchoolPermission::AcademicYearsManage,
            SchoolPermission::ClassesManage,
            SchoolPermission::SectionsManage,
            SchoolPermission::SubjectsManage,
            SchoolPermission::StaffView,
            SchoolPermission::StaffManage,
            SchoolPermission::StudentsManage,
            SchoolPermission::StudentsViewSensitive,
            SchoolPermission::StudentsCorrectIdentity,
            SchoolPermission::AttendanceView,
            SchoolPermission::AttendanceMark,
            SchoolPermission::AttendanceManage,
            SchoolPermission::FeesManage,
            SchoolPermission::FeesCancel,
            SchoolPermission::FeesRefund,
            SchoolPermission::ExamsView,
            SchoolPermission::ExamsManage,
            SchoolPermission::ExamsEnterMarks,
            SchoolPermission::AcademicYearsReopen,
        ],
    ],
    'Teacher' => [
        SchoolRole::Teacher,
        [
            SchoolPermission::AcademicsView,
            SchoolPermission::AcademicYearsView,
            SchoolPermission::ClassesView,
            SchoolPermission::SectionsView,
            SchoolPermission::SubjectsView,
            SchoolPermission::StudentsView,
            SchoolPermission::AttendanceView,
            SchoolPermission::AttendanceMark,
            SchoolPermission::ExamsEnterMarks,
        ],
        [
            SchoolPermission::AcademicYearsManage,
            SchoolPermission::ClassesManage,
            SchoolPermission::SectionsManage,
            SchoolPermission::SubjectsManage,
            SchoolPermission::StaffView,
            SchoolPermission::StaffManage,
            SchoolPermission::StudentsManage,
            SchoolPermission::StudentsViewSensitive,
            SchoolPermission::StudentsCorrectIdentity,
            SchoolPermission::AttendanceManage,
            SchoolPermission::FeesView,
            SchoolPermission::FeesCollect,
            SchoolPermission::FeesManage,
            SchoolPermission::FeesCancel,
            SchoolPermission::ExamsView,
            SchoolPermission::ExamsManage,
            SchoolPermission::AcademicYearsReopen,
        ],
    ],
    'Parent' => [
        SchoolRole::Parent,
        [],
        [
            SchoolPermission::AcademicsView,
            SchoolPermission::AcademicYearsView,
            SchoolPermission::AcademicYearsManage,
            SchoolPermission::ClassesView,
            SchoolPermission::ClassesManage,
            SchoolPermission::SectionsView,
            SchoolPermission::SectionsManage,
            SchoolPermission::SubjectsView,
            SchoolPermission::SubjectsManage,
            SchoolPermission::StaffView,
            SchoolPermission::StaffManage,
            SchoolPermission::StudentsView,
            SchoolPermission::StudentsManage,
            SchoolPermission::StudentsViewSensitive,
            SchoolPermission::StudentsCorrectIdentity,
            SchoolPermission::AttendanceView,
            SchoolPermission::AttendanceMark,
            SchoolPermission::AttendanceManage,
            SchoolPermission::FeesView,
            SchoolPermission::FeesCollect,
            SchoolPermission::FeesManage,
            SchoolPermission::FeesCancel,
            SchoolPermission::ExamsView,
            SchoolPermission::ExamsManage,
            SchoolPermission::ExamsEnterMarks,
            SchoolPermission::AcademicYearsReopen,
        ],
    ],
    'Student' => [
        SchoolRole::Student,
        [],
        [
            SchoolPermission::AcademicsView,
            SchoolPermission::AcademicYearsView,
            SchoolPermission::AcademicYearsManage,
            SchoolPermission::ClassesView,
            SchoolPermission::ClassesManage,
            SchoolPermission::SectionsView,
            SchoolPermission::SectionsManage,
            SchoolPermission::SubjectsView,
            SchoolPermission::SubjectsManage,
            SchoolPermission::StaffView,
            SchoolPermission::StaffManage,
            SchoolPermission::StudentsView,
            SchoolPermission::StudentsManage,
            SchoolPermission::StudentsViewSensitive,
            SchoolPermission::StudentsCorrectIdentity,
            SchoolPermission::AttendanceView,
            SchoolPermission::AttendanceMark,
            SchoolPermission::AttendanceManage,
            SchoolPermission::FeesView,
            SchoolPermission::FeesCollect,
            SchoolPermission::FeesManage,
            SchoolPermission::FeesCancel,
            SchoolPermission::ExamsView,
            SchoolPermission::ExamsManage,
            SchoolPermission::ExamsEnterMarks,
            SchoolPermission::AcademicYearsReopen,
        ],
    ],
]);

test('policies enforce current school, matching team ID, permissions, and record school boundary', function () {
    $this->seed(PermissionSeeder::class);

    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $owner = User::factory()->create();
    $teacher = User::factory()->create();

    setPermissionsTeamId($schoolA->id);
    $owner->assignRole(SchoolRole::Owner->value);
    $teacher->assignRole(SchoolRole::Teacher->value);

    setPermissionsTeamId($schoolB->id);
    $owner->unsetRelation('roles');
    $owner->assignRole(SchoolRole::Parent->value);

    CurrentSchool::set($schoolA);
    $yearA = AcademicYear::factory()->for($schoolA)->create();
    $classA = SchoolClass::factory()->for($schoolA)->create();
    $sectionA = Section::factory()->for($schoolA)->for($yearA)->for($classA)->create();
    $subjectA = Subject::factory()->for($schoolA)->create();

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->create();
    $classB = SchoolClass::factory()->for($schoolB)->create();
    $sectionB = Section::factory()->for($schoolB)->for($yearB)->for($classB)->create();
    $subjectB = Subject::factory()->for($schoolB)->create();

    // Fails closed without CurrentSchool or mismatched team ID
    CurrentSchool::forget();
    setPermissionsTeamId($schoolA->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');
    expect($owner->can('viewAny', AcademicYear::class))->toBeFalse()
        ->and($owner->can('viewAny', SchoolClass::class))->toBeFalse()
        ->and($owner->can('viewAny', Section::class))->toBeFalse()
        ->and($owner->can('viewAny', Subject::class))->toBeFalse();

    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolB->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');
    expect($owner->can('viewAny', AcademicYear::class))->toBeFalse()
        ->and($owner->can('create', SchoolClass::class))->toBeFalse()
        ->and($owner->can('create', Section::class))->toBeFalse()
        ->and($owner->can('create', Subject::class))->toBeFalse();

    // Valid School A context
    setPermissionsTeamId($schoolA->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');
    $teacher->unsetRelation('roles')->unsetRelation('permissions');

    expect($owner->can('viewAny', AcademicYear::class))->toBeTrue()
        ->and($owner->can('create', AcademicYear::class))->toBeTrue()
        ->and($owner->can('update', $yearA))->toBeTrue()
        ->and($owner->can('makeCurrent', $yearA))->toBeTrue()
        ->and($owner->can('update', $yearB))->toBeFalse()
        ->and($owner->can('viewAny', SchoolClass::class))->toBeTrue()
        ->and($owner->can('create', SchoolClass::class))->toBeTrue()
        ->and($owner->can('update', $classA))->toBeTrue()
        ->and($owner->can('delete', $classA))->toBeFalse()
        ->and($owner->can('update', $classB))->toBeFalse()
        ->and($owner->can('viewAny', Section::class))->toBeTrue()
        ->and($owner->can('create', Section::class))->toBeTrue()
        ->and($owner->can('update', $sectionA))->toBeTrue()
        ->and($owner->can('delete', $sectionA))->toBeTrue()
        ->and($owner->can('update', $sectionB))->toBeFalse()
        ->and($owner->can('delete', $sectionB))->toBeFalse()
        ->and($owner->can('viewAny', Subject::class))->toBeTrue()
        ->and($owner->can('create', Subject::class))->toBeTrue()
        ->and($owner->can('update', $subjectA))->toBeTrue()
        ->and($owner->can('delete', $subjectA))->toBeFalse()
        ->and($owner->can('update', $subjectB))->toBeFalse()
        ->and($teacher->can('viewAny', AcademicYear::class))->toBeTrue()
        ->and($teacher->can('create', AcademicYear::class))->toBeFalse()
        ->and($teacher->can('update', $yearA))->toBeFalse()
        ->and($teacher->can('viewAny', SchoolClass::class))->toBeTrue()
        ->and($teacher->can('create', SchoolClass::class))->toBeFalse()
        ->and($teacher->can('update', $classA))->toBeFalse()
        ->and($teacher->can('viewAny', Section::class))->toBeTrue()
        ->and($teacher->can('create', Section::class))->toBeFalse()
        ->and($teacher->can('update', $sectionA))->toBeFalse()
        ->and($teacher->can('delete', $sectionA))->toBeFalse()
        ->and($teacher->can('viewAny', Subject::class))->toBeTrue()
        ->and($teacher->can('create', Subject::class))->toBeFalse()
        ->and($teacher->can('update', $subjectA))->toBeFalse();
});

test('SchoolRole hierarchy helpers define staff roles, ranks, and assignable permissions cleanly', function () {
    expect(SchoolRole::staffCases())->toBe([
        SchoolRole::Owner,
        SchoolRole::Admin,
        SchoolRole::Accountant,
        SchoolRole::Teacher,
    ]);

    expect(SchoolRole::Owner->isStaff())->toBeTrue()
        ->and(SchoolRole::Admin->isStaff())->toBeTrue()
        ->and(SchoolRole::Accountant->isStaff())->toBeTrue()
        ->and(SchoolRole::Teacher->isStaff())->toBeTrue()
        ->and(SchoolRole::Parent->isStaff())->toBeFalse()
        ->and(SchoolRole::Student->isStaff())->toBeFalse();

    expect(SchoolRole::Owner->rank())->toBeGreaterThan(SchoolRole::Admin->rank())
        ->and(SchoolRole::Admin->rank())->toBeGreaterThan(SchoolRole::Accountant->rank())
        ->and(SchoolRole::Accountant->rank())->toBeGreaterThan(SchoolRole::Teacher->rank())
        ->and(SchoolRole::Teacher->rank())->toBeGreaterThan(SchoolRole::Parent->rank())
        ->and(SchoolRole::Parent->rank())->toBeGreaterThan(SchoolRole::Student->rank());

    expect(SchoolRole::assignableBy(SchoolRole::Owner))->toBe([
        SchoolRole::Admin,
        SchoolRole::Accountant,
        SchoolRole::Teacher,
    ])->and(SchoolRole::assignableBy(SchoolRole::Admin))->toBe([
        SchoolRole::Accountant,
        SchoolRole::Teacher,
    ])->and(SchoolRole::assignableBy(SchoolRole::Accountant))->toBe([])
        ->and(SchoolRole::assignableBy(SchoolRole::Teacher))->toBe([])
        ->and(SchoolRole::assignableBy(SchoolRole::Parent))->toBe([])
        ->and(SchoolRole::assignableBy(SchoolRole::Student))->toBe([]);

    expect(SchoolRole::Owner->canManage(SchoolRole::Owner))->toBeFalse()
        ->and(SchoolRole::Owner->canManage(SchoolRole::Admin))->toBeTrue()
        ->and(SchoolRole::Admin->canManage(SchoolRole::Admin))->toBeFalse()
        ->and(SchoolRole::Admin->canManage(SchoolRole::Owner))->toBeFalse()
        ->and(SchoolRole::Admin->canManage(SchoolRole::Accountant))->toBeTrue()
        ->and(SchoolRole::Admin->canManage(SchoolRole::Teacher))->toBeTrue();
});

test('MembershipPolicy and InvitationPolicy enforce hierarchy, self-protection, and school boundaries', function () {
    $this->seed(PermissionSeeder::class);

    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    $owner = User::factory()->create();
    $adminA = User::factory()->create();
    $otherAdminA = User::factory()->create();
    $teacherA = User::factory()->create();
    $parentA = User::factory()->create();
    $teacherB = User::factory()->create();

    $ownerMembership = Membership::factory()->for($schoolA)->for($owner)->create();
    $adminMembership = Membership::factory()->for($schoolA)->for($adminA)->create();
    $otherAdminMembership = Membership::factory()->for($schoolA)->for($otherAdminA)->create();
    $teacherMembership = Membership::factory()->for($schoolA)->for($teacherA)->create();
    $parentMembership = Membership::factory()->for($schoolA)->for($parentA)->create();
    $foreignMembership = Membership::factory()->for($schoolB)->for($teacherB)->create();

    StaffProfile::factory()->for($schoolA)->for($ownerMembership)->create();
    StaffProfile::factory()->for($schoolA)->for($adminMembership)->create();
    StaffProfile::factory()->for($schoolA)->for($otherAdminMembership)->create();
    StaffProfile::factory()->for($schoolA)->for($teacherMembership)->create();
    StaffProfile::factory()->for($schoolB)->for($foreignMembership)->create();

    setPermissionsTeamId($schoolA->id);
    $owner->assignRole(SchoolRole::Owner->value);
    $adminA->assignRole(SchoolRole::Admin->value);
    $otherAdminA->assignRole(SchoolRole::Admin->value);
    $teacherA->assignRole(SchoolRole::Teacher->value);
    $parentA->assignRole(SchoolRole::Parent->value);

    setPermissionsTeamId($schoolB->id);
    $teacherB->assignRole(SchoolRole::Teacher->value);

    CurrentSchool::set($schoolB);
    $foreignInvitation = Invitation::factory()->for($schoolB)->pending()->create(['role' => SchoolRole::Teacher]);

    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');
    $adminA->unsetRelation('roles')->unsetRelation('permissions');
    $teacherA->unsetRelation('roles')->unsetRelation('permissions');

    $adminInvitation = Invitation::factory()->for($schoolA)->pending()->create(['role' => SchoolRole::Admin]);
    $teacherInvitation = Invitation::factory()->for($schoolA)->pending()->create(['role' => SchoolRole::Teacher]);
    $acceptedInvitation = Invitation::factory()->for($schoolA)->accepted()->create(['role' => SchoolRole::Teacher]);

    // Owner hierarchy + self check
    expect($owner->can('viewAny', Membership::class))->toBeTrue()
        ->and($owner->can('manageAny', Membership::class))->toBeTrue()
        ->and($owner->can('update', $ownerMembership))->toBeFalse()
        ->and($owner->can('update', $adminMembership))->toBeTrue()
        ->and($owner->can('update', $teacherMembership))->toBeTrue()
        ->and($owner->can('update', $parentMembership))->toBeFalse()
        ->and($owner->can('update', $foreignMembership))->toBeFalse()
        ->and($owner->can('resend', $adminInvitation))->toBeTrue()
        ->and($owner->can('revoke', $adminInvitation))->toBeTrue()
        ->and($owner->can('resend', $acceptedInvitation))->toBeFalse()
        ->and($owner->can('revoke', $acceptedInvitation))->toBeFalse()
        ->and($owner->can('resend', $foreignInvitation))->toBeFalse();

    // Admin hierarchy + self check
    expect($adminA->can('viewAny', Membership::class))->toBeTrue()
        ->and($adminA->can('manageAny', Membership::class))->toBeTrue()
        ->and($adminA->can('manageAny', Invitation::class))->toBeTrue()
        ->and($adminA->can('update', $ownerMembership))->toBeFalse()
        ->and($adminA->can('update', $adminMembership))->toBeFalse()
        ->and($adminA->can('update', $otherAdminMembership))->toBeFalse()
        ->and($adminA->can('update', $teacherMembership))->toBeTrue()
        ->and($adminA->can('resend', $adminInvitation))->toBeFalse()
        ->and($adminA->can('revoke', $adminInvitation))->toBeFalse()
        ->and($adminA->can('resend', $teacherInvitation))->toBeTrue()
        ->and($adminA->can('revoke', $teacherInvitation))->toBeTrue();

    // Teacher has no staff view or management rights
    expect($teacherA->can('viewAny', Membership::class))->toBeFalse()
        ->and($teacherA->can('view', $teacherMembership))->toBeFalse()
        ->and($teacherA->can('manageAny', Membership::class))->toBeFalse()
        ->and($teacherA->can('update', $teacherMembership))->toBeFalse()
        ->and($teacherA->can('manageAny', Invitation::class))->toBeFalse()
        ->and($teacherA->can('resend', $teacherInvitation))->toBeFalse();
});

test('disabling Spatie Gate hook prevents policy-ability-named permissions from bypassing school policies', function () {
    $this->seed(PermissionSeeder::class);

    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $ownerA = User::factory()->create();

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->create();

    CurrentSchool::set($schoolA);
    $yearA = AcademicYear::factory()->for($schoolA)->create();

    Permission::firstOrCreate([
        'name' => 'update',
        'guard_name' => 'web',
    ]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    setPermissionsTeamId($schoolA->id);
    $ownerA->assignRole(SchoolRole::Owner->value);
    $ownerA->givePermissionTo('update');
    $ownerA->unsetRelation('roles')->unsetRelation('permissions');

    expect(config('permission.register_permission_check_method'))->toBeFalse()
        ->and($ownerA->hasPermissionTo('update'))->toBeTrue()
        ->and($ownerA->can('update', $yearA))->toBeTrue()
        ->and($ownerA->can('update', $yearB))->toBeFalse();
});
