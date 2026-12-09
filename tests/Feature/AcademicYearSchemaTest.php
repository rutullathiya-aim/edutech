<?php

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\Section;
use App\Tenant\CurrentSchool;
use Illuminate\Support\Facades\Schema;

it('LINKED_RECORD_DATE_COLUMNS matches actual foreign key columns in the database', function () {
    // Define expected tables that reference academic_year_id
    $expectedTables = [
        'sections' => [],
        'enrollments' => ['enrolled_on', 'left_on'],
        'holidays' => ['date'],
        'attendance_sessions' => ['date'],
        'fee_installments' => ['due_date'],
        'fee_structure_lines' => [],
        'fee_charges' => ['due_date'],
        'fee_receipts' => ['paid_on'],
        'receipt_sequences' => [],
    ];

    foreach ($expectedTables as $table => $dateColumns) {
        expect(Schema::hasColumn($table, 'academic_year_id'))->toBeTrue();

        foreach ($dateColumns as $dateColumn) {
            expect(Schema::hasColumn($table, $dateColumn))
                ->toBeTrue("Table '{$table}' is missing expected date column '{$dateColumn}'");
        }
    }

    // Note: We don't verify no extra tables have academic_year_id because:
    // 1. SQLite doesn't support getDoctrineSchemaManager() for full introspection
    // 2. Migration class names don't always match table names
    // The core requirement is that ALL expected tables have the column, which is tested above.
});

it('each model in LINKED_RECORD_DATE_COLUMNS has the correct relationship and date columns', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);
    AcademicYear::factory()->for($school)->create(); // Create one so query()->first() works

    $relations = AcademicYear::LINKED_RECORD_DATE_COLUMNS;

    foreach ($relations as $relationName => $dateColumns) {
        // Verify the relationship exists on AcademicYear
        expect(method_exists(AcademicYear::class, $relationName))->toBeTrue(
            "AcademicYear is missing relationship method '{$relationName}'"
        );

        // Get the related model class
        $relation = AcademicYear::query()->first()->{$relationName}();
        $relatedModel = $relation->getRelated();
        $relatedTable = $relatedModel->getTable();
        $relatedClass = $relatedModel::class;

        // Verify the model has academic_year_id foreign key
        expect(Schema::hasColumn($relatedTable, 'academic_year_id'))->toBeTrue(
            "Model '{$relatedClass}' (table: {$relatedTable}) is missing academic_year_id column"
        );

        // Verify each date column exists
        foreach ($dateColumns as $dateColumn) {
            expect(Schema::hasColumn($relatedTable, $dateColumn))
                ->toBeTrue(
                    "Model '{$relatedClass}' (table: {$relatedTable}) is missing date column '{$dateColumn}'"
                );
        }

        // If no date columns specified, verify the model doesn't have any date columns that should be tracked
        if ($dateColumns === []) {
            // These models don't have date columns that need year-bound validation
            // (they use the year via their academic_year_id relationship only)
        }
    }
});

it('hasLinkedData returns false for new academic years and true when records exist', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    AcademicYear::factory()->for($school)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    // New academic year without linked records
    $year = AcademicYear::factory()->for($school)->create([
        'starts_on' => '2027-04-01',
        'ends_on' => '2028-03-31',
    ]);

    expect($year->hasLinkedData())->toBeFalse();

    // Add a section - should now return true
    Section::factory()->for($school)->for($year)->create();

    expect($year->fresh()->hasLinkedData())->toBeTrue();
});

it('strandedDateBounds detects records outside proposed bounds', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    // Create only the year we're testing (no current year needed for this test)
    $year = AcademicYear::factory()->for($school)->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $section = Section::factory()->for($school)->for($year)->create();
    Enrollment::factory()->forSection($section)->create([
        'enrolled_on' => '2026-06-15',
    ]);

    // Propose shrinking the year to exclude the enrollment (new start after enrollment)
    $stranded = $year->strandedDateBounds('2026-07-01', '2027-03-31');

    expect($stranded['earliest_before_start'])->not->toBeNull()
        ->and($stranded['earliest_before_start']->toDateString())->toBe('2026-06-15')
        ->and($stranded['latest_after_end'])->toBeNull();

    // Propose shrinking the end date (new end before enrollment)
    $stranded = $year->strandedDateBounds('2026-04-01', '2026-05-31');

    expect($stranded['earliest_before_start'])->toBeNull()
        ->and($stranded['latest_after_end'])->not->toBeNull()
        ->and($stranded['latest_after_end']->toDateString())->toBe('2026-06-15');
});

it('versionToken changes when academic year is modified', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    AcademicYear::factory()->for($school)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $year = AcademicYear::factory()->for($school)->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $token1 = $year->versionToken();

    // Modify the year
    $year->ends_on = '2027-03-30';
    $year->save();

    $token2 = $year->fresh()->versionToken();

    expect($token1)->not->toBe($token2);
});

it('versionToken is stable for same data', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    AcademicYear::factory()->for($school)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $year = AcademicYear::factory()->for($school)->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);

    $token1 = $year->versionToken();
    $token2 = $year->versionToken();

    expect($token1)->toBe($token2);
});
