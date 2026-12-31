<?php

use App\Enums\HolidayType;
use App\Enums\SchoolRole;
use App\Livewire\Academics\Holidays\HolidayFormModal;
use App\Livewire\Academics\Holidays\Index as Holidays;
use App\Models\AcademicYear;
use App\Models\Holiday;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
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
 * Provision an active user with a given role in the specified school.
 */
function setupUserForHolidayUi(School $school, SchoolRole $role): User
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
 * Bind CurrentSchool and Spatie permission team context for Livewire Holiday UI tests.
 */
function actInSchoolForHolidays(User $user, School $school): void
{
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    test()->actingAs($user);
}

it('allows Owner and Admin to manage single-day and multi-day holidays via modal and dropdown, while Teacher has read-only access', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserForHolidayUi($school, SchoolRole::Owner);
    $admin = setupUserForHolidayUi($school, SchoolRole::Admin);
    $teacher = setupUserForHolidayUi($school, SchoolRole::Teacher);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $holiday = Holiday::factory()->for($school)->for($year)->create([
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
        'name' => 'Independence Day',
    ]);
    $vacation = Holiday::factory()->for($school)->for($year)->vacation()->create([
        'starts_on' => '2026-12-25',
        'ends_on' => '2027-01-01',
        'name' => 'Christmas Vacation',
    ]);

    foreach ([$owner, $admin] as $manager) {
        CurrentSchool::forget();
        setPermissionsTeamId(null);

        test()->actingAs($manager)
            ->get(route('academics.index', ['school' => $school->id, 'tab' => 'holidays']))
            ->assertOk()
            ->assertSeeLivewire(Holidays::class)
            ->assertSee('data-test="holiday-year-selector"', false)
            ->assertSee('data-test="add-holiday-button"', false)
            ->assertSeeInOrder(['Holiday', 'Date(s)', 'Duration', 'Type', 'Actions'])
            ->assertSeeInOrder(['Independence Day', '15/08/2026', '1 day', 'General'])
            ->assertSeeInOrder(['Christmas Vacation', '25/12/2026 – 01/01/2027', '8 days', 'Vacation'])
            ->assertSeeInOrder([
                'data-test="holiday-actions-'.$holiday->id.'"',
                'data-test="edit-holiday-'.$holiday->id.'"',
                'data-test="delete-holiday-'.$holiday->id.'"',
            ], false);
    }

    CurrentSchool::forget();
    setPermissionsTeamId(null);

    test()->actingAs($teacher)
        ->get(route('academics.index', ['school' => $school->id, 'tab' => 'holidays']))
        ->assertOk()
        ->assertSeeInOrder(['Holiday', 'Date(s)', 'Duration', 'Type'])
        ->assertSeeInOrder(['Independence Day', '15/08/2026', '1 day', 'General'])
        ->assertSeeInOrder(['Christmas Vacation', '25/12/2026 – 01/01/2027', '8 days', 'Vacation'])
        ->assertDontSee('data-test="add-holiday-button"', false)
        ->assertDontSee('data-test="holiday-actions-'.$holiday->id.'"', false)
        ->assertDontSee('data-test="edit-holiday-'.$holiday->id.'"', false)
        ->assertDontSee('data-test="delete-holiday-'.$holiday->id.'"', false)
        ->assertDontSee('data-test="holiday-actions-'.$vacation->id.'"', false);

    actInSchoolForHolidays($teacher, $school);

    Livewire::test(HolidayFormModal::class)
        ->call('openCreateModal', $year->id)
        ->assertForbidden();

    Livewire::test(HolidayFormModal::class)
        ->call('openEditModal', $holiday->id)
        ->assertForbidden();

    Livewire::test(Holidays::class)
        ->call('confirmDelete', $holiday->id)
        ->assertForbidden();
});

it('blocks IDOR attempts against another schools holidays in Livewire and over HTTP', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $ownerA = setupUserForHolidayUi($schoolA, SchoolRole::Owner);

    CurrentSchool::set($schoolB);
    $yearB = AcademicYear::factory()->for($schoolB)->current()->create();
    $holidayB = Holiday::factory()->for($schoolB)->for($yearB)->create([
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
        'name' => 'Foreign Holiday',
    ]);

    actInSchoolForHolidays($ownerA, $schoolA);

    Livewire::test(Holidays::class)
        ->set('academic_year_id', $yearB->id)
        ->assertSet('selectedAcademicYear', null)
        ->assertDontSee('Foreign Holiday');

    Livewire::test(HolidayFormModal::class)
        ->call('openCreateModal', $yearB->id)
        ->assertNotFound();

    Livewire::test(HolidayFormModal::class)
        ->call('openEditModal', $holidayB->id)
        ->assertNotFound();

    Livewire::test(Holidays::class)
        ->call('confirmDelete', $holidayB->id)
        ->assertNotFound();

    test()->actingAs($ownerA)
        ->get(route('academics.index', ['school' => $schoolB->id, 'tab' => 'holidays']))
        ->assertNotFound();
});

