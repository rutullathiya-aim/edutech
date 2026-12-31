<?php

namespace Database\Seeders;

use App\Actions\Attendance\ResolveRegister;
use App\Actions\Attendance\TakeAttendance;
use App\Actions\Exams\CreateExam;
use App\Actions\Exams\Data\MarksSheetRow;
use App\Actions\Exams\LockExam;
use App\Actions\Exams\ResolveMarksSheet;
use App\Actions\Exams\SaveExamMarks;
use App\Actions\Exams\SaveExamPaper;
use App\Actions\Exams\UpdateExamClassScale;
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
use App\Actions\GradeScales\AddStandardGradeScale;
use App\Actions\GradeScales\CreateGradeScale;
use App\Actions\Holidays\CreateHoliday;
use App\Actions\Students\AdmitStudent;
use App\Actions\Students\AttachGuardian;
use App\Enums\AttendanceStatus;
use App\Enums\BloodGroup;
use App\Enums\ConcessionKind;
use App\Enums\EnrollmentStatus;
use App\Enums\ExamTerm;
use App\Enums\FeeChargeKind;
use App\Enums\FeeHeadAppliesTo;
use App\Enums\Gender;
use App\Enums\GuardianRelationship;
use App\Enums\HolidayType;
use App\Enums\IndianState;
use App\Enums\LeavingReason;
use App\Enums\MembershipStatus;
use App\Enums\PaymentMode;
use App\Enums\Religion;
use App\Enums\SchoolBoard;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Enums\SocialCategory;
use App\Enums\StudentStatus;
use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use App\Events\FeePaymentReceived;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\ConcessionType;
use App\Models\Enrollment;
use App\Models\EnrollmentConcession;
use App\Models\EnrollmentOptionalHead;
use App\Models\Exam;
use App\Models\ExamClass;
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
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\Subject;
use App\Models\User;
use App\Support\ExamMarkCell;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Spatie\Activitylog\Support\ActivityLogStatus;
use Throwable;

/**
 * @phpstan-type BulkSeedContext array{actor: User, randomizer: Randomizer, number: int, families: array<int, array{template: int, father_id: string, mother_id: string|null, address: string, children: int}>, rolls: array<string, int>, sizes: array<string, int>}
 */
class DemoSeeder extends Seeder
{
    /**
     * Multi-regional Indian first names and surnames paired deterministically for 90 demo students.
     *
     * @var list<array{first: string, surname: string, father_first: string, mother_first: string, gender: Gender, city: string, state: IndianState, tongue: string, religion: Religion, category: SocialCategory}>
     */
    private const array FAMILY_CATALOG = [
        ['first' => 'Aarav', 'surname' => 'Patel', 'father_first' => 'Rajesh', 'mother_first' => 'Kiran', 'gender' => Gender::Male, 'city' => 'Ahmedabad', 'state' => IndianState::Gujarat, 'tongue' => 'Gujarati', 'religion' => Religion::Hindu, 'category' => SocialCategory::General],
        ['first' => 'Kavya', 'surname' => 'Sharma', 'father_first' => 'Manoj', 'mother_first' => 'Priya', 'gender' => Gender::Female, 'city' => 'Jaipur', 'state' => IndianState::Rajasthan, 'tongue' => 'Hindi', 'religion' => Religion::Hindu, 'category' => SocialCategory::General],
        ['first' => 'Ishaan', 'surname' => 'Verma', 'father_first' => 'Alok', 'mother_first' => 'Neha', 'gender' => Gender::Male, 'city' => 'Lucknow', 'state' => IndianState::UttarPradesh, 'tongue' => 'Hindi', 'religion' => Religion::Hindu, 'category' => SocialCategory::Obc],
        ['first' => 'Nandini', 'surname' => 'Reddy', 'father_first' => 'Srinivas', 'mother_first' => 'Padma', 'gender' => Gender::Female, 'city' => 'Hyderabad', 'state' => IndianState::Telangana, 'tongue' => 'Telugu', 'religion' => Religion::Hindu, 'category' => SocialCategory::General],
        ['first' => 'Ananya', 'surname' => 'Iyer', 'father_first' => 'Subramanian', 'mother_first' => 'Lakshmi', 'gender' => Gender::Female, 'city' => 'Chennai', 'state' => IndianState::TamilNadu, 'tongue' => 'Tamil', 'religion' => Religion::Hindu, 'category' => SocialCategory::General],
        ['first' => 'Harpreet', 'surname' => 'Singh', 'father_first' => 'Gurmeet', 'mother_first' => 'Simran', 'gender' => Gender::Male, 'city' => 'Chandigarh', 'state' => IndianState::Punjab, 'tongue' => 'Punjabi', 'religion' => Religion::Sikh, 'category' => SocialCategory::General],
        ['first' => 'Sneha', 'surname' => 'Kulkarni', 'father_first' => 'Prashant', 'mother_first' => 'Ashwini', 'gender' => Gender::Female, 'city' => 'Pune', 'state' => IndianState::Maharashtra, 'tongue' => 'Marathi', 'religion' => Religion::Hindu, 'category' => SocialCategory::General],
        ['first' => 'Aaron', 'surname' => "D'Souza", 'father_first' => 'Francis', 'mother_first' => 'Maria', 'gender' => Gender::Male, 'city' => 'Panaji', 'state' => IndianState::Goa, 'tongue' => 'Konkani', 'religion' => Religion::Christian, 'category' => SocialCategory::General],
        ['first' => 'Arjun', 'surname' => 'Deshmukh', 'father_first' => 'Nitin', 'mother_first' => 'Swati', 'gender' => Gender::Male, 'city' => 'Nagpur', 'state' => IndianState::Maharashtra, 'tongue' => 'Marathi', 'religion' => Religion::Hindu, 'category' => SocialCategory::Obc],
        ['first' => 'Zoya', 'surname' => 'Khan', 'father_first' => 'Imran', 'mother_first' => 'Farhana', 'gender' => Gender::Female, 'city' => 'Bhopal', 'state' => IndianState::MadhyaPradesh, 'tongue' => 'Urdu', 'religion' => Religion::Muslim, 'category' => SocialCategory::Obc],
        ['first' => 'Ritvik', 'surname' => 'Banerjee', 'father_first' => 'Soumen', 'mother_first' => 'Anindita', 'gender' => Gender::Male, 'city' => 'Kolkata', 'state' => IndianState::WestBengal, 'tongue' => 'Bengali', 'religion' => Religion::Hindu, 'category' => SocialCategory::General],
        ['first' => 'Tanvi', 'surname' => 'Joshi', 'father_first' => 'Hemant', 'mother_first' => 'Meera', 'gender' => Gender::Female, 'city' => 'Dehradun', 'state' => IndianState::Uttarakhand, 'tongue' => 'Hindi', 'religion' => Religion::Hindu, 'category' => SocialCategory::General],
        ['first' => 'Pranav', 'surname' => 'Menon', 'father_first' => 'Gopal', 'mother_first' => 'Radha', 'gender' => Gender::Male, 'city' => 'Kochi', 'state' => IndianState::Kerala, 'tongue' => 'Malayalam', 'religion' => Religion::Hindu, 'category' => SocialCategory::General],
        ['first' => 'Sana', 'surname' => 'Shaikh', 'father_first' => 'Tariq', 'mother_first' => 'Shabnam', 'gender' => Gender::Female, 'city' => 'Surat', 'state' => IndianState::Gujarat, 'tongue' => 'Gujarati', 'religion' => Religion::Muslim, 'category' => SocialCategory::Obc],
        ['first' => 'Meera', 'surname' => 'Nair', 'father_first' => 'Suresh', 'mother_first' => 'Geetha', 'gender' => Gender::Female, 'city' => 'Thiruvananthapuram', 'state' => IndianState::Kerala, 'tongue' => 'Malayalam', 'religion' => Religion::Hindu, 'category' => SocialCategory::General],
        ['first' => 'Devansh', 'surname' => 'Gupta', 'father_first' => 'Pankaj', 'mother_first' => 'Ritu', 'gender' => Gender::Male, 'city' => 'Delhi', 'state' => IndianState::Delhi, 'tongue' => 'Hindi', 'religion' => Religion::Hindu, 'category' => SocialCategory::General],
        ['first' => 'Rhea', 'surname' => "D'Souza", 'father_first' => 'Peter', 'mother_first' => 'Claire', 'gender' => Gender::Female, 'city' => 'Mumbai', 'state' => IndianState::Maharashtra, 'tongue' => 'English', 'religion' => Religion::Christian, 'category' => SocialCategory::General],
        ['first' => 'Karthik', 'surname' => 'Pillai', 'father_first' => 'Raghavan', 'mother_first' => 'Usha', 'gender' => Gender::Male, 'city' => 'Madurai', 'state' => IndianState::TamilNadu, 'tongue' => 'Tamil', 'religion' => Religion::Hindu, 'category' => SocialCategory::Sc],
        ['first' => 'Nisha', 'surname' => 'Rao', 'father_first' => 'Venkat', 'mother_first' => 'Sarita', 'gender' => Gender::Female, 'city' => 'Bengaluru', 'state' => IndianState::Karnataka, 'tongue' => 'Kannada', 'religion' => Religion::Hindu, 'category' => SocialCategory::General],
        ['first' => 'Kabir', 'surname' => 'Mehta', 'father_first' => 'Sandeep', 'mother_first' => 'Pooja', 'gender' => Gender::Male, 'city' => 'Vadodara', 'state' => IndianState::Gujarat, 'tongue' => 'Gujarati', 'religion' => Religion::Jain, 'category' => SocialCategory::General],
        ['first' => 'Aditi', 'surname' => 'Singh', 'father_first' => 'Harish', 'mother_first' => 'Kavita', 'gender' => Gender::Female, 'city' => 'Patna', 'state' => IndianState::Bihar, 'tongue' => 'Hindi', 'religion' => Religion::Hindu, 'category' => SocialCategory::Obc],
        ['first' => 'Siddharth', 'surname' => 'Chatterjee', 'father_first' => 'Debashish', 'mother_first' => 'Mitali', 'gender' => Gender::Male, 'city' => 'Howrah', 'state' => IndianState::WestBengal, 'tongue' => 'Bengali', 'religion' => Religion::Hindu, 'category' => SocialCategory::General],
        ['first' => 'Lakshmi', 'surname' => 'Reddy', 'father_first' => 'Rameshwar', 'mother_first' => 'Sujata', 'gender' => Gender::Female, 'city' => 'Vijayawada', 'state' => IndianState::AndhraPradesh, 'tongue' => 'Telugu', 'religion' => Religion::Hindu, 'category' => SocialCategory::General],
        ['first' => 'Farhan', 'surname' => 'Khan', 'father_first' => 'Salman', 'mother_first' => 'Nadia', 'gender' => Gender::Male, 'city' => 'Indore', 'state' => IndianState::MadhyaPradesh, 'tongue' => 'Hindi', 'religion' => Religion::Muslim, 'category' => SocialCategory::Obc],
        ['first' => 'Pallavi', 'surname' => 'Das', 'father_first' => 'Bimal', 'mother_first' => 'Smita', 'gender' => Gender::Female, 'city' => 'Bhubaneswar', 'state' => IndianState::Odisha, 'tongue' => 'Odia', 'religion' => Religion::Hindu, 'category' => SocialCategory::Sc],
        ['first' => 'Yash', 'surname' => 'Bhat', 'father_first' => 'Keshav', 'mother_first' => 'Sharda', 'gender' => Gender::Male, 'city' => 'Jammu', 'state' => IndianState::JammuAndKashmir, 'tongue' => 'Hindi', 'religion' => Religion::Hindu, 'category' => SocialCategory::St],
        ['first' => 'Nikhil', 'surname' => 'Parmar', 'father_first' => 'Dinesh', 'mother_first' => 'Bhavna', 'gender' => Gender::Male, 'city' => 'Rajkot', 'state' => IndianState::Gujarat, 'tongue' => 'Gujarati', 'religion' => Religion::Hindu, 'category' => SocialCategory::Sc],
        ['first' => 'Tanya', 'surname' => 'Gogoi', 'father_first' => 'Pradip', 'mother_first' => 'Rina', 'gender' => Gender::Female, 'city' => 'Guwahati', 'state' => IndianState::Assam, 'tongue' => 'Assamese', 'religion' => Religion::Hindu, 'category' => SocialCategory::St],
    ];

    /**
     * Sibling overrides pointing later demo students to earlier seeded father accounts.
     *
     * @var array<int, array{sibling_of_index: int, first: string, gender: Gender}>
     */
    private const array SIBLING_OVERRIDES = [
        16 => ['sibling_of_index' => 0, 'first' => 'Diya', 'gender' => Gender::Female],     // Patel siblings (Nursery-A & UKG-B)
        22 => ['sibling_of_index' => 4, 'first' => 'Rohan', 'gender' => Gender::Male],     // Iyer siblings (Nursery-B & Class 1-B)
        31 => ['sibling_of_index' => 9, 'first' => 'Ayaan', 'gender' => Gender::Male],     // Khan siblings (LKG-B & Class 3-A)
        43 => ['sibling_of_index' => 14, 'first' => 'Vikram', 'gender' => Gender::Male],   // Nair siblings (UKG-A & Class 5-A)
        58 => ['sibling_of_index' => 7, 'first' => 'Rachel', 'gender' => Gender::Female],  // D'Souza siblings (LKG-A & Class 7-B)
        73 => ['sibling_of_index' => 13, 'first' => 'Zainab', 'gender' => Gender::Female], // Shaikh siblings (UKG-A & Class 10-A)
    ];

    /**
     * Student indices (0-based out of 90) left without roll numbers to illustrate unassigned state.
     *
     * @var list<int>
     */
    private const array UNASSIGNED_ROLL_INDICES = [3, 21, 44, 67, 83];

    /**
     * Student indices (0-based out of 90) transitioned to status Left.
     *
     * @var list<int>
     */
    private const array LEFT_STUDENT_INDICES = [11, 52, 79];

