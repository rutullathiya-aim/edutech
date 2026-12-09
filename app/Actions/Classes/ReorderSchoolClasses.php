<?php

namespace App\Actions\Classes;

use App\Actions\Classes\Concerns\InteractsWithClassActions;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Reorder classes within the current school using 1-based contiguous sort orders.
 */
class ReorderSchoolClasses
{
    use InteractsWithClassActions;

    /**
     * Maximum value supported by the unsignedSmallInteger sort_order column.
     */
    private const int MAX_SORT_ORDER = 65535;

    /**
     * Move a class to a 0-based target index within the current school's ordered class list.
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException<SchoolClass>
     * @throws ValidationException
     */
    public function handle(User $actor, SchoolClass $schoolClass, int $position): bool
    {
        if ($position < 0) {
            throw ValidationException::withMessages([
                'position' => __('The class position is invalid.'),
            ]);
        }

        $school = CurrentSchool::getOrFail();

        if ($schoolClass->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(SchoolClass::class, [$schoolClass->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $schoolClass);

        return $this->transactionWithBackoff(function () use ($actor, $school, $schoolClass, $position): bool {
            $schoolId = $school->id;
            $this->lockSchool($schoolId);

            $lockedTarget = $this->lockSchoolClass($schoolId, $schoolClass->id);

            $this->authorizeLockedActor($actor, $schoolId, 'update', $lockedTarget);

            /** @var EloquentCollection<int, SchoolClass> $classes */
            $classes = SchoolClass::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->ordered()
                ->lockForUpdate()
                ->get();

            $orderedClasses = $classes->values()->toBase();
            $currentIndex = $orderedClasses->search(
                fn (SchoolClass $item): bool => $item->id === $lockedTarget->id,
            );

            if (! is_int($currentIndex)) {
                return false;
            }

            $targetIndex = min($position, $orderedClasses->count() - 1);

            if ($currentIndex !== $targetIndex) {
                $movedClass = $orderedClasses->splice($currentIndex, 1)->first();

                if ($movedClass instanceof SchoolClass) {
                    $orderedClasses->splice($targetIndex, 0, [$movedClass]);
                }
            }

            /** @var list<array{model: SchoolClass, desired: int}> $changes */
            $changes = [];

            foreach ($orderedClasses->values() as $index => $item) {
                $desiredSortOrder = $index + 1;

                if ($desiredSortOrder > self::MAX_SORT_ORDER) {
                    throw new LogicException('Too many classes exist to assign contiguous sort orders.');
                }

                if ((int) $item->sort_order !== $desiredSortOrder) {
                    $changes[] = [
                        'model' => $item,
                        'desired' => $desiredSortOrder,
                    ];
                }
            }

            if ($changes === []) {
                return false;
            }

            $temporaryOrders = $this->resolveTemporarySortOrders($classes, count($changes));

            // Shift all modified rows to collision-free temporary values before writing final 1..N sort orders,
            // bypassing Eloquent events so activity logs record only the final order transition once per row.
            foreach ($changes as $offset => $change) {
                DB::table('classes')
                    ->where('school_id', $schoolId)
                    ->where('id', $change['model']->id)
                    ->update(['sort_order' => $temporaryOrders[$offset]]);
            }

            foreach ($changes as $change) {
                $model = $change['model'];
                $model->sort_order = $change['desired'];
                $model->save();
            }

            return true;
        });
    }

    /**
     * Reserve distinct unused sort_order slots within 0..65535 for two-phase unique swapping.
     *
     * @param  EloquentCollection<int, SchoolClass>  $existingClasses
     * @return list<int>
     */
    private function resolveTemporarySortOrders(EloquentCollection $existingClasses, int $needed): array
    {
        $maxExisting = (int) ($existingClasses->max('sort_order') ?? 0);

        if ($maxExisting + $needed <= self::MAX_SORT_ORDER) {
            return range($maxExisting + 1, $maxExisting + $needed);
        }

        $occupied = [];

        foreach ($existingClasses as $item) {
            $occupied[(int) $item->sort_order] = true;
        }

        $slots = [];

        for ($candidate = self::MAX_SORT_ORDER; $candidate >= 0; $candidate--) {
            if (isset($occupied[$candidate])) {
                continue;
            }

            $slots[] = $candidate;

            if (count($slots) === $needed) {
                return $slots;
            }
        }

        throw new LogicException('Unable to allocate temporary sort orders within column limits.');
    }
}
