<?php

use App\Models\AcademicYear;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Tenant\CurrentSchool;
use Illuminate\Support\Facades\Schema;

it('LINKED_RELATIONS and DEPENDENT_RELATIONS together match actual tables referencing section_id', function () {
    $tablesReferencingSections = collect(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false))
        ->filter(fn (string $table): bool => Schema::hasColumn($table, 'section_id'))
        ->sort()
        ->values()
        ->all();

    $section = new Section;

    $listedTables = collect([...Section::LINKED_RELATIONS, ...Section::DEPENDENT_RELATIONS])
        ->map(function (string $relationName) use ($section): string {
            expect(method_exists(Section::class, $relationName))->toBeTrue(
                "Section is missing relationship method '{$relationName}'."
            );

            $relatedTable = $section->{$relationName}()->getRelated()->getTable();

            expect(Schema::hasColumn($relatedTable, 'section_id'))->toBeTrue(
                "Table '{$relatedTable}' listed in LINKED_RELATIONS or DEPENDENT_RELATIONS is missing section_id."
            );

            return $relatedTable;
        })
        ->sort()
        ->values()
        ->all();

    expect($listedTables)->toBe($tablesReferencingSections)
        ->and(array_intersect(Section::LINKED_RELATIONS, Section::DEPENDENT_RELATIONS))->toBe([]);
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

it('computes collision-free versionToken distinguishing null from empty room and pipe delimiters', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create([
        'name' => 'A',
        'capacity' => 40,
        'room' => null,
    ]);

    $nullRoomToken = $section->versionToken();
    $section->room = '';
    $emptyRoomToken = $section->versionToken();

    expect($nullRoomToken)->not->toBe($emptyRoomToken);

    $section->name = 'A|B';
    $section->room = 'C';
    $firstPipeToken = $section->versionToken();

    $section->name = 'A';
    $section->room = 'B|C';
    $secondPipeToken = $section->versionToken();

    expect($firstPipeToken)->not->toBe($secondPipeToken);
});