    /**
     * Student indices (0-based out of 90) admitted laterally in 2026-27 with previous school details.
     *
     * @var array<int, array{previous_school: string, tc_prefix: string}>
     */
    private const array LATERAL_TRANSFER_INDICES = [
        28 => ['previous_school' => 'Kendriya Vidyalaya Ahmedabad', 'tc_prefix' => 'KV-AHM-2026'],
        61 => ['previous_school' => 'Delhi Public School Gandhinagar', 'tc_prefix' => 'DPS-GNR-2026'],
    ];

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
     * Five academic years seeded per demo school (three historical closed, one prior open, one current).
     *
     * @var list<array{name: string, start_year: int, starts_on: string, ends_on: string, is_current: bool, closed_at: string|null}>
     */
    private const array DEMO_ACADEMIC_YEARS = [
        ['name' => '2022-23', 'start_year' => 2022, 'starts_on' => '2022-04-01', 'ends_on' => '2023-03-31', 'is_current' => false, 'closed_at' => '2023-04-15 18:00:00'],
        ['name' => '2023-24', 'start_year' => 2023, 'starts_on' => '2023-04-01', 'ends_on' => '2024-03-31', 'is_current' => false, 'closed_at' => '2024-04-15 18:00:00'],
        ['name' => '2024-25', 'start_year' => 2024, 'starts_on' => '2024-04-01', 'ends_on' => '2025-03-31', 'is_current' => false, 'closed_at' => '2025-04-15 18:00:00'],
        ['name' => '2025-26', 'start_year' => 2025, 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false, 'closed_at' => null],
        ['name' => '2026-27', 'start_year' => 2026, 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true, 'closed_at' => null],
    ];

