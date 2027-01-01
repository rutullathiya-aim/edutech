<?php

use App\Enums\AttendanceStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\ExamMarkStatus;
use App\Enums\FeeChargeKind;
use App\Enums\FeeHeadAppliesTo;
use App\Enums\HolidayType;
use App\Enums\MembershipStatus;
use App\Enums\SchoolClassStatus;
use App\Enums\SchoolRole;
use App\Enums\StudentStatus;
use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use App\Events\FeePaymentReceived;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\ConcessionType;
use App\Models\Enrollment;
use App\Models\EnrollmentConcession;
use App\Models\EnrollmentOptionalHead;
use App\Models\Exam;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeReceipt;
use App\Models\FeeStructureLine;
use App\Models\GradeScale;
use App\Models\Guardian;
use App\Models\Holiday;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\ReceiptSequence;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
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

it('seeds rich 5-year multi-school idempotent demo data without audit noise', function () {
    CarbonImmutable::setTestNow('2026-11-30 10:00:00 Asia/Kolkata');
    Event::fake([FeePaymentReceived::class]);
    Storage::fake('public');

    try {
        $this->artisan('db:seed', [
            '--class' => DemoSeeder::class,
            '--force' => true,
        ])->assertSuccessful();

        Event::assertNotDispatched(FeePaymentReceived::class);

        $sunrise = School::query()->where('name', 'Sunrise Public School')->firstOrFail();
        $stXaviers = School::query()->where('name', "St. Xavier's High School")->firstOrFail();
        $greenValley = School::query()->where('name', 'Green Valley Academy')->firstOrFail();

        $sunriseCurrentYear = AcademicYear::withoutGlobalScopes()
            ->where('school_id', $sunrise->id)
            ->where('name', '2026-27')
            ->firstOrFail();

        $firstUserCount = User::query()->count();
        $firstMembershipCount = Membership::query()->count();
        $firstInvitationCount = Invitation::withoutGlobalScopes()->count();
        $firstYearCount = AcademicYear::withoutGlobalScopes()->count();
        $firstSubjectCount = Subject::withoutGlobalScopes()->count();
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
        $firstGradeScaleCount = GradeScale::withoutGlobalScopes()->count();
        $firstExamCount = Exam::withoutGlobalScopes()->count();
        $firstExamPaperCount = ExamPaper::withoutGlobalScopes()->count();
        $firstExamMarkCount = ExamMark::withoutGlobalScopes()->count();
        $firstActivityCount = Activity::query()->count();
        $firstAvatarPaths = User::query()->pluck('avatar_path', 'id')->all();

        foreach ($firstAvatarPaths as $userId => $avatarPath) {
            expect($avatarPath)->toBeString()
                ->toStartWith("avatars/{$userId}/");

            Storage::disk('public')->assertExists($avatarPath);
            expect((string) Storage::disk('public')->get($avatarPath))->toStartWith("\xFF\xD8\xFF");
        }

        // Sunrise academic setup: 5 years (3 closed, 1 open, 1 current), 15 classes, 16 subjects (active/inactive).
        $sunriseYears = AcademicYear::withoutGlobalScopes()->where('school_id', $sunrise->id)->get();
        expect($sunriseYears)->toHaveCount(5)
            ->and($sunriseYears->whereNotNull('closed_at'))->toHaveCount(3)
            ->and($sunriseYears->whereNull('closed_at')->where('is_current', false))->toHaveCount(1)
            ->and($sunriseYears->where('is_current', true))->toHaveCount(1)
            ->and(Subject::withoutGlobalScopes()->where('school_id', $sunrise->id)->count())->toBe(16)
            ->and(Subject::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('kind', SubjectKind::Scholastic)->count())->toBe(12)
            ->and(Subject::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('kind', SubjectKind::CoScholastic)->count())->toBe(4)
            ->and(Subject::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('status', SubjectStatus::Inactive)->count())->toBe(2);

        // Sunrise staff: 21 memberships (active + disabled across roles) and 3 invitations (2 pending, 1 expired).
        $sunriseInvitations = Invitation::withoutGlobalScopes()->where('school_id', $sunrise->id)->get();
        expect(Membership::query()->where('school_id', $sunrise->id)->count())->toBe(21)
            ->and(Membership::query()->where('school_id', $sunrise->id)->where('status', MembershipStatus::Disabled)->count())->toBe(2)
            ->and($sunriseInvitations)->toHaveCount(3)
            ->and($sunriseInvitations->filter(static fn (Invitation $inv): bool => $inv->isPending()))->toHaveCount(2)
            ->and($sunriseInvitations->filter(static fn (Invitation $inv): bool => $inv->isExpired()))->toHaveCount(1);

        $sunriseStudents = Student::withoutGlobalScopes()->where('school_id', $sunrise->id)->count();
        $sunriseCurrentSections = Section::withoutGlobalScopes()
            ->where('school_id', $sunrise->id)
            ->where('academic_year_id', $sunriseCurrentYear->id)
            ->get();

        expect($sunriseStudents)->toBe(90)
            ->and(Section::withoutGlobalScopes()->where('school_id', $sunrise->id)->count())->toBe(150) // 5 years x 30 sections
            ->and($sunriseCurrentSections)->toHaveCount(30) // Nursery..Class 12 (A & B)
            ->and($sunriseCurrentSections->whereNotNull('class_teacher_user_id'))->toHaveCount(15)
            ->and(Holiday::withoutGlobalScopes()->where('school_id', $sunrise->id)->count())->toBe(40)
            ->and(Holiday::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('type', HolidayType::Vacation)->count())->toBeGreaterThanOrEqual(14)
            ->and(AttendanceSession::withoutGlobalScopes()->where('school_id', $sunrise->id)->count())->toBe(899) // 30 sections x 30 working days minus 1 gap
            ->and($firstRecordCount)->toBeGreaterThan(0)
            ->and(FeeHead::withoutGlobalScopes()->where('school_id', $sunrise->id)->count())->toBe(6)
            ->and(FeeInstallment::withoutGlobalScopes()->where('school_id', $sunrise->id)->count())->toBe(4)
            ->and(FeeStructureLine::withoutGlobalScopes()->where('school_id', $sunrise->id)->count())->toBe(SchoolClass::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('status', SchoolClassStatus::Active->value)->count() * 10)
            ->and(Student::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('status', StudentStatus::Left)->count())->toBe(3)
            ->and(Enrollment::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('academic_year_id', $sunriseCurrentYear->id)->whereNull('roll_number')->count())->toBe(5)
            ->and(Enrollment::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('status', EnrollmentStatus::Promoted)->count())->toBe(291)
            ->and(Student::withoutGlobalScopes()->where('school_id', $sunrise->id)->whereNotNull('apaar_id')->count())->toBe(45)
            ->and(Student::withoutGlobalScopes()->where('school_id', $sunrise->id)->whereNull('apaar_id')->count())->toBe(45)
            ->and(Guardian::withoutGlobalScopes()->where('school_id', $sunrise->id)->whereHas('studentGuardians', static fn ($query) => $query->withoutGlobalScopes(), '>=', 2)->count())->toBe(6)
            ->and(Student::withoutGlobalScopes()->where('school_id', $stXaviers->id)->count())->toBe(12)
            ->and(Student::withoutGlobalScopes()->where('school_id', $greenValley->id)->count())->toBe(6)
            ->and(app(ActivityLogStatus::class)->disabled())->toBeFalse()
            ->and(Activity::query()->whereIn('log_name', ['academic_year', 'school_class', 'section', 'subject', 'student', 'guardian', 'student_guardian', 'enrollment', 'holiday', 'attendance', 'fee_setup', 'fee_concession', 'fee_charge', 'fee_receipt'])->count())->toBe(0);

        // Verify Sunrise demo fee setup, concessions, transport opt-ins, Q1-Q2 ~70% collections, cancellations, and late fees.
        $sunriseReceiptCount = FeeReceipt::withoutGlobalScopes()->where('school_id', $sunrise->id)->count();
        expect(FeeHead::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('code', 'ADM')->value('applies_to'))->toBe(FeeHeadAppliesTo::NewAdmissions)
            ->and((bool) FeeHead::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('code', 'TRANS')->value('is_optional'))->toBeTrue()
            ->and(EnrollmentOptionalHead::withoutGlobalScopes()->where('school_id', $sunrise->id)->count())->toBe(24)
            ->and(EnrollmentConcession::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('concession_type_id', ConcessionType::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('name', 'RTE 25% Quota (100% Tuition)')->value('id'))->count())->toBe(3)
            ->and(Student::withoutGlobalScopes()->where('school_id', $sunrise->id)->whereNotNull('documents_received')->count())->toBeGreaterThan(0)
            ->and(EnrollmentConcession::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('concession_type_id', ConcessionType::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('name', 'Sibling Discount (10%)')->value('id'))->count())->toBe(12)
            ->and(FeeReceipt::withoutGlobalScopes()->where('school_id', $sunrise->id)->whereNotNull('cancelled_at')->count())->toBe(2)
            ->and(FeeReceipt::withoutGlobalScopes()->where('school_id', $sunrise->id)->whereNull('cancelled_at')->distinct('payment_mode')->count('payment_mode'))->toBeGreaterThanOrEqual(4)
            ->and(FeeCharge::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('kind', FeeChargeKind::Manual)->count())->toBe(1)
            ->and(FeeCharge::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('kind', FeeChargeKind::LateFee)->count())->toBeGreaterThan(0);

        // Grade scales and Sunrise's three exams in their locked, part-marked, and draft states.
        $sunriseExams = Exam::withoutGlobalScopes()->where('school_id', $sunrise->id)->get()->keyBy('name');
        $sunriseMarks = ExamMark::withoutGlobalScopes()->where('school_id', $sunrise->id);
        expect(GradeScale::withoutGlobalScopes()->where('school_id', $sunrise->id)->count())->toBe(2)
            ->and(GradeScale::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('is_default', true)->value('name'))->toBe(GradeScale::STANDARD_NAME)
            ->and(GradeScale::withoutGlobalScopes()->where('school_id', $stXaviers->id)->count())->toBe(1)
            ->and(GradeScale::withoutGlobalScopes()->where('school_id', $greenValley->id)->count())->toBe(1)
            ->and($sunriseExams->keys()->sort()->values()->all())->toBe(['Annual Exam', 'Half-Yearly Exam', 'Unit Test 1'])
            ->and($sunriseExams['Unit Test 1']->isLocked())->toBeTrue()
            ->and($sunriseExams['Half-Yearly Exam']->isLocked())->toBeFalse()
            ->and(ExamPaper::withoutGlobalScopes()->where('exam_id', $sunriseExams['Unit Test 1']->id)->count())->toBe(48)
            ->and(ExamPaper::withoutGlobalScopes()->where('exam_id', $sunriseExams['Half-Yearly Exam']->id)->count())->toBe(60)
            ->and(ExamPaper::withoutGlobalScopes()->where('exam_id', $sunriseExams['Annual Exam']->id)->count())->toBe(60)
            ->and((clone $sunriseMarks)->where('status', ExamMarkStatus::Present)->count())->toBeGreaterThan(0)
            ->and((clone $sunriseMarks)->where('status', ExamMarkStatus::Absent)->count())->toBeGreaterThan(0)
            ->and((clone $sunriseMarks)->where('status', ExamMarkStatus::Exempt)->count())->toBeGreaterThan(0)
            ->and(Exam::withoutGlobalScopes()->where('school_id', $stXaviers->id)->count())->toBe(1)
            ->and(Activity::query()->whereIn('log_name', ['grade_scale', 'teaching_assignment', 'exam', 'class_subject', 'subject_choice'])->count())->toBe(0);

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

        // Every seeded 2026-27 section in Sunrise has 2-4 students.
        $sectionCounts = Section::withoutGlobalScopes()
            ->where('school_id', $sunrise->id)
            ->where('academic_year_id', $sunriseCurrentYear->id)
            ->withCount(['enrollments' => static fn ($query) => $query->withoutGlobalScopes()])
            ->get()
            ->pluck('enrollments_count');
        expect($sectionCounts->min())->toBeGreaterThanOrEqual(2)
            ->and($sectionCounts->max())->toBeLessThanOrEqual(4);

        // Senior students carry realistic earlier admission years and 5-year promoted history while 2026-27 enrollments clamp to starts_on.
        $class12Student = Student::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('admission_no', 'SPS-2026-090')->firstOrFail();
        $class12CurrentEnrollment = Enrollment::withoutGlobalScopes()
            ->where('student_id', $class12Student->id)
            ->where('academic_year_id', $sunriseCurrentYear->id)
            ->firstOrFail();
        expect($class12Student->admission_date->year)->toBe(2012)
            ->and($class12CurrentEnrollment->enrolled_on->toDateString())->toBe('2026-04-01')
            ->and(Enrollment::withoutGlobalScopes()->where('student_id', $class12Student->id)->count())->toBe(5)
            ->and(Enrollment::withoutGlobalScopes()->where('student_id', $class12Student->id)->where('status', EnrollmentStatus::Promoted)->count())->toBe(4);

        // Today stays unmarked for every section, 1 recent past working day has 1 unmarked section, and holidays/Sundays have no sessions.
        $todayStr = $sunrise->today()->toDateString();
        $diwali = Holiday::withoutGlobalScopes()
            ->where('school_id', $sunrise->id)
            ->where('academic_year_id', $sunriseCurrentYear->id)
            ->where('name', 'Diwali')
            ->firstOrFail();
        expect($diwali->starts_on->toDateString())->toBe('2026-11-08')
            ->and($diwali->ends_on->toDateString())->toBe('2026-11-08')
            ->and(AttendanceSession::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('date', $todayStr)->count())->toBe(0)
            ->and(AttendanceSession::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('date', $diwali->starts_on->toDateString())->count())->toBe(0);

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
        expect($sectionsMarkedOnLatestPastDay)->toBe(29);

        // Showcase low-attendance student (SPS-2026-001) has ~70% attendance so the Below 75% badge renders cleanly.
        $lowStudent = Student::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('admission_no', 'SPS-2026-001')->firstOrFail();
        $lowEnrollment = Enrollment::withoutGlobalScopes()
            ->where('student_id', $lowStudent->id)
            ->where('academic_year_id', $sunriseCurrentYear->id)
            ->firstOrFail();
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

        // The 3 Left enrollments must never have attendance records after their left_on date.
        $leftEnrollments = Enrollment::withoutGlobalScopes()
            ->whereIn('student_id', Student::withoutGlobalScopes()->where('school_id', $sunrise->id)->where('status', StudentStatus::Left)->pluck('id'))
            ->where('status', EnrollmentStatus::Left)
            ->get();
        expect($leftEnrollments)->toHaveCount(3);

        foreach ($leftEnrollments as $leftEnrollment) {
            expect($leftEnrollment->left_on)->not->toBeNull()
                ->and(AttendanceRecord::withoutGlobalScopes()
                    ->where('enrollment_id', $leftEnrollment->id)
                    ->where('date', '>', $leftEnrollment->left_on->toDateString())
                    ->count())->toBe(0);
        }

        // Re-running DemoSeeder must not duplicate users, staff, invites, years, subjects, students, guardians, sections, enrollments, holidays, sessions, records, fee rows, or logs.
        $this->artisan('db:seed', [
            '--class' => DemoSeeder::class,
            '--force' => true,
        ])->assertSuccessful();

        Event::assertNotDispatched(FeePaymentReceived::class);

        expect(User::query()->count())->toBe($firstUserCount)
            ->and(Membership::query()->count())->toBe($firstMembershipCount)
            ->and(Invitation::withoutGlobalScopes()->count())->toBe($firstInvitationCount)
            ->and(AcademicYear::withoutGlobalScopes()->count())->toBe($firstYearCount)
            ->and(Subject::withoutGlobalScopes()->count())->toBe($firstSubjectCount)
            ->and(Student::withoutGlobalScopes()->count())->toBe($firstStudentCount)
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
            ->and(ReceiptSequence::withoutGlobalScopes()->where('school_id', $sunrise->id)->value('last_number'))->toBe($sunriseReceiptCount)
            ->and(GradeScale::withoutGlobalScopes()->count())->toBe($firstGradeScaleCount)
            ->and(Exam::withoutGlobalScopes()->count())->toBe($firstExamCount)
            ->and(ExamPaper::withoutGlobalScopes()->count())->toBe($firstExamPaperCount)
            ->and(ExamMark::withoutGlobalScopes()->count())->toBe($firstExamMarkCount)
            ->and(Activity::query()->count())->toBe($firstActivityCount)
            ->and(User::query()->pluck('avatar_path', 'id')->all())->toBe($firstAvatarPaths);
    } finally {
        CarbonImmutable::setTestNow();
        CurrentSchool::forget();
        setPermissionsTeamId(null);
    }
});

it('excludes the 3 Left students from attendance after left_on even when seeded across the leaving date', function () {
    CarbonImmutable::setTestNow('2026-09-25 10:00:00 Asia/Kolkata');
    Event::fake([FeePaymentReceived::class]);
    Storage::fake('public');

    try {
        $this->artisan('db:seed', [
            '--class' => DemoSeeder::class,
            '--force' => true,
        ])->assertSuccessful();

        $leftEnrollments = Enrollment::withoutGlobalScopes()
            ->whereIn('student_id', Student::withoutGlobalScopes()->where('status', StudentStatus::Left)->pluck('id'))
            ->where('status', EnrollmentStatus::Left)
            ->get();

        expect($leftEnrollments)->toHaveCount(3);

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
