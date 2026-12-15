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

        $createdClass = $this->transactionWithBackoff(function () use ($actor, $school, $input): SchoolClass {
            $this->lockSchool($school->id);
            $this->authorizeLockedActor($actor, $school->id, 'create', SchoolClass::class);

            $hasExplicitSortOrder = $this->hasExplicitSortOrder($input);
            $defaultSortOrder = $hasExplicitSortOrder ? 0 : $this->nextSortOrder($school->id);
            $validated = $this->validateClassPayload(
                $input,
                allowInactive: false,
                defaultSortOrder: $defaultSortOrder,
                schoolId: $school->id,
            );

            if ($hasExplicitSortOrder) {
                $this->prepareSortOrderPlacement($school->id, $validated['sort_order']);
            }

            $createdClass = new SchoolClass([
                'name' => $validated['name'],
                'short_name' => $validated['short_name'],
                'sort_order' => $validated['sort_order'],
            ]);
            $createdClass->school_id = $school->id;
            $createdClass->status = $validated['status'];
            $createdClass->save();

            return $createdClass;
        });

        return $createdClass->refresh();
    }

    /**
     * Compute the next sequential sort order inside the locked school transaction.
     */
    private function nextSortOrder(string $schoolId): int
    {
        $maxSortOrder = SchoolClass::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->orderByDesc('sort_order')
            ->limit(1)
            ->lockForUpdate()
            ->value('sort_order');

        return is_numeric($maxSortOrder) ? ((int) $maxSortOrder) + 1 : 1;
    }
}
