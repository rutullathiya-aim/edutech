<?php

use App\Enums\AttendanceStatus;
use App\Enums\FeeChargeKind;
use App\Enums\FeeHeadAppliesTo;
use App\Enums\SchoolClassStatus;
use App\Enums\SchoolRole;
use App\Enums\StudentStatus;
use App\Events\AttendanceTaken;
use App\Events\FeePaymentReceived;
use App\Models\Activity;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\ConcessionType;
use App\Models\Enrollment;
use App\Models\EnrollmentConcession;
use App\Models\EnrollmentOptionalHead;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeReceipt;
use App\Models\FeeStructureLine;
use App\Models\Guardian;
use App\Models\Holiday;
use App\Models\ReceiptSequence;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Event;
use Spatie\Activitylog\Support\ActivityLogStatus;
use Spatie\Permission\Models\Role;

it('refuses to run DemoSeeder in production and creates no users', function () {
    $originalEnv = app()->environment();
    app()->detectEnvironment(fn (): string => 'production');

    try {
        expect(fn () => $this->artisan('db:seed', [
            '--class' => DemoSeeder::class,
            '--force' => true,
        ]))->toThrow(RuntimeException::class);

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('schools', 0);
    } finally {
        app()->detectEnvironment(fn (): string => $originalEnv);
    }
});

it('seeds only roles and creates no test user when DatabaseSeeder runs in production', function () {
    $originalEnv = app()->environment();
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('db:seed', [
            '--class' => DatabaseSeeder::class,
            '--force' => true,
        ])->assertSuccessful();

        expect(Role::count())->toBe(count(SchoolRole::cases()));
        $this->assertDatabaseCount('users', 0);
    } finally {
        app()->detectEnvironment(fn (): string => $originalEnv);
    }
});

