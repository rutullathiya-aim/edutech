<?php

use App\Actions\Fees\CollectFeePayment;
use App\Actions\Fees\SaveOpeningBalances;
use App\Enums\EnrollmentStatus;
use App\Enums\FeeChargeKind;
use App\Enums\PaymentMode;
use App\Enums\SchoolRole;
use App\Livewire\Fees\OpeningBalances;
use App\Livewire\Students\Show\Fees as StudentShowFees;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    CarbonImmutable::setTestNow('2026-06-15 10:00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

/**
 * Create a user with an active membership in the school and the given role.
 */
function createOpeningBalancesMember(School $school, SchoolRole $role): User
{
    $user = User::factory()->create();
    Membership::factory()->active()->for($user)->for($school)->create();

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    setPermissionsTeamId(null);

    return $user;
}

/**
 * Sign in and enter the school's tenant and permission context.
 */
function actInSchoolForOpeningBalances(User $user, School $school): void
{
    test()->actingAs($user);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
}

/**
 * Enroll a new student in the section with the given name and roll number.
 */
function enrollOpeningBalancesStudent(Section $section, string $name, int $rollNumber): Enrollment
{
    $student = Student::factory()->create(['school_id' => $section->school_id, 'name' => $name]);

    return Enrollment::factory()->forSection($section)->create(['student_id' => $student->id, 'roll_number' => $rollNumber]);
}

/**
 * Build a school with Class 5 (sections A and B) in an open 2026-27 year, and Previous dues and Transport fee heads.
 *
 * Section A has Asha, Bharat, and Chitra (who left); section B has Dev.
 *
 * @return array{school: School, admin: User, accountant: User, teacher: User, year: AcademicYear, sectionA: Section, sectionB: Section, previousDues: FeeHead, transport: FeeHead, asha: Enrollment, bharat: Enrollment, chitra: Enrollment, dev: Enrollment}
 */
function openingBalancesSchool(): array
{
    $school = School::factory()->active()->create();
    $admin = createOpeningBalancesMember($school, SchoolRole::Admin);
    $accountant = createOpeningBalancesMember($school, SchoolRole::Accountant);
    $teacher = createOpeningBalancesMember($school, SchoolRole::Teacher);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31']);
    $class5 = SchoolClass::factory()->for($school)->create(['name' => 'Class 5', 'sort_order' => 5]);
    $sectionA = Section::factory()->for($school)->for($year)->for($class5)->create(['name' => 'A']);
    $sectionB = Section::factory()->for($school)->for($year)->for($class5)->create(['name' => 'B']);
    $previousDues = FeeHead::factory()->for($school)->create(['name' => 'Previous dues', 'code' => 'PRV', 'sort_order' => 1]);
    $transport = FeeHead::factory()->for($school)->create(['name' => 'Transport', 'code' => 'TRN', 'sort_order' => 2]);

    $asha = enrollOpeningBalancesStudent($sectionA, 'Asha Rao', 1);
    $bharat = enrollOpeningBalancesStudent($sectionA, 'Bharat Shah', 2);
    $chitra = enrollOpeningBalancesStudent($sectionA, 'Chitra Iyer', 3);
    $chitra->update(['status' => EnrollmentStatus::Left, 'left_on' => '2026-05-30']);
    $dev = enrollOpeningBalancesStudent($sectionB, 'Dev Patel', 1);
    CurrentSchool::forget();

    return compact('school', 'admin', 'accountant', 'teacher', 'year', 'sectionA', 'sectionB', 'previousDues', 'transport', 'asha', 'bharat', 'chitra', 'dev');
}

/**
 * Get the version token of a section's opening balances under a fee head, as the page reads it.
 */
function openingBalancesVersion(Section $section, FeeHead $feeHead): string
{
    $enrollmentIds = Enrollment::withoutGlobalScopes()->where('section_id', $section->id)->pluck('id')->all();

    return SaveOpeningBalances::versionTokenFor(SaveOpeningBalances::openingChargesQuery($section->school_id, $enrollmentIds, $feeHead->id)->get());
}

/**
 * Get the opening balance a student has under a fee head, cancelled ones included, newest first.
 */
function openingChargeOf(Enrollment $enrollment, FeeHead $feeHead): ?FeeCharge
{
    return FeeCharge::withoutGlobalScopes()
        ->where('enrollment_id', $enrollment->id)
        ->where('fee_head_id', $feeHead->id)
        ->where('kind', FeeChargeKind::OpeningBalance)
        ->latest('created_at')
        ->first();
}

test('only fee staff who raise charges enter opening balances, and only in their own school', function () {
    $setup = openingBalancesSchool();
    $otherSchool = School::factory()->active()->create();
    $otherAdmin = createOpeningBalancesMember($otherSchool, SchoolRole::Admin);
    $amounts = [$setup['asha']->id => '2500'];

    foreach ([$setup['teacher']] as $actor) {
        actInSchoolForOpeningBalances($actor, $setup['school']);

        expect(fn () => app(SaveOpeningBalances::class)->handle($actor, $setup['sectionA'], $setup['previousDues'], $amounts, openingBalancesVersion($setup['sectionA'], $setup['previousDues'])))
            ->toThrow(AuthorizationException::class);

        $this->get(route('fees.opening-balances', ['school' => $setup['school']->id]))->assertForbidden();
    }

    actInSchoolForOpeningBalances($otherAdmin, $otherSchool);

    expect(fn () => app(SaveOpeningBalances::class)->handle($otherAdmin, $setup['sectionA'], $setup['previousDues'], $amounts, 'any-version'))
        ->toThrow(ModelNotFoundException::class);

    actInSchoolForOpeningBalances($setup['accountant'], $setup['school']);

    app(SaveOpeningBalances::class)->handle($setup['accountant'], $setup['sectionA'], $setup['previousDues'], $amounts, openingBalancesVersion($setup['sectionA'], $setup['previousDues']));

    expect(openingChargeOf($setup['asha'], $setup['previousDues'])?->amount_paise)->toBe(250_000);

    $this->get(route('fees.opening-balances', ['school' => $setup['school']->id]))->assertOk()->assertSee('Asha Rao');
});

test('saving opening balances adds, changes, and clears them, leaves unlisted students alone, and logs one summary per save', function () {
    $setup = openingBalancesSchool();
    ['accountant' => $accountant, 'sectionA' => $sectionA, 'previousDues' => $previousDues, 'asha' => $asha, 'bharat' => $bharat, 'chitra' => $chitra] = $setup;
    actInSchoolForOpeningBalances($accountant, $setup['school']);
    $action = app(SaveOpeningBalances::class);

    $firstSave = $action->handle($accountant, $sectionA, $previousDues, [$asha->id => '2500', $bharat->id => '1,200.50', $chitra->id => '800'], openingBalancesVersion($sectionA, $previousDues));

    $ashaCharge = openingChargeOf($asha, $previousDues);

    expect([$firstSave->added, $firstSave->changed, $firstSave->cleared])->toBe([3, 0, 0])
        ->and($ashaCharge?->amount_paise)->toBe(250_000)
        ->and($ashaCharge?->due_date->toDateString())->toBe('2026-04-01')
        ->and($ashaCharge?->fee_installment_id)->toBeNull()
        ->and($ashaCharge?->academic_year_id)->toBe($setup['year']->id)
        ->and($ashaCharge?->created_by)->toBe($accountant->id)
        ->and(openingChargeOf($bharat, $previousDues)?->amount_paise)->toBe(120_050)
        ->and(openingChargeOf($chitra, $previousDues)?->amount_paise)->toBe(80_000);

    $secondSave = $action->handle($accountant, $sectionA, $previousDues, [$asha->id => '3000', $bharat->id => ''], openingBalancesVersion($sectionA, $previousDues));
    $clearedCharge = openingChargeOf($bharat, $previousDues);

    expect([$secondSave->added, $secondSave->changed, $secondSave->cleared])->toBe([0, 1, 1])
        ->and(openingChargeOf($asha, $previousDues)?->amount_paise)->toBe(300_000)
        ->and($clearedCharge?->isCancelled())->toBeTrue()
        ->and($clearedCharge?->cancel_reason)->toBe('Opening balance cleared')
        ->and(openingChargeOf($chitra, $previousDues)?->amount_paise)->toBe(80_000)
        ->and($action->handle($accountant, $sectionA, $previousDues, [$asha->id => '3000.00'], openingBalancesVersion($sectionA, $previousDues))->hasChanges())->toBeFalse();

    $logs = Activity::query()->where('event', 'opening_balances_saved')->oldest('id')->get();

    expect($logs)->toHaveCount(2)
        ->and($logs[1]->subject_id)->toBe($sectionA->id)
        ->and($logs[1]->properties['changes'])->toEqual([
            ['enrollment_id' => $asha->id, 'student_id' => $asha->student_id, 'old_amount_paise' => 250_000, 'new_amount_paise' => 300_000],
            ['enrollment_id' => $bharat->id, 'student_id' => $bharat->student_id, 'old_amount_paise' => 120_050, 'new_amount_paise' => 0],
        ]);
});

test('saving opening balances refuses amounts below what is paid, unreadable amounts, other sections\' students, stale versions, inactive heads, and closed years', function () {
    $setup = openingBalancesSchool();
    ['accountant' => $accountant, 'sectionA' => $sectionA, 'previousDues' => $previousDues, 'asha' => $asha, 'year' => $year] = $setup;
    actInSchoolForOpeningBalances($accountant, $setup['school']);
    $action = app(SaveOpeningBalances::class);
    $save = fn (mixed $amounts, ?string $version = null) => $action->handle($accountant, $sectionA, $previousDues, $amounts, $version ?? openingBalancesVersion($sectionA, $previousDues));

    $save([$asha->id => '2500']);
    app(CollectFeePayment::class)->handle($accountant, $asha, 100_000, PaymentMode::Cash, '2026-06-15', strtolower((string) Str::ulid()));

    expect(fn () => $save([$asha->id => '500']))->toThrow(ValidationException::class, '₹1,000.00 is already paid against this opening balance')
        ->and(fn () => $save([$asha->id => '']))->toThrow(ValidationException::class, '₹1,000.00 is already paid against this opening balance')
        ->and(fn () => $save([$asha->id => 'abc']))->toThrow(ValidationException::class, 'Enter the amount in rupees')
        ->and(fn () => $save([$asha->id => '-200']))->toThrow(ValidationException::class, 'Enter the amount in rupees')
        ->and(fn () => $save([$asha->id => '20000000']))->toThrow(ValidationException::class, 'An opening balance cannot be more than')
        ->and(fn () => $save([$setup['dev']->id => '100']))->toThrow(ValidationException::class, 'The students in this section changed')
        ->and(fn () => $save('2500'))->toThrow(ValidationException::class, 'The opening balances could not be read')
        ->and(fn () => $save([$asha->id => ['2500']]))->toThrow(ValidationException::class, 'The opening balances could not be read')
        ->and(fn () => $save([$asha->id => '4000'], 'stale-version'))->toThrow(ValidationException::class, SaveOpeningBalances::STALE_VERSION_MESSAGE);

    $previousDues->update(['is_active' => false]);

    expect(fn () => $save([$asha->id => '4000']))->toThrow(ValidationException::class, 'Previous dues is inactive');

    $previousDues->update(['is_active' => true]);
    $year->is_current = false;
    $year->closed_at = now();
    $year->save();

    expect(fn () => $save([$asha->id => '4000']))->toThrow(ValidationException::class, 'This academic year is closed')
        ->and(openingChargeOf($asha, $previousDues)?->amount_paise)->toBe(250_000);
});

test('an opening balance is billed from the first day of the year, so the counter collects it before later dues', function () {
    $setup = openingBalancesSchool();
    ['accountant' => $accountant, 'asha' => $asha, 'previousDues' => $previousDues] = $setup;
    actInSchoolForOpeningBalances($accountant, $setup['school']);
    $transportCharge = FeeCharge::factory()->create([
        'school_id' => $setup['school']->id,
        'academic_year_id' => $setup['year']->id,
        'enrollment_id' => $asha->id,
        'fee_head_id' => $setup['transport']->id,
        'amount_paise' => 500_000,
        'due_date' => '2026-04-10',
        'created_by' => $accountant->id,
    ]);

    app(SaveOpeningBalances::class)->handle($accountant, $setup['sectionA'], $previousDues, [$asha->id => '2500'], openingBalancesVersion($setup['sectionA'], $previousDues));
    app(CollectFeePayment::class)->handle($accountant, $asha, 200_000, PaymentMode::Cash, '2026-06-15', strtolower((string) Str::ulid()));

    expect(openingChargeOf($asha, $previousDues)?->paid_paise)->toBe(200_000)
        ->and($transportCharge->refresh()->paid_paise)->toBe(0);

    Livewire::test(StudentShowFees::class, ['student' => $asha->student])
        ->assertSee('Opening balance')
        ->assertSee('₹500.00');
});

test('accountants enter opening balances section by section and head by head on the page', function () {
    $setup = openingBalancesSchool();
    ['accountant' => $accountant, 'sectionA' => $sectionA, 'previousDues' => $previousDues, 'asha' => $asha, 'bharat' => $bharat] = $setup;
    actInSchoolForOpeningBalances($accountant, $setup['school']);

    $page = Livewire::test(OpeningBalances::class)
        ->assertSet('sectionId', $sectionA->id)
        ->assertSet('feeHeadId', $previousDues->id)
        ->assertSee('Asha Rao')
        ->assertSee('Chitra Iyer')
        ->assertDontSee('Dev Patel')
        ->set("amounts.{$asha->id}", '2500')
        ->set("amounts.{$bharat->id}", 'abc')
        ->call('save')
        ->assertHasErrors(["amounts.{$bharat->id}"])
        ->set("amounts.{$bharat->id}", '')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('₹2,500.00');

    expect(openingChargeOf($asha, $previousDues)?->amount_paise)->toBe(250_000);

    $page->set('feeHeadId', $setup['transport']->id)
        ->assertSet("amounts.{$asha->id}", '')
        ->set('feeHeadId', $previousDues->id)
        ->assertSet("amounts.{$asha->id}", '2500')
        ->set('sectionId', $setup['sectionB']->id)
        ->assertSee('Dev Patel')
        ->assertDontSee('Asha Rao')
        ->set('sectionId', $sectionA->id);

    app(SaveOpeningBalances::class)->handle($setup['admin'], $sectionA, $previousDues, [$asha->id => '2800'], openingBalancesVersion($sectionA, $previousDues));

    $page->set("amounts.{$asha->id}", '3000')
        ->call('save')
        ->assertSet("amounts.{$asha->id}", '2800');

    expect(openingChargeOf($asha, $previousDues)?->amount_paise)->toBe(280_000);

    $setup['year']->is_current = false;
    $setup['year']->closed_at = now();
    $setup['year']->save();

    Livewire::test(OpeningBalances::class)
        ->assertSee('Opening balances in a closed academic year are read-only.')
        ->assertDontSee('Save opening balances');
});

test('the opening balances grid splits a large section into pages but saves every page together', function () {
    $setup = openingBalancesSchool();
    ['accountant' => $accountant, 'sectionA' => $sectionA, 'previousDues' => $previousDues, 'asha' => $asha] = $setup;

    CurrentSchool::set($setup['school']);
    $pupils = [];
    for ($roll = 4; $roll <= 12; $roll++) {
        $pupils[$roll] = enrollOpeningBalancesStudent($sectionA, sprintf('Pupil %02d', $roll), $roll);
    }
    CurrentSchool::forget();

    actInSchoolForOpeningBalances($accountant, $setup['school']);

    $page = Livewire::withQueryParams(['perPage' => '10'])
        ->test(OpeningBalances::class)
        ->assertSet('perPage', 10)
        ->assertSee('Asha Rao')
        ->assertDontSee('Pupil 11')
        ->assertSeeHtml('data-test="opening-balances-all-pages-note"')
        ->set("amounts.{$asha->id}", '1200')
        ->call('nextPage')
        ->assertSee('Pupil 11')
        ->assertDontSee('Asha Rao')
        ->set("amounts.{$pupils[12]->id}", '900')
        ->call('save')
        ->assertHasNoErrors();

    expect(openingChargeOf($asha, $previousDues)?->amount_paise)->toBe(120_000)
        ->and(openingChargeOf($pupils[12], $previousDues)?->amount_paise)->toBe(90_000);

    // A rejected amount on another page brings that page into view.
    $page->call('previousPage')
        ->set("amounts.{$pupils[11]->id}", 'abc')
        ->call('save')
        ->assertHasErrors(["amounts.{$pupils[11]->id}"])
        ->assertSet('paginators.page', 2)
        ->assertSee('Pupil 11');

    // Choosing another section starts again from its first page.
    $page->set('sectionId', $setup['sectionB']->id)
        ->assertSet('paginators.page', 1)
        ->assertSee('Dev Patel');

    // A size from the link is not saved; one picked from the dropdown is remembered for the next visit.
    expect($accountant->fresh()?->table_page_sizes)->toBeNull();

    $page->set('perPage', '25');

    Livewire::withQueryParams([])->test(OpeningBalances::class)->assertSet('perPage', 25);

    expect($accountant->fresh()?->table_page_sizes)->toBe(['fees.opening_balances' => 25]);
});
