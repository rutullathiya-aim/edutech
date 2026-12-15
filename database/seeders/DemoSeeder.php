<?php

namespace Database\Seeders;

use App\Actions\Attendance\ResolveRegister;
use App\Actions\Attendance\TakeAttendance;
use App\Actions\Fees\ApplyLateFees;
use App\Actions\Fees\AssignEnrollmentConcession;
use App\Actions\Fees\AssignEnrollmentOptionalHead;
use App\Actions\Fees\CancelFeeReceipt;
use App\Actions\Fees\CollectFeePayment;
use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Fees\SaveConcessionType;
use App\Actions\Fees\SaveFeeHead;
use App\Actions\Fees\SaveFeeInstallment;
use App\Actions\Fees\SaveFeeStructure;
use App\Actions\Holidays\CreateHoliday;
use App\Actions\Students\AdmitStudent;
use App\Actions\Students\AttachGuardian;
use App\Enums\AttendanceStatus;
use App\Enums\BloodGroup;
use App\Enums\ConcessionKind;
use App\Enums\EnrollmentStatus;
use App\Enums\FeeChargeKind;
use App\Enums\FeeHeadAppliesTo;
use App\Enums\Gender;
use App\Enums\GuardianRelationship;
use App\Enums\IndianState;
use App\Enums\MembershipStatus;
use App\Enums\PaymentMode;
use App\Enums\SchoolBoard;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Enums\SocialCategory;
use App\Enums\StudentStatus;
use App\Events\AttendanceTaken;
use App\Events\FeePaymentReceived;
use App\Models\AcademicYear;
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
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Spatie\Activitylog\Support\ActivityLogStatus;

class DemoSeeder extends Seeder
{
    /**
     * Multi-regional Indian first names and surnames paired deterministically for 60 demo students.
     *
     * @var list<array{first: string, surname: string, father_first: string, mother_first: string, gender: Gender, city: string, state: IndianState, tongue: string, religion: string, category: SocialCategory}>
     */
    private const array FAMILY_CATALOG = [
        ['first' => 'Aarav', 'surname' => 'Patel', 'father_first' => 'Rajesh', 'mother_first' => 'Kiran', 'gender' => Gender::Male, 'city' => 'Ahmedabad', 'state' => IndianState::Gujarat, 'tongue' => 'Gujarati', 'religion' => 'Hindu', 'category' => SocialCategory::General],
        ['first' => 'Kavya', 'surname' => 'Sharma', 'father_first' => 'Manoj', 'mother_first' => 'Priya', 'gender' => Gender::Female, 'city' => 'Jaipur', 'state' => IndianState::Rajasthan, 'tongue' => 'Hindi', 'religion' => 'Hindu', 'category' => SocialCategory::General],
        ['first' => 'Ishaan', 'surname' => 'Verma', 'father_first' => 'Alok', 'mother_first' => 'Neha', 'gender' => Gender::Male, 'city' => 'Lucknow', 'state' => IndianState::UttarPradesh, 'tongue' => 'Hindi', 'religion' => 'Hindu', 'category' => SocialCategory::Obc],
        ['first' => 'Nandini', 'surname' => 'Reddy', 'father_first' => 'Srinivas', 'mother_first' => 'Padma', 'gender' => Gender::Female, 'city' => 'Hyderabad', 'state' => IndianState::Telangana, 'tongue' => 'Telugu', 'religion' => 'Hindu', 'category' => SocialCategory::General],
        ['first' => 'Ananya', 'surname' => 'Iyer', 'father_first' => 'Subramanian', 'mother_first' => 'Lakshmi', 'gender' => Gender::Female, 'city' => 'Chennai', 'state' => IndianState::TamilNadu, 'tongue' => 'Tamil', 'religion' => 'Hindu', 'category' => SocialCategory::General],
        ['first' => 'Harpreet', 'surname' => 'Singh', 'father_first' => 'Gurmeet', 'mother_first' => 'Simran', 'gender' => Gender::Male, 'city' => 'Chandigarh', 'state' => IndianState::Punjab, 'tongue' => 'Punjabi', 'religion' => 'Sikh', 'category' => SocialCategory::General],
        ['first' => 'Sneha', 'surname' => 'Kulkarni', 'father_first' => 'Prashant', 'mother_first' => 'Ashwini', 'gender' => Gender::Female, 'city' => 'Pune', 'state' => IndianState::Maharashtra, 'tongue' => 'Marathi', 'religion' => 'Hindu', 'category' => SocialCategory::General],
        ['first' => 'Aaron', 'surname' => "D'Souza", 'father_first' => 'Francis', 'mother_first' => 'Maria', 'gender' => Gender::Male, 'city' => 'Panaji', 'state' => IndianState::Goa, 'tongue' => 'Konkani', 'religion' => 'Christian', 'category' => SocialCategory::General],
        ['first' => 'Arjun', 'surname' => 'Deshmukh', 'father_first' => 'Nitin', 'mother_first' => 'Swati', 'gender' => Gender::Male, 'city' => 'Nagpur', 'state' => IndianState::Maharashtra, 'tongue' => 'Marathi', 'religion' => 'Hindu', 'category' => SocialCategory::Obc],
        ['first' => 'Zoya', 'surname' => 'Khan', 'father_first' => 'Imran', 'mother_first' => 'Farhana', 'gender' => Gender::Female, 'city' => 'Bhopal', 'state' => IndianState::MadhyaPradesh, 'tongue' => 'Urdu', 'religion' => 'Muslim', 'category' => SocialCategory::Obc],
        ['first' => 'Ritvik', 'surname' => 'Banerjee', 'father_first' => 'Soumen', 'mother_first' => 'Anindita', 'gender' => Gender::Male, 'city' => 'Kolkata', 'state' => IndianState::WestBengal, 'tongue' => 'Bengali', 'religion' => 'Hindu', 'category' => SocialCategory::General],
        ['first' => 'Tanvi', 'surname' => 'Joshi', 'father_first' => 'Hemant', 'mother_first' => 'Meera', 'gender' => Gender::Female, 'city' => 'Dehradun', 'state' => IndianState::Uttarakhand, 'tongue' => 'Hindi', 'religion' => 'Hindu', 'category' => SocialCategory::General],
        ['first' => 'Pranav', 'surname' => 'Menon', 'father_first' => 'Gopal', 'mother_first' => 'Radha', 'gender' => Gender::Male, 'city' => 'Kochi', 'state' => IndianState::Kerala, 'tongue' => 'Malayalam', 'religion' => 'Hindu', 'category' => SocialCategory::General],
        ['first' => 'Sana', 'surname' => 'Shaikh', 'father_first' => 'Tariq', 'mother_first' => 'Shabnam', 'gender' => Gender::Female, 'city' => 'Surat', 'state' => IndianState::Gujarat, 'tongue' => 'Gujarati', 'religion' => 'Muslim', 'category' => SocialCategory::Obc],
        ['first' => 'Meera', 'surname' => 'Nair', 'father_first' => 'Suresh', 'mother_first' => 'Geetha', 'gender' => Gender::Female, 'city' => 'Thiruvananthapuram', 'state' => IndianState::Kerala, 'tongue' => 'Malayalam', 'religion' => 'Hindu', 'category' => SocialCategory::General],
        ['first' => 'Devansh', 'surname' => 'Gupta', 'father_first' => 'Pankaj', 'mother_first' => 'Ritu', 'gender' => Gender::Male, 'city' => 'Delhi', 'state' => IndianState::Delhi, 'tongue' => 'Hindi', 'religion' => 'Hindu', 'category' => SocialCategory::General],
        ['first' => 'Rhea', 'surname' => "D'Souza", 'father_first' => 'Peter', 'mother_first' => 'Claire', 'gender' => Gender::Female, 'city' => 'Mumbai', 'state' => IndianState::Maharashtra, 'tongue' => 'English', 'religion' => 'Christian', 'category' => SocialCategory::General],
        ['first' => 'Karthik', 'surname' => 'Pillai', 'father_first' => 'Raghavan', 'mother_first' => 'Usha', 'gender' => Gender::Male, 'city' => 'Madurai', 'state' => IndianState::TamilNadu, 'tongue' => 'Tamil', 'religion' => 'Hindu', 'category' => SocialCategory::Sc],
        ['first' => 'Nisha', 'surname' => 'Rao', 'father_first' => 'Venkat', 'mother_first' => 'Sarita', 'gender' => Gender::Female, 'city' => 'Bengaluru', 'state' => IndianState::Karnataka, 'tongue' => 'Kannada', 'religion' => 'Hindu', 'category' => SocialCategory::General],
        ['first' => 'Kabir', 'surname' => 'Mehta', 'father_first' => 'Sandeep', 'mother_first' => 'Pooja', 'gender' => Gender::Male, 'city' => 'Vadodara', 'state' => IndianState::Gujarat, 'tongue' => 'Gujarati', 'religion' => 'Jain', 'category' => SocialCategory::General],
        ['first' => 'Aditi', 'surname' => 'Singh', 'father_first' => 'Harish', 'mother_first' => 'Kavita', 'gender' => Gender::Female, 'city' => 'Patna', 'state' => IndianState::Bihar, 'tongue' => 'Hindi', 'religion' => 'Hindu', 'category' => SocialCategory::Obc],
        ['first' => 'Siddharth', 'surname' => 'Chatterjee', 'father_first' => 'Debashish', 'mother_first' => 'Mitali', 'gender' => Gender::Male, 'city' => 'Howrah', 'state' => IndianState::WestBengal, 'tongue' => 'Bengali', 'religion' => 'Hindu', 'category' => SocialCategory::General],
        ['first' => 'Lakshmi', 'surname' => 'Reddy', 'father_first' => 'Rameshwar', 'mother_first' => 'Sujata', 'gender' => Gender::Female, 'city' => 'Vijayawada', 'state' => IndianState::AndhraPradesh, 'tongue' => 'Telugu', 'religion' => 'Hindu', 'category' => SocialCategory::General],
        ['first' => 'Farhan', 'surname' => 'Khan', 'father_first' => 'Salman', 'mother_first' => 'Nadia', 'gender' => Gender::Male, 'city' => 'Indore', 'state' => IndianState::MadhyaPradesh, 'tongue' => 'Hindi', 'religion' => 'Muslim', 'category' => SocialCategory::Obc],
        ['first' => 'Pallavi', 'surname' => 'Das', 'father_first' => 'Bimal', 'mother_first' => 'Smita', 'gender' => Gender::Female, 'city' => 'Bhubaneswar', 'state' => IndianState::Odisha, 'tongue' => 'Odia', 'religion' => 'Hindu', 'category' => SocialCategory::Sc],
        ['first' => 'Yash', 'surname' => 'Bhat', 'father_first' => 'Keshav', 'mother_first' => 'Sharda', 'gender' => Gender::Male, 'city' => 'Jammu', 'state' => IndianState::JammuAndKashmir, 'tongue' => 'Hindi', 'religion' => 'Hindu', 'category' => SocialCategory::St],
        ['first' => 'Nikhil', 'surname' => 'Parmar', 'father_first' => 'Dinesh', 'mother_first' => 'Bhavna', 'gender' => Gender::Male, 'city' => 'Rajkot', 'state' => IndianState::Gujarat, 'tongue' => 'Gujarati', 'religion' => 'Hindu', 'category' => SocialCategory::Sc],
        ['first' => 'Tanya', 'surname' => 'Gogoi', 'father_first' => 'Pradip', 'mother_first' => 'Rina', 'gender' => Gender::Female, 'city' => 'Guwahati', 'state' => IndianState::Assam, 'tongue' => 'Assamese', 'religion' => 'Hindu', 'category' => SocialCategory::St],
    ];