    /**
     * Realistic scholastic and co-scholastic subjects seeded per demo school (including two inactive entries).
     *
     * @var list<array{name: string, code: string, kind: SubjectKind, status: SubjectStatus}>
     */
    private const array DEMO_SUBJECTS = [
        ['name' => 'English', 'code' => 'ENG', 'kind' => SubjectKind::Scholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Hindi', 'code' => 'HIN', 'kind' => SubjectKind::Scholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Mathematics', 'code' => 'MATH', 'kind' => SubjectKind::Scholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Environmental Studies', 'code' => 'EVS', 'kind' => SubjectKind::Scholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Science', 'code' => 'SCI', 'kind' => SubjectKind::Scholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Social Science', 'code' => 'SST', 'kind' => SubjectKind::Scholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Physics', 'code' => 'PHY', 'kind' => SubjectKind::Scholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Chemistry', 'code' => 'CHEM', 'kind' => SubjectKind::Scholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Biology', 'code' => 'BIO', 'kind' => SubjectKind::Scholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Accountancy', 'code' => 'ACC', 'kind' => SubjectKind::Scholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Computer Science', 'code' => 'CS', 'kind' => SubjectKind::Scholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Sanskrit', 'code' => 'SAN', 'kind' => SubjectKind::Scholastic, 'status' => SubjectStatus::Inactive],
        ['name' => 'Art & Craft', 'code' => 'ART', 'kind' => SubjectKind::CoScholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Music & Dance', 'code' => 'MUS', 'kind' => SubjectKind::CoScholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Physical Education', 'code' => 'PE', 'kind' => SubjectKind::CoScholastic, 'status' => SubjectStatus::Active],
        ['name' => 'Photography Club', 'code' => 'PHOT', 'kind' => SubjectKind::CoScholastic, 'status' => SubjectStatus::Inactive],
    ];

    /**
     * Full teaching and administrative staff roster seeded for Sunrise Public School.
     *
     * @var list<array{name: string, email: string, mobile: string, role: SchoolRole, status: MembershipStatus}>
     */
    private const array DEMO_SUNRISE_STAFF = [
        ['name' => 'Kavita Kulkarni', 'email' => 'kavita.admin@sunrise.demo.test', 'mobile' => '+919825010001', 'role' => SchoolRole::Admin, 'status' => MembershipStatus::Active],
        ['name' => 'Rameshwar Iyer', 'email' => 'ramesh.accounts@sunrise.demo.test', 'mobile' => '+919825010002', 'role' => SchoolRole::Accountant, 'status' => MembershipStatus::Active],
        ['name' => 'Neha Agarwal', 'email' => 'neha.accounts@sunrise.demo.test', 'mobile' => '+919825010003', 'role' => SchoolRole::Accountant, 'status' => MembershipStatus::Active],
        ['name' => 'Sneha Joshi', 'email' => 'sneha.joshi@sunrise.demo.test', 'mobile' => '+919825010004', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Vikram Nair', 'email' => 'vikram.nair@sunrise.demo.test', 'mobile' => '+919825010005', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Pooja Verma', 'email' => 'pooja.verma@sunrise.demo.test', 'mobile' => '+919825010006', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Arvind Patel', 'email' => 'arvind.patel@sunrise.demo.test', 'mobile' => '+919825010007', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Meenakshi Rao', 'email' => 'meenakshi.rao@sunrise.demo.test', 'mobile' => '+919825010008', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Sanjay Gupta', 'email' => 'sanjay.gupta@sunrise.demo.test', 'mobile' => '+919825010009', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Farhan Siddiqui', 'email' => 'farhan.siddiqui@sunrise.demo.test', 'mobile' => '+919825010010', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Anindita Sen', 'email' => 'anindita.sen@sunrise.demo.test', 'mobile' => '+919825010011', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Prashant Menon', 'email' => 'prashant.menon@sunrise.demo.test', 'mobile' => '+919825010012', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Bhavna Parmar', 'email' => 'bhavna.parmar@sunrise.demo.test', 'mobile' => '+919825010013', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Harish Chauhan', 'email' => 'harish.chauhan@sunrise.demo.test', 'mobile' => '+919825010014', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Divya Bansal', 'email' => 'divya.bansal@sunrise.demo.test', 'mobile' => '+919825010015', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Manpreet Kaur', 'email' => 'manpreet.kaur@sunrise.demo.test', 'mobile' => '+919825010016', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Nitin Tiwari', 'email' => 'nitin.tiwari@sunrise.demo.test', 'mobile' => '+919825010017', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Suresh Malhotra', 'email' => 'suresh.former@sunrise.demo.test', 'mobile' => '+919825010018', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Disabled],
        ['name' => 'Alka Trivedi', 'email' => 'alka.former@sunrise.demo.test', 'mobile' => '+919825010019', 'role' => SchoolRole::Accountant, 'status' => MembershipStatus::Disabled],
    ];

    /**
     * Pending and expired staff invitations seeded for Sunrise Public School.
     *
     * @var list<array{name: string, email: string, mobile: string|null, role: SchoolRole, expires_in_days: int}>
     */
    private const array DEMO_SUNRISE_INVITATIONS = [
        ['name' => 'Radhika Sharma', 'email' => 'radhika.pending@sunrise.demo.test', 'mobile' => '+919825010020', 'role' => SchoolRole::Teacher, 'expires_in_days' => 5],
        ['name' => 'Deepak Krishnan', 'email' => 'deepak.pending@sunrise.demo.test', 'mobile' => '+919825010021', 'role' => SchoolRole::Accountant, 'expires_in_days' => 6],
        ['name' => 'Swati Kulkarni', 'email' => 'swati.expired@sunrise.demo.test', 'mobile' => null, 'role' => SchoolRole::Teacher, 'expires_in_days' => -2],
    ];

    /**
     * Staff roster for St. Xavier's High School.
     *
     * @var list<array{name: string, email: string, mobile: string, role: SchoolRole, status: MembershipStatus}>
     */
    private const array DEMO_ST_XAVIERS_STAFF = [
        ['name' => "Father Thomas D'Souza", 'email' => 'thomas.owner@stxaviers.demo.test', 'mobile' => '+919820110001', 'role' => SchoolRole::Owner, 'status' => MembershipStatus::Active],
        ['name' => 'Mariam Fernandes', 'email' => 'mariam.admin@stxaviers.demo.test', 'mobile' => '+919820110002', 'role' => SchoolRole::Admin, 'status' => MembershipStatus::Active],
        ['name' => 'Anjali Menon', 'email' => 'anjali.accounts@stxaviers.demo.test', 'mobile' => '+919820110003', 'role' => SchoolRole::Accountant, 'status' => MembershipStatus::Active],
        ['name' => 'Rohan Bhatia', 'email' => 'rohan.bhatia@stxaviers.demo.test', 'mobile' => '+919820110004', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Claire Fernandes', 'email' => 'claire.fernandes@stxaviers.demo.test', 'mobile' => '+919820110005', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Siddharth Gokhale', 'email' => 'siddharth.gokhale@stxaviers.demo.test', 'mobile' => '+919820110006', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
    ];

    /**
     * Staff roster for Green Valley Academy.
     *
     * @var list<array{name: string, email: string, mobile: string, role: SchoolRole, status: MembershipStatus}>
     */
    private const array DEMO_GREEN_VALLEY_STAFF = [
        ['name' => 'Vikramaditya Singh', 'email' => 'owner@greenvalley.demo.test', 'mobile' => '+919814010001', 'role' => SchoolRole::Owner, 'status' => MembershipStatus::Active],
        ['name' => 'Pallavi Deshpande', 'email' => 'pallavi.teacher@greenvalley.demo.test', 'mobile' => '+919814010002', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Gaurav Saxena', 'email' => 'gaurav.teacher@greenvalley.demo.test', 'mobile' => '+919814010003', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Active],
        ['name' => 'Leena Kapoor', 'email' => 'leena.former@greenvalley.demo.test', 'mobile' => '+919814010004', 'role' => SchoolRole::Teacher, 'status' => MembershipStatus::Disabled],
    ];

    /**
     * Single-day general holidays and multi-day vacations per academic year (keep 2026-10-15..2026-11-29 clear except Diwali on 2026-11-08).
     *
     * @var array<string, list<array{name: string, starts_on: string, ends_on: string, type: HolidayType}>>
     */
    private const array DEMO_YEAR_HOLIDAYS = [
        '2022-23' => [
            ['name' => 'Summer Vacation', 'starts_on' => '2022-05-01', 'ends_on' => '2022-05-31', 'type' => HolidayType::Vacation],
            ['name' => 'Independence Day', 'starts_on' => '2022-08-15', 'ends_on' => '2022-08-15', 'type' => HolidayType::General],
            ['name' => 'Gandhi Jayanti', 'starts_on' => '2022-10-02', 'ends_on' => '2022-10-02', 'type' => HolidayType::General],
            ['name' => 'Diwali Break', 'starts_on' => '2022-10-22', 'ends_on' => '2022-10-26', 'type' => HolidayType::Vacation],
            ['name' => 'Winter Vacation', 'starts_on' => '2022-12-25', 'ends_on' => '2023-01-03', 'type' => HolidayType::Vacation],
            ['name' => 'Makar Sankranti', 'starts_on' => '2023-01-14', 'ends_on' => '2023-01-14', 'type' => HolidayType::General],
            ['name' => 'Republic Day', 'starts_on' => '2023-01-26', 'ends_on' => '2023-01-26', 'type' => HolidayType::General],
            ['name' => 'Holi', 'starts_on' => '2023-03-08', 'ends_on' => '2023-03-08', 'type' => HolidayType::General],
        ],
        '2023-24' => [
            ['name' => 'Summer Vacation', 'starts_on' => '2023-05-01', 'ends_on' => '2023-05-31', 'type' => HolidayType::Vacation],
            ['name' => 'Independence Day', 'starts_on' => '2023-08-15', 'ends_on' => '2023-08-15', 'type' => HolidayType::General],
            ['name' => 'Gandhi Jayanti', 'starts_on' => '2023-10-02', 'ends_on' => '2023-10-02', 'type' => HolidayType::General],
            ['name' => 'Diwali Break', 'starts_on' => '2023-11-11', 'ends_on' => '2023-11-15', 'type' => HolidayType::Vacation],
            ['name' => 'Winter Vacation', 'starts_on' => '2023-12-25', 'ends_on' => '2024-01-03', 'type' => HolidayType::Vacation],
            ['name' => 'Makar Sankranti', 'starts_on' => '2024-01-14', 'ends_on' => '2024-01-14', 'type' => HolidayType::General],
            ['name' => 'Republic Day', 'starts_on' => '2024-01-26', 'ends_on' => '2024-01-26', 'type' => HolidayType::General],
            ['name' => 'Holi', 'starts_on' => '2024-03-25', 'ends_on' => '2024-03-25', 'type' => HolidayType::General],
        ],
        '2024-25' => [
            ['name' => 'Summer Vacation', 'starts_on' => '2024-05-01', 'ends_on' => '2024-05-31', 'type' => HolidayType::Vacation],
            ['name' => 'Independence Day', 'starts_on' => '2024-08-15', 'ends_on' => '2024-08-15', 'type' => HolidayType::General],
            ['name' => 'Gandhi Jayanti', 'starts_on' => '2024-10-02', 'ends_on' => '2024-10-02', 'type' => HolidayType::General],
            ['name' => 'Diwali Break', 'starts_on' => '2024-10-30', 'ends_on' => '2024-11-03', 'type' => HolidayType::Vacation],
            ['name' => 'Winter Vacation', 'starts_on' => '2024-12-25', 'ends_on' => '2025-01-03', 'type' => HolidayType::Vacation],
            ['name' => 'Makar Sankranti', 'starts_on' => '2025-01-14', 'ends_on' => '2025-01-14', 'type' => HolidayType::General],
            ['name' => 'Republic Day', 'starts_on' => '2025-01-26', 'ends_on' => '2025-01-26', 'type' => HolidayType::General],
            ['name' => 'Holi', 'starts_on' => '2025-03-14', 'ends_on' => '2025-03-14', 'type' => HolidayType::General],
        ],
        '2025-26' => [
            ['name' => 'Summer Vacation', 'starts_on' => '2025-05-01', 'ends_on' => '2025-05-31', 'type' => HolidayType::Vacation],
            ['name' => 'Independence Day', 'starts_on' => '2025-08-15', 'ends_on' => '2025-08-15', 'type' => HolidayType::General],
            ['name' => 'Gandhi Jayanti', 'starts_on' => '2025-10-02', 'ends_on' => '2025-10-02', 'type' => HolidayType::General],
            ['name' => 'Diwali Break', 'starts_on' => '2025-10-18', 'ends_on' => '2025-10-22', 'type' => HolidayType::Vacation],
            ['name' => 'Winter Vacation', 'starts_on' => '2025-12-25', 'ends_on' => '2026-01-03', 'type' => HolidayType::Vacation],
            ['name' => 'Makar Sankranti', 'starts_on' => '2026-01-14', 'ends_on' => '2026-01-14', 'type' => HolidayType::General],
            ['name' => 'Republic Day', 'starts_on' => '2026-01-26', 'ends_on' => '2026-01-26', 'type' => HolidayType::General],
            ['name' => 'Holi', 'starts_on' => '2026-03-04', 'ends_on' => '2026-03-04', 'type' => HolidayType::General],
        ],
        '2026-27' => [
            ['name' => 'Summer Vacation', 'starts_on' => '2026-05-01', 'ends_on' => '2026-05-31', 'type' => HolidayType::Vacation],
            ['name' => 'Independence Day', 'starts_on' => '2026-08-15', 'ends_on' => '2026-08-15', 'type' => HolidayType::General],
            ['name' => 'Gandhi Jayanti', 'starts_on' => '2026-10-02', 'ends_on' => '2026-10-02', 'type' => HolidayType::General],
            ['name' => 'Diwali', 'starts_on' => self::DEMO_DIWALI_DATE, 'ends_on' => self::DEMO_DIWALI_DATE, 'type' => HolidayType::General],
            ['name' => 'Winter Vacation', 'starts_on' => '2026-12-25', 'ends_on' => '2027-01-03', 'type' => HolidayType::Vacation],
            ['name' => 'Makar Sankranti', 'starts_on' => '2027-01-14', 'ends_on' => '2027-01-14', 'type' => HolidayType::General],
            ['name' => 'Republic Day', 'starts_on' => '2027-01-26', 'ends_on' => '2027-01-26', 'type' => HolidayType::General],
            ['name' => 'Holi', 'starts_on' => '2027-03-22', 'ends_on' => '2027-03-22', 'type' => HolidayType::General],
        ],
    ];

    /**
     * Fixed PRNG seed so demo exam marks are the same on every run.
     */
    private const int DEMO_EXAM_MARKS_SEED = 20261225;

    /**
     * Subject codes taught to each band of classes, keyed by the highest class sort order in the band.
     *
     * @var array<int, list<string>>
     */
    private const array DEMO_SUBJECTS_BY_CLASS_BAND = [
        3 => ['ENG', 'HIN', 'MATH', 'EVS', 'ART'],
        8 => ['ENG', 'HIN', 'MATH', 'EVS', 'ART', 'PE'],
        11 => ['ENG', 'HIN', 'MATH', 'SCI', 'SST', 'CS'],
        13 => ['ENG', 'HIN', 'MATH', 'SCI', 'SST'],
        15 => ['ENG', 'PHY', 'CHEM', 'MATH', 'BIO', 'CS'],
    ];

    /**
     * Primary-years grade scale seeded in Sunrise alongside the standard CBSE scale.
     *
     * @var list<array{grade: string, min_percent: string}>
     */
    private const array DEMO_PRIMARY_GRADE_BANDS = [
        ['grade' => 'A', 'min_percent' => '80'],
        ['grade' => 'B', 'min_percent' => '60'],
        ['grade' => 'C', 'min_percent' => '45'],
        ['grade' => 'D', 'min_percent' => '33'],
        ['grade' => 'E', 'min_percent' => '0'],
    ];

    /**
     * Fixed PRNG seed so the bulk Sunrise students, families, leavers, and payments are the same on every run.
     */
    private const int DEMO_BULK_SEED = 20261231;

    /**
     * Number of portraits per gender kept in the shared demo photo pool.
     */
    private const int DEMO_AVATAR_POOL_SIZE = 100;

    /**
     * Number of extra Sunrise staff added by the bulk layer (bringing Sunrise to over 50 staff).
     */
    private const int DEMO_BULK_STAFF_COUNT = 34;

    /**
     * Bulk staff indices (0-based) whose membership was disabled in a past year.
     *
     * @var list<int>
     */
    private const array DEMO_BULK_DISABLED_STAFF_INDICES = [5, 10, 15, 20, 25, 30, 33];

    /**
     * Bulk students placed in each class in the founding demo year (2022-23).
     */
    private const int DEMO_BULK_INITIAL_PER_CLASS = 40;

    /**
     * New Nursery admissions in each later demo year.
     */
    private const int DEMO_BULK_NURSERY_INTAKE = 60;

    /**
     * Lateral joiners admitted to each class from LKG to Class 10 in each later demo year.
     */
    private const int DEMO_BULK_LATERAL_PER_CLASS = 2;

    /**
     * First names for bulk boys.
     *
     * @var list<string>
     */
    private const array DEMO_BULK_BOY_NAMES = [
        'Aarav', 'Vivaan', 'Aditya', 'Vihaan', 'Arjun', 'Sai', 'Reyansh', 'Ayaan', 'Krishna', 'Ishaan',
        'Shaurya', 'Atharv', 'Advik', 'Pranav', 'Advait', 'Dhruv', 'Kabir', 'Ritvik', 'Aarush', 'Kian',
        'Darsh', 'Veer', 'Rudra', 'Arnav', 'Yuvraj', 'Rohan', 'Aryan', 'Ansh', 'Laksh', 'Parth',
        'Harsh', 'Dev', 'Jay', 'Neel', 'Om', 'Rishi', 'Samarth', 'Tanmay', 'Utkarsh', 'Vedant',
        'Yash', 'Zaid', 'Aman', 'Chirag', 'Hardik', 'Jainil', 'Kavish', 'Manan', 'Nirav', 'Pratham',
    ];

    /**
     * First names for bulk girls.
     *
     * @var list<string>
     */
    private const array DEMO_BULK_GIRL_NAMES = [
        'Aadhya', 'Ananya', 'Diya', 'Saanvi', 'Pari', 'Anika', 'Navya', 'Myra', 'Sara', 'Ira',
        'Aarohi', 'Kiara', 'Riya', 'Avni', 'Prisha', 'Siya', 'Kavya', 'Ishita', 'Mahi', 'Nitya',
        'Tanvi', 'Shruti', 'Khushi', 'Jiya', 'Mehak', 'Anvi', 'Dhriti', 'Hetvi', 'Krisha', 'Mira',
        'Nysa', 'Palak', 'Riddhi', 'Sanvi', 'Tisha', 'Urvi', 'Vanshika', 'Zara', 'Aanya', 'Bhavya',
        'Charvi', 'Drashti', 'Esha', 'Freya', 'Gauri', 'Hiral', 'Isha', 'Juhi', 'Kashvi', 'Lavanya',
    ];

    /**
     * First names for bulk women staff.
     *
     * @var list<string>
     */
    private const array DEMO_BULK_STAFF_FEMALE_NAMES = [
        'Asha', 'Bindu', 'Chitra', 'Deepika', 'Ekta', 'Falguni', 'Gayatri', 'Hema', 'Indira', 'Jyoti',
        'Kalpana', 'Leela', 'Madhuri', 'Namrata', 'Parul', 'Rashmi', 'Shilpa', 'Trupti', 'Usha', 'Vaishali',
    ];

    /**
     * First names for bulk men staff.
     *
     * @var list<string>
     */
    private const array DEMO_BULK_STAFF_MALE_NAMES = [
        'Ajay', 'Bharat', 'Chetan', 'Dilip', 'Gaurang', 'Hitesh', 'Jignesh', 'Ketan', 'Lalit', 'Mitesh',
        'Nilesh', 'Paresh', 'Rajiv', 'Sameer', 'Tushar', 'Umesh', 'Vipul', 'Yogesh', 'Alpesh', 'Bhavesh',
    ];

    /**
     * Occupations given to bulk guardians.
     *
     * @var list<string>
     */
    private const array DEMO_BULK_OCCUPATIONS = [
        'Business', 'Service', 'Engineer', 'Doctor', 'Teacher', 'Shopkeeper', 'Accountant', 'Farmer',
        'Government Employee', 'Lawyer', 'Driver', 'Banker', 'Pharmacist', 'Contractor', 'Self-employed',
    ];

    /**
     * Ahmedabad streets and societies used for bulk family addresses.
     *
     * @var list<string>
     */
    private const array DEMO_BULK_STREETS = [
        'Shivranjani Society, Satellite', 'Navrangpura Main Road', 'Vastrapur Lake Road', 'Paldi Char Rasta',
        'Maninagar East', 'Bodakdev Society', 'Thaltej Cross Road', 'Gota Housing', 'Naranpura Gam',
        'Chandkheda Main Road', 'Ghatlodia Society', 'Nikol Road', 'Bopal Ring Road', 'Prahlad Nagar',
        'Ambawadi Circle', 'Ellisbridge', 'Memnagar', 'Sabarmati Ashram Road', 'Vejalpur', 'Isanpur',
    ];

    /**
     * Ahmedabad pincodes used for bulk family addresses.
     *
     * @var list<string>
     */
    private const array DEMO_BULK_PINCODES = [
        '380001', '380006', '380007', '380008', '380009', '380013', '380014', '380015', '380051', '380052',
        '380054', '380058', '380059', '380061', '380063',
    ];

    /**
     * Previous schools given to bulk lateral joiners.
     *
     * @var list<string>
     */
    private const array DEMO_BULK_PREVIOUS_SCHOOLS = [
        'Kendriya Vidyalaya Ahmedabad', 'Delhi Public School Bopal', 'Anand Niketan School', 'Udgam School for Children',
        'St. Kabir School', 'Zydus School for Excellence', 'Nirma Vidyavihar', 'Tripada International School',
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

        $seedBulk = $this->shouldSeedBulkDemoData();

        $this->withoutActivityLogging(function () use (
            $multiSchoolUser,
            $singleSchoolUser,
            $sunrise,
            $stXaviers,
            $greenValley,
            $suspendedSchool,
            $disabledMembershipSchool,
            $foreignSchool,
            $seedBulk,
        ): void {
            $sunriseTeachers = $this->seedSunriseStaffAndInvitations($sunrise, $multiSchoolUser, $singleSchoolUser);
            $avatarPool = $seedBulk ? $this->ensureDemoAvatarPool() : ['male' => [], 'female' => []];
            $bulkTeachers = $seedBulk ? $this->seedSunriseBulkStaff($sunrise, $avatarPool) : [];
            $stXaviersStaff = $this->seedSecondaryStaffAndInvitations(
                school: $stXaviers,
                inviter: $multiSchoolUser,
                staffSpecs: self::DEMO_ST_XAVIERS_STAFF,
                pendingInvitation: [
                    'name' => 'Priya Menon',
                    'email' => 'priya.pending@stxaviers.demo.test',
                    'mobile' => '+919820110010',
                    'role' => SchoolRole::Teacher,
                ],
            );
            $greenValleyStaff = $this->seedSecondaryStaffAndInvitations(
                school: $greenValley,
                inviter: $multiSchoolUser,
                staffSpecs: self::DEMO_GREEN_VALLEY_STAFF,
                pendingInvitation: [
                    'name' => 'Rohit Chatterjee',
                    'email' => 'rohit.pending@greenvalley.demo.test',
                    'mobile' => '+919814010010',
                    'role' => SchoolRole::Teacher,
                ],
            );

            foreach ([$sunrise, $stXaviers, $greenValley, $suspendedSchool, $disabledMembershipSchool, $foreignSchool] as $school) {
                $this->ensureDemoSchoolSetup($school);
            }

            $this->seedSchoolHolidays($sunrise, $multiSchoolUser, allYears: true);
            $this->seedSchoolHolidays($stXaviers, $stXaviersStaff['owner'], allYears: false);
            $this->seedSchoolHolidays($greenValley, $greenValleyStaff['owner'], allYears: false);

            $this->seedSunriseStudents($sunrise, $multiSchoolUser, $sunriseTeachers);

            if ($seedBulk) {
                $this->seedSunriseBulkStudents($sunrise, $multiSchoolUser, $bulkTeachers, $avatarPool);
            }

            $this->seedSecondarySchoolStudents($stXaviers, $stXaviersStaff['owner'], $stXaviersStaff['teachers'], 'SXHS', 4, '911');
            $this->seedSecondarySchoolStudents($greenValley, $greenValleyStaff['owner'], $greenValleyStaff['teachers'], 'GVA', 3, '922');

            foreach ([$sunrise, $stXaviers, $greenValley, $suspendedSchool, $disabledMembershipSchool, $foreignSchool] as $school) {
                $this->closeHistoricalAcademicYears($school);
            }

            $this->seedSunriseAttendance($sunrise, $multiSchoolUser);
            $this->seedSunriseFees($sunrise, $multiSchoolUser);

            if ($seedBulk) {
                $this->seedSunriseBulkFeePayments($sunrise, $multiSchoolUser);
            }

            $this->seedSunriseAdmissionDocuments($sunrise);
            $this->seedSecondarySchoolFees($stXaviers, $stXaviersStaff['owner']);

            $primaryScale = $this->seedGradeScales($sunrise, $multiSchoolUser, withPrimaryScale: true);
            $this->seedGradeScales($stXaviers, $stXaviersStaff['owner']);
            $this->seedGradeScales($greenValley, $greenValleyStaff['owner']);

            $this->seedSunriseExams($sunrise, $multiSchoolUser, $primaryScale);
            $this->seedSecondarySchoolExams($stXaviers, $stXaviersStaff['owner']);
        });

        setPermissionsTeamId(null);
    }

    /**
     * Ensure each demo school has five academic years, fifteen classes, and sixteen subjects.
     */
    private function ensureDemoSchoolSetup(School $school): void
    {
        CurrentSchool::runFor($school, function () use ($school): void {
            foreach (self::DEMO_ACADEMIC_YEARS as $yearSpec) {
                AcademicYear::firstOrCreate(
                    ['name' => $yearSpec['name']],
                    [
                        'starts_on' => $yearSpec['starts_on'],
                        'ends_on' => $yearSpec['ends_on'],
                    ],
                );
            }

            if (! AcademicYear::current()->exists()) {
                $currentYear = AcademicYear::query()->where('name', '2026-27')->first();

                if ($currentYear instanceof AcademicYear && ! $currentYear->isClosed()) {
                    $currentYear->is_current = true;
                    $currentYear->save();
                }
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

            $existingSubjects = Subject::query()
                ->where('school_id', $school->id)
                ->get(['name', 'code']);

            $existingSubjectNames = $existingSubjects->pluck('name')->all();
            $existingSubjectCodes = $existingSubjects->pluck('code')->filter()->all();

            foreach (self::DEMO_SUBJECTS as $subjectSpec) {
                if (
                    in_array($subjectSpec['name'], $existingSubjectNames, true)
                    || in_array($subjectSpec['code'], $existingSubjectCodes, true)
                ) {
                    continue;
                }

                $subject = new Subject([
                    'name' => $subjectSpec['name'],
                    'code' => $subjectSpec['code'],
                    'kind' => $subjectSpec['kind'],
                ]);
                $subject->school_id = $school->id;
                $subject->status = $subjectSpec['status'];
                $subject->save();
            }
        });
    }

    /**
     * Seed multi-year sections, 90 Nursery-Class 12 students (2026-27), and historical promoted enrollments in Sunrise.
     *
     * @param  list<User>  $teachers
     */
    private function seedSunriseStudents(School $sunrise, User $actor, array $teachers = []): void
    {
        CurrentSchool::set($sunrise);
        setPermissionsTeamId($sunrise->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        $this->withoutActivityLogging(function () use ($sunrise, $actor, $teachers): void {
            CurrentSchool::set($sunrise);
            setPermissionsTeamId($sunrise->id);

            $year = AcademicYear::query()->where('name', '2026-27')->firstOrFail();

            $classNames = array_column(self::DEMO_CLASSES, 'name');

            $schoolClasses = SchoolClass::query()
                ->whereIn('name', $classNames)
                ->ordered()
                ->get()
                ->values();

            if ($schoolClasses->count() !== count($classNames)) {
                throw new RuntimeException('Expected all 15 demo classes (Nursery through Class 12) before seeding demo students.');
            }

            $sectionsByYear = $this->seedSunriseSections($sunrise, $schoolClasses, $teachers);

            /** @var list<array{schoolClass: SchoolClass, class_offset: int, section: Section}> $sectionSlots */
            $sectionSlots = [];

            foreach ($schoolClasses as $classOffset => $schoolClass) {
                foreach (['A', 'B'] as $sectionName) {
                    $section = $sectionsByYear['2026-27'][$classOffset][$sectionName] ?? null;

                    if (! $section instanceof Section) {
                        throw new RuntimeException("Missing 2026-27 section {$schoolClass->name} - {$sectionName}.");
                    }

                    $sectionSlots[] = [
                        'schoolClass' => $schoolClass,
                        'class_offset' => $classOffset,
                        'section' => $section,
                    ];
                }
            }

            $admitStudent = app(AdmitStudent::class);
            $attachGuardian = app(AttachGuardian::class);

            // Spread 90 students evenly across 30 sections (2-4 per section: 4, 2, 3, 3, 3 repeated 6 times).
            $studentsPerSectionCycle = [4, 2, 3, 3, 3];
            $bloodGroups = BloodGroup::cases();
            $familyMobilePrefixes = ['9', '8', '7'];

            $studentIndex = 0;

            /** @var list<array{student: Student, class_offset: int, section_name: string, admission_year: int, student_index: int}> $studentHistories */
            $studentHistories = [];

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

                    $isLateralTransfer = array_key_exists($studentIndex, self::LATERAL_TRANSFER_INDICES);
                    $admissionYear = $isLateralTransfer ? 2026 : (2026 - $slot['class_offset']);

                    $existingStudent = Student::query()->firstWhere('admission_no', $admissionNo);

                    if (! $existingStudent instanceof Student) {
                        $birthYear = 2022 - $slot['class_offset'];
                        $birthMonth = (($number % 12) + 1);
                        $birthDay = (($number % 25) + 1);
                        $dob = sprintf('%04d-%02d-%02d', $birthYear, $birthMonth, $birthDay);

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

                        if ($isLateralTransfer) {
                            $transferSpec = self::LATERAL_TRANSFER_INDICES[$studentIndex];
                            $studentData['previous_school'] = $transferSpec['previous_school'];
                            $studentData['previous_tc_no'] = sprintf('%s-%03d', $transferSpec['tc_prefix'], $number);
                        }

                        if ($includeSensitive) {
                            $studentData['social_category'] = $family['category']->value;
                            $studentData['religion'] = $family['religion']->value;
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

                        $studentHistories[] = [
                            'student' => $admittedStudent,
                            'class_offset' => $slot['class_offset'],
                            'section_name' => $slot['section']->name,
                            'admission_year' => $admissionYear,
                            'student_index' => $studentIndex,
                        ];
                    } else {
                        $studentHistories[] = [
                            'student' => $existingStudent,
                            'class_offset' => $slot['class_offset'],
                            'section_name' => $slot['section']->name,
                            'admission_year' => $admissionYear,
                            'student_index' => $studentIndex,
                        ];
                    }

                    $studentIndex++;
                }
            }

            $this->seedHistoricalEnrollments($sunrise, $sectionsByYear, $studentHistories);
        });
    }

    /**
     * Record Sunrise admission documents as received on each admission date, leaving every eighth student with one document still pending.
     */
    private function seedSunriseAdmissionDocuments(School $sunrise): void
    {
        CurrentSchool::set($sunrise);

        $students = Student::query()->orderBy('admission_no')->get();

        foreach ($students->values() as $index => $student) {
            if ($student->documents_received !== null) {
                continue;
            }

            $documents = $student->expectedDocuments(includeSensitive: true);

            if ($index % 8 === 0) {
                array_pop($documents);
            }

            $received = [];

            foreach ($documents as $document) {
                $received[$document->value] = $student->admission_date->toDateString();
            }

            $student->documents_received = $received === [] ? null : $received;
            $student->saveQuietly();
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

            $this->seedSunriseAttendanceDays($sunrise, $actor);
        } finally {
            if (! $wasDisabled) {
                $activityLogStatus->enable();
            }

            CurrentSchool::forget();
            setPermissionsTeamId(null);
        }
    }

    /**
     * Take the last 30 working days of Sunrise attendance, leaving one past register unmarked.
     */
    private function seedSunriseAttendanceDays(School $sunrise, User $actor): void
    {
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

        // Keep the most recent past working day unmarked for Class 1 - B so the "Not marked" filter has a past gap.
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

                // Three active non-sibling students get the RTE tuition waiver.
                $rteAssignedIds = [];

                foreach ($enrollments as $index => $enrollment) {
                    if (count($rteAssignedIds) >= 3) {
                        break;
                    }

                    if ($enrollment->status !== EnrollmentStatus::Active) {
                        continue;
                    }

                    if (isset($siblingStudentLookup[$enrollment->student_id]) || $index === 0) {
                        continue;
                    }

                    if (! isset($existingConcessions["{$enrollment->id}|{$rteConcession->id}"])) {
                        $assignConcession->handle($actor, $enrollment, $rteConcession, 'Admitted under the RTE 25% quota');
                        $existingConcessions["{$enrollment->id}|{$rteConcession->id}"] = true;
                    }

                    $rteAssignedIds[$enrollment->id] = true;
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
                    if ($transportCount >= 24) {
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

                    $overridePaise = $transportCount >= 21 ? 180_000 : null;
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
                    $targetFullPayments = 60;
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
                                ($paidCount % 2 === 0) => $clampDate(CarbonImmutable::parse('2026-05-12')),
                                default => $clampDate(CarbonImmutable::parse('2026-08-18')),
                            };

                            // Leave 2 students partially paid on Q1-Q2 while keeping the rest fully cleared for Q1-Q2.
                            $amountToCollect = ($paidCount >= ($targetFullPayments - 2) && $q1OnlyOwed > 0 && $q1OnlyOwed < $q1Q2Owed)
                                ? $q1OnlyOwed
                                : $q1Q2Owed;

                            $reference = $mode === PaymentMode::Cash ? null : sprintf('%s-DEMO-%04d', strtoupper($mode->value), $idx + 1);
                            $bankName = $mode === PaymentMode::Cheque ? 'State Bank of India' : null;
                            $chequeDate = $mode === PaymentMode::Cheque
                                ? $clampDate(CarbonImmutable::parse($paidOn)->subDay())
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
                                chequeDate: $clampDate(CarbonImmutable::parse($chequePaidOn)->subDay()),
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
        $diwaliDate = CarbonImmutable::createFromFormat('!Y-m-d', self::DEMO_DIWALI_DATE);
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
                'starts_on' => self::DEMO_DIWALI_DATE,
                'ends_on' => self::DEMO_DIWALI_DATE,
                'name' => 'Diwali',
                'type' => HolidayType::General->value,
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
                    'starts_on' => $candidateStr,
                    'ends_on' => $candidateStr,
                    'name' => 'Diwali',
                    'type' => HolidayType::General->value,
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
        $holidayLookup = [];

        $holidays = Holiday::query()
            ->where('academic_year_id', $year->id)
            ->get(['starts_on', 'ends_on']);

        foreach ($holidays as $holiday) {
            $cursor = $holiday->starts_on->greaterThan($yearStart) ? $holiday->starts_on : $yearStart;
            $end = $holiday->ends_on->lessThan($anchorEnd) ? $holiday->ends_on : $anchorEnd;

            while ($cursor->lessThanOrEqualTo($end)) {
                $holidayLookup[$cursor->toDateString()] = true;
                $cursor = $cursor->addDay();
            }
        }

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
     * Find or create a verified demo user without overwriting existing credentials, ensuring a demo avatar exists.
     */
    private function ensureUser(string $name, string $email, ?string $mobile = null): User
    {
        $user = User::where('email', $email)->first();

        if ($user instanceof User) {
            $this->ensureDemoAvatar($user);

            return $user;
        }

        $seed = abs(crc32($email));
        $genders = [Gender::Female, Gender::Male];
        $bloodGroups = BloodGroup::cases();
        $addresses = [
            ['line' => 'B-302, Lotus Residency, Satellite Road', 'city' => 'Ahmedabad', 'state' => IndianState::Gujarat, 'pincode' => '380015'],
            ['line' => '14, Civil Lines, Ajmer Road', 'city' => 'Jaipur', 'state' => IndianState::Rajasthan, 'pincode' => '302006'],
            ['line' => '401, Shanti Vihar, Kothrud', 'city' => 'Pune', 'state' => IndianState::Maharashtra, 'pincode' => '411038'],
            ['line' => '22, Indiranagar 2nd Stage', 'city' => 'Bengaluru', 'state' => IndianState::Karnataka, 'pincode' => '560038'],
        ];
        $address = $addresses[$seed % count($addresses)];

        $attributes = [
            'name' => $name,
            'email' => $email,
            'password' => 'test@123',
            'gender' => $genders[$seed % count($genders)],
            'date_of_birth' => sprintf('%04d-%02d-%02d', 1982 + ($seed % 14), 1 + ($seed % 12), 1 + ($seed % 28)),
            'blood_group' => $bloodGroups[$seed % count($bloodGroups)],
            'address_line' => $address['line'],
            'city' => $address['city'],
            'state' => $address['state'],
            'pincode' => $address['pincode'],
        ];

        if ($mobile !== null) {
            $attributes['mobile'] = $mobile;
        }

        $user = new User($attributes);
        $user->email_verified_at = now();
        $user->save();

        $this->ensureDemoAvatar($user);

        return $user;
    }

    /**
     * Photorealistic square JPEG portraits bundled for every seeded demo user, keyed by lowercase email.
     *
     * @var array<string, string>
     */
    private const array DEMO_AVATAR_FILES = [
        'test@example.com' => 'test-user.jpg',
        'single@example.com' => 'single-school-user.jpg',
        'noschool@example.com' => 'no-school-user.jpg',
        'other@example.com' => 'other-school-user.jpg',
        'kavita.admin@sunrise.demo.test' => 'kavita-kulkarni.jpg',
        'ramesh.accounts@sunrise.demo.test' => 'rameshwar-iyer.jpg',
        'neha.accounts@sunrise.demo.test' => 'neha-agarwal.jpg',
        'sneha.joshi@sunrise.demo.test' => 'sneha-joshi.jpg',
        'vikram.nair@sunrise.demo.test' => 'vikram-nair.jpg',
        'pooja.verma@sunrise.demo.test' => 'pooja-verma.jpg',
        'arvind.patel@sunrise.demo.test' => 'arvind-patel.jpg',
        'meenakshi.rao@sunrise.demo.test' => 'meenakshi-rao.jpg',
        'sanjay.gupta@sunrise.demo.test' => 'sanjay-gupta.jpg',
        'farhan.siddiqui@sunrise.demo.test' => 'farhan-siddiqui.jpg',
        'anindita.sen@sunrise.demo.test' => 'anindita-sen.jpg',
        'prashant.menon@sunrise.demo.test' => 'prashant-menon.jpg',
        'bhavna.parmar@sunrise.demo.test' => 'bhavna-parmar.jpg',
        'harish.chauhan@sunrise.demo.test' => 'harish-chauhan.jpg',
        'divya.bansal@sunrise.demo.test' => 'divya-bansal.jpg',
        'manpreet.kaur@sunrise.demo.test' => 'manpreet-kaur.jpg',
        'nitin.tiwari@sunrise.demo.test' => 'nitin-tiwari.jpg',
        'suresh.former@sunrise.demo.test' => 'suresh-malhotra.jpg',
        'alka.former@sunrise.demo.test' => 'alka-trivedi.jpg',
        'thomas.owner@stxaviers.demo.test' => 'thomas-dsouza.jpg',
        'mariam.admin@stxaviers.demo.test' => 'mariam-fernandes.jpg',
        'anjali.accounts@stxaviers.demo.test' => 'anjali-menon.jpg',
        'rohan.bhatia@stxaviers.demo.test' => 'rohan-bhatia.jpg',
        'claire.fernandes@stxaviers.demo.test' => 'claire-fernandes.jpg',
        'siddharth.gokhale@stxaviers.demo.test' => 'siddharth-gokhale.jpg',
        'owner@greenvalley.demo.test' => 'vikramaditya-singh.jpg',
        'pallavi.teacher@greenvalley.demo.test' => 'pallavi-deshpande.jpg',
        'gaurav.teacher@greenvalley.demo.test' => 'gaurav-saxena.jpg',
        'leena.former@greenvalley.demo.test' => 'leena-kapoor.jpg',
    ];

    /**
     * Store a bundled photorealistic JPEG portrait for a demo user when none exists on the public disk.
     */
    private function ensureDemoAvatar(User $user): void
    {
        $disk = Storage::disk('public');

        if (filled($user->avatar_path) && $disk->exists($user->avatar_path)) {
            return;
        }

        $filename = self::DEMO_AVATAR_FILES[strtolower((string) $user->email)] ?? null;

        if ($filename === null) {
            return;
        }

        $sourcePath = database_path('seeders/avatars/'.$filename);

        if (! is_file($sourcePath)) {
            return;
        }

        $contents = file_get_contents($sourcePath);

        if (! is_string($contents) || $contents === '') {
            return;
        }

        $avatarPath = 'avatars/'.$user->id.'/'.$filename;

        if (! $disk->put($avatarPath, $contents)) {
            return;
        }

        $user->avatar_path = $avatarPath;
        $user->save();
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

            if ($role->isStaff()) {
                $staffProfile = StaffProfile::withoutGlobalScope(SchoolScope::class)
                    ->where('membership_id', $membership->id)
                    ->first();

                if (! $staffProfile instanceof StaffProfile) {
                    $staffProfile = new StaffProfile([
                        'joined_at' => $membership->joined_at,
                    ]);
                    $staffProfile->school_id = $school->id;
                    $staffProfile->membership_id = $membership->id;
                    $staffProfile->save();
                }

                if ($status === MembershipStatus::Disabled) {
                    if ($staffProfile->isActive()) {
                        $staffProfile->disable([$role->value]);
                    }

                    if ($user->hasRole($role->value)) {
                        $user->removeRole($role->value);
                    }
                } else {
                    if (! $staffProfile->isActive()) {
                        $staffProfile->activate();
                    }

                    if (! $user->hasRole($role->value)) {
                        $user->assignRole($role->value);
                    }
                }
            } elseif (! $user->hasRole($role->value)) {
                $user->assignRole($role->value);
            }
        }

        return $membership;
    }

    /**
     * Run a seeding block with Spatie activity logging disabled and restore tenant context cleanly afterward.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function withoutActivityLogging(Closure $callback): mixed
    {
        $activityLogStatus = app(ActivityLogStatus::class);
        $wasDisabled = $activityLogStatus->disabled();

        try {
            $activityLogStatus->disable();

            return $callback();
        } finally {
            if (! $wasDisabled) {
                $activityLogStatus->enable();
            }

            CurrentSchool::forget();
            setPermissionsTeamId(null);
        }
    }

    /**
     * Seed Sunrise's full staff directory (Admin, Accountants, Teachers, Disabled staff, and pending/expired invites).
     *
     * @return list<User>
     */
    private function seedSunriseStaffAndInvitations(School $sunrise, User $owner, User $singleSchoolTeacher): array
    {
        /** @var list<User> $activeTeachers */
        $activeTeachers = [$singleSchoolTeacher];

        foreach (self::DEMO_SUNRISE_STAFF as $spec) {
            $user = $this->ensureUser($spec['name'], $spec['email'], $spec['mobile']);
            $this->ensureMembership($user, $sunrise, $spec['status'], $spec['role']);

            if ($spec['role'] === SchoolRole::Teacher && $spec['status'] === MembershipStatus::Active) {
                $activeTeachers[] = $user;
            }
        }

        foreach (self::DEMO_SUNRISE_INVITATIONS as $invite) {
            $exists = Invitation::withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $sunrise->id)
                ->where('email', $invite['email'])
                ->exists();

            if ($exists) {
                continue;
            }

            Invitation::createWithToken([
                'school_id' => $sunrise->id,
                'name' => $invite['name'],
                'email' => $invite['email'],
                'mobile' => $invite['mobile'],
                'role' => $invite['role'],
                'invited_by' => $owner->id,
                'expires_at' => now()->addDays($invite['expires_in_days']),
                'last_sent_at' => now()->subDays(max(1, abs($invite['expires_in_days']))),
            ]);
        }

        return $activeTeachers;
    }

    /**
     * Seed staff members and an optional pending invitation for a secondary demo school.
     *
     * @param  list<array{name: string, email: string, mobile: string, role: SchoolRole, status: MembershipStatus}>  $staffSpecs
     * @param  array{name: string, email: string, mobile: string, role: SchoolRole}|null  $pendingInvitation
     * @return array{owner: User, teachers: list<User>}
     */
    private function seedSecondaryStaffAndInvitations(
        School $school,
        User $inviter,
        array $staffSpecs,
        ?array $pendingInvitation = null,
    ): array {
        $owner = null;

        /** @var list<User> $teachers */
        $teachers = [];

        foreach ($staffSpecs as $spec) {
            $user = $this->ensureUser($spec['name'], $spec['email'], $spec['mobile']);
            $this->ensureMembership($user, $school, $spec['status'], $spec['role']);

            if ($spec['role'] === SchoolRole::Owner && $spec['status'] === MembershipStatus::Active) {
                $owner ??= $user;
            }

            if ($spec['role'] === SchoolRole::Teacher && $spec['status'] === MembershipStatus::Active) {
                $teachers[] = $user;
            }
        }

        if ($pendingInvitation !== null) {
            $exists = Invitation::withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('email', $pendingInvitation['email'])
                ->exists();

            if (! $exists) {
                Invitation::createWithToken([
                    'school_id' => $school->id,
                    'name' => $pendingInvitation['name'],
                    'email' => $pendingInvitation['email'],
                    'mobile' => $pendingInvitation['mobile'],
                    'role' => $pendingInvitation['role'],
                    'invited_by' => ($owner ?? $inviter)->id,
                    'expires_at' => now()->addDays(5),
                    'last_sent_at' => now()->subDay(),
                ]);
            }
        }

        return [
            'owner' => $owner ?? $inviter,
            'teachers' => $teachers,
        ];
    }

    /**
     * Seed single-day general holidays and multi-day vacations across open/unclosed academic years via CreateHoliday.
     */
    private function seedSchoolHolidays(School $school, User $actor, bool $allYears = true): void
    {
        CurrentSchool::set($school);
        setPermissionsTeamId($school->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        $createHoliday = app(CreateHoliday::class);
        $targetYears = $allYears
            ? array_keys(self::DEMO_YEAR_HOLIDAYS)
            : ['2025-26', '2026-27'];

        /** @var Collection<string, AcademicYear> $yearsByName */
        $yearsByName = AcademicYear::query()
            ->where('school_id', $school->id)
            ->whereIn('name', $targetYears)
            ->get()
            ->keyBy('name');

        foreach ($targetYears as $yearName) {
            $year = $yearsByName->get($yearName);

            if (! $year instanceof AcademicYear || $year->isClosed()) {
                continue;
            }

            if (Holiday::query()->where('academic_year_id', $year->id)->exists()) {
                continue;
            }

            foreach (self::DEMO_YEAR_HOLIDAYS[$yearName] as $holidaySpec) {
                $hasAttendance = AttendanceSession::query()
                    ->where('date', '>=', $holidaySpec['starts_on'])
                    ->where('date', '<=', $holidaySpec['ends_on'])
                    ->exists();

                if ($hasAttendance) {
                    continue;
                }

                $createHoliday->handle($actor, [
                    'academic_year_id' => $year->id,
                    'starts_on' => $holidaySpec['starts_on'],
                    'ends_on' => $holidaySpec['ends_on'],
                    'name' => $holidaySpec['name'],
                    'type' => $holidaySpec['type']->value,
                ]);
            }
        }
    }

    /**
     * Seed sections A & B for all 15 classes across every unclosed academic year in Sunrise, assigning rooms and class teachers.
     *
     * @param  Collection<int, SchoolClass>  $schoolClasses
     * @param  list<User>  $teachers
     * @return array<string, array<int, array<string, Section>>>
     */
    private function seedSunriseSections(School $sunrise, Collection $schoolClasses, array $teachers): array
    {
        /** @var Collection<string, AcademicYear> $yearsByName */
        $yearsByName = AcademicYear::query()
            ->where('school_id', $sunrise->id)
            ->whereIn('name', array_column(self::DEMO_ACADEMIC_YEARS, 'name'))
            ->get()
            ->keyBy('name');

        /** @var array<string, array<int, array<string, Section>>> $sectionsByYear */
        $sectionsByYear = [];
        $rotatingTeachers = array_slice($teachers, 1);

        foreach (self::DEMO_ACADEMIC_YEARS as $yearSpec) {
            $year = $yearsByName->get($yearSpec['name']);

            if (! $year instanceof AcademicYear || $year->isClosed()) {
                continue;
            }

            // A teacher is class teacher of at most one section per year, so sections past the last teacher stay unassigned.
            $unassignedTeachers = $rotatingTeachers;

            foreach ($schoolClasses as $classOffset => $schoolClass) {
                foreach (['A', 'B'] as $sectionIndex => $sectionName) {
                    $floor = 1 + intdiv($classOffset, 5);
                    $roomNumber = ($floor * 100) + (($classOffset % 5) * 2) + $sectionIndex + 1;
                    $room = "Room {$roomNumber}";

                    $section = Section::firstOrCreate(
                        [
                            'academic_year_id' => $year->id,
                            'class_id' => $schoolClass->id,
                            'name' => $sectionName,
                        ],
                        [
                            'room' => $room,
                        ],
                    );

                    $isUnassignedShowcase = ($schoolClass->name === 'Nursery' && $sectionName === 'B')
                        || ($schoolClass->name === 'Class 12' && $sectionName === 'B');

                    if ($section->wasRecentlyCreated && ! $isUnassignedShowcase && $teachers !== []) {
                        $assignedTeacher = ($schoolClass->name === 'Class 1' && $sectionName === 'A')
                            ? $teachers[0]
                            : array_shift($unassignedTeachers);

                        if ($assignedTeacher instanceof User) {
                            $section->class_teacher_user_id = $assignedTeacher->id;
                            $section->save();
                        }
                    }

                    $sectionsByYear[$yearSpec['name']][$classOffset][$sectionName] = $section;
                }
            }
        }

        return $sectionsByYear;
    }

    /**
     * Backfill historical Promoted enrollments across 2022-23 through 2025-26 for multi-year Sunrise students.
     *
     * @param  array<string, array<int, array<string, Section>>>  $sectionsByYear
     * @param  list<array{student: Student, class_offset: int, section_name: string, admission_year: int, student_index: int}>  $studentHistories
     */
    private function seedHistoricalEnrollments(School $sunrise, array $sectionsByYear, array $studentHistories): void
    {
        $historicalSpecs = [
            ['name' => '2025-26', 'start_year' => 2025, 'delta' => 1],
            ['name' => '2024-25', 'start_year' => 2024, 'delta' => 2],
            ['name' => '2023-24', 'start_year' => 2023, 'delta' => 3],
            ['name' => '2022-23', 'start_year' => 2022, 'delta' => 4],
        ];

        /** @var Collection<string, AcademicYear> $yearsByName */
        $yearsByName = AcademicYear::query()
            ->where('school_id', $sunrise->id)
            ->whereIn('name', array_column($historicalSpecs, 'name'))
            ->get()
            ->keyBy('name');

        /** @var array<string, int> $rollCounters */
        $rollCounters = [];

        foreach ($historicalSpecs as $spec) {
            $historicalYear = $yearsByName->get($spec['name']);

            if (! $historicalYear instanceof AcademicYear || $historicalYear->isClosed()) {
                continue;
            }

            $existingStudentLookup = array_flip(
                Enrollment::query()
                    ->where('academic_year_id', $historicalYear->id)
                    ->pluck('student_id')
                    ->all(),
            );

            foreach ($studentHistories as $entry) {
                $student = $entry['student'];

                if (isset($existingStudentLookup[$student->id])) {
                    continue;
                }

                $historicalClassOffset = $entry['class_offset'] - $spec['delta'];

                if ($historicalClassOffset < 0 || $spec['start_year'] < $entry['admission_year']) {
                    continue;
                }

                $historicalSection = $sectionsByYear[$spec['name']][$historicalClassOffset][$entry['section_name']] ?? null;

                if (! $historicalSection instanceof Section) {
                    continue;
                }

                $roll = ($rollCounters[$historicalSection->id] ?? 0) + 1;
                $rollCounters[$historicalSection->id] = $roll;

                $enrollment = new Enrollment([
                    'student_id' => $student->id,
                    'academic_year_id' => $historicalYear->id,
                    'section_id' => $historicalSection->id,
                    'roll_number' => $roll,
                    'status' => EnrollmentStatus::Promoted,
                    'enrolled_on' => sprintf('%04d-04-%02d', $spec['start_year'], 2 + ($entry['student_index'] % 5)),
                ]);
                $enrollment->school_id = $sunrise->id;
                $enrollment->save();
            }
        }
    }

    /**
     * Seed sections and sample students (plus prior-year Promoted history) in secondary demo schools.
     *
     * @param  list<User>  $teachers
     */
    private function seedSecondarySchoolStudents(
        School $school,
        User $actor,
        array $teachers,
        string $codePrefix,
        int $classCount,
        string $mobilePrefix,
    ): void {
        CurrentSchool::set($school);
        setPermissionsTeamId($school->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        $currentYear = AcademicYear::query()->where('name', '2026-27')->firstOrFail();
        $priorYear = AcademicYear::query()->where('name', '2025-26')->first();

        $allClasses = SchoolClass::query()
            ->where('school_id', $school->id)
            ->active()
            ->ordered()
            ->get()
            ->values();

        // Start secondary sample classes at Class 1 (offset 3) up to $classCount classes.
        $targetClasses = $allClasses->slice(3, $classCount)->values();

        if ($targetClasses->isEmpty()) {
            return;
        }

        /** @var array<int, array<string, Section>> $priorSectionsByOffset */
        $priorSectionsByOffset = [];

        if ($priorYear instanceof AcademicYear && ! $priorYear->isClosed()) {
            foreach ($allClasses->slice(2, $classCount) as $offset => $schoolClass) {
                foreach (['A', 'B'] as $sectionName) {
                    $priorSectionsByOffset[$offset][$sectionName] = Section::firstOrCreate(
                        [
                            'academic_year_id' => $priorYear->id,
                            'class_id' => $schoolClass->id,
                            'name' => $sectionName,
                        ],
                        [
                            'room' => "Block B - {$schoolClass->short_name}{$sectionName}",
                        ],
                    );
                }
            }
        }

        $admitStudent = app(AdmitStudent::class);
        $bloodGroups = BloodGroup::cases();
        $studentNumber = 1;
        $priorRolls = [];

        // A teacher is class teacher of at most one section per year, so sections past the last teacher stay unassigned.
        $unassignedTeachers = $teachers;

        foreach ($targetClasses as $relativeIdx => $schoolClass) {
            $classOffset = 3 + $relativeIdx;
            $sectionNames = $codePrefix === 'SXHS' ? ['A', 'B'] : ['A'];

            foreach ($sectionNames as $secIdx => $sectionName) {
                $section = Section::firstOrCreate(
                    [
                        'academic_year_id' => $currentYear->id,
                        'class_id' => $schoolClass->id,
                        'name' => $sectionName,
                    ],
                    [
                        'room' => "Main {$schoolClass->short_name}-{$sectionName}",
                    ],
                );

                $assignedTeacher = $section->wasRecentlyCreated ? array_shift($unassignedTeachers) : null;

                if ($assignedTeacher instanceof User) {
                    $section->class_teacher_user_id = $assignedTeacher->id;
                    $section->save();
                }

                $perSection = ($codePrefix === 'SXHS' && $secIdx === 0) ? 2 : ($codePrefix === 'SXHS' ? 1 : 2);

                for ($pos = 1; $pos <= $perSection; $pos++) {
                    $admissionNo = sprintf('%s-2026-%03d', $codePrefix, $studentNumber);
                    $family = self::FAMILY_CATALOG[($studentNumber + 5) % count(self::FAMILY_CATALOG)];
                    $firstName = $this->alternateFirstName($family['gender'], $studentNumber + 3);
                    $fatherFirst = $this->alternateParentFirstName(true, $studentNumber + 7);
                    $admissionYear = 2026 - ($classOffset >= 4 ? 1 : 0);

                    $existingStudent = Student::query()->firstWhere('admission_no', $admissionNo);

                    if (! $existingStudent instanceof Student) {
                        $birthYear = 2022 - $classOffset;
                        $dob = sprintf('%04d-%02d-%02d', $birthYear, ($studentNumber % 12) + 1, ($studentNumber % 25) + 1);
                        $admissionDate = sprintf('%04d-04-%02d', $admissionYear, ($studentNumber % 10) + 2);
                        $enrolledOn = $currentYear->resolveEnrollmentDate($admissionDate)->toDateString();

                        $admittedStudent = $admitStudent->handle(
                            actor: $actor,
                            studentData: [
                                'admission_no' => $admissionNo,
                                'admission_date' => $admissionDate,
                                'name' => "{$firstName} {$family['surname']}",
                                'date_of_birth' => $dob,
                                'gender' => $family['gender']->value,
                                'nationality' => 'Indian',
                                'mother_tongue' => $family['tongue'],
                                'blood_group' => $bloodGroups[$studentNumber % count($bloodGroups)]->value,
                                'address_line' => sprintf('%d Heritage Avenue', 20 + $studentNumber),
                                'city' => $school->city ?? $family['city'],
                                'state' => ($school->state ?? $family['state'])->value,
                                'pincode' => $school->pincode ?? '380009',
                            ],
                            guardiansData: [[
                                'name' => "{$fatherFirst} {$family['surname']}",
                                'mobile' => '+91'.$mobilePrefix.sprintf('000%04d', 100 + $studentNumber),
                                'occupation' => 'Business',
                                'relationship' => GuardianRelationship::Father->value,
                                'is_primary' => true,
                            ]],
                            enrollmentData: [
                                'academic_year_id' => $currentYear->id,
                                'class_id' => $schoolClass->id,
                                'section_id' => $section->id,
                                'roll_number' => $pos,
                                'enrolled_on' => $enrolledOn,
                            ],
                            consentConfirmed: true,
                        );

                        if (
                            $priorYear instanceof AcademicYear
                            && ! $priorYear->isClosed()
                            && $admissionYear <= 2025
                            && isset($priorSectionsByOffset[$classOffset - 1][$sectionName])
                        ) {
                            $priorSection = $priorSectionsByOffset[$classOffset - 1][$sectionName];
                            $roll = ($priorRolls[$priorSection->id] ?? 0) + 1;
                            $priorRolls[$priorSection->id] = $roll;

                            $priorEnrollment = new Enrollment([
                                'student_id' => $admittedStudent->id,
                                'academic_year_id' => $priorYear->id,
                                'section_id' => $priorSection->id,
                                'roll_number' => $roll,
                                'status' => EnrollmentStatus::Promoted,
                                'enrolled_on' => '2025-04-04',
                            ]);
                            $priorEnrollment->school_id = $school->id;
                            $priorEnrollment->save();
                        }
                    }

                    $studentNumber++;
                }
            }
        }
    }

    /**
     * Seed baseline fee structure, charges, and sample receipts in St. Xavier's High School.
     */
    private function seedSecondarySchoolFees(School $school, User $actor): void
    {
        CurrentSchool::set($school);
        setPermissionsTeamId($school->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        Event::fakeFor(function () use ($school, $actor): void {
            $year = AcademicYear::query()->where('name', '2026-27')->firstOrFail();

            if ($year->isClosed()) {
                return;
            }

            $saveHead = app(SaveFeeHead::class);
            $tuitionHead = FeeHead::query()->where('code', 'TUIT')->first()
                ?? $saveHead->handle($actor, 'Tuition', 'TUIT', FeeHeadAppliesTo::All, false, 1);
            $annualHead = FeeHead::query()->where('code', 'ANN')->first()
                ?? $saveHead->handle($actor, 'Annual', 'ANN', FeeHeadAppliesTo::All, false, 2);

            $saveInstallment = app(SaveFeeInstallment::class);
            $q1 = FeeInstallment::query()->where('academic_year_id', $year->id)->where('name', 'Term 1 (Apr-Sep)')->first()
                ?? $saveInstallment->handle($actor, $year, 'Term 1 (Apr-Sep)', '2026-04-15', 10, 25_000, 1);
            $q2 = FeeInstallment::query()->where('academic_year_id', $year->id)->where('name', 'Term 2 (Oct-Mar)')->first()
                ?? $saveInstallment->handle($actor, $year, 'Term 2 (Oct-Mar)', '2026-10-15', 10, 25_000, 2);

            $saveStructure = app(SaveFeeStructure::class);
            $classes = SchoolClass::query()->where('school_id', $school->id)->active()->ordered()->get();

            foreach ($classes as $schoolClass) {
                if (FeeStructureLine::query()->where('academic_year_id', $year->id)->where('class_id', $schoolClass->id)->exists()) {
                    continue;
                }

                $saveStructure->handle($actor, $year, $schoolClass, [
                    ['fee_head_id' => $annualHead->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 400_000],
                    ['fee_head_id' => $tuitionHead->id, 'fee_installment_id' => $q1->id, 'amount_paise' => 1_200_000],
                    ['fee_head_id' => $tuitionHead->id, 'fee_installment_id' => $q2->id, 'amount_paise' => 1_200_000],
                ]);
            }

            if (FeeCharge::query()->where('academic_year_id', $year->id)->doesntExist()) {
                app(GenerateFeeCharges::class)->handle($actor, $year);
            }

            if (FeeReceipt::query()->where('academic_year_id', $year->id)->doesntExist()) {
                $collectPayment = app(CollectFeePayment::class);
                $enrollments = Enrollment::query()->where('academic_year_id', $year->id)->limit(6)->get();
                $yearStart = $year->starts_on->startOfDay();
                $today = $school->today()->startOfDay();
                $paidDate = $today->greaterThan($year->ends_on) ? $year->ends_on->toDateString() : ($today->lessThan($yearStart) ? $yearStart->toDateString() : $today->toDateString());

                foreach ($enrollments as $idx => $enrollment) {
                    $term1Charges = FeeCharge::query()
                        ->where('enrollment_id', $enrollment->id)
                        ->where('fee_installment_id', $q1->id)
                        ->whereNull('cancelled_at')
                        ->get();

                    $owed = $term1Charges->sum(static fn (FeeCharge $charge): int => $charge->owedPaise());

                    if ($owed <= 0) {
                        continue;
                    }

                    $collectPayment->handle(
                        actor: $actor,
                        enrollment: $enrollment,
                        amountPaise: $owed,
                        paymentMode: $idx % 2 === 0 ? PaymentMode::Upi : PaymentMode::BankTransfer,
                        paidOn: $paidDate,
                        idempotencyKey: strtolower((string) Str::ulid()),
                        reference: sprintf('SXHS-PAY-%03d', $idx + 1),
                    );
                }
            }
        }, [FeePaymentReceived::class]);
    }

    /**
     * Add the standard CBSE grade scale as the school's default and, for Sunrise, a primary-years scale.
     */
    private function seedGradeScales(School $school, User $actor, bool $withPrimaryScale = false): ?GradeScale
    {
        CurrentSchool::set($school);
        setPermissionsTeamId($school->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        if (GradeScale::query()->where('name', GradeScale::STANDARD_NAME)->doesntExist()) {
            app(AddStandardGradeScale::class)->handle($actor);
        }

        if (! $withPrimaryScale) {
            return null;
        }

        return GradeScale::query()->where('name', 'Primary (A-E)')->first()
            ?? app(CreateGradeScale::class)->handle($actor, [
                'name' => 'Primary (A-E)',
                'bands' => self::DEMO_PRIMARY_GRADE_BANDS,
            ]);
    }

    /**
     * Seed Sunrise's 2026-27 exams: a locked Unit Test 1, a part-marked Half-Yearly, and a draft Annual Exam copied from it.
     */
    private function seedSunriseExams(School $sunrise, User $actor, ?GradeScale $primaryScale): void
    {
        CurrentSchool::set($sunrise);
        setPermissionsTeamId($sunrise->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        $year = AcademicYear::query()->where('name', '2026-27')->firstOrFail();

        if ($year->isClosed() || Exam::query()->where('academic_year_id', $year->id)->exists()) {
            return;
        }

        $randomizer = new Randomizer(new Mt19937(self::DEMO_EXAM_MARKS_SEED));
        $classes = SchoolClass::query()->active()->ordered()->get();

        // Unit Test 1: Class 1-10, one 25-mark written paper per subject, fully marked, then locked.
        $unitTest = $this->createDemoExam(
            actor: $actor,
            year: $year,
            name: 'Unit Test 1',
            term: ExamTerm::Term1,
            classes: $classes->filter(static fn (SchoolClass $schoolClass): bool => $schoolClass->sort_order >= 4 && $schoolClass->sort_order <= 13),
            primaryScale: $primaryScale,
        );
        $this->addDemoPapers($actor, $unitTest, '2026-07-20', 9, [['name' => 'Written', 'max_marks' => 25]]);
        $this->enterDemoMarks($actor, $unitTest, $randomizer, fillRatio: 10, withGaps: false);
        app(LockExam::class)->handle($actor, $unitTest->refresh(), $unitTest->versionToken());

        // Half-Yearly: Class 1-12, theory + internal assessment, about 70% of papers marked with absences, exemptions, and gaps.
        $halfYearly = $this->createDemoExam(
            actor: $actor,
            year: $year,
            name: 'Half-Yearly Exam',
            term: ExamTerm::Term1,
            classes: $classes->filter(static fn (SchoolClass $schoolClass): bool => $schoolClass->sort_order >= 4),
            primaryScale: $primaryScale,
        );
        $this->addDemoPapers($actor, $halfYearly, '2026-09-21', 33, [
            ['name' => 'Theory', 'max_marks' => 80],
            ['name' => 'Internal', 'max_marks' => 20],
        ]);
        $this->enterDemoMarks($actor, $halfYearly, $randomizer, fillRatio: 7, withGaps: true);

        // Annual Exam: copies the Half-Yearly papers and grade scales, with no dates or marks yet.
        app(CreateExam::class)->handle($actor, [
            'academic_year_id' => $year->id,
            'name' => 'Annual Exam',
            'term' => ExamTerm::Term2->value,
            'class_ids' => $halfYearly->examClasses()->pluck('class_id')->all(),
            'copy_from_exam_id' => $halfYearly->id,
        ]);
    }

    /**
     * Seed one fully marked, unlocked Unit Test in a secondary demo school.
     */
    private function seedSecondarySchoolExams(School $school, User $actor): void
    {
        CurrentSchool::set($school);
        setPermissionsTeamId($school->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        $year = AcademicYear::query()->where('name', '2026-27')->firstOrFail();

        if ($year->isClosed() || Exam::query()->where('academic_year_id', $year->id)->exists()) {
            return;
        }

        $classIdsWithSections = Section::query()->where('academic_year_id', $year->id)->pluck('class_id')->unique()->all();
        $classes = SchoolClass::query()->whereIn('id', $classIdsWithSections)->ordered()->get();

        if ($classes->isEmpty()) {
            return;
        }

        $unitTest = $this->createDemoExam($actor, $year, 'Unit Test 1', ExamTerm::Term1, $classes, null);
        $this->addDemoPapers($actor, $unitTest, '2026-07-27', 12, [['name' => 'Written', 'max_marks' => 30]]);
        $this->enterDemoMarks($actor, $unitTest, new Randomizer(new Mt19937(self::DEMO_EXAM_MARKS_SEED + 1)), fillRatio: 10, withGaps: false);
    }

    /**
     * Create an exam for the given classes, grading Class 1-5 on the primary scale when one is given.
     *
     * @param  Collection<int, SchoolClass>  $classes
     */
    private function createDemoExam(
        User $actor,
        AcademicYear $year,
        string $name,
        ExamTerm $term,
        Collection $classes,
        ?GradeScale $primaryScale,
    ): Exam {
        $exam = app(CreateExam::class)->handle($actor, [
            'academic_year_id' => $year->id,
            'name' => $name,
            'term' => $term->value,
            'class_ids' => $classes->pluck('id')->values()->all(),
        ]);

        if ($primaryScale instanceof GradeScale) {
            $updateScale = app(UpdateExamClassScale::class);

            foreach ($exam->examClasses()->with('schoolClass:id,sort_order')->get() as $examClass) {
                if ($examClass->schoolClass->sort_order >= 4 && $examClass->schoolClass->sort_order <= 8) {
                    $updateScale->handle($actor, $exam, $examClass, $primaryScale->id);
                }
            }
        }

        return $exam;
    }

    /**
     * Add a paper for each scholastic subject taught to every class in the exam, one subject per day from the first date.
     *
     * @param  list<array{name: string, max_marks: int}>  $components
     */
    private function addDemoPapers(User $actor, Exam $exam, string $firstDate, int $passMarks, array $components): void
    {
        $saveExamPaper = app(SaveExamPaper::class);
        $scholasticSubjects = Subject::query()
            ->where('kind', SubjectKind::Scholastic)
            ->where('status', SubjectStatus::Active)
            ->pluck('id', 'code')
            ->all();
        $startDate = CarbonImmutable::parse($firstDate);

        foreach ($exam->examClasses()->with('schoolClass:id,sort_order')->get() as $examClass) {
            $dayOffset = 0;

            foreach ($this->demoSubjectCodesFor($examClass->schoolClass) as $code) {
                $subjectId = $scholasticSubjects[$code] ?? null;

                if (! is_string($subjectId)) {
                    continue;
                }

                $examDate = $startDate->addDays($dayOffset);

                if ($examDate->isSunday()) {
                    $dayOffset++;
                    $examDate = $examDate->addDay();
                }

                $saveExamPaper->handle($actor, $exam, $examClass, null, [
                    'subject_id' => $subjectId,
                    'exam_date' => $examDate->toDateString(),
                    'pass_marks' => $passMarks,
                    'components' => $components,
                ]);

                $dayOffset++;
            }
        }
    }

    /**
     * Enter marks for fillRatio-in-10 of the exam's papers in every section, with rare absences and, when asked,
     * one fully exempt student per class and one blank cell in a few sections.
     */
    private function enterDemoMarks(User $actor, Exam $exam, Randomizer $randomizer, int $fillRatio, bool $withGaps): void
    {
        $resolveMarksSheet = app(ResolveMarksSheet::class);
        $saveExamMarks = app(SaveExamMarks::class);

        $examClasses = $exam->examClasses()
            ->with([
                'schoolClass:id,sort_order',
                'papers' => static fn ($query) => $query->with(['components', 'subject:id,code'])->orderBy('id'),
            ])
            ->get()
            ->sortBy(static fn (ExamClass $examClass): int => $examClass->schoolClass->sort_order)
            ->values();

        foreach ($examClasses as $classIndex => $examClass) {
            $sections = Section::query()
                ->where('academic_year_id', $exam->academic_year_id)
                ->where('class_id', $examClass->class_id)
                ->orderBy('name')
                ->get();

            foreach ($examClass->papers->values() as $paperIndex => $paper) {
                if (($paperIndex + $classIndex) % 10 >= $fillRatio) {
                    continue;
                }

                foreach ($sections as $sectionIndex => $section) {
                    $sheet = $resolveMarksSheet->handle($section, $paper);
                    $entries = [];
                    $activeRows = $sheet->rows->reject(static fn (MarksSheetRow $row): bool => $row->hasLeft)->values();

                    foreach ($activeRows as $rowIndex => $row) {
                        $isExempt = $withGaps && $sectionIndex === 0 && $rowIndex === 0 && $paper->subject->code === 'HIN';
                        $isAbsent = ! $isExempt && $randomizer->getInt(1, 100) <= 2;
                        $ability = 0.40 + (crc32($row->studentName) % 56) / 100;

                        foreach ($paper->components as $component) {
                            if ($isExempt) {
                                $entries[$row->enrollmentId][$component->id] = ExamMarkCell::EXEMPT;

                                continue;
                            }

                            if ($isAbsent) {
                                $entries[$row->enrollmentId][$component->id] = ExamMarkCell::ABSENT;

                                continue;
                            }

                            $isGap = $withGaps
                                && $sectionIndex === 1
                                && $paperIndex === 0
                                && $rowIndex === $activeRows->count() - 1
                                && $component->sort_order === 1;

                            if ($isGap) {
                                continue;
                            }

                            $percent = max(0.0, min(1.0, $ability + $randomizer->getInt(-12, 12) / 100));
                            $entries[$row->enrollmentId][$component->id] = (string) (int) round($component->max_marks * $percent);
                        }
                    }

                    if ($entries === []) {
                        continue;
                    }

                    $saveExamMarks->handle($actor, $exam, $section, $paper, $entries, $sheet->cells());
                }
            }
        }
    }

    /**
     * Get the subject codes taught to a class, by its place in the class order.
     *
     * @return list<string>
     */
    private function demoSubjectCodesFor(SchoolClass $schoolClass): array
    {
        foreach (self::DEMO_SUBJECTS_BY_CLASS_BAND as $highestSortOrder => $codes) {
            if ($schoolClass->sort_order <= $highestSortOrder) {
                return $codes;
            }
        }

        return [];
    }

    /**
     * Permanently close historical academic years (2022-23 through 2024-25) once historical records are seeded.
     */
    private function closeHistoricalAcademicYears(School $school): void
    {
        $closedSpecs = array_filter(
            self::DEMO_ACADEMIC_YEARS,
            static fn (array $spec): bool => $spec['closed_at'] !== null,
        );

        CurrentSchool::runFor($school, function () use ($closedSpecs): void {
            foreach ($closedSpecs as $spec) {
                $year = AcademicYear::query()->where('name', $spec['name'])->first();

                if (! $year instanceof AcademicYear || $year->closed_at !== null) {
                    continue;
                }

                $year->is_current = false;
                $year->closed_at = CarbonImmutable::parse((string) $spec['closed_at']);
                $year->save();
            }
        });
    }

    /**
     * Decide whether to add the large Sunrise dataset (about 1,000 students and 55 staff with photos).
     *
     * Tests skip it so seeder tests keep checking the curated data and stay fast.
     */
    private function shouldSeedBulkDemoData(): bool
    {
        return ! app()->environment('testing');
    }

    /**
     * Download any missing portraits of the shared demo photo pool and list the usable files by gender.
     *
     * Files live in database/seeders/avatars/pool, which git ignores. A failed download is skipped, so seeding works offline with fewer photos.
     *
     * @return array{male: list<string>, female: list<string>}
     */
    private function ensureDemoAvatarPool(): array
    {
        $directory = database_path('seeders/avatars/pool');
        $pool = ['male' => [], 'female' => []];

        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            return $pool;
        }

        foreach (['male' => 'men', 'female' => 'women'] as $gender => $remoteFolder) {
            for ($number = 0; $number < self::DEMO_AVATAR_POOL_SIZE; $number++) {
                $path = "{$directory}/{$remoteFolder}-{$number}.jpg";

                if (! is_file($path)) {
                    try {
                        $response = Http::connectTimeout(5)
                            ->timeout(15)
                            ->get("https://randomuser.me/api/portraits/{$remoteFolder}/{$number}.jpg");
                    } catch (Throwable) {
                        continue;
                    }

                    if (! $response->successful() || $response->body() === '') {
                        continue;
                    }

                    file_put_contents($path, $response->body());
                }

                $pool[$gender][] = $path;
            }
        }

        return $pool;
    }

    /**
     * Pick a pool portrait for a gender, cycling through the pool by number.
     *
     * @param  array{male: list<string>, female: list<string>}  $avatarPool
     */
    private function pickPoolAvatar(array $avatarPool, ?Gender $gender, int $number): ?string
    {
        $files = $gender === Gender::Male ? $avatarPool['male'] : $avatarPool['female'];

        if ($files === []) {
            $files = [...$avatarPool['male'], ...$avatarPool['female']];
        }

        return $files === [] ? null : $files[$number % count($files)];
    }

    /**
     * Seed 34 more Sunrise staff with past joining dates, 7 of them disabled in earlier years, each with a pool portrait.
     *
     * @param  array{male: list<string>, female: list<string>}  $avatarPool
     * @return list<User> The active teachers, for class teacher assignment.
     */
    private function seedSunriseBulkStaff(School $sunrise, array $avatarPool): array
    {
        /** @var list<User> $activeTeachers */
        $activeTeachers = [];
        $disk = Storage::disk('public');

        for ($index = 0; $index < self::DEMO_BULK_STAFF_COUNT; $index++) {
            $gender = $index % 2 === 0 ? Gender::Female : Gender::Male;
            $firstNames = $gender === Gender::Female ? self::DEMO_BULK_STAFF_FEMALE_NAMES : self::DEMO_BULK_STAFF_MALE_NAMES;
            $firstName = $firstNames[intdiv($index, 2) % count($firstNames)];
            $family = self::FAMILY_CATALOG[($index * 7 + 3) % count(self::FAMILY_CATALOG)];
            $name = "{$firstName} {$family['surname']}";
            $email = sprintf('%s.%s%02d@sunrise.demo.test', Str::slug($firstName, ''), Str::slug($family['surname'], ''), $index + 1);
            $mobile = sprintf('+9198250%05d', 20000 + $index);
            $role = match (true) {
                $index === 0 => SchoolRole::Admin,
                $index <= 3 => SchoolRole::Accountant,
                default => SchoolRole::Teacher,
            };
            $isDisabled = in_array($index, self::DEMO_BULK_DISABLED_STAFF_INDICES, true);

            $user = $this->ensureUser($name, $email, $mobile);

            if ($user->gender !== $gender) {
                $user->gender = $gender;
                $user->save();
            }

            $membership = $this->ensureMembership(
                $user,
                $sunrise,
                $isDisabled ? MembershipStatus::Disabled : MembershipStatus::Active,
                $role,
            );

            // Disabled staff joined earlier and left between 2023 and 2025; others joined across 2014 to 2025.
            $joinedAt = $isDisabled
                ? CarbonImmutable::create(2015 + ($index % 6), 6, 1 + ($index % 20), 9)
                : CarbonImmutable::create(2014 + ($index % 12), 6, 1 + ($index % 20), 9);
            $disabledAt = $isDisabled
                ? CarbonImmutable::create(2023 + ($index % 3), 1 + ($index % 11), 10 + ($index % 15), 17)
                : null;

            $membershipUpdate = ['joined_at' => $joinedAt];
            $profileUpdate = ['joined_at' => $joinedAt->toDateString()];

            if ($disabledAt instanceof CarbonImmutable) {
                $membershipUpdate['disabled_at'] = $disabledAt;
                $profileUpdate['disabled_at'] = $disabledAt;
            }

            DB::table('memberships')->where('id', $membership->id)->update($membershipUpdate);
            DB::table('staff_profiles')->where('membership_id', $membership->id)->update($profileUpdate);

            $sourcePath = $this->pickPoolAvatar($avatarPool, $gender, $index * 3 + 1);

            if ($sourcePath !== null && ! (filled($user->avatar_path) && $disk->exists($user->avatar_path))) {
                $avatarPath = 'avatars/'.$user->id.'/'.basename($sourcePath);
                $contents = file_get_contents($sourcePath);

                if (is_string($contents) && $contents !== '' && $disk->put($avatarPath, $contents)) {
                    $user->avatar_path = $avatarPath;
                    $user->save();
                }
            }

            if ($role === SchoolRole::Teacher && ! $isDisabled) {
                $activeTeachers[] = $user;
            }
        }

        return $activeTeachers;
    }

    /**
     * Seed about 950 more Sunrise students across 2022-23 to 2026-27 with year-by-year promotion, Class 12 pass-outs, and mid-year leavers.
     *
     * Runs before past years close and before attendance, fees, and exams, so those steps include the new students.
     *
     * @param  list<User>  $bulkTeachers
     * @param  array{male: list<string>, female: list<string>}  $avatarPool
     */
    private function seedSunriseBulkStudents(School $sunrise, User $actor, array $bulkTeachers, array $avatarPool): void
    {
        CurrentSchool::set($sunrise);
        setPermissionsTeamId($sunrise->id);

        /** @var Collection<int, AcademicYear> $years */
        $years = AcademicYear::query()
            ->whereIn('name', array_column(self::DEMO_ACADEMIC_YEARS, 'name'))
            ->get();
        $yearsByName = $years->keyBy('name');
        $yearNamesById = $years->pluck('name', 'id')->all();
        $yearIds = $years->modelKeys();

        /** @var array<string, int> $classOffsets */
        $classOffsets = SchoolClass::query()
            ->whereIn('name', array_column(self::DEMO_CLASSES, 'name'))
            ->ordered()
            ->pluck('id')
            ->flip()
            ->all();

        /** @var array<string, array<int, array<string, Section>>> $sectionsByYear */
        $sectionsByYear = [];

        foreach (Section::query()->whereIn('academic_year_id', $yearIds)->get() as $section) {
            $yearName = $yearNamesById[$section->academic_year_id] ?? null;
            $offset = $classOffsets[$section->class_id] ?? null;

            if (is_string($yearName) && is_int($offset)) {
                $sectionsByYear[$yearName][$offset][$section->name] = $section;
            }
        }

        $this->assignBulkClassTeachers($sectionsByYear, $bulkTeachers);

        /** @var array<string, int> $rollCounters */
        $rollCounters = Enrollment::query()
            ->whereIn('academic_year_id', $yearIds)
            ->groupBy('section_id')
            ->selectRaw('section_id, MAX(roll_number) as max_roll')
            ->pluck('max_roll', 'section_id')
            ->map(static fn (mixed $roll): int => is_numeric($roll) ? (int) $roll : 0)
            ->all();

        /** @var array<string, int> $sectionSizes */
        $sectionSizes = Enrollment::query()
            ->whereIn('academic_year_id', $yearIds)
            ->groupBy('section_id')
            ->selectRaw('section_id, COUNT(*) as size')
            ->pluck('size', 'section_id')
            ->map(static fn (mixed $size): int => is_numeric($size) ? (int) $size : 0)
            ->all();

        $randomizer = new Randomizer(new Mt19937(self::DEMO_BULK_SEED));
        $context = [
            'actor' => $actor,
            'randomizer' => $randomizer,
            'number' => 0,
            'families' => [],
            'rolls' => $rollCounters,
            'sizes' => $sectionSizes,
        ];
        $lastOffset = count(self::DEMO_CLASSES) - 1;

        /** @var array<string, array{student: Student, offset: int, section: string, enrollment: Enrollment}> $roster */
        $roster = [];
        $previousYear = null;

        foreach (self::DEMO_ACADEMIC_YEARS as $yearSpec) {
            $year = $yearsByName->get($yearSpec['name']);

            if (! $year instanceof AcademicYear || $year->isClosed()) {
                continue;
            }

            // Year end: Class 12 passes out and everyone else moves up a class in the same section.
            if ($previousYear instanceof AcademicYear) {
                foreach ($roster as $key => $entry) {
                    if ($entry['offset'] === $lastOffset) {
                        $entry['enrollment']->status = EnrollmentStatus::Left;
                        $entry['enrollment']->left_on = $previousYear->ends_on;
                        $entry['enrollment']->leaving_reason = LeavingReason::CompletedSchooling;
                        $entry['enrollment']->save();
                        $entry['student']->status = StudentStatus::PassedOut;
                        $entry['student']->save();
                        unset($roster[$key]);

                        continue;
                    }

                    $entry['enrollment']->status = EnrollmentStatus::Promoted;
                    $entry['enrollment']->save();

                    $nextSection = $sectionsByYear[$year->name][$entry['offset'] + 1][$entry['section']] ?? null;

                    if (! $nextSection instanceof Section) {
                        unset($roster[$key]);

                        continue;
                    }

                    $roster[$key]['offset'] = $entry['offset'] + 1;
                    $roster[$key]['enrollment'] = $this->createBulkEnrollment(
                        $context,
                        $entry['student'],
                        $year,
                        $nextSection,
                        $year->starts_on->addDays($randomizer->getInt(0, 4))->toDateString(),
                        false,
                    );
                }
            }

            // New admissions: a full school in the first year, then a Nursery intake plus a few lateral joiners each year.
            $intake = $previousYear === null
                ? array_fill(0, count(self::DEMO_CLASSES), self::DEMO_BULK_INITIAL_PER_CLASS)
                : [0 => self::DEMO_BULK_NURSERY_INTAKE] + array_fill(1, $lastOffset - 2, self::DEMO_BULK_LATERAL_PER_CLASS);

            foreach ($intake as $offset => $count) {
                $sectionA = $sectionsByYear[$year->name][$offset]['A'] ?? null;
                $sectionB = $sectionsByYear[$year->name][$offset]['B'] ?? null;

                if (! $sectionA instanceof Section || ! $sectionB instanceof Section) {
                    continue;
                }

                for ($position = 0; $position < $count; $position++) {
                    $section = ($context['sizes'][$sectionA->id] ?? 0) <= ($context['sizes'][$sectionB->id] ?? 0) ? $sectionA : $sectionB;
                    $admitted = $this->createBulkStudent($context, $year, $section, $offset, $previousYear === null);
                    $roster[$admitted['student']->id] = [
                        'student' => $admitted['student'],
                        'offset' => $offset,
                        'section' => $section->name,
                        'enrollment' => $admitted['enrollment'],
                    ];
                }
            }

            // About 3% leave during the year, never later than yesterday.
            $leaverCount = intdiv(count($roster) * 3, 100);

            if ($leaverCount > 0 && $roster !== []) {
                $yesterday = $sunrise->today()->subDay();
                $yearLeaveEnd = $year->ends_on->subMonth();
                $leaveEnd = $yearLeaveEnd->lessThan($yesterday) ? $yearLeaveEnd : $yesterday;
                $leaveStart = $year->starts_on->addMonths(3);
                $leaveSpanDays = max(0, (int) $leaveStart->diffInDays($leaveEnd));
                $reasons = [LeavingReason::Transfer, LeavingReason::Relocation, LeavingReason::Financial, LeavingReason::Medical];

                foreach ((array) $randomizer->pickArrayKeys($roster, $leaverCount) as $key) {
                    $entry = $roster[$key];
                    $entry['enrollment']->status = EnrollmentStatus::Left;
                    $entry['enrollment']->left_on = $leaveStart->addDays($randomizer->getInt(0, $leaveSpanDays));
                    $entry['enrollment']->leaving_reason = $reasons[$randomizer->getInt(0, count($reasons) - 1)];
                    $entry['enrollment']->save();
                    $entry['student']->status = StudentStatus::Left;
                    $entry['student']->save();
                    unset($roster[$key]);
                }
            }

            $previousYear = $year;
        }

        $this->assignDemoStudentPhotos($sunrise, $avatarPool);
    }

    /**
     * Give each year's sections that still have no class teacher one of the extra teachers, keeping the two showcase sections unassigned.
     *
     * @param  array<string, array<int, array<string, Section>>>  $sectionsByYear
     * @param  list<User>  $bulkTeachers
     */
    private function assignBulkClassTeachers(array $sectionsByYear, array $bulkTeachers): void
    {
        $lastOffset = count(self::DEMO_CLASSES) - 1;

        foreach ($sectionsByYear as $sectionsByOffset) {
            $availableTeachers = $bulkTeachers;
            ksort($sectionsByOffset);

            foreach ($sectionsByOffset as $offset => $sectionsByName) {
                foreach ($sectionsByName as $sectionName => $section) {
                    $isUnassignedShowcase = $sectionName === 'B' && ($offset === 0 || $offset === $lastOffset);

                    if ($section->class_teacher_user_id !== null || $isUnassignedShowcase) {
                        continue;
                    }

                    $teacher = array_shift($availableTeachers);

                    if (! $teacher instanceof User) {
                        return;
                    }

                    $section->class_teacher_user_id = $teacher->id;
                    $section->save();
                }
            }
        }
    }

    /**
     * Create one bulk student with a father (sometimes a mother, sometimes a sibling's family) and their first enrollment.
     *
     * @param  BulkSeedContext  $context
     * @return array{student: Student, enrollment: Enrollment}
     */
    private function createBulkStudent(array &$context, AcademicYear $year, Section $section, int $offset, bool $isFoundingYear): array
    {
        $randomizer = $context['randomizer'];
        $number = ++$context['number'];
        $startYear = $year->starts_on->year;

        // Founding-year students in higher classes joined the school in earlier years; everyone else is admitted for this year.
        $admissionYear = $isFoundingYear ? $startYear - $randomizer->getInt(0, min($offset, 7)) : $startYear;
        $isLateral = ! $isFoundingYear && $offset > 0;
        $admissionDate = $isLateral
            ? CarbonImmutable::create($admissionYear, $randomizer->getInt(4, 6), $randomizer->getInt(1, 28))
            : CarbonImmutable::create($admissionYear, $randomizer->getInt(2, 3), $randomizer->getInt(1, 28));
        $enrolledOn = $isLateral
            ? $admissionDate->toDateString()
            : $year->resolveEnrollmentDate($admissionDate->toDateString())->toDateString();

        $siblingFamilies = array_keys(array_filter($context['families'], static fn (array $family): bool => $family['children'] < 3));
        $isSibling = $siblingFamilies !== [] && $randomizer->getInt(1, 100) <= 8;

        if ($isSibling) {
            $familyIndex = $siblingFamilies[$randomizer->getInt(0, count($siblingFamilies) - 1)];
        } else {
            $templateIndex = $randomizer->getInt(0, count(self::FAMILY_CATALOG) - 1);
            $surname = self::FAMILY_CATALOG[$templateIndex]['surname'];
            $father = new Guardian([
                'name' => $this->alternateParentFirstName(true, $randomizer->getInt(0, 999)).' '.$surname,
                'mobile' => sprintf('+917%09d', 512000000 + $number),
                'occupation' => self::DEMO_BULK_OCCUPATIONS[$randomizer->getInt(0, count(self::DEMO_BULK_OCCUPATIONS) - 1)],
            ]);
            $father->save();

            $motherId = null;

            if ($randomizer->getInt(1, 100) <= 30) {
                $mother = new Guardian([
                    'name' => $this->alternateParentFirstName(false, $randomizer->getInt(0, 999)).' '.$surname,
                    'mobile' => sprintf('+916%09d', 512000000 + $number),
                    'occupation' => $number % 2 === 0
                        ? 'Homemaker'
                        : self::DEMO_BULK_OCCUPATIONS[$randomizer->getInt(0, count(self::DEMO_BULK_OCCUPATIONS) - 1)],
                ]);
                $mother->save();
                $motherId = $mother->id;
            }

            $context['families'][] = [
                'template' => $templateIndex,
                'father_id' => $father->id,
                'mother_id' => $motherId,
                'address' => sprintf('%d, %s', $randomizer->getInt(1, 450), self::DEMO_BULK_STREETS[$randomizer->getInt(0, count(self::DEMO_BULK_STREETS) - 1)]),
                'children' => 0,
            ];
            $familyIndex = array_key_last($context['families']);
        }

        $family = $context['families'][$familyIndex];
        $template = self::FAMILY_CATALOG[$family['template']];
        $gender = $randomizer->getInt(0, 1) === 0 ? Gender::Male : Gender::Female;
        $firstNames = $gender === Gender::Male ? self::DEMO_BULK_BOY_NAMES : self::DEMO_BULK_GIRL_NAMES;
        $bloodGroups = BloodGroup::cases();

        $studentData = [
            'admission_no' => sprintf('SPS-%d-%04d', $admissionYear, 1000 + $number),
            'admission_date' => $admissionDate->toDateString(),
            'name' => $firstNames[$randomizer->getInt(0, count($firstNames) - 1)].' '.$template['surname'],
            'date_of_birth' => CarbonImmutable::create($startYear - 4 - $offset, $randomizer->getInt(1, 12), $randomizer->getInt(1, 28))->toDateString(),
            'gender' => $gender->value,
            'nationality' => 'Indian',
            'mother_tongue' => $template['tongue'],
            'blood_group' => $bloodGroups[$randomizer->getInt(0, count($bloodGroups) - 1)]->value,
            'address_line' => $family['address'],
            'city' => 'Ahmedabad',
            'state' => IndianState::Gujarat->value,
            'pincode' => self::DEMO_BULK_PINCODES[$randomizer->getInt(0, count(self::DEMO_BULK_PINCODES) - 1)],
        ];

        if ($isLateral) {
            $studentData['previous_school'] = self::DEMO_BULK_PREVIOUS_SCHOOLS[$randomizer->getInt(0, count(self::DEMO_BULK_PREVIOUS_SCHOOLS) - 1)];
            $studentData['previous_tc_no'] = sprintf('TC-%d-%04d', $admissionYear, 1000 + $number);
        }

        if ($number % 2 === 0) {
            $studentData['social_category'] = $template['category']->value;
            $studentData['religion'] = $template['religion']->value;
            $studentData['apaar_id'] = sprintf('5%011d', $number);
            $studentData['pen'] = sprintf('6%010d', $number);
            $studentData['aadhaar_last4'] = sprintf('%04d', ($number * 37) % 10000);
        }

        $student = new Student($studentData);
        $student->consent_recorded_at = $admissionDate->setTime(11, 0);
        $student->consent_recorded_by = $context['actor']->id;
        $student->save();

        $fatherLink = new StudentGuardian([
            'student_id' => $student->id,
            'guardian_id' => $family['father_id'],
            'relationship' => GuardianRelationship::Father->value,
            'is_primary' => true,
        ]);
        $fatherLink->save();

        if ($family['mother_id'] !== null) {
            $motherLink = new StudentGuardian([
                'student_id' => $student->id,
                'guardian_id' => $family['mother_id'],
                'relationship' => GuardianRelationship::Mother->value,
                'is_primary' => false,
            ]);
            $motherLink->save();
        }

        $family['children']++;
        $context['families'][$familyIndex] = $family;

        $enrollment = $this->createBulkEnrollment(
            $context,
            $student,
            $year,
            $section,
            $enrolledOn,
            Enrollment::suggestsNewAdmission($admissionDate, $year),
        );

        return ['student' => $student, 'enrollment' => $enrollment];
    }

    /**
     * Enroll a bulk student in a section with the next free roll number.
     *
     * @param  BulkSeedContext  $context
     */
    private function createBulkEnrollment(array &$context, Student $student, AcademicYear $year, Section $section, string $enrolledOn, bool $isNewAdmission): Enrollment
    {
        $roll = ($context['rolls'][$section->id] ?? 0) + 1;
        $context['rolls'][$section->id] = $roll;
        $context['sizes'][$section->id] = ($context['sizes'][$section->id] ?? 0) + 1;

        $enrollment = new Enrollment([
            'student_id' => $student->id,
            'academic_year_id' => $year->id,
            'section_id' => $section->id,
            'roll_number' => $roll,
            'status' => EnrollmentStatus::Active,
            'enrolled_on' => $enrolledOn,
            'is_new_admission' => $isNewAdmission,
        ]);
        $enrollment->school_id = $section->school_id;
        $enrollment->save();

        return $enrollment;
    }

    /**
     * Give every Sunrise student without a photo a pool portrait, stored privately like an uploaded photo.
     *
     * @param  array{male: list<string>, female: list<string>}  $avatarPool
     */
    private function assignDemoStudentPhotos(School $sunrise, array $avatarPool): void
    {
        if ($avatarPool['male'] === [] && $avatarPool['female'] === []) {
            return;
        }

        $disk = Storage::disk(Student::PHOTO_DISK);
        /** @var array<string, string> $contentsByFile */
        $contentsByFile = [];

        $students = Student::query()
            ->whereNull('photo_path')
            ->get(['id', 'school_id', 'gender']);

        foreach ($students as $student) {
            $sourcePath = $this->pickPoolAvatar($avatarPool, $student->gender, abs(crc32($student->id)));

            if ($sourcePath === null) {
                continue;
            }

            if (! isset($contentsByFile[$sourcePath])) {
                $contents = file_get_contents($sourcePath);
                $contentsByFile[$sourcePath] = is_string($contents) ? $contents : '';
            }

            if ($contentsByFile[$sourcePath] === '') {
                continue;
            }

            $photoPath = "schools/{$sunrise->id}/students/{$student->id}/".basename($sourcePath);

            if ($disk->put($photoPath, $contentsByFile[$sourcePath])) {
                DB::table('students')->where('id', $student->id)->update(['photo_path' => $photoPath]);
            }
        }
    }

    /**
     * Record fee receipts for students without one: about 55% pay every instalment due so far, 20% pay only the first, the rest owe.
     */
    private function seedSunriseBulkFeePayments(School $sunrise, User $actor): void
    {
        CurrentSchool::set($sunrise);
        setPermissionsTeamId($sunrise->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        try {
            Event::fakeFor(function () use ($sunrise, $actor): void {
                $year = AcademicYear::query()->where('name', '2026-27')->first();

                if (! $year instanceof AcademicYear || $year->isClosed()) {
                    return;
                }

                $today = $sunrise->today()->startOfDay();

                /** @var Collection<int, FeeInstallment> $dueInstallments */
                $dueInstallments = FeeInstallment::query()
                    ->where('academic_year_id', $year->id)
                    ->where('due_date', '<=', $today->toDateString())
                    ->orderBy('due_date')
                    ->get();

                $firstInstallment = $dueInstallments->first();

                if (! $firstInstallment instanceof FeeInstallment) {
                    return;
                }

                $paidEnrollmentIds = array_flip(
                    FeeReceipt::query()->where('academic_year_id', $year->id)->distinct()->pluck('enrollment_id')->all(),
                );

                $chargesByEnrollment = FeeCharge::query()
                    ->where('academic_year_id', $year->id)
                    ->whereIn('fee_installment_id', $dueInstallments->modelKeys())
                    ->whereNull('cancelled_at')
                    ->get()
                    ->groupBy('enrollment_id');

                $enrollments = Enrollment::query()
                    ->where('academic_year_id', $year->id)
                    ->where('status', EnrollmentStatus::Active)
                    ->orderBy('id')
                    ->get();

                $randomizer = new Randomizer(new Mt19937(self::DEMO_BULK_SEED + 7));
                $collectPayment = app(CollectFeePayment::class);
                $modes = [
                    ...array_fill(0, 8, PaymentMode::Upi),
                    ...array_fill(0, 6, PaymentMode::Cash),
                    ...array_fill(0, 3, PaymentMode::BankTransfer),
                    ...array_fill(0, 2, PaymentMode::Card),
                    PaymentMode::Cheque,
                ];

                foreach ($enrollments as $enrollment) {
                    $charges = $chargesByEnrollment->get($enrollment->id);

                    if (isset($paidEnrollmentIds[$enrollment->id]) || $charges === null) {
                        continue;
                    }

                    $choice = $randomizer->getInt(1, 100);

                    if ($choice > 75) {
                        continue;
                    }

                    $payable = $choice <= 55
                        ? $charges
                        : $charges->where('fee_installment_id', $firstInstallment->id);
                    $amount = 0;
                    $lastDueDate = $firstInstallment->due_date;

                    foreach ($payable as $charge) {
                        $amount += $charge->owedPaise();
                        $chargeDueDate = $dueInstallments->firstWhere('id', $charge->fee_installment_id)?->due_date;

                        if ($chargeDueDate !== null && $chargeDueDate->greaterThan($lastDueDate)) {
                            $lastDueDate = $chargeDueDate;
                        }
                    }

                    if ($amount <= 0) {
                        continue;
                    }

                    $earliest = $enrollment->enrolled_on->greaterThan($year->starts_on) ? $enrollment->enrolled_on : $year->starts_on;
                    $paidOn = $lastDueDate->subDays($randomizer->getInt(0, 20));
                    $paidOn = $paidOn->lessThan($earliest) ? $earliest : $paidOn;
                    $paidOn = $paidOn->greaterThan($today) ? $today : $paidOn;
                    $mode = $modes[$randomizer->getInt(0, count($modes) - 1)];

                    $collectPayment->handle(
                        actor: $actor,
                        enrollment: $enrollment,
                        amountPaise: $amount,
                        paymentMode: $mode,
                        paidOn: $paidOn->toDateString(),
                        idempotencyKey: strtolower((string) Str::ulid()),
                        reference: $mode === PaymentMode::Cash ? null : sprintf('%s-BULK-%06d', strtoupper($mode->value), $randomizer->getInt(1, 999999)),
                        bankName: $mode === PaymentMode::Cheque ? 'Bank of Baroda' : null,
                        chequeDate: $mode === PaymentMode::Cheque ? $paidOn->subDay()->toDateString() : null,
                    );
                }
            }, [FeePaymentReceived::class]);
        } finally {
            CurrentSchool::forget();
            setPermissionsTeamId(null);
        }
    }
}
