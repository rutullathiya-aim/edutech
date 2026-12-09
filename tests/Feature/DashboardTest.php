<?php

use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Models\AcademicYear;
use App\Models\ClassSubject;
use App\Models\Enrollment;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Create a user with an active membership and the given school role inside the school.
 */
function setupUserForDashboard(School $school, ?SchoolRole $role = null, ?User $existingUser = null): User
{
    test()->seed(PermissionSeeder::class);

    $user = $existingUser ?? User::factory()->create();

    Membership::factory()->active()->for($user)->for($school)->create([
        'status' => MembershipStatus::Active,
    ]);

    if ($role !== null) {
        setPermissionsTeamId($school->id);
        $user->unsetRelation('roles')->unsetRelation('permissions');
        $user->assignRole($role->value);
        $user->unsetRelation('roles')->unsetRelation('permissions');
        setPermissionsTeamId(null);
    }

    return $user;
}

it('redirects guests to the login page', function () {
    $school = School::factory()->create();

    $this->get(route('dashboard', ['school' => $school->id]))
        ->assertRedirect(route('login'));
});

it('allows authenticated active members to visit the dashboard', function () {
    $school = School::factory()->active()->create([
        'name' => 'Sunrise Public School',
    ]);
    $user = setupUserForDashboard($school);

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('Sunrise Public School')
        ->assertSee('Welcome to Sunrise Public School');
});

