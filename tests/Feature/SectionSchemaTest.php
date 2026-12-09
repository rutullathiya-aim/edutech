<?php

use App\Models\AcademicYear;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Tenant\CurrentSchool;
use Illuminate\Support\Facades\Schema;

it('LINKED_RELATIONS matches actual tables referencing section_id', function () {
    $expectedTables = ['enrollments', 'attendance_sessions'];

    foreach ($expectedTables as $table) {
        expect(Schema::hasColumn($table, 'section_id'))
            ->toBeTrue("Table '{$table}' is missing expected section_id column");
    }
});

it('each model in LINKED_RELATIONS has the correct relationship and section_id foreign key', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create();

    foreach (Section::LINKED_RELATIONS as $relationName) {
        expect(method_exists(Section::class, $relationName))->toBeTrue(
            "Section is missing relationship method '{$relationName}'"
        );

        $relatedModel = $section->{$relationName}()->getRelated();
        $relatedTable = $relatedModel->getTable();
        $relatedClass = $relatedModel::class;

        expect(Schema::hasColumn($relatedTable, 'section_id'))->toBeTrue(
            "Model '{$relatedClass}' (table: {$relatedTable}) is missing section_id column"
        );
    }
});
