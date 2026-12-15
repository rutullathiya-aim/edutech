<?php

namespace App\Actions\Classes\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Shared locking, logging, and sort-order shifting helpers for school class actions.
 *
 * Lock order: school -> class(es). Take the initial school (and target class) locks before the first
 * plain read: on MySQL the first plain read in a transaction fixes the snapshot that later plain reads see,
 * so reading earlier would hide rows other transactions committed while this one waited for a lock. Later
 * locking reads (such as `prepareSortOrderPlacement()` or `nextSortOrder()`) after plain reads remain safe
 * because locking reads always inspect the latest committed rows.
 */
trait InteractsWithClassActions
{
    use InteractsWithTenantActions;

    /**
     * Maximum value supported by the unsignedSmallInteger sort_order column for temporary swaps.
     */
    private const int MAX_COLUMN_SORT_ORDER = 65535;

    /**
     * Lock one of the school's classes for update.
     *
     * @throws ModelNotFoundException<SchoolClass>
     */
    protected function lockSchoolClass(string $schoolId, string $classId): SchoolClass
    {
        return SchoolClass::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($classId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Shift only the connected chain of colliding classes inside the locked school so the target slot is free.
     *
     * @throws ValidationException
     */
    protected function prepareSortOrderPlacement(
        string $schoolId,
        int $targetSortOrder,
        ?SchoolClass $movingClass = null,
    ): void {
        /** @var EloquentCollection<int, SchoolClass> $classes */
        $classes = SchoolClass::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->ordered()
            ->lockForUpdate()
            ->get();

        /** @var array<int, SchoolClass> $otherByOrder */
        $otherByOrder = [];

        foreach ($classes as $class) {
            if ($movingClass instanceof SchoolClass && $class->id === $movingClass->id) {
                continue;
            }

            $otherByOrder[(int) $class->sort_order] = $class;
        }

        $step = $movingClass instanceof SchoolClass && $targetSortOrder > (int) $movingClass->sort_order
            ? -1
            : 1;

        /** @var list<array{model: SchoolClass, desired: int}> $changes */
        $changes = [];
        $cursor = $targetSortOrder;

        while (isset($otherByOrder[$cursor])) {
            $desired = $cursor + $step;

            if ($desired < SchoolClass::MIN_SORT_ORDER || $desired > SchoolClass::MAX_SORT_ORDER) {
                throw ValidationException::withMessages([
                    'sort_order' => $step > 0
                        ? __('Shifting existing classes would exceed the maximum sort order of :max.', ['max' => SchoolClass::MAX_SORT_ORDER])
                        : __('Shifting existing classes would fall below the minimum sort order of :min.', ['min' => SchoolClass::MIN_SORT_ORDER]),
                ]);
            }

            $changes[] = [
                'model' => $otherByOrder[$cursor],
                'desired' => $desired,
            ];

            $cursor = $desired;
        }

        if ($changes === []) {
            return;
        }

        /** @var list<SchoolClass> $modelsToPark */
        $modelsToPark = array_map(
            static fn (array $change): SchoolClass => $change['model'],
            $changes,
        );

        if ($movingClass instanceof SchoolClass) {
            $modelsToPark[] = $movingClass;
        }

        $temporaryOrders = $this->resolveTemporarySortOrders($classes, count($modelsToPark));

        // Park colliding rows in temporary slots via query builder so MySQL's unique sort_order constraint
        // never conflicts mid-shift and model activity logs record only each class's final sort_order transition.
        foreach ($modelsToPark as $offset => $model) {
            DB::table('classes')
                ->where('school_id', $schoolId)
                ->where('id', $model->id)
                ->update(['sort_order' => $temporaryOrders[$offset]]);
        }

        foreach ($changes as $change) {
            $model = $change['model'];
            $model->sort_order = $change['desired'];
            $model->save();
        }
    }

    /**
     * Run a callback with automatic activity logging suppressed on the given class while preserving prior state.
     *
     * @param  Closure(): void  $callback
     */
    protected function withoutModelLogging(SchoolClass $schoolClass, Closure $callback): void
    {
        $wasLoggingEnabled = $schoolClass->enableLoggingModelsEvents;
        $schoolClass->disableLogging();

        try {
            $callback();
        } finally {
            if ($wasLoggingEnabled) {
                $schoolClass->enableLogging();
            }
        }
    }

    /**
     * Reserve distinct unused sort_order slots within 0..65535 for two-phase unique shifting.
     *
     * @param  EloquentCollection<int, SchoolClass>  $existingClasses
     * @return list<int>
     */
    private function resolveTemporarySortOrders(EloquentCollection $existingClasses, int $needed): array
    {
        $maxExisting = (int) ($existingClasses->max('sort_order') ?? 0);

        if ($maxExisting + $needed <= self::MAX_COLUMN_SORT_ORDER) {
            return range($maxExisting + 1, $maxExisting + $needed);
        }

        $occupied = [];

        foreach ($existingClasses as $item) {
            $occupied[(int) $item->sort_order] = true;
        }

        $slots = [];

        for ($candidate = self::MAX_COLUMN_SORT_ORDER; $candidate >= 0; $candidate--) {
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
