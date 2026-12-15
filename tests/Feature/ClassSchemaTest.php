<?php

use App\Models\ClassSubject;
use App\Models\FeeStructureLine;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Tenant\CurrentSchool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('lists every table that references a class as a linked relation', function () {
    $tablesReferencingClasses = collect(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false))
        ->filter(fn (string $table): bool => Schema::hasColumn($table, 'class_id'))
        ->sort()
        ->values()
        ->all();

    $schoolClass = new SchoolClass;

    $listedTables = collect(SchoolClass::LINKED_RELATIONS)
        ->map(function (string $relationName) use ($schoolClass): string {
            expect(method_exists(SchoolClass::class, $relationName))->toBeTrue(
                "SchoolClass is missing relationship method '{$relationName}'."
            );

            $relatedTable = $schoolClass->{$relationName}()->getRelated()->getTable();

            expect(Schema::hasColumn($relatedTable, 'class_id'))->toBeTrue(
                "Table '{$relatedTable}' listed in LINKED_RELATIONS is missing class_id."
            );

            return $relatedTable;
        })
        ->sort()
        ->values()
        ->all();

    expect($listedTables)->toBe($tablesReferencingClasses);
});

it('detects linked records across all referenced tables and clears memoized state on refresh', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $classForSection = SchoolClass::factory()->for($school)->create(['name' => 'Class 1', 'sort_order' => 1]);
    $classForSubject = SchoolClass::factory()->for($school)->create(['name' => 'Class 2', 'sort_order' => 2]);
    $classForFee = SchoolClass::factory()->for($school)->create(['name' => 'Class 3', 'sort_order' => 3]);

    expect($classForSection->hasLinkedData())->toBeFalse()
        ->and($classForSubject->hasLinkedData())->toBeFalse()
        ->and($classForFee->hasLinkedData())->toBeFalse();

    Section::factory()->for($school)->create(['class_id' => $classForSection->id]);
    ClassSubject::factory()->for($school)->create(['class_id' => $classForSubject->id]);
    FeeStructureLine::factory()->for($school)->create(['class_id' => $classForFee->id]);

    // Cached false value refreshes cleanly via refresh() and refreshForUpdate()
    expect($classForSection->hasLinkedData())->toBeFalse()
        ->and($classForSection->refresh()->hasLinkedData())->toBeTrue();

    expect($classForSubject->hasLinkedData())->toBeFalse();
    DB::transaction(function () use ($classForSubject): void {
        expect($classForSubject->refreshForUpdate()->hasLinkedData())->toBeTrue();
    });

    expect($classForFee->refresh()->hasLinkedData())->toBeTrue();
});

it('computes a stable versionToken that changes when persisted class state changes', function () {
    $school = School::factory()->create();
    CurrentSchool::set($school);

    $schoolClass = SchoolClass::factory()->for($school)->create([
        'name' => 'Class 5',
        'short_name' => '5',
        'sort_order' => 1,
    ]);

    $token1 = $schoolClass->versionToken();
    $token2 = $schoolClass->versionToken();

    expect($token1)->toBe($token2);

    $schoolClass->short_name = 'V';
    $schoolClass->save();

    $token3 = $schoolClass->fresh()?->versionToken();

    expect($token3)->toBeString()
        ->and($token3)->not->toBe($token1);

    // Null short_name and empty string produce distinct version tokens, and pipe delimiters cannot collide across fields
    $schoolClass->short_name = '';
    $emptyToken = $schoolClass->versionToken();
    $schoolClass->short_name = null;
    $nullToken = $schoolClass->versionToken();

    expect($emptyToken)->not->toBe($nullToken);

    $schoolClass->name = 'A|B';
    $schoolClass->short_name = 'C';
    $firstPipeToken = $schoolClass->versionToken();

    $schoolClass->name = 'A';
    $schoolClass->short_name = 'B|C';
    $secondPipeToken = $schoolClass->versionToken();

    expect($firstPipeToken)->not->toBe($secondPipeToken);
});