    /**
     * Sibling overrides pointing later demo students to earlier seeded father accounts.
     *
     * @var array<int, array{sibling_of_index: int, first: string, gender: Gender}>
     */
    private const array SIBLING_OVERRIDES = [
        16 => ['sibling_of_index' => 0, 'first' => 'Diya', 'gender' => Gender::Female],     // Patel siblings (Class 1-A & Class 3-B)
        22 => ['sibling_of_index' => 4, 'first' => 'Rohan', 'gender' => Gender::Male],     // Iyer siblings (Class 1-B & Class 4-B)
        31 => ['sibling_of_index' => 9, 'first' => 'Ayaan', 'gender' => Gender::Male],     // Khan siblings (Class 2-B & Class 6-A)
        43 => ['sibling_of_index' => 14, 'first' => 'Vikram', 'gender' => Gender::Male],   // Nair siblings (Class 3-A & Class 8-A)
    ];

    /**
     * Student indices (0-based out of 60) left without roll numbers to illustrate unassigned state.
     *
     * @var list<int>
     */
    private const array UNASSIGNED_ROLL_INDICES = [3, 19, 38, 57];

    /**
     * Student indices (0-based out of 60) transitioned to status Left.
     *
     * @var list<int>
     */
    private const array LEFT_STUDENT_INDICES = [11, 46];

    /**
     * Realistic 2026 Diwali calendar date used when inside Sunrise's recent seeding window.
     */
    private const string DEMO_DIWALI_DATE = '2026-11-08';

    /**
     * Number of recent working days of demo attendance to seed for Sunrise Public School.
     */
    private const int DEMO_ATTENDANCE_WORKING_DAYS = 30;

    /**
     * Fixed PRNG seed so Sunrise's ~90/4/3/2/1 attendance distribution is reproducible across runs.
     */
    private const int DEMO_ATTENDANCE_SEED = 20261130;

    /**
     * Demo school classes seeded for local exploration and sample student sections.
     *
     * @var list<array{name: string, short_name: string, sort_order: int}>
     */
    private const array DEMO_CLASSES = [
        ['name' => 'Nursery', 'short_name' => 'Nursery', 'sort_order' => 1],
        ['name' => 'LKG', 'short_name' => 'LKG', 'sort_order' => 2],
        ['name' => 'UKG', 'short_name' => 'UKG', 'sort_order' => 3],
        ['name' => 'Class 1', 'short_name' => '1', 'sort_order' => 4],
        ['name' => 'Class 2', 'short_name' => '2', 'sort_order' => 5],
        ['name' => 'Class 3', 'short_name' => '3', 'sort_order' => 6],
        ['name' => 'Class 4', 'short_name' => '4', 'sort_order' => 7],
        ['name' => 'Class 5', 'short_name' => '5', 'sort_order' => 8],
        ['name' => 'Class 6', 'short_name' => '6', 'sort_order' => 9],
        ['name' => 'Class 7', 'short_name' => '7', 'sort_order' => 10],
        ['name' => 'Class 8', 'short_name' => '8', 'sort_order' => 11],
        ['name' => 'Class 9', 'short_name' => '9', 'sort_order' => 12],
        ['name' => 'Class 10', 'short_name' => '10', 'sort_order' => 13],
        ['name' => 'Class 11', 'short_name' => '11', 'sort_order' => 14],
        ['name' => 'Class 12', 'short_name' => '12', 'sort_order' => 15],
    ];

