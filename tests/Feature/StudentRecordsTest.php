<?php

use App\Actions\Students\RecordStudentDocuments;
use App\Actions\Students\UpdateStudent;
use App\Actions\Students\UpdateStudentPhoto;
use App\Enums\AdmissionDocument;
use App\Enums\MembershipStatus;
use App\Enums\SchoolPermission;
use App\Enums\SchoolRole;
use App\Enums\SocialCategory;
use App\Livewire\Students\DocumentsCard;
use App\Livewire\Students\Edit as StudentsEdit;
use App\Livewire\Students\PhotoCard;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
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
 * Create an active member of the school with the given role, with the school as the current tenant.
 */
function createStudentRecordsMember(School $school, SchoolRole $role): User
{
    $user = User::factory()->create();
    Membership::factory()->active()->for($user)->for($school)->create(['status' => MembershipStatus::Active]);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');

    return $user;
}

/**
 * Create a member who may view and manage students but not see sensitive details or correct identity fields.
 */
function createStudentRecordsClerk(School $school): User
{
    setPermissionsTeamId(null);
    $clerkRole = Role::firstOrCreate(['name' => 'Records Clerk', 'guard_name' => 'web', 'school_id' => null]);
    $clerkRole->syncPermissions([SchoolPermission::StudentsView->value, SchoolPermission::StudentsManage->value]);

    $clerk = User::factory()->create();
    Membership::factory()->active()->for($clerk)->for($school)->create(['status' => MembershipStatus::Active]);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $clerk->assignRole($clerkRole);
    $clerk->unsetRelation('roles')->unsetRelation('permissions');

    return $clerk;
}

/**
 * Build an update payload from the student's current profile, with overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function studentRecordsProfile(Student $student, array $overrides = []): array
{
    return array_merge([
        'expected_version' => $student->versionToken(),
        'admission_no' => $student->admission_no,
        'admission_date' => $student->admission_date->toDateString(),
        'name' => $student->name,
        'date_of_birth' => $student->date_of_birth->toDateString(),
        'gender' => $student->gender->value,
    ], $overrides);
}

/**
 * Create the current academic year with one section of Class 5.
 *
 * @return array{year: AcademicYear, section: Section}
 */
function createStudentRecordsSection(School $school): array
{
    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 5']);
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);

    return ['year' => $year, 'section' => $section];
}

test('student profiles reject a religion outside the official list', function (string $field, string $value) {
    $school = School::factory()->active()->create();
    $owner = createStudentRecordsMember($school, SchoolRole::Owner);
    $student = Student::factory()->for($school)->create();

    expect(fn () => (new UpdateStudent)->handle($owner, $student, studentRecordsProfile($student, [$field => $value])))
        ->toThrow(ValidationException::class);

    expect($student->fresh()?->getAttributes()[$field])->toBeNull();
})->with([
    'religion' => ['religion', 'Zoroastrian'],
]);

test('correcting a name or date of birth is forbidden without the identity correction permission while other edits still save', function (string $field, string $correctedValue) {
    $school = School::factory()->active()->create();
    $clerk = createStudentRecordsClerk($school);
    $student = Student::factory()->for($school)->create(['name' => 'Riya Nair', 'date_of_birth' => '2016-05-10']);

    expect(fn () => (new UpdateStudent)->handle($clerk, $student, studentRecordsProfile($student, [
        $field => $correctedValue,
        'correction_reason' => 'Checked against the birth certificate.',
    ])))->toThrow(AuthorizationException::class);

    $updated = (new UpdateStudent)->handle($clerk, $student, studentRecordsProfile($student, ['city' => 'Kochi']))->student;

    expect($updated->name)->toBe('Riya Nair')
        ->and($updated->date_of_birth->toDateString())->toBe('2016-05-10')
        ->and($updated->city)->toBe('Kochi');
})->with([
    'name' => ['name', 'Riya S. Nair'],
    'date of birth' => ['date_of_birth', '2016-05-11'],
]);

