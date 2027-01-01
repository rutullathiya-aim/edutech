<?php

namespace App\Actions\Classes\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Shared locking, logging, constraint-translation, and sort-order shifting helpers for school class actions.
 *
 * Canonical lock order: school -> class(es) -> membership. Take the initial school (and class) locks before the first
 * plain read: on MySQL the first plain read in a transaction fixes the snapshot that later plain reads see,
 * so reading earlier would hide rows other transactions committed while this one waited for a lock.
 */
trait InteractsWithClassActions
{
    use InteractsWithTenantActions;

    /**
     * Maximum value supported by the unsignedSmallInteger sort_order column for temporary swaps.
     */
    private const int MAX_COLUMN_SORT_ORDER = 65535;

    /**
     * Lock all of the school's classes ordered deterministically for update.
     *
     * @return EloquentCollection<int, SchoolClass>
     */
    protected function lockSchoolClasses(string $schoolId): EloquentCollection
    {
        /** @var EloquentCollection<int, SchoolClass> $classes */
        $classes = SchoolClass::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->ordered()
            ->lockForUpdate()
            ->get();

        return $classes;
    }

    /**
     * Shift only the connected chain of colliding classes inside the locked school so the target slot is free.
     *
     * @param  EloquentCollection<int, SchoolClass>|null  $prelockedClasses
     *
     * @throws ValidationException
     */
    protected function prepareSortOrderPlacement(
        string $schoolId,
        int $targetSortOrder,
        ?SchoolClass $movingClass = null,
        ?EloquentCollection $prelockedClasses = null,
    ): void {
        $classes = $prelockedClasses ?? $this->lockSchoolClasses($schoolId);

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

        // Park colliding rows in a single batched CASE update so MySQL's unique sort_order constraint
        // never conflicts mid-shift and model activity logs record only each class's final sort_order transition.
        $caseParts = [];
        $bindings = [];
        $ids = [];

        foreach ($modelsToPark as $offset => $model) {
            $caseParts[] = 'WHEN ? THEN ?';
            $bindings[] = $model->id;
            $bindings[] = $temporaryOrders[$offset];
            $ids[] = $model->id;
        }

        $bindings[] = $schoolId;
        array_push($bindings, ...$ids);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        DB::update(
            'UPDATE `classes` SET `sort_order` = CASE `id` '.implode(' ', $caseParts).' ELSE `sort_order` END WHERE `school_id` = ? AND `id` IN ('.$placeholders.')',
            $bindings,
        );

        foreach ($changes as $change) {
            $model = $change['model'];
            $model->sort_order = $change['desired'];
            $model->save();
        }
    }

    /**
     * Translate database unique-key conflicts into user-facing validation errors.
     */
    protected function translateUniqueConstraintViolation(UniqueConstraintViolationException $exception): ValidationException
    {
        $message = $exception->getMessage();

        if (str_contains($message, 'classes_school_sort_unique')) {
            return ValidationException::withMessages([
                'sort_order' => __('Another class already uses this sort order. Refresh and try again.'),
            ]);
        }

        return ValidationException::withMessages([
            'name' => __('A class with this name already exists for this school.'),
        ]);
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