    /**
     * Run the database seeds for local visual exploration of the school picker, switcher, and student views.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DemoSeeder can only run in local or testing environments.');
        }

        $this->call([
            RoleSeeder::class,
            PermissionSeeder::class,
        ]);

        $multiSchoolUser = $this->ensureUser('Test User', 'test@example.com');
        $singleSchoolUser = $this->ensureUser('Single School User', 'single@example.com');
        $this->ensureUser('No School User', 'noschool@example.com');
        $otherUser = $this->ensureUser('Other School User', 'other@example.com');

        $sunrise = $this->ensureSchool(
            name: 'Sunrise Public School',
            status: SchoolStatus::Active,
            board: SchoolBoard::Cbse,
            city: 'Ahmedabad',
            state: IndianState::Gujarat,
            pincode: '380009',
        );

        $stXaviers = $this->ensureSchool(
            name: "St. Xavier's High School",
            status: SchoolStatus::Trial,
            board: SchoolBoard::Cisce,
            city: 'Pune',
            state: IndianState::Maharashtra,
            pincode: '411001',
            trialEndsAt: now()->addDays(30),
        );

        $greenValley = $this->ensureSchool(
            name: 'Green Valley Academy',
            status: SchoolStatus::Active,
            board: SchoolBoard::State,
            city: 'Bengaluru',
            state: IndianState::Karnataka,
            pincode: '560001',
        );

        $suspendedSchool = $this->ensureSchool(
            name: 'Archived Heritage School',
            status: SchoolStatus::Suspended,
            board: SchoolBoard::Cbse,
            city: 'Jaipur',
            state: IndianState::Rajasthan,
            pincode: '302001',
        );

        $disabledMembershipSchool = $this->ensureSchool(
            name: 'Former Oakridge School',
            status: SchoolStatus::Active,
            board: SchoolBoard::Other,
            city: 'Surat',
            state: IndianState::Gujarat,
            pincode: '395007',
        );

        $foreignSchool = $this->ensureSchool(
            name: 'Maple Leaf International School',
            status: SchoolStatus::Active,
            board: SchoolBoard::Cbse,
            city: 'Mumbai',
            state: IndianState::Maharashtra,
            pincode: '400001',
        );

        $this->ensureMembership($multiSchoolUser, $sunrise, MembershipStatus::Active, SchoolRole::Owner);
        $this->ensureMembership($multiSchoolUser, $stXaviers, MembershipStatus::Active, SchoolRole::Teacher);
        $this->ensureMembership($multiSchoolUser, $greenValley, MembershipStatus::Active, SchoolRole::Parent);
        $this->ensureMembership($multiSchoolUser, $suspendedSchool, MembershipStatus::Active, SchoolRole::Admin);
        $this->ensureMembership($multiSchoolUser, $disabledMembershipSchool, MembershipStatus::Disabled);

        $this->ensureMembership($singleSchoolUser, $sunrise, MembershipStatus::Active, SchoolRole::Teacher);
        $this->ensureMembership($otherUser, $foreignSchool, MembershipStatus::Active, SchoolRole::Owner);

        foreach ([$sunrise, $stXaviers, $greenValley, $suspendedSchool, $disabledMembershipSchool, $foreignSchool] as $school) {
            $this->ensureDemoSchoolSetup($school);
        }

        $this->seedSunriseStudents($sunrise, $multiSchoolUser);
        $this->seedSunriseAttendance($sunrise, $multiSchoolUser);
        $this->seedSunriseFees($sunrise, $multiSchoolUser);

        setPermissionsTeamId(null);
    }

    /**
     * Ensure each demo school has past/current academic years and demo classes.
     */
    private function ensureDemoSchoolSetup(School $school): void
    {
        CurrentSchool::runFor($school, function () use ($school): void {
            AcademicYear::firstOrCreate(
                ['name' => '2025-26'],
                [
                    'starts_on' => '2025-04-01',
                    'ends_on' => '2026-03-31',
                ],
            );

            $currentYear = AcademicYear::firstOrCreate(
                ['name' => '2026-27'],
                [
                    'starts_on' => '2026-04-01',
                    'ends_on' => '2027-03-31',
                ],
            );

            if (! $currentYear->is_current && ! AcademicYear::current()->exists()) {
                $currentYear->is_current = true;
                $currentYear->save();
            }

            $existing = SchoolClass::query()
                ->where('school_id', $school->id)
                ->get(['name', 'sort_order']);

            $existingNames = $existing->pluck('name')->all();
            $existingSortOrders = $existing->pluck('sort_order')->all();

            foreach (self::DEMO_CLASSES as $attributes) {
                if (
                    in_array($attributes['name'], $existingNames, true)
                    || in_array($attributes['sort_order'], $existingSortOrders, true)
                ) {
                    continue;
                }

                SchoolClass::create($attributes);
            }
        });
    }