test('correcting a name or date of birth needs a reason, which the audit log records with the corrected fields', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentRecordsMember($school, SchoolRole::Owner);
    $student = Student::factory()->for($school)->create(['name' => 'Riya Nair', 'date_of_birth' => '2016-05-10']);

    try {
        (new UpdateStudent)->handle($owner, $student, studentRecordsProfile($student, ['name' => 'Riya S. Nair']));
        $this->fail('Expected the missing reason to be rejected.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['correction_reason'][0] ?? '')
            ->toBe('Enter why the name or date of birth is being corrected, for example the document it was checked against.');
    }

    $result = (new UpdateStudent)->handle($owner, $student, studentRecordsProfile($student, [
        'name' => 'Riya S. Nair',
        'date_of_birth' => '2016-05-11',
        'correction_reason' => 'Checked against the birth certificate.',
    ]));

    $correctionLog = Activity::query()
        ->where('subject_id', $student->id)
        ->where('event', 'student_identity_corrected')
        ->sole();

    expect($result->identityCorrected)->toBeTrue()
        ->and($result->student->name)->toBe('Riya S. Nair')
        ->and($correctionLog->causer_id)->toBe($owner->id)
        ->and($correctionLog->getProperty('fields'))->toBe(['name', 'date_of_birth'])
        ->and($correctionLog->getProperty('reason'))->toBe('Checked against the birth certificate.')
        ->and(json_encode($correctionLog->toArray()))->not->toContain('2016-05-11');
});

test('edit screen asks for a correction reason once the name changes and locks identity fields for staff who cannot correct them', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentRecordsMember($school, SchoolRole::Owner);
    $clerk = createStudentRecordsClerk($school);
    $student = Student::factory()->for($school)->create(['name' => 'Riya Nair']);

    Livewire::actingAs($owner)
        ->test(StudentsEdit::class, ['student' => $student])
        ->assertDontSee('data-test="correction-reason-field"', false)
        ->set('form.name', 'Riya S. Nair')
        ->assertSee('data-test="correction-reason-field"', false)
        ->call('saveProfile')
        ->assertHasErrors(['form.correction_reason']);

    Livewire::actingAs($clerk)
        ->test(StudentsEdit::class, ['student' => $student])
        ->assertSee('Only the principal or an admin can correct the name or date of birth.')
        ->set('form.name', 'Riya S. Nair')
        ->assertDontSee('data-test="correction-reason-field"', false)
        ->call('saveProfile')
        ->assertForbidden();

    expect($student->fresh()?->name)->toBe('Riya Nair');
});

test('uploading a photo keeps it on the private disk, and replacing or removing it deletes the earlier file', function () {
    Storage::fake(Student::PHOTO_DISK);
    $school = School::factory()->active()->create();
    $owner = createStudentRecordsMember($school, SchoolRole::Owner);
    $student = Student::factory()->for($school)->create();

    $card = Livewire::actingAs($owner)
        ->test(PhotoCard::class, ['studentId' => $student->id])
        ->set('photo', UploadedFile::fake()->image('first.jpg', 300, 400))
        ->call('save')
        ->assertHasNoErrors();

    $firstPath = (string) $student->fresh()?->photo_path;

    expect($firstPath)->toStartWith("schools/{$school->id}/students/{$student->id}/")
        ->and($student->fresh()?->photoUrl())->not->toBeNull();
    Storage::disk(Student::PHOTO_DISK)->assertExists($firstPath);

    $card->set('photo', UploadedFile::fake()->image('second.png', 300, 400))
        ->call('save')
        ->assertHasNoErrors();

    $secondPath = (string) $student->fresh()?->photo_path;

    expect($secondPath)->not->toBe($firstPath);
    Storage::disk(Student::PHOTO_DISK)->assertMissing($firstPath);
    Storage::disk(Student::PHOTO_DISK)->assertExists($secondPath);

    $card->call('remove')->assertHasNoErrors();

    expect($student->fresh()?->photo_path)->toBeNull()
        ->and($student->fresh()?->photoUrl())->toBeNull()
        ->and(Activity::query()->where('subject_id', $student->id)->whereIn('event', ['photo_updated', 'photo_removed'])->orderBy('id')->pluck('event')->all())
        ->toBe(['photo_updated', 'photo_updated', 'photo_removed']);
    Storage::disk(Student::PHOTO_DISK)->assertMissing($secondPath);
});

test('a photo that is not an image or is larger than 2 MB is rejected and nothing is stored', function (Closure $makeUpload) {
    Storage::fake(Student::PHOTO_DISK);
    $school = School::factory()->active()->create();
    $owner = createStudentRecordsMember($school, SchoolRole::Owner);
    $student = Student::factory()->for($school)->create();

    expect(fn () => (new UpdateStudentPhoto)->handle($owner, $student, $makeUpload()))
        ->toThrow(ValidationException::class);

    expect($student->fresh()?->photo_path)->toBeNull()
        ->and(Storage::disk(Student::PHOTO_DISK)->allFiles("schools/{$school->id}"))->toBe([]);
})->with([
    'a PDF' => [fn (): UploadedFile => UploadedFile::fake()->create('photo.pdf', 100, 'application/pdf')],
    'a 3 MB image' => [fn (): UploadedFile => UploadedFile::fake()->image('photo.jpg', 300, 400)->size(3_000)],
]);