it('supports search, type filter, multi-day modal CRUD, reset, close state reset, optimistic concurrency, mid-session year close recovery, and fixed query scaling', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserForHolidayUi($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $alpha = Holiday::factory()->for($school)->for($year)->create([
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
        'name' => 'Independence Day',
    ]);
    $beta = Holiday::factory()->for($school)->for($year)->vacation()->create([
        'starts_on' => '2026-10-02',
        'ends_on' => '2026-10-04',
        'name' => 'Gandhi Jayanti Break',
    ]);

    actInSchoolForHolidays($owner, $school);

    // Search, type filter, empty state ('No holiday found'), and Reset on the tab.
    $host = Livewire::test(Holidays::class)
        ->assertSee('Independence Day')
        ->assertSee('Gandhi Jayanti Break')
        ->set('search', 'Independence')
        ->assertSee('Independence Day')
        ->assertDontSee('Gandhi Jayanti Break')
        ->set('search', '')
        ->set('typeFilter', HolidayType::Vacation->value)
        ->assertSee('Gandhi Jayanti Break')
        ->assertDontSee('Independence Day')
        ->set('typeFilter', 'bogus')
        ->assertSet('typeFilter', '')
        ->set('search', 'NonExistentHoliday')
        ->assertSeeHtml('data-test="empty-holidays-row"')
        ->assertSee('No holiday found')
        ->call('resetFilters')
        ->assertSet('search', '')
        ->assertSet('typeFilter', '')
        ->assertSee('Independence Day')
        ->assertSee('Gandhi Jayanti Break');

    // Multi-day vacation CRUD, date-picker markup bounded by the year, and reset on close in the modal.
    Livewire::test(HolidayFormModal::class)
        ->call('openCreateModal', $year->id)
        ->assertSet('academicYearId', $year->id)
        ->assertSeeHtml('data-test="holiday-type-select"')
        ->assertSeeHtml('x-data="edutechDatePicker()"')
        ->assertSeeHtml('x-modelable="value"')
        ->assertSeeHtml('popover="manual"')
        ->assertSeeHtml('data-min="2026-04-01"')
        ->assertSeeHtml('data-max="2027-03-31"')
        ->assertSeeHtml('wire:submit="save"')
        ->set('form.starts_on', 'bad')
        ->set('form.name', '')
        ->set('form.type', 'bogus')
        ->call('save')
        ->assertHasErrors(['form.starts_on', 'form.name', 'form.type'])
        ->assertSeeHtml('aria-invalid="true"')
        ->set('showFormModal', false)
        ->assertSet('showFormModal', false)
        ->assertSet('form.starts_on', '')
        ->assertSet('form.ends_on', '')
        ->assertSet('form.name', '')
        ->assertSet('form.type', HolidayType::General->value)
        ->assertHasNoErrors()
        ->call('openCreateModal', $year->id)
        ->set('form.starts_on', '2026-12-25')
        ->set('form.ends_on', '2027-01-01')
        ->set('form.name', 'Christmas Vacation')
        ->set('form.type', HolidayType::Vacation->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(HolidayFormModal::HOLIDAYS_CHANGED_EVENT);

    $host->dispatch(HolidayFormModal::HOLIDAYS_CHANGED_EVENT)
        ->assertSee('25/12/2026 – 01/01/2027')
        ->assertSee('8 days')
        ->assertSee('Christmas Vacation');

    $vacation = Holiday::query()->where('name', 'Christmas Vacation')->firstOrFail();
    expect($vacation->type)->toBe(HolidayType::Vacation);

    // Edit modal pre-fills ends_on and type for multi-day and clears form.ends_on for single-day.
    Livewire::test(HolidayFormModal::class)
        ->call('openEditModal', $alpha->id)
        ->assertSet('form.starts_on', '2026-08-15')
        ->assertSet('form.ends_on', '')
        ->assertSet('form.type', HolidayType::General->value)
        ->call('openEditModal', $vacation->id)
        ->assertSet('form.starts_on', '2026-12-25')
        ->assertSet('form.ends_on', '2027-01-01')
        ->assertSet('form.type', HolidayType::Vacation->value)
        ->set('form.ends_on', '2027-01-03')
        ->set('form.type', HolidayType::General->value)
        ->call('save')
        ->assertHasNoErrors();

    $host->dispatch(HolidayFormModal::HOLIDAYS_CHANGED_EVENT)
        ->assertSee('25/12/2026 – 03/01/2027')
        ->assertSee('10 days');

    expect($vacation->fresh()->type)->toBe(HolidayType::General);

    // Optimistic concurrency rejects stale modal saves and stale delete confirmations.
    $editModal = Livewire::test(HolidayFormModal::class)->call('openEditModal', $beta->id);
    $deleteModal = Livewire::test(Holidays::class)->call('confirmDelete', $beta->id);

    DB::table('holidays')
        ->where('id', $beta->id)
        ->update(['updated_at' => now()->addSeconds(5)]);

    $editModal
        ->set('form.name', 'Stale Edit Attempt')
        ->call('save')
        ->assertHasErrors(['form.holiday'])
        ->assertDispatched(HolidayFormModal::HOLIDAYS_CHANGED_EVENT);

    $deleteModal
        ->call('delete')
        ->assertSet('showDeleteModal', false)
        ->assertDispatched('toast-show');

    expect($beta->fresh()->name)->toBe('Gandhi Jayanti Break');

    // Concurrent academic year close between openEditModal and save closes the modal cleanly with danger toast.
    $raceComponent = Livewire::test(HolidayFormModal::class)
        ->call('openEditModal', $alpha->id);

    $year->is_current = false;
    $year->closed_at = now();
    $year->save();

    $raceComponent
        ->set('form.name', 'Should Not Save')
        ->call('save')
        ->assertSet('showFormModal', false)
        ->assertSet('editingId', null)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Holidays in a closed academic year cannot be edited.');

    // Query count stays constant between 5 and 50 holidays.
    $smallSchool = School::factory()->active()->create();
    $largeSchool = School::factory()->active()->create();
    $smallOwner = setupUserForHolidayUi($smallSchool, SchoolRole::Owner);
    $largeOwner = setupUserForHolidayUi($largeSchool, SchoolRole::Owner);

    CurrentSchool::set($smallSchool);
    $smallYear = AcademicYear::factory()->for($smallSchool)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    for ($i = 0; $i < 5; $i++) {
        Holiday::factory()->for($smallSchool)->for($smallYear)->create([
            'starts_on' => $smallYear->starts_on->addDays($i)->toDateString(),
            'ends_on' => $smallYear->starts_on->addDays($i)->toDateString(),
            'name' => "Holiday {$i}",
        ]);
    }

    CurrentSchool::set($largeSchool);
    $largeYear = AcademicYear::factory()->for($largeSchool)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    for ($i = 0; $i < 50; $i++) {
        Holiday::factory()->for($largeSchool)->for($largeYear)->create([
            'starts_on' => $largeYear->starts_on->addDays($i)->toDateString(),
            'ends_on' => $largeYear->starts_on->addDays($i)->toDateString(),
            'name' => "Holiday {$i}",
        ]);
    }
    CurrentSchool::forget();

    test()->actingAs($smallOwner)->get(route('academics.index', ['school' => $smallSchool->id, 'tab' => 'holidays']))->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->actingAs($smallOwner)->get(route('academics.index', ['school' => $smallSchool->id, 'tab' => 'holidays']))->assertOk();
    $smallQueryCount = count(DB::getQueryLog());

    DB::flushQueryLog();
    test()->actingAs($largeOwner)->get(route('academics.index', ['school' => $largeSchool->id, 'tab' => 'holidays']))->assertOk();
    $largeQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeQueryCount)->toBe($smallQueryCount)->toBeLessThanOrEqual(20);
});

