<?php

namespace App\Actions\Classes;

use App\Actions\Classes\Concerns\InteractsWithClassActions;
use App\Actions\Classes\Concerns\ValidatesClassPayload;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;

/**
 * Create a new school class for the active school.
 *
 * @phpstan-import-type ClassInput from ValidatesClassPayload
 */
class CreateSchoolClass
{
    use InteractsWithClassActions, ValidatesClassPayload;

    /**
     * Authorize, lock the school row, validate atomically, and create a new school class.
     *
     * @param  ClassInput  $input
     */
    public function handle(User $actor, array $input): SchoolClass
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', SchoolClass::class);

        return $this->transactionWithBackoff(function () use ($actor, $school, $input): SchoolClass {
            $this->lockSchool($school->id);
            $this->authorizeLockedActor($actor, $school->id, 'create', SchoolClass::class);

            $hasExplicitSortOrder = $this->hasExplicitSortOrder($input);
            $defaultSortOrder = $hasExplicitSortOrder ? 0 : $this->nextSortOrder($school->id);
            $validated = $this->validateClassPayload(
                $input,
                allowInactive: false,
                defaultSortOrder: $defaultSortOrder,
                schoolId: $school->id,
                checkSortOrderUniqueness: $hasExplicitSortOrder,
            );

            $createdClass = new SchoolClass([
                'name' => $validated['name'],
                'short_name' => $validated['short_name'],
                'sort_order' => $validated['sort_order'],
            ]);
            $createdClass->status = $validated['status'];
            $createdClass->save();

            return $createdClass->refresh();
        });
    }

    /**
     * Compute the next sequential sort order inside the locked school transaction.
     */
    private function nextSortOrder(string $schoolId): int
    {
        $maxSortOrder = SchoolClass::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->lockForUpdate()
            ->max('sort_order');

        return $maxSortOrder !== null ? ((int) $maxSortOrder) + 1 : 1;
    }
}