it('seeds 60 realistic idempotent demo students into Sunrise Public School without audit noise', function () {
    CarbonImmutable::setTestNow('2026-11-30 10:00:00 Asia/Kolkata');
    Event::fake([AttendanceTaken::class, FeePaymentReceived::class]);

    try {
        $this->artisan('db:seed', [
            '--class' => DemoSeeder::class,
            '--force' => true,
        ])->assertSuccessful();

        Event::assertNotDispatched(AttendanceTaken::class);
        Event::assertNotDispatched(FeePaymentReceived::class);

        $sunrise = School::query()->where('name', 'Sunrise Public School')->firstOrFail();

        $firstStudentCount = Student::withoutGlobalScopes()->count();
        $firstGuardianCount = Guardian::withoutGlobalScopes()->count();
        $firstEnrollmentCount = Enrollment::withoutGlobalScopes()->count();
        $firstSectionCount = Section::withoutGlobalScopes()->count();
        $firstHolidayCount = Holiday::withoutGlobalScopes()->count();
        $firstSessionCount = AttendanceSession::withoutGlobalScopes()->count();
        $firstRecordCount = AttendanceRecord::withoutGlobalScopes()->count();
        $firstFeeHeadCount = FeeHead::withoutGlobalScopes()->count();
        $firstFeeInstallmentCount = FeeInstallment::withoutGlobalScopes()->count();
        $firstFeeStructureCount = FeeStructureLine::withoutGlobalScopes()->count();
        $firstConcessionCount = EnrollmentConcession::withoutGlobalScopes()->count();
        $firstOptionalHeadCount = EnrollmentOptionalHead::withoutGlobalScopes()->count();
        $firstFeeChargeCount = FeeCharge::withoutGlobalScopes()->count();
        $firstFeeReceiptCount = FeeReceipt::withoutGlobalScopes()->count();
        $firstActivityCount = Activity::query()->count();

        expect($firstStudentCount)->toBe(60)
            ->and($firstEnrollmentCount)->toBe(60)
            ->and($firstSectionCount)->toBe(20) // Class 1-10 sections A & B in 2026-27
            ->and($firstHolidayCount)->toBe(1)
            ->and($firstSessionCount)->toBe(599) // 20 sections x 30 working days minus 1 intentional past gap
            ->and($firstRecordCount)->toBeGreaterThan(0)
            ->and($firstFeeHeadCount)->toBe(6)
            ->and($firstFeeInstallmentCount)->toBe(4)
            ->and($firstFeeStructureCount)->toBe(SchoolClass::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('status', SchoolClassStatus::Active->value)->count() * 10)
            ->and(Student::withoutGlobalScopes()->where('school_id', $sunrise->id)->count())->toBe(60)
            ->and(Student::withoutGlobalScopes()->where('status', StudentStatus::Left)->count())->toBe(2)
            ->and(Enrollment::withoutGlobalScopes()->whereNull('roll_number')->count())->toBe(4)
            ->and(Student::withoutGlobalScopes()->whereNotNull('apaar_id')->count())->toBe(30)
            ->and(Student::withoutGlobalScopes()->whereNull('apaar_id')->count())->toBe(30)
            ->and(Guardian::withoutGlobalScopes()->whereHas('studentGuardians', static fn ($query) => $query->withoutGlobalScopes(), '>=', 2)->count())->toBe(4)
            ->and(app(ActivityLogStatus::class)->disabled())->toBeFalse()
            ->and(Activity::query()->whereIn('log_name', ['student', 'guardian', 'student_guardian', 'enrollment', 'holiday', 'attendance', 'fee_setup', 'fee_concession', 'fee_charge', 'fee_receipt'])->count())->toBe(0);

        // Verify Sunrise demo fee setup, concessions, transport opt-ins, Q1-Q2 ~70% collections, cancellations, and late fees.
        expect(FeeHead::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('code', 'ADM')->value('applies_to'))->toBe(FeeHeadAppliesTo::NewAdmissions)
            ->and((bool) FeeHead::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('code', 'TRANS')->value('is_optional'))->toBeTrue()
            ->and(EnrollmentOptionalHead::withoutGlobalScopes()->where('school_id', $sunrise->id)->count())->toBe(15)
            ->and(EnrollmentConcession::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('concession_type_id', ConcessionType::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('name', 'RTE 25% Quota (100% Tuition)')->value('id'))->count())->toBe(2)
            ->and(EnrollmentConcession::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('concession_type_id', ConcessionType::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('name', 'Sibling Discount (10%)')->value('id'))->count())->toBe(8)
            ->and(FeeReceipt::withoutGlobalScopes()->where('school_id', $sunrise->id)->whereNotNull('cancelled_at')->count())->toBe(2)
            ->and(FeeReceipt::withoutGlobalScopes()->where('school_id', $sunrise->id)->whereNull('cancelled_at')->distinct('payment_mode')->count('payment_mode'))->toBeGreaterThanOrEqual(4)
            ->and(FeeCharge::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('kind', FeeChargeKind::Manual)->count())->toBe(1)
            ->and(FeeCharge::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('kind', FeeChargeKind::LateFee)->count())->toBeGreaterThan(0);

        $q1Q2InstallmentIds = FeeInstallment::withoutGlobalScopes()
            ->where('school_id', $sunrise->id)
            ->whereIn('name', ['Q1 (Apr-Jun)', 'Q2 (Jul-Sep)'])
            ->pluck('id');
        $q1Q2Stats = FeeCharge::withoutGlobalScopes()
            ->where('school_id', $sunrise->id)
            ->whereIn('fee_installment_id', $q1Q2InstallmentIds)
            ->whereNull('cancelled_at')
            ->selectRaw('COALESCE(SUM(amount_paise - concession_paise), 0) as net_paise, COALESCE(SUM(paid_paise), 0) as paid_paise')
            ->first();
        $q1Q2Pct = ((int) $q1Q2Stats->paid_paise / max(1, (int) $q1Q2Stats->net_paise)) * 100;
        expect($q1Q2Pct)->toBeGreaterThan(55.0)->toBeLessThan(85.0);

        // Every seeded section has 2-4 students.
        $sectionCounts = Section::withoutGlobalScopes()
            ->withCount(['enrollments' => static fn ($query) => $query->withoutGlobalScopes()])
            ->get()
            ->pluck('enrollments_count');
        expect($sectionCounts->min())->toBeGreaterThanOrEqual(2)
            ->and($sectionCounts->max())->toBeLessThanOrEqual(4);

        // Senior students carry realistic earlier admission years while 2026-27 enrollments clamp to starts_on.
        $class10Student = Student::withoutGlobalScopes()->where('admission_no', 'SPS-2026-060')->firstOrFail();
        $class10Enrollment = Enrollment::withoutGlobalScopes()->where('student_id', $class10Student->id)->firstOrFail();
        expect($class10Student->admission_date->year)->toBe(2017)
            ->and($class10Enrollment->enrolled_on->toDateString())->toBe('2026-04-01');

        // Today stays unmarked for every section, 1 recent past working day has 1 unmarked section, and holidays/Sundays have no sessions.
        $todayStr = $sunrise->today()->toDateString();
        $holiday = Holiday::withoutGlobalScopes()->where('school_id', $sunrise->id)->firstOrFail();
        expect($holiday->name)->toBe('Diwali')
            ->and($holiday->date->toDateString())->toBe('2026-11-08')
            ->and(AttendanceSession::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('date', $todayStr)->count())->toBe(0)
            ->and(AttendanceSession::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('date', $holiday->date->toDateString())->count())->toBe(0);

        $sessions = AttendanceSession::withoutGlobalScopes()
            ->where('school_id', $sunrise->id)
            ->orderBy('date')
            ->get();

        foreach ($sessions as $session) {
            expect($sunrise->isWeeklyOff($session->date))->toBeFalse();
        }

        $mostRecentSessionDate = $sessions->last()->date->toDateString();
        $sectionsMarkedOnLatestPastDay = $sessions
            ->filter(static fn (AttendanceSession $session): bool => $session->date->toDateString() === $mostRecentSessionDate)
            ->count();
        expect($sectionsMarkedOnLatestPastDay)->toBe(19);

        // Showcase low-attendance student (SPS-2026-001) has ~70% attendance so the Below 75% badge renders cleanly.
        $lowStudent = Student::withoutGlobalScopes()->where('admission_no', 'SPS-2026-001')->firstOrFail();
        $lowEnrollment = Enrollment::withoutGlobalScopes()->where('student_id', $lowStudent->id)->firstOrFail();
        $lowRecords = AttendanceRecord::withoutGlobalScopes()->where('enrollment_id', $lowEnrollment->id)->get();
        $lowPct = AttendanceStatus::weightedPercentage(
            $lowRecords->where('status', AttendanceStatus::Present)->count(),
            $lowRecords->where('status', AttendanceStatus::Absent)->count(),
            $lowRecords->where('status', AttendanceStatus::Late)->count(),
            $lowRecords->where('status', AttendanceStatus::HalfDay)->count(),
            $lowRecords->where('status', AttendanceStatus::Leave)->count(),
        );
        expect($lowRecords->count())->toBe(30)
            ->and($lowPct)->toBe(70.0);

        // Spread across records includes all five statuses with roughly 90% Present.
        $statusCounts = AttendanceRecord::withoutGlobalScopes()
            ->where('school_id', $sunrise->id)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $presentShare = ($statusCounts->get(AttendanceStatus::Present->value, 0) / $firstRecordCount) * 100;
        expect($presentShare)->toBeGreaterThan(85.0)->toBeLessThan(95.0)
            ->and($statusCounts->get(AttendanceStatus::Absent->value, 0))->toBeGreaterThan(0)
            ->and($statusCounts->get(AttendanceStatus::Late->value, 0))->toBeGreaterThan(0)
            ->and($statusCounts->get(AttendanceStatus::HalfDay->value, 0))->toBeGreaterThan(0)
            ->and($statusCounts->get(AttendanceStatus::Leave->value, 0))->toBeGreaterThan(0);

        // The 2 Left students must never have attendance records after their left_on date.
        $leftEnrollments = Enrollment::withoutGlobalScopes()
            ->whereIn('student_id', Student::withoutGlobalScopes()->where('status', StudentStatus::Left)->pluck('id'))
            ->get();
        expect($leftEnrollments)->toHaveCount(2);

        foreach ($leftEnrollments as $leftEnrollment) {
            expect($leftEnrollment->left_on)->not->toBeNull()
                ->and(AttendanceRecord::withoutGlobalScopes()
                    ->where('enrollment_id', $leftEnrollment->id)
                    ->where('date', '>', $leftEnrollment->left_on->toDateString())
                    ->count())->toBe(0);
        }

        // Re-running DemoSeeder must not duplicate students, guardians, sections, enrollments, holidays, sessions, records, fee rows, or logs.
        $this->artisan('db:seed', [
            '--class' => DemoSeeder::class,
            '--force' => true,
        ])->assertSuccessful();

        Event::assertNotDispatched(AttendanceTaken::class);
        Event::assertNotDispatched(FeePaymentReceived::class);

        expect(Student::withoutGlobalScopes()->count())->toBe($firstStudentCount)
            ->and(Guardian::withoutGlobalScopes()->count())->toBe($firstGuardianCount)
            ->and(Enrollment::withoutGlobalScopes()->count())->toBe($firstEnrollmentCount)
            ->and(Section::withoutGlobalScopes()->count())->toBe($firstSectionCount)
            ->and(Holiday::withoutGlobalScopes()->count())->toBe($firstHolidayCount)
            ->and(AttendanceSession::withoutGlobalScopes()->count())->toBe($firstSessionCount)
            ->and(AttendanceRecord::withoutGlobalScopes()->count())->toBe($firstRecordCount)
            ->and(FeeHead::withoutGlobalScopes()->count())->toBe($firstFeeHeadCount)
            ->and(FeeInstallment::withoutGlobalScopes()->count())->toBe($firstFeeInstallmentCount)
            ->and(FeeStructureLine::withoutGlobalScopes()->count())->toBe($firstFeeStructureCount)
            ->and(EnrollmentConcession::withoutGlobalScopes()->count())->toBe($firstConcessionCount)
            ->and(EnrollmentOptionalHead::withoutGlobalScopes()->count())->toBe($firstOptionalHeadCount)
            ->and(FeeCharge::withoutGlobalScopes()->count())->toBe($firstFeeChargeCount)
            ->and(FeeReceipt::withoutGlobalScopes()->count())->toBe($firstFeeReceiptCount)
            ->and(ReceiptSequence::withoutGlobalScopes()->value('last_number'))->toBe($firstFeeReceiptCount)
            ->and(Activity::query()->count())->toBe($firstActivityCount);
    } finally {
        CarbonImmutable::setTestNow();
        CurrentSchool::forget();
        setPermissionsTeamId(null);
    }
});