it('renders the required asterisk on required date pickers like other required Flux fields', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserForHolidayUi($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    actInSchoolForHolidays($owner, $school);

    // Holiday name, From date, and Type are required (3 asterisks); the optional To date picker omits it.
    $createHtml = Livewire::test(HolidayFormModal::class)
        ->call('openCreateModal', $year->id)
        ->html();

    expect(substr_count($createHtml, 'data-required-mark'))->toBe(3);
});

it('rejects hidden characters in the holiday name and tells the user when nothing changed', function () {
    $school = School::factory()->active()->create();
    $owner = setupUserForHolidayUi($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $holiday = Holiday::factory()->for($school)->for($year)->create([
        'starts_on' => '2026-08-15',
        'ends_on' => '2026-08-15',
        'name' => 'Independence Day',
    ]);

    actInSchoolForHolidays($owner, $school);

    // Control and bidirectional-override characters are rejected, like staff and subject names.
    Livewire::test(HolidayFormModal::class)
        ->call('openCreateModal', $year->id)
        ->set('form.name', "Diwali \u{202E}Break")
        ->set('form.starts_on', '2026-11-09')
        ->set('form.type', HolidayType::General->value)
        ->call('save')
        ->assertHasErrors(['form.name' => 'The holiday name contains characters that are not allowed.']);

    expect(Holiday::query()->count())->toBe(1);

    Livewire::test(HolidayFormModal::class)
        ->call('openEditModal', $holiday->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'No changes to save.');

    Livewire::test(HolidayFormModal::class)
        ->call('openEditModal', $holiday->id)
        ->set('form.name', 'Independence Day Celebration')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Holiday updated.');

    expect($holiday->refresh()->name)->toBe('Independence Day Celebration');
});