test('staff who cannot edit students cannot change a photo', function () {
    Storage::fake(Student::PHOTO_DISK);
    $school = School::factory()->active()->create();
    $teacher = createStudentRecordsMember($school, SchoolRole::Teacher);
    $student = Student::factory()->for($school)->create();

    expect(fn () => (new UpdateStudentPhoto)->handle($teacher, $student, UploadedFile::fake()->image('photo.jpg')))
        ->toThrow(AuthorizationException::class);

    expect($student->fresh()?->photo_path)->toBeNull();
});

test('recording documents dates newly received ones, keeps earlier dates, makes unticked ones pending, and logs sensitive certificates only as a count', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentRecordsMember($school, SchoolRole::Owner);
    $student = Student::factory()->for($school)->create([
        'social_category' => SocialCategory::Obc,
        'previous_school' => 'Green Valley School',
    ]);

    $this->travelTo('2026-06-10 10:00:00');
    (new RecordStudentDocuments)->handle($owner, $student, ['birth_certificate', 'caste_certificate']);

    $this->travelTo('2026-06-20 10:00:00');
    $recorded = (new RecordStudentDocuments)->handle($owner, $student, ['caste_certificate', 'transfer_certificate']);

    $logs = Activity::query()->where('subject_id', $student->id)->where('event', 'documents_updated')->orderBy('id')->get();

    expect($recorded->documents_received)->toEqual([
        'caste_certificate' => '2026-06-10',
        'transfer_certificate' => '2026-06-20',
    ])
        ->and($recorded->pendingDocuments(true))->toBe([AdmissionDocument::BirthCertificate, AdmissionDocument::PreviousReportCard])
        ->and($logs)->toHaveCount(2)
        ->and($logs[0]->getProperty('received'))->toBe(['birth_certificate'])
        ->and($logs[0]->getProperty('sensitive_documents_changed'))->toBe(1)
        ->and($logs[1]->getProperty('received'))->toBe(['transfer_certificate'])
        ->and($logs[1]->getProperty('marked_pending'))->toBe(['birth_certificate'])
        ->and(json_encode($logs->toArray()))->not->toContain('caste_certificate');
});

test('staff who cannot see sensitive details neither see nor clear the certificates that would reveal them', function () {
    $school = School::factory()->active()->create();
    $clerk = createStudentRecordsClerk($school);
    $student = Student::factory()->for($school)->create([
        'social_category' => SocialCategory::Sc,
        'documents_received' => ['caste_certificate' => '2026-04-01'],
    ]);

    Livewire::actingAs($clerk)
        ->test(DocumentsCard::class, ['studentId' => $student->id])
        ->assertSee('data-test="document-row-birth_certificate"', false)
        ->assertDontSee('data-test="document-row-caste_certificate"', false)
        ->set('received', ['birth_certificate'])
        ->call('save');

    expect($student->fresh()?->documents_received)->toEqual([
        'caste_certificate' => '2026-04-01',
        'birth_certificate' => CurrentSchool::getOrFail()->today()->toDateString(),
    ]);

    expect(fn () => (new RecordStudentDocuments)->handle($clerk, $student, ['caste_certificate']))
        ->toThrow(ValidationException::class, 'Choose only documents listed for this student.');
});

test('student profile lists each expected admission document as received or pending', function () {
    $school = School::factory()->active()->create();
    $owner = createStudentRecordsMember($school, SchoolRole::Owner);
    $student = Student::factory()->for($school)->create([
        'previous_school' => 'Green Valley School',
        'documents_received' => ['birth_certificate' => '2026-04-01'],
    ]);
    CurrentSchool::forget();

    $html = (string) $this->actingAs($owner)
        ->get(route('students.show', ['school' => $school->id, 'student' => $student->id]))
        ->assertOk()
        ->getContent();

    expect($html)
        ->toContain('data-test="profile-document-birth_certificate"')
        ->toContain('Received 01/04/2026')
        ->toContain('data-test="profile-document-transfer_certificate"')
        ->toContain('data-test="profile-document-previous_report_card"')
        ->not->toContain('data-test="profile-document-caste_certificate"');
});