it('excludes the 2 Left students from attendance after left_on even when seeded across the leaving date', function () {
    CarbonImmutable::setTestNow('2026-09-25 10:00:00 Asia/Kolkata');
    Event::fake([AttendanceTaken::class, FeePaymentReceived::class]);

    try {
        $this->artisan('db:seed', [
            '--class' => DemoSeeder::class,
            '--force' => true,
        ])->assertSuccessful();

        Event::assertNotDispatched(AttendanceTaken::class);

        $leftEnrollments = Enrollment::withoutGlobalScopes()
            ->whereIn('student_id', Student::withoutGlobalScopes()->where('status', StudentStatus::Left)->pluck('id'))
            ->get();

        expect($leftEnrollments)->toHaveCount(2);

        foreach ($leftEnrollments as $leftEnrollment) {
            $leftDate = $leftEnrollment->left_on->toDateString();

            expect(AttendanceRecord::withoutGlobalScopes()
                ->where('enrollment_id', $leftEnrollment->id)
                ->where('date', '<', $leftDate)
                ->count())->toBeGreaterThan(0)
                ->and(AttendanceRecord::withoutGlobalScopes()
                    ->where('enrollment_id', $leftEnrollment->id)
                    ->where('date', '>=', $leftDate)
                    ->count())->toBe(0);
        }

        expect(app(ActivityLogStatus::class)->disabled())->toBeFalse()
            ->and(Activity::query()->whereIn('log_name', ['student', 'guardian', 'student_guardian', 'enrollment', 'holiday', 'attendance'])->count())->toBe(0);
    } finally {
        CarbonImmutable::setTestNow();
        CurrentSchool::forget();
        setPermissionsTeamId(null);
    }
});