    /**
     * Seed Class 1-10 sections (A & B) and 60 realistic students in Sunrise Public School for 2026-27 via real actions.
     */
    private function seedSunriseStudents(School $sunrise, User $actor): void
    {
        CurrentSchool::set($sunrise);
        setPermissionsTeamId($sunrise->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        $activityLogStatus = app(ActivityLogStatus::class);
        $wasDisabled = $activityLogStatus->disabled();

        try {
            $activityLogStatus->disable();

            $year = AcademicYear::query()->where('name', '2026-27')->firstOrFail();

            $classNames = array_map(
                static fn (int $classNum): string => "Class {$classNum}",
                range(1, 10),
            );

            $schoolClasses = SchoolClass::query()
                ->whereIn('name', $classNames)
                ->ordered()
                ->get();

            if ($schoolClasses->count() !== count($classNames)) {
                throw new RuntimeException('Expected Class 1 through Class 10 classes to exist before seeding demo students.');
            }

            /** @var list<array{schoolClass: SchoolClass, class_num: int, section: Section}> $sectionSlots */
            $sectionSlots = [];

            foreach ($schoolClasses as $classIndex => $schoolClass) {
                $classNum = $classIndex + 1;

                foreach (['A', 'B'] as $sectionName) {
                    $section = Section::firstOrCreate(
                        [
                            'academic_year_id' => $year->id,
                            'class_id' => $schoolClass->id,
                            'name' => $sectionName,
                        ],
                        [
                            'capacity' => 40,
                        ],
                    );

                    $sectionSlots[] = [
                        'schoolClass' => $schoolClass,
                        'class_num' => $classNum,
                        'section' => $section,
                    ];
                }
            }

            $admitStudent = app(AdmitStudent::class);
            $attachGuardian = app(AttachGuardian::class);

            // Spread 60 students cleanly across 20 sections (2-4 per section: 4, 2, 3, 3 repeated 5 times).
            $studentsPerSectionCycle = [4, 2, 3, 3];
            $bloodGroups = BloodGroup::cases();
            $familyMobilePrefixes = ['9', '8', '7'];

            $studentIndex = 0;

            foreach ($sectionSlots as $slotIndex => $slot) {
                $countForSection = $studentsPerSectionCycle[$slotIndex % count($studentsPerSectionCycle)];
                $nextRoll = 1;

                for ($position = 0; $position < $countForSection; $position++) {
                    $number = $studentIndex + 1;
                    $admissionNo = sprintf('SPS-2026-%03d', $number);
                    $isSibling = array_key_exists($studentIndex, self::SIBLING_OVERRIDES);
                    $sourceFamilyIndex = $isSibling
                        ? self::SIBLING_OVERRIDES[$studentIndex]['sibling_of_index']
                        : $studentIndex;

                    $family = self::FAMILY_CATALOG[$sourceFamilyIndex % count(self::FAMILY_CATALOG)];
                    $firstName = $isSibling
                        ? self::SIBLING_OVERRIDES[$studentIndex]['first']
                        : ($studentIndex < count(self::FAMILY_CATALOG) ? $family['first'] : $this->alternateFirstName($family['gender'], $number));
                    $gender = $isSibling ? self::SIBLING_OVERRIDES[$studentIndex]['gender'] : $family['gender'];
                    $fatherFirst = (! $isSibling && $studentIndex >= count(self::FAMILY_CATALOG))
                        ? $this->alternateParentFirstName(true, $number)
                        : $family['father_first'];
                    $motherFirst = (! $isSibling && $studentIndex >= count(self::FAMILY_CATALOG))
                        ? $this->alternateParentFirstName(false, $number)
                        : $family['mother_first'];
                    $fatherName = "{$fatherFirst} {$family['surname']}";
                    $motherName = "{$motherFirst} {$family['surname']}";

                    $mobilePrefix = $familyMobilePrefixes[$sourceFamilyIndex % count($familyMobilePrefixes)];
                    $fatherMobile = '+91'.$mobilePrefix.sprintf('00000%04d', 100 + $sourceFamilyIndex);
                    $motherMobile = '+91'.$mobilePrefix.sprintf('00000%04d', 500 + $sourceFamilyIndex);

                    $existingStudent = Student::query()->firstWhere('admission_no', $admissionNo);

                    if (! $existingStudent instanceof Student) {
                        $birthYear = 2020 - $slot['class_num'];
                        $birthMonth = (($number % 12) + 1);
                        $birthDay = (($number % 25) + 1);
                        $dob = sprintf('%04d-%02d-%02d', $birthYear, $birthMonth, $birthDay);

                        $admissionYear = 2026 - ($slot['class_num'] - 1);
                        $admissionDate = sprintf('%04d-04-%02d', $admissionYear, ($number % 15) + 1);
                        $enrolledOn = $year->resolveEnrollmentDate($admissionDate)->toDateString();

                        $includeSensitive = $studentIndex % 2 === 0;
                        $rollNumber = in_array($studentIndex, self::UNASSIGNED_ROLL_INDICES, true)
                            ? null
                            : $nextRoll++;

                        $studentData = [
                            'admission_no' => $admissionNo,
                            'admission_date' => $admissionDate,
                            'name' => "{$firstName} {$family['surname']}",
                            'date_of_birth' => $dob,
                            'gender' => $gender->value,
                            'nationality' => 'Indian',
                            'mother_tongue' => $family['tongue'],
                            'blood_group' => $bloodGroups[$studentIndex % count($bloodGroups)]->value,
                            'address_line' => sprintf('%d Shanti Nagar Society', 10 + $sourceFamilyIndex),
                            'city' => $family['city'],
                            'state' => $family['state']->value,
                            'pincode' => $sunrise->pincode ?? '380009',
                        ];

                        if ($includeSensitive) {
                            $studentData['social_category'] = $family['category']->value;
                            $studentData['religion'] = $family['religion'];
                            $studentData['apaar_id'] = sprintf('40000000%04d', $number);
                            $studentData['pen'] = sprintf('3000000%04d', $number);
                            $studentData['aadhaar_last4'] = sprintf('%04d', 1000 + $number);
                        }

                        $existingFather = Guardian::query()
                            ->where('mobile', $fatherMobile)
                            ->where('name', $fatherName)
                            ->first();

                        $primaryGuardianPayload = $existingFather instanceof Guardian
                            ? [
                                'guardian_id' => $existingFather->id,
                                'relationship' => GuardianRelationship::Father->value,
                                'is_primary' => true,
                            ]
                            : [
                                'name' => $fatherName,
                                'mobile' => $fatherMobile,
                                'occupation' => 'Service',
                                'relationship' => GuardianRelationship::Father->value,
                                'is_primary' => true,
                            ];

                        $admittedStudent = $admitStudent->handle(
                            actor: $actor,
                            studentData: $studentData,
                            guardiansData: [$primaryGuardianPayload],
                            enrollmentData: [
                                'academic_year_id' => $year->id,
                                'class_id' => $slot['schoolClass']->id,
                                'section_id' => $slot['section']->id,
                                'roll_number' => $rollNumber,
                                'enrolled_on' => $enrolledOn,
                            ],
                            consentConfirmed: true,
                        );

                        if ($studentIndex % 3 === 0) {
                            $existingMother = Guardian::query()
                                ->where('mobile', $motherMobile)
                                ->where('name', $motherName)
                                ->first();

                            $motherPayload = $existingMother instanceof Guardian
                                ? [
                                    'guardian_id' => $existingMother->id,
                                    'relationship' => GuardianRelationship::Mother->value,
                                    'is_primary' => false,
                                ]
                                : [
                                    'name' => $motherName,
                                    'mobile' => $motherMobile,
                                    'relationship' => GuardianRelationship::Mother->value,
                                    'is_primary' => false,
                                ];

                            $attachGuardian->handle($actor, $admittedStudent, $motherPayload);
                        }

                        if (in_array($studentIndex, self::LEFT_STUDENT_INDICES, true)) {
                            $admittedStudent->status = StudentStatus::Left;
                            $admittedStudent->save();

                            $enrollment = $admittedStudent->enrollments()
                                ->where('academic_year_id', $year->id)
                                ->firstOrFail();
                            $enrollment->update([
                                'status' => EnrollmentStatus::Left,
                                'left_on' => '2026-09-15',
                            ]);
                        }
                    }

                    $studentIndex++;
                }
            }
        } finally {
            if (! $wasDisabled) {
                $activityLogStatus->enable();
            }

            CurrentSchool::forget();
            setPermissionsTeamId(null);
        }
    }

    /**
     * Seed a demo holiday and the last 30 working days of attendance for Sunrise via TakeAttendance.
     */
    private function seedSunriseAttendance(School $sunrise, User $actor): void
    {
        CurrentSchool::set($sunrise);
        setPermissionsTeamId($sunrise->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        $activityLogStatus = app(ActivityLogStatus::class);
        $wasDisabled = $activityLogStatus->disabled();

        try {
            $activityLogStatus->disable();

            Event::fakeFor(function () use ($sunrise, $actor): void {
                $year = AcademicYear::query()->where('name', '2026-27')->firstOrFail();

                if ($year->isClosed()) {
                    return;
                }

                $today = $sunrise->today();
                $yesterday = $today->subDay()->startOfDay();
                $yearStart = $year->starts_on->startOfDay();
                $yearEnd = $year->ends_on->startOfDay();
                $anchorEnd = $yesterday->greaterThan($yearEnd) ? $yearEnd : $yesterday;

                if ($anchorEnd->lessThan($yearStart)) {
                    return;
                }

                $this->ensureDemoHoliday($sunrise, $actor, $year, $yearStart, $anchorEnd);

                $workingDates = $this->collectRecentWorkingDates($sunrise, $year, $yearStart, $anchorEnd);

                if ($workingDates === []) {
                    return;
                }

                $sections = Section::query()
                    ->join('classes', 'classes.id', '=', 'sections.class_id')
                    ->where('sections.academic_year_id', $year->id)
                    ->select('sections.*')
                    ->with('schoolClass:id,name')
                    ->orderBy('classes.sort_order')
                    ->orderBy('sections.name')
                    ->get();

                if ($sections->isEmpty()) {
                    return;
                }

                $existingSessionKeys = AttendanceSession::query()
                    ->where('academic_year_id', $year->id)
                    ->whereIn('date', $workingDates)
                    ->get(['section_id', 'date'])
                    ->mapWithKeys(static fn (AttendanceSession $session): array => [
                        $session->section_id.'|'.$session->date->toDateString() => true,
                    ])
                    ->all();

                // Keep the most recent past working day unmarked for Class 1 - B so "Not marked only" has a past gap.
                $gapDateStr = $workingDates[count($workingDates) - 1];
                $gapSection = $sections->first(
                    static fn (Section $section): bool => $section->schoolClass->name === 'Class 1' && $section->name === 'B',
                ) ?? $sections->first();
                $gapSectionId = $gapSection->id;

                $lowAttendanceEnrollmentId = Enrollment::query()
                    ->where('academic_year_id', $year->id)
                    ->whereHas('student', static function ($query): void {
                        $query->where('admission_no', 'SPS-2026-001');
                    })
                    ->value('id');

                $resolveRegister = app(ResolveRegister::class);
                $takeAttendance = app(TakeAttendance::class);
                $randomizer = new Randomizer(new Mt19937(self::DEMO_ATTENDANCE_SEED));

                foreach ($workingDates as $dayIndex => $dateStr) {
                    foreach ($sections as $section) {
                        if ($section->id === $gapSectionId && $dateStr === $gapDateStr) {
                            continue;
                        }

                        if (isset($existingSessionKeys[$section->id.'|'.$dateStr])) {
                            continue;
                        }

                        $register = $resolveRegister->handle($section, $dateStr);

                        if ($register->rows->isEmpty()) {
                            continue;
                        }

                        $statuses = [];
                        $remarks = [];

                        foreach ($register->rows as $row) {
                            [$status, $remark] = $this->pickDemoAttendanceStatus(
                                $randomizer,
                                $dayIndex,
                                is_string($lowAttendanceEnrollmentId) && $row->enrollmentId === $lowAttendanceEnrollmentId,
                            );

                            $statuses[$row->enrollmentId] = $status->value;

                            if ($remark !== null) {
                                $remarks[$row->enrollmentId] = $remark;
                            }
                        }

                        $takeAttendance->handle(
                            actor: $actor,
                            section: $section,
                            date: $dateStr,
                            statuses: $statuses,
                            expectedVersion: 0,
                            remarks: $remarks,
                        );
                    }
                }
            }, [AttendanceTaken::class]);
        } finally {
            if (! $wasDisabled) {
                $activityLogStatus->enable();
            }

            CurrentSchool::forget();
            setPermissionsTeamId(null);
        }
    }

    /**
     * Seed realistic fee setup, class structures, concessions, transport opt-ins, ~70% Q1-Q2 payments, cancellations, and late fees for Sunrise.
     */
    private function seedSunriseFees(School $sunrise, User $actor): void
    {
        CurrentSchool::set($sunrise);
        setPermissionsTeamId($sunrise->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        $activityLogStatus = app(ActivityLogStatus::class);
        $wasDisabled = $activityLogStatus->disabled();

        try {
            $activityLogStatus->disable();

            Event::fakeFor(function () use ($sunrise, $actor): void {
                $year = AcademicYear::query()->where('name', '2026-27')->firstOrFail();

                if ($year->isClosed()) {
                    return;
                }

                $saveHead = app(SaveFeeHead::class);
                $headSpecs = [
                    ['key' => 'tuition', 'name' => 'Tuition', 'code' => 'TUIT', 'applies_to' => FeeHeadAppliesTo::All, 'optional' => false, 'sort' => 1],
                    ['key' => 'annual', 'name' => 'Annual', 'code' => 'ANN', 'applies_to' => FeeHeadAppliesTo::All, 'optional' => false, 'sort' => 2],
                    ['key' => 'admission', 'name' => 'Admission', 'code' => 'ADM', 'applies_to' => FeeHeadAppliesTo::NewAdmissions, 'optional' => false, 'sort' => 3],
                    ['key' => 'transport', 'name' => 'Transport', 'code' => 'TRANS', 'applies_to' => FeeHeadAppliesTo::All, 'optional' => true, 'sort' => 4],
                    ['key' => 'late', 'name' => 'Late Fee', 'code' => 'LATE', 'applies_to' => FeeHeadAppliesTo::All, 'optional' => false, 'sort' => 5],
                    ['key' => 'bounce', 'name' => 'Cheque Bounce Fee', 'code' => 'BNCE', 'applies_to' => FeeHeadAppliesTo::All, 'optional' => false, 'sort' => 6],
                ];

                /** @var array<string, FeeHead> $heads */
                $heads = [];

                foreach ($headSpecs as $spec) {
                    $heads[$spec['key']] = FeeHead::query()->where('code', $spec['code'])->first()
                        ?? $saveHead->handle(
                            actor: $actor,
                            name: $spec['name'],
                            code: $spec['code'],
                            appliesTo: $spec['applies_to'],
                            isOptional: $spec['optional'],
                            sortOrder: $spec['sort'],
                        );
                }

                $saveInstallment = app(SaveFeeInstallment::class);
                $instSpecs = [
                    ['key' => 'q1', 'name' => 'Q1 (Apr-Jun)', 'due_date' => '2026-04-10', 'sort' => 1],
                    ['key' => 'q2', 'name' => 'Q2 (Jul-Sep)', 'due_date' => '2026-07-10', 'sort' => 2],
                    ['key' => 'q3', 'name' => 'Q3 (Oct-Dec)', 'due_date' => '2026-10-10', 'sort' => 3],
                    ['key' => 'q4', 'name' => 'Q4 (Jan-Mar)', 'due_date' => '2027-01-10', 'sort' => 4],
                ];

                /** @var array<string, FeeInstallment> $installments */
                $installments = [];

                foreach ($instSpecs as $spec) {
                    $installments[$spec['key']] = FeeInstallment::query()
                        ->where('academic_year_id', $year->id)
                        ->where('name', $spec['name'])
                        ->first()
                        ?? $saveInstallment->handle(
                            actor: $actor,
                            academicYear: $year,
                            name: $spec['name'],
                            dueDate: $spec['due_date'],
                            graceDays: 10,
                            lateFeePaise: 25_000,
                            sortOrder: $spec['sort'],
                        );
                }

                $saveStructure = app(SaveFeeStructure::class);
                $activeClasses = SchoolClass::query()->active()->ordered()->get();

                foreach ($activeClasses as $schoolClass) {
                    if (FeeStructureLine::query()->where('academic_year_id', $year->id)->where('class_id', $schoolClass->id)->exists()) {
                        continue;
                    }

                    [$tuitionQuarterPaise, $annualPaise, $admissionPaise] = match (true) {
                        $schoolClass->sort_order <= 3 => [450_000, 300_000, 500_000],
                        $schoolClass->sort_order <= 8 => [550_000, 350_000, 750_000],
                        $schoolClass->sort_order <= 11 => [650_000, 400_000, 850_000],
                        $schoolClass->sort_order <= 13 => [750_000, 450_000, 950_000],
                        default => [850_000, 500_000, 1_000_000],
                    };

                    $lines = [
                        ['fee_head_id' => $heads['annual']->id, 'fee_installment_id' => $installments['q1']->id, 'amount_paise' => $annualPaise],
                        ['fee_head_id' => $heads['admission']->id, 'fee_installment_id' => $installments['q1']->id, 'amount_paise' => $admissionPaise],
                    ];

                    foreach ($installments as $inst) {
                        $lines[] = ['fee_head_id' => $heads['tuition']->id, 'fee_installment_id' => $inst->id, 'amount_paise' => $tuitionQuarterPaise];
                        $lines[] = ['fee_head_id' => $heads['transport']->id, 'fee_installment_id' => $inst->id, 'amount_paise' => 150_000];
                    }

                    $saveStructure->handle($actor, $year, $schoolClass, $lines);
                }

                $saveConcession = app(SaveConcessionType::class);
                $siblingConcession = ConcessionType::query()->where('name', 'Sibling Discount (10%)')->first()
                    ?? $saveConcession->handle(
                        actor: $actor,
                        name: 'Sibling Discount (10%)',
                        kind: ConcessionKind::Percent,
                        value: 1000,
                        feeHeadIds: [$heads['tuition']->id],
                    );

                $rteConcession = ConcessionType::query()->where('name', 'RTE 25% Quota (100% Tuition)')->first()
                    ?? $saveConcession->handle(
                        actor: $actor,
                        name: 'RTE 25% Quota (100% Tuition)',
                        kind: ConcessionKind::Percent,
                        value: 10_000,
                        feeHeadIds: [$heads['tuition']->id],
                    );

                /** @var Collection<int, Enrollment> $enrollments */
                $enrollments = Enrollment::query()
                    ->join('students', 'students.id', '=', 'enrollments.student_id')
                    ->where('enrollments.academic_year_id', $year->id)
                    ->select('enrollments.*')
                    ->with('student:id,admission_no,status')
                    ->orderBy('students.admission_no')
                    ->get();

                if ($enrollments->isEmpty()) {
                    return;
                }

                $siblingGuardianIds = DB::table('student_guardian')
                    ->where('school_id', $sunrise->id)
                    ->where('is_primary', 1)
                    ->groupBy('guardian_id')
                    ->havingRaw('COUNT(*) >= 2')
                    ->pluck('guardian_id')
                    ->all();

                $siblingStudentLookup = $siblingGuardianIds !== []
                    ? array_flip(
                        DB::table('student_guardian')
                            ->where('school_id', $sunrise->id)
                            ->whereIn('guardian_id', $siblingGuardianIds)
                            ->pluck('student_id')
                            ->all(),
                    )
                    : [];

                $existingConcessions = EnrollmentConcession::query()
                    ->whereIn('enrollment_id', $enrollments->pluck('id')->all())
                    ->get(['enrollment_id', 'concession_type_id'])
                    ->mapWithKeys(static fn (EnrollmentConcession $row): array => ["{$row->enrollment_id}|{$row->concession_type_id}" => true])
                    ->all();

                $assignConcession = app(AssignEnrollmentConcession::class);

                foreach ($enrollments as $enrollment) {
                    if (isset($siblingStudentLookup[$enrollment->student_id]) && ! isset($existingConcessions["{$enrollment->id}|{$siblingConcession->id}"])) {
                        $assignConcession->handle($actor, $enrollment, $siblingConcession, 'Verified sibling enrolled in Sunrise');
                        $existingConcessions["{$enrollment->id}|{$siblingConcession->id}"] = true;
                    }
                }

                $rteAssignedIds = [];
                $alreadyRteCount = EnrollmentConcession::query()
                    ->where('concession_type_id', $rteConcession->id)
                    ->whereIn('enrollment_id', $enrollments->pluck('id')->all())
                    ->count();

                foreach ($enrollments as $index => $enrollment) {
                    if ($enrollment->status !== EnrollmentStatus::Active) {
                        continue;
                    }

                    if (isset($siblingStudentLookup[$enrollment->student_id]) || $index === 0) {
                        continue;
                    }

                    if (isset($existingConcessions["{$enrollment->id}|{$rteConcession->id}"])) {
                        $rteAssignedIds[$enrollment->id] = true;

                        continue;
                    }

                    if ($alreadyRteCount < 2) {
                        $assignConcession->handle($actor, $enrollment, $rteConcession, 'State RTE statutory admission quota');
                        $existingConcessions["{$enrollment->id}|{$rteConcession->id}"] = true;
                        $rteAssignedIds[$enrollment->id] = true;
                        $alreadyRteCount++;
                    }
                }

                $existingTransport = EnrollmentOptionalHead::query()
                    ->where('fee_head_id', $heads['transport']->id)
                    ->whereIn('enrollment_id', $enrollments->pluck('id')->all())
                    ->pluck('enrollment_id')
                    ->all();
                $transportLookup = array_flip($existingTransport);
                $transportCount = count($transportLookup);

                $assignOptional = app(AssignEnrollmentOptionalHead::class);

                foreach ($enrollments as $index => $enrollment) {
                    if ($transportCount >= 15) {
                        break;
                    }

                    if (
                        $enrollment->status !== EnrollmentStatus::Active
                        || isset($rteAssignedIds[$enrollment->id])
                        || isset($transportLookup[$enrollment->id])
                        || ($index % 3 !== 0)
                    ) {
                        continue;
                    }

                    $overridePaise = $transportCount >= 13 ? 180_000 : null;
                    $assignOptional->handle($actor, $enrollment, $heads['transport'], $overridePaise);
                    $transportLookup[$enrollment->id] = true;
                    $transportCount++;
                }

                if (FeeCharge::query()->where('academic_year_id', $year->id)->doesntExist()) {
                    app(GenerateFeeCharges::class)->handle($actor, $year);
                }

                $yearStart = $year->starts_on->startOfDay();
                $yearEnd = $year->ends_on->startOfDay();
                $today = $sunrise->today()->startOfDay();
                $anchorDate = $today->greaterThan($yearEnd) ? $yearEnd : ($today->lessThan($yearStart) ? $yearStart : $today);

                $clampDate = static function (CarbonImmutable $candidate) use ($yearStart, $anchorDate): string {
                    if ($candidate->greaterThan($anchorDate)) {
                        return $anchorDate->toDateString();
                    }

                    if ($candidate->lessThan($yearStart)) {
                        return $yearStart->toDateString();
                    }

                    return $candidate->toDateString();
                };

                if (FeeReceipt::query()->where('academic_year_id', $year->id)->doesntExist()) {
                    $q1Q2Charges = FeeCharge::query()
                        ->where('academic_year_id', $year->id)
                        ->whereIn('fee_installment_id', [$installments['q1']->id, $installments['q2']->id])
                        ->whereNull('cancelled_at')
                        ->get()
                        ->groupBy('enrollment_id');

                    $collectPayment = app(CollectFeePayment::class);
                    $cancelReceipt = app(CancelFeeReceipt::class);

                    $eligibleActive = $enrollments->filter(
                        static fn (Enrollment $enrollment): bool => $enrollment->status === EnrollmentStatus::Active
                            && $q1Q2Charges->has($enrollment->id),
                    )->values();

                    $paidCount = 0;
                    $targetFullPayments = 40;
                    $paymentModes = [
                        PaymentMode::Upi,
                        PaymentMode::Cash,
                        PaymentMode::BankTransfer,
                        PaymentMode::Card,
                        PaymentMode::Cheque,
                    ];

                    foreach ($eligibleActive as $idx => $enrollment) {
                        $charges = $q1Q2Charges->get($enrollment->id);

                        if ($charges === null) {
                            continue;
                        }

                        $q1Q2Owed = 0;
                        $q1OnlyOwed = 0;

                        foreach ($charges as $charge) {
                            $owed = $charge->owedPaise();
                            $q1Q2Owed += $owed;

                            if ($charge->fee_installment_id === $installments['q1']->id) {
                                $q1OnlyOwed += $owed;
                            }
                        }

                        if ($q1Q2Owed <= 0) {
                            continue;
                        }

                        if ($paidCount < $targetFullPayments) {
                            // Keep last 4 receipts within today & this month so Dashboard tiles show live collections cleanly.
                            $mode = $paymentModes[$paidCount % count($paymentModes)];
                            $paidOn = match (true) {
                                $paidCount >= ($targetFullPayments - 2) => $anchorDate->toDateString(),
                                $paidCount >= ($targetFullPayments - 4) => $clampDate($anchorDate->subDays(2)),
                                ($paidCount % 2 === 0) => $clampDate(CarbonImmutable::parse('2026-05-12', $anchorDate->getTimezone())),
                                default => $clampDate(CarbonImmutable::parse('2026-08-18', $anchorDate->getTimezone())),
                            };

                            // Leave 2 students partially paid on Q1-Q2 while keeping the rest fully cleared for Q1-Q2.
                            $amountToCollect = ($paidCount >= ($targetFullPayments - 2) && $q1OnlyOwed > 0 && $q1OnlyOwed < $q1Q2Owed)
                                ? $q1OnlyOwed
                                : $q1Q2Owed;

                            $reference = $mode === PaymentMode::Cash ? null : sprintf('%s-DEMO-%04d', strtoupper($mode->value), $idx + 1);
                            $bankName = $mode === PaymentMode::Cheque ? 'State Bank of India' : null;
                            $chequeDate = $mode === PaymentMode::Cheque
                                ? $clampDate(CarbonImmutable::parse($paidOn, $anchorDate->getTimezone())->subDay())
                                : null;

                            $collectPayment->handle(
                                actor: $actor,
                                enrollment: $enrollment,
                                amountPaise: $amountToCollect,
                                paymentMode: $mode,
                                paidOn: $paidOn,
                                idempotencyKey: strtolower((string) Str::ulid()),
                                reference: $reference,
                                bankName: $bankName,
                                chequeDate: $chequeDate,
                            );

                            $paidCount++;

                            continue;
                        }

                        if ($paidCount === $targetFullPayments) {
                            $cashCancelReceipt = $collectPayment->handle(
                                actor: $actor,
                                enrollment: $enrollment,
                                amountPaise: $q1Q2Owed,
                                paymentMode: PaymentMode::Cash,
                                paidOn: $clampDate($anchorDate->subDay()),
                                idempotencyKey: strtolower((string) Str::ulid()),
                            );
                            $cancelReceipt->handle(
                                actor: $actor,
                                receipt: $cashCancelReceipt,
                                reason: 'Recorded under wrong mode at counter',
                                addBounceCharge: false,
                            );
                            $paidCount++;

                            continue;
                        }

                        if ($paidCount === $targetFullPayments + 1) {
                            $chequePaidOn = $clampDate($anchorDate->subDays(3));
                            $chequeCancelReceipt = $collectPayment->handle(
                                actor: $actor,
                                enrollment: $enrollment,
                                amountPaise: $q1Q2Owed,
                                paymentMode: PaymentMode::Cheque,
                                paidOn: $chequePaidOn,
                                idempotencyKey: strtolower((string) Str::ulid()),
                                reference: 'CHQ-408211',
                                bankName: 'HDFC Bank',
                                chequeDate: $clampDate(CarbonImmutable::parse($chequePaidOn, $anchorDate->getTimezone())->subDay()),
                            );
                            $cancelReceipt->handle(
                                actor: $actor,
                                receipt: $chequeCancelReceipt,
                                reason: 'Cheque returned unpaid due to insufficient funds',
                                addBounceCharge: true,
                                bounceFeeHead: $heads['bounce'],
                                bounceAmountPaise: 25_000,
                            );
                            $paidCount++;

                            break;
                        }
                    }
                }

                $q1GraceEnd = $installments['q1']->due_date->addDays($installments['q1']->grace_days);

                if (
                    FeeCharge::query()->where('academic_year_id', $year->id)->where('kind', FeeChargeKind::LateFee)->doesntExist()
                    && $anchorDate->greaterThan($q1GraceEnd)
                ) {
                    app(ApplyLateFees::class)->handle(
                        actor: $actor,
                        academicYear: $year,
                        asOfDate: $anchorDate->toDateString(),
                        lateFeeHead: $heads['late'],
                        installment: $installments['q1'],
                    );
                }
            }, [FeePaymentReceived::class]);
        } finally {
            if (! $wasDisabled) {
                $activityLogStatus->enable();
            }

            CurrentSchool::forget();
            setPermissionsTeamId(null);
        }
    }

    /**
     * Create one demo holiday (Diwali) inside the open academic year when none exists yet.
     */
    private function ensureDemoHoliday(
        School $sunrise,
        User $actor,
        AcademicYear $year,
        CarbonImmutable $yearStart,
        CarbonImmutable $anchorEnd,
    ): void {
        if (Holiday::query()->where('academic_year_id', $year->id)->exists()) {
            return;
        }

        $createHoliday = app(CreateHoliday::class);
        $diwaliDate = CarbonImmutable::createFromFormat('!Y-m-d', self::DEMO_DIWALI_DATE, IndianDate::TIMEZONE);
        $windowStart = $anchorEnd->subDays(35);

        if ($windowStart->lessThan($yearStart)) {
            $windowStart = $yearStart;
        }

        if (
            $diwaliDate instanceof CarbonImmutable
            && $diwaliDate->greaterThanOrEqualTo($windowStart)
            && $diwaliDate->lessThanOrEqualTo($anchorEnd)
            && AttendanceSession::query()->where('date', self::DEMO_DIWALI_DATE)->doesntExist()
        ) {
            $createHoliday->handle($actor, [
                'academic_year_id' => $year->id,
                'date' => self::DEMO_DIWALI_DATE,
                'name' => 'Diwali',
            ]);

            return;
        }

        $candidate = $anchorEnd->subDays(9);

        if ($candidate->lessThan($yearStart)) {
            $candidate = $anchorEnd;
        }

        while ($candidate->greaterThanOrEqualTo($yearStart)) {
            $candidateStr = $candidate->toDateString();

            if (
                ! $sunrise->isWeeklyOff($candidate)
                && AttendanceSession::query()->where('date', $candidateStr)->doesntExist()
            ) {
                $createHoliday->handle($actor, [
                    'academic_year_id' => $year->id,
                    'date' => $candidateStr,
                    'name' => 'Diwali',
                ]);

                return;
            }

            $candidate = $candidate->subDay();
        }
    }

    /**
     * Collect up to 30 working dates strictly before today in chronological order, skipping weekly offs and holidays.
     *
     * @return list<string>
     */
    private function collectRecentWorkingDates(
        School $sunrise,
        AcademicYear $year,
        CarbonImmutable $yearStart,
        CarbonImmutable $anchorEnd,
    ): array {
        $holidayDates = Holiday::query()
            ->where('academic_year_id', $year->id)
            ->pluck('date')
            ->map(static fn ($date): string => CarbonImmutable::parse($date)->toDateString())
            ->all();

        $holidayLookup = array_flip($holidayDates);

        /** @var list<string> $dates */
        $dates = [];
        $cursor = $anchorEnd;

        while (count($dates) < self::DEMO_ATTENDANCE_WORKING_DAYS && $cursor->greaterThanOrEqualTo($yearStart)) {
            $dateStr = $cursor->toDateString();

            if (! $sunrise->isWeeklyOff($cursor) && ! isset($holidayLookup[$dateStr])) {
                $dates[] = $dateStr;
            }

            $cursor = $cursor->subDay();
        }

        return array_reverse($dates);
    }

    /**
     * Pick a deterministic attendance status (~90/4/3/2/1 spread, and ~70% for the showcase low-attendance student).
     *
     * @return array{0: AttendanceStatus, 1: string|null}
     */
    private function pickDemoAttendanceStatus(Randomizer $randomizer, int $dayIndex, bool $isLowAttendanceStudent): array
    {
        if ($isLowAttendanceStudent) {
            // Over 30 days: 19 Present + 1 Late + 2 Half day (21.0 weight) + 6 Absent + 2 Leave = 70.0%.
            if ($dayIndex === 4 || $dayIndex === 24) {
                return [AttendanceStatus::Leave, $dayIndex === 4 ? 'Family wedding' : 'Medical leave'];
            }

            if ($dayIndex === 9 || $dayIndex === 19) {
                return [AttendanceStatus::HalfDay, 'Doctor appointment'];
            }

            if ($dayIndex === 14) {
                return [AttendanceStatus::Late, 'Bus delayed'];
            }

            if ($dayIndex % 10 === 2 || $dayIndex % 10 === 7) {
                return [AttendanceStatus::Absent, $dayIndex % 20 === 2 ? 'Fever' : 'Out of station'];
            }

            return [AttendanceStatus::Present, null];
        }

        $roll = $randomizer->getInt(1, 100);

        return match (true) {
            $roll <= 90 => [AttendanceStatus::Present, null],
            $roll <= 94 => [AttendanceStatus::Absent, $roll === 91 ? 'Fever' : null],
            $roll <= 97 => [AttendanceStatus::Late, $roll === 95 ? 'Bus delayed' : null],
            $roll <= 99 => [AttendanceStatus::HalfDay, $roll === 98 ? 'Doctor appointment' : null],
            default => [AttendanceStatus::Leave, 'Medical leave'],
        };
    }

    /**
     * Provide distinct secondary first names when reusing base family entries across 60 students.
     */
    private function alternateFirstName(Gender $gender, int $number): string
    {
        $maleNames = ['Vivaan', 'Aditya', 'Reyansh', 'Atharv', 'Shaurya', 'Kabir', 'Om', 'Rishabh', 'Parth', 'Naman', 'Kunal', 'Varun', 'Dev', 'Tejas', 'Tarun', 'Nikhil', 'Samar', 'Mihir'];
        $femaleNames = ['Aadhya', 'Siya', 'Pari', 'Navya', 'Ira', 'Myra', 'Nitya', 'Aarohi', 'Riya', 'Saanvi', 'Avni', 'Tisha', 'Jiya', 'Khushi', 'Shruti', 'Mehak', 'Priyal', 'Anvi'];

        $pool = $gender === Gender::Female ? $femaleNames : $maleNames;

        return $pool[$number % count($pool)];
    }

    /**
     * Provide distinct secondary parent first names when reusing surname templates across families.
     */
    private function alternateParentFirstName(bool $isFather, int $number): string
    {
        $fathers = ['Rakesh', 'Sanjay', 'Vijay', 'Sunil', 'Mahesh', 'Dinesh', 'Naveen', 'Ashok', 'Amit', 'Pradeep', 'Girish', 'Ravi', 'Mukesh', 'Tarun', 'Narendra', 'Harish', 'Kishore', 'Uday'];
        $mothers = ['Sunita', 'Anita', 'Rekha', 'Geeta', 'Seema', 'Deepa', 'Lata', 'Shobha', 'Vandana', 'Alka', 'Asha', 'Bharti', 'Nirmala', 'Suman', 'Archana', 'Kalpana', 'Jyoti', 'Urmila'];

        $pool = $isFather ? $fathers : $mothers;

        return $pool[$number % count($pool)];
    }

    /**
     * Find or create a verified demo user without overwriting existing passwords.
     */
    private function ensureUser(string $name, string $email): User
    {
        $user = User::where('email', $email)->first();

        if ($user instanceof User) {
            return $user;
        }

        $user = new User([
            'name' => $name,
            'email' => $email,
            'password' => 'test@123',
        ]);
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    /**
     * Find or create a school by name with explicit non-fillable status and trial bounds.
     */
    private function ensureSchool(
        string $name,
        SchoolStatus $status,
        SchoolBoard $board,
        string $city,
        IndianState $state,
        string $pincode,
        ?CarbonInterface $trialEndsAt = null,
    ): School {
        $school = School::withTrashed()->where('name', $name)->first();

        if ($school instanceof School) {
            if ($school->trashed()) {
                $school->restore();
            }

            return $school;
        }

        $school = new School([
            'name' => $name,
            'board' => $board,
            'city' => $city,
            'state' => $state,
            'pincode' => $pincode,
        ]);
        $school->status = $status;
        $school->trial_ends_at = $trialEndsAt;
        $school->save();

        return $school;
    }

    /**
     * Find or create a membership for a user and school, and optionally assign a school role.
     */
    private function ensureMembership(
        User $user,
        School $school,
        MembershipStatus $status,
        ?SchoolRole $role = null,
    ): Membership {
        $membership = Membership::where('school_id', $school->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $membership instanceof Membership) {
            $membership = new Membership([
                'joined_at' => now(),
            ]);
            $membership->school_id = $school->id;
            $membership->user_id = $user->id;
            $membership->save();
        }

        if ($status === MembershipStatus::Disabled && $membership->isActive()) {
            $membership->disable();
        } elseif ($status === MembershipStatus::Active && ! $membership->isActive()) {
            $membership->activate();
        }

        if ($role !== null) {
            setPermissionsTeamId($school->id);
            if (! $user->hasRole($role->value)) {
                $user->assignRole($role->value);
            }
        }

        return $membership;
    }
}