it('displays school header title, timezone date, and current academic year or warning without breadcrumbs', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 20:00:00', 'UTC'));

    try {
        $school = School::factory()->active()->create([
            'name' => 'Navodaya Vidyalaya',
        ]);
        $owner = setupUserForDashboard($school, SchoolRole::Owner);

        $this->actingAs($owner)
            ->get(route('dashboard', ['school' => $school->id]))
            ->assertOk()
            ->assertSee('data-test="school-header"', false)
            ->assertDontSee('aria-label="Breadcrumb"', false)
            ->assertSee('Dashboard')
            ->assertSee('<h1', false)
            ->assertSee('text-violet-600', false)
            ->assertSee('Mon, 7 Dec 2026')
            ->assertSee('No current academic year')
            ->assertDontSee('data-test="current-year-badge"', false);

        CurrentSchool::set($school);
        AcademicYear::factory()->for($school)->create([
            'name' => '2026-27',
            'starts_on' => '2026-04-01',
            'ends_on' => '2027-03-31',
            'is_current' => true,
        ]);
        CurrentSchool::forget();

        $this->actingAs($owner)
            ->get(route('dashboard', ['school' => $school->id]))
            ->assertOk()
            ->assertSee('Current year: 2026-27')
            ->assertDontSee('data-test="no-current-year-warning"', false);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('shows the trial banner only to Owner and Admin on trial schools', function () {
    $trialSchool = School::factory()->create([
        'trial_ends_at' => now('Asia/Kolkata')->addDays(14)->endOfDay()->startOfSecond()->utc(),
    ]);

    $owner = setupUserForDashboard($trialSchool, SchoolRole::Owner);
    $admin = setupUserForDashboard($trialSchool, SchoolRole::Admin);
    $teacher = setupUserForDashboard($trialSchool, SchoolRole::Teacher);
    $accountant = setupUserForDashboard($trialSchool, SchoolRole::Accountant);
    $parent = setupUserForDashboard($trialSchool, SchoolRole::Parent);
    $student = setupUserForDashboard($trialSchool, SchoolRole::Student);

    foreach ([$owner, $admin] as $manager) {
        $this->actingAs($manager)
            ->get(route('dashboard', ['school' => $trialSchool->id]))
            ->assertOk()
            ->assertSee('data-test="trial-banner"', false)
            ->assertSee('Your trial ends in 14 days');
    }

    foreach ([$teacher, $accountant, $parent, $student] as $nonManager) {
        $this->actingAs($nonManager)
            ->get(route('dashboard', ['school' => $trialSchool->id]))
            ->assertOk()
            ->assertDontSee('data-test="trial-banner"', false)
            ->assertDontSee('Your trial ends in');
    }

    $activeSchool = School::factory()->active()->create([
        'trial_ends_at' => now()->addDays(14),
    ]);
    $activeOwner = setupUserForDashboard($activeSchool, SchoolRole::Owner);

    $this->actingAs($activeOwner)
        ->get(route('dashboard', ['school' => $activeSchool->id]))
        ->assertOk()
        ->assertDontSee('data-test="trial-banner"', false)
        ->assertDontSee('Your trial ends in');
});

it('scopes quick counts and welcome card by role', function () {
    $school = School::factory()->active()->create([
        'name' => 'St. Xavier School',
    ]);

    $teacher = setupUserForDashboard($school, SchoolRole::Teacher);
    $accountant = setupUserForDashboard($school, SchoolRole::Accountant);
    $parent = setupUserForDashboard($school, SchoolRole::Parent);
    $student = setupUserForDashboard($school, SchoolRole::Student);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->create(['is_current' => true]);
    $schoolClass = SchoolClass::factory()->for($school)->create();
    SchoolClass::factory()->inactive()->for($school)->create();
    Section::factory()->for($school)->for($year, 'academicYear')->for($schoolClass)->create(['name' => 'A']);
    Section::factory()->for($school)->for($year, 'academicYear')->for($schoolClass)->create(['name' => 'B']);
    Subject::factory()->for($school)->create();
    Subject::factory()->for($school)->create();
    Subject::factory()->for($school)->create();
    Subject::factory()->archived()->for($school)->create();
    CurrentSchool::forget();

    foreach ([$teacher, $accountant] as $staffMember) {
        $this->actingAs($staffMember)
            ->get(route('dashboard', ['school' => $school->id]))
            ->assertOk()
            ->assertSee('St. Xavier School')
            ->assertSee('data-test="setup-stats"', false)
            ->assertSeeInOrder(['Active classes', '1', 'Current-year sections', '2', 'Active subjects', '3'])
            ->assertDontSee('data-test="welcome-card"', false);
    }

    foreach ([$parent, $student] as $portalUser) {
        $this->actingAs($portalUser)
            ->get(route('dashboard', ['school' => $school->id]))
            ->assertOk()
            ->assertSee('St. Xavier School')
            ->assertSee('data-test="welcome-card"', false)
            ->assertSee('Welcome to St. Xavier School')
            ->assertDontSee('data-test="setup-stats"', false);
    }
});

it('isolates counts per school', function () {
    $schoolA = School::factory()->active()->create(['name' => 'School A']);
    $schoolB = School::factory()->active()->create(['name' => 'School B']);

    $owner = setupUserForDashboard($schoolA, SchoolRole::Owner);
    setupUserForDashboard($schoolB, SchoolRole::Owner, $owner);

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->create([
        'name' => '2026-27',
        'is_current' => true,
    ]);
    $classB = SchoolClass::factory()->for($schoolB)->create();
    $classB2 = SchoolClass::factory()->for($schoolB)->create();
    $sectionA = Section::factory()->for($schoolB)->for($yearB, 'academicYear')->for($classB)->create(['name' => 'A']);
    Section::factory()->for($schoolB)->for($yearB, 'academicYear')->for($classB2)->create(['name' => 'B']);
    Subject::factory()->for($schoolB)->create();
    $studentB = Student::factory()->for($schoolB)->create();
    Enrollment::factory()->for($schoolB)->for($studentB)->forSection($sectionA)->create();
    CurrentSchool::forget();

    $this->actingAs($owner)
        ->get(route('dashboard', ['school' => $schoolA->id]))
        ->assertOk()
        ->assertSee('School A')
        ->assertSee('No current academic year')
        ->assertSeeInOrder(['Active classes', '0', 'Current-year sections', '0', 'Active subjects', '0', 'Active students', '0']);

    $this->actingAs($owner)
        ->get(route('dashboard', ['school' => $schoolB->id]))
        ->assertOk()
        ->assertSee('School B')
        ->assertSee('Current year: 2026-27')
        ->assertSeeInOrder(['Active classes', '2', 'Current-year sections', '2', 'Active subjects', '1', 'Active students', '1']);
});

it('executes a constant number of database queries regardless of class count', function () {
    $smallSchool = School::factory()->active()->create();
    $largeSchool = School::factory()->active()->create();

    $smallOwner = setupUserForDashboard($smallSchool, SchoolRole::Owner);
    $largeOwner = setupUserForDashboard($largeSchool, SchoolRole::Owner);

    CurrentSchool::set($smallSchool);
    $smallYear = AcademicYear::factory()->for($smallSchool)->create(['is_current' => true]);
    $smallClass = SchoolClass::factory()->for($smallSchool)->create();
    Section::factory()->for($smallSchool)->for($smallYear, 'academicYear')->for($smallClass)->create(['name' => 'A']);
    $smallSubject = Subject::factory()->for($smallSchool)->create();
    ClassSubject::factory()->for($smallSchool)->for($smallClass)->for($smallSubject)->create();
    CurrentSchool::forget();

    CurrentSchool::set($largeSchool);
    $largeYear = AcademicYear::factory()->for($largeSchool)->create(['is_current' => true]);
    $largeSubject = Subject::factory()->for($largeSchool)->create();
    for ($index = 1; $index <= 15; $index++) {
        $schoolClass = SchoolClass::factory()->for($largeSchool)->create(['sort_order' => $index]);
        Section::factory()->for($largeSchool)->for($largeYear, 'academicYear')->for($schoolClass)->create(['name' => 'A']);
        if ($index < 15) {
            ClassSubject::factory()->for($largeSchool)->for($schoolClass)->for($largeSubject)->create();
        }
    }
    CurrentSchool::forget();

    // Warm caches with an initial render so both measurements capture steady-state runtime queries.
    $this->actingAs($smallOwner)->get(route('dashboard', ['school' => $smallSchool->id]))->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($smallOwner)->get(route('dashboard', ['school' => $smallSchool->id]))->assertOk();
    $smallSchoolQueryCount = count(DB::getQueryLog());

    DB::flushQueryLog();
    $this->actingAs($largeOwner)->get(route('dashboard', ['school' => $largeSchool->id]))->assertOk();
    $largeSchoolQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeSchoolQueryCount)
        ->toBe($smallSchoolQueryCount)
        ->toBeLessThanOrEqual(15);
});

it('shows ends today when a trial ends later today in India time even across UTC midnight', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-26 14:00:00', 'Asia/Kolkata'));

    try {
        $sameDayTrialSchool = School::factory()->create([
            'trial_ends_at' => now('Asia/Kolkata')->addHours(3)->utc(),
        ]);
        $owner = setupUserForDashboard($sameDayTrialSchool, SchoolRole::Owner);

        $this->actingAs($owner)
            ->get(route('dashboard', ['school' => $sameDayTrialSchool->id]))
            ->assertOk()
            ->assertSee('data-test="trial-banner"', false)
            ->assertSee('Your trial ends today')
            ->assertDontSee('ends in 1 day');

        // 20:00 UTC on Nov 26 is 01:30 IST on Nov 27: still ends today in Asia/Kolkata.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-26 20:00:00', 'UTC'));

        $istCrossMidnightSchool = School::factory()->create([
            'trial_ends_at' => CarbonImmutable::parse('2026-11-27 23:59:59', 'Asia/Kolkata')->utc(),
        ]);
        $secondOwner = setupUserForDashboard($istCrossMidnightSchool, SchoolRole::Owner);

        $this->actingAs($secondOwner)
            ->get(route('dashboard', ['school' => $istCrossMidnightSchool->id]))
            ->assertOk()
            ->assertSee('Your trial ends today')
            ->assertDontSee('ends in 1 day');
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('queries the current academic year at most once when a school has no current year', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserForDashboard($school, SchoolRole::Owner);

    $this->actingAs($owner)->get(route('dashboard', ['school' => $school->id]))->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($owner)->get(route('dashboard', ['school' => $school->id]))->assertOk();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $academicYearQueries = array_filter(
        $queries,
        static fn (array $entry): bool => str_contains($entry['query'], 'academic_years'),
    );

    expect($academicYearQueries)->toHaveCount(1);
});

it('renders a clean landing page and sidebar without starter-kit links', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertSee(config('app.name'))
        ->assertSee('Log in')
        ->assertSee(route('login'), false)
        ->assertSee('Register your school')
        ->assertSee(route('schools.register'), false)
        ->assertDontSee('livewire-starter-kit')
        ->assertDontSee('starter-kits')
        ->assertDontSee('https://laravel.com/docs', false)
        ->assertDontSee('https://laracasts.com', false)
        ->assertDontSee('Documentation')
        ->assertDontSee('Repository');

    $school = School::factory()->active()->create();
    $owner = setupUserForDashboard($school, SchoolRole::Owner);

    $this->actingAs($owner)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertDontSee(' data-flux-sidebar-group', false)
        ->assertSee('data-test="sidebar-staff"', false)
        ->assertSee('data-test="sidebar-students"', false)
        ->assertSee(route('staff.index', ['school' => $school->id]), false)
        ->assertSee(route('students.index', ['school' => $school->id]), false)
        ->assertDontSee('livewire-starter-kit')
        ->assertDontSee('starter-kits')
        ->assertDontSee('Repository')
        ->assertDontSee('Documentation');

    foreach ([SchoolRole::Teacher, SchoolRole::Accountant] as $staffViewer) {
        $viewer = setupUserForDashboard($school, $staffViewer);

        $this->actingAs($viewer)
            ->get(route('dashboard', ['school' => $school->id]))
            ->assertOk()
            ->assertDontSee('data-test="sidebar-staff"', false)
            ->assertSee('data-test="sidebar-students"', false)
            ->assertSee(route('students.index', ['school' => $school->id]), false);
    }

    foreach ([SchoolRole::Parent, SchoolRole::Student] as $portalViewer) {
        $viewer = setupUserForDashboard($school, $portalViewer);

        $this->actingAs($viewer)
            ->get(route('dashboard', ['school' => $school->id]))
            ->assertOk()
            ->assertDontSee('data-test="sidebar-staff"', false)
            ->assertDontSee('data-test="sidebar-students"', false)
            ->assertDontSee(route('staff.index', ['school' => $school->id]), false)
            ->assertDontSee(route('students.index', ['school' => $school->id]), false);
    }
});
