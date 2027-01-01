<?php

namespace App\Actions\Classes;

use App\Actions\Classes\Concerns\InteractsWithClassActions;
use App\Actions\Classes\Concerns\ValidatesClassPayload;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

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
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School>
     * @throws ValidationException
     */
    public function handle(User $actor, array $input): SchoolClass
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', SchoolClass::class);

        try {
            $createdClass = $this->transactionWithBackoff(function () use ($actor, $school, $input): SchoolClass {
                // Canonical lock order: school -> class(es) -> membership.
                $this->lockSchool($school->id);
                $lockedClasses = $this->lockSchoolClasses($school->id);
                $this->authorizeLockedActor($actor, $school->id, 'create', SchoolClass::class);

                $hasExplicitSortOrder = $this->hasExplicitSortOrder($input);
                $defaultSortOrder = $hasExplicitSortOrder ? 0 : $this->nextSortOrder($lockedClasses);
                $validated = $this->validateClassPayload(
                    $input,
                    allowInactive: false,
                    defaultSortOrder: $defaultSortOrder,
                    schoolId: $school->id,
                );

                if ($hasExplicitSortOrder) {
                    $this->prepareSortOrderPlacement($school->id, $validated['sort_order'], prelockedClasses: $lockedClasses);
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
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }

        return $createdClass->refresh();
    }

    /**
     * Compute the next available sort order, reusing free slots in 1..50 (then 0) when MAX_SORT_ORDER is occupied.
     *
     * @param  EloquentCollection<int, SchoolClass>  $lockedClasses
     */
    private function nextSortOrder(EloquentCollection $lockedClasses): int
    {
        if ($lockedClasses->isEmpty()) {
            return 1;
        }

        $maxSortOrder = (int) $lockedClasses->max('sort_order');

        if ($maxSortOrder + 1 <= SchoolClass::MAX_SORT_ORDER) {
            return $maxSortOrder + 1;
        }

        /** @var array<int, true> $occupied */
        $occupied = [];

        foreach ($lockedClasses as $schoolClass) {
            $occupied[(int) $schoolClass->sort_order] = true;
        }

        for ($slot = 1; $slot <= SchoolClass::MAX_SORT_ORDER; $slot++) {
            if (! isset($occupied[$slot])) {
                return $slot;
            }
        }

        if (! isset($occupied[SchoolClass::MIN_SORT_ORDER])) {
            return SchoolClass::MIN_SORT_ORDER;
        }

        return SchoolClass::MAX_SORT_ORDER + 1;
    }
}
