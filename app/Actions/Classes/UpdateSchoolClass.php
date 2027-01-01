<?php

namespace App\Actions\Classes;

use App\Actions\Classes\Concerns\InteractsWithClassActions;
use App\Actions\Classes\Concerns\ValidatesClassPayload;
use App\Enums\SchoolClassStatus;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Update an existing school class and its lifecycle status within the active school.
 *
 * @phpstan-import-type ClassInput from ValidatesClassPayload
 */
class UpdateSchoolClass
{
    use InteractsWithClassActions, ValidatesClassPayload;

    /**
     * Message shown when attempting to rename a class that already has linked records.
     */
    public const string LINKED_NAME_LOCKED_MESSAGE = 'Class name cannot be changed once sections or fee structure lines exist.';

    /**
     * Authorize, lock the school and class rows, validate atomically, and update the school class.
     *
     * @param  ClassInput  $input
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|SchoolClass>
     * @throws ValidationException
     */
    public function handle(User $actor, SchoolClass $schoolClass, array $input): SchoolClass
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', SchoolClass::class);

        if ($schoolClass->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(SchoolClass::class, [$schoolClass->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $schoolClass);

        try {
            /** @var array{class: SchoolClass, saved: bool} $result */
            $result = $this->transactionWithBackoff(function () use ($actor, $school, $schoolClass, $input): array {
                // Canonical lock order: school -> class(es) -> membership.
                $this->lockSchool($school->id);
                $lockedClasses = $this->lockSchoolClasses($school->id);
                $lockedClass = $lockedClasses->firstWhere('id', $schoolClass->id);

                if (! $lockedClass instanceof SchoolClass) {
                    throw (new ModelNotFoundException)->setModel(SchoolClass::class, [$schoolClass->id]);
                }

                $this->authorizeLockedActor($actor, $school->id, 'update', $lockedClass);

                $this->ensureExpectedVersion($lockedClass, $input['expected_version'] ?? null);

                $normalized = $this->normalizeClassInput(
                    $input,
                    $lockedClass->sort_order,
                    $lockedClass->status->value,
                    $lockedClass->short_name,
                    fallbackBlankSortOrderToDefault: false,
                    defaultName: $lockedClass->name,
                );

                $nameChanged = array_key_exists('name', $input) && $normalized['name'] !== $lockedClass->name;
                $shortNameChanged = array_key_exists('short_name', $input) && $normalized['short_name'] !== $lockedClass->short_name;
                $sortOrderChanged = array_key_exists('sort_order', $input)
                    && (
                        (! is_int($normalized['sort_order']) && ! is_string($normalized['sort_order']))
                        || (string) $normalized['sort_order'] !== (string) $lockedClass->sort_order
                    );
                $fieldsChanged = $nameChanged || $shortNameChanged || $sortOrderChanged;

                if ($fieldsChanged) {
                    if ($nameChanged && $lockedClass->hasLinkedData()) {
                        throw ValidationException::withMessages([
                            'name' => __(self::LINKED_NAME_LOCKED_MESSAGE),
                        ]);
                    }

                    $validated = $this->validateNormalizedClassPayload(
                        $normalized,
                        allowInactive: true,
                        ignoreClassId: $lockedClass->id,
                        schoolId: $school->id,
                        checkNameUniqueness: $nameChanged,
                    );

                    if ($validated['sort_order'] !== (int) $lockedClass->sort_order) {
                        $this->prepareSortOrderPlacement($school->id, $validated['sort_order'], $lockedClass, $lockedClasses);
                    }

                    $lockedClass->fill([
                        'name' => $validated['name'],
                        'short_name' => $validated['short_name'],
                        'sort_order' => $validated['sort_order'],
                    ]);
                } else {
                    $validated = $this->validateNormalizedClassStatusOnly(
                        $normalized,
                        allowInactive: true,
                    );
                }

                $previousStatus = $lockedClass->status;
                $targetStatus = $validated['status'];
                $statusActuallyChanges = $targetStatus !== $previousStatus;

                $wasSaved = false;

                if ($fieldsChanged && $lockedClass->isDirty()) {
                    $lockedClass->save();
                    $wasSaved = true;
                }

                if ($statusActuallyChanges) {
                    $lockedClass->status = $targetStatus;

                    if ($lockedClass->isDirty()) {
                        $this->withoutModelLogging($lockedClass, static function () use ($lockedClass): void {
                            $lockedClass->save();
                        });
                        $wasSaved = true;
                    }

                    $this->logStatusChangeActivity($actor, $lockedClass, $previousStatus, $targetStatus);
                }

                return ['class' => $lockedClass, 'saved' => $wasSaved];
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }

        return $result['saved'] ? $result['class']->refresh() : $result['class'];
    }

    /**
     * Write the domain activity log entry for an applied lifecycle status transition.
     */
    private function logStatusChangeActivity(
        User $actor,
        SchoolClass $lockedClass,
        SchoolClassStatus $fromStatus,
        SchoolClassStatus $toStatus,
    ): void {
        if ($fromStatus === SchoolClassStatus::Active && $toStatus === SchoolClassStatus::Inactive) {
            activity('school_class')
                ->causedBy($actor)
                ->performedOn($lockedClass)
                ->event('school_class_inactivated')
                ->log('Class marked inactive');

            return;
        }

        if ($fromStatus === SchoolClassStatus::Inactive && $toStatus === SchoolClassStatus::Active) {
            activity('school_class')
                ->causedBy($actor)
                ->performedOn($lockedClass)
                ->event('school_class_activated')
                ->log('Class marked active');
        }
    }

    /**
     * Reject stale UI saves when another session already modified this class.
     *
     * @throws ValidationException
     */
    private function ensureExpectedVersion(SchoolClass $lockedClass, mixed $expectedVersion): void
    {
        if (! is_string($expectedVersion) || $expectedVersion === '') {
            throw ValidationException::withMessages([
                'school_class' => __('A valid version token is required to update this class.'),
            ]);
        }

        if (! hash_equals($lockedClass->versionToken(), $expectedVersion)) {
            throw ValidationException::withMessages([
                'school_class' => __('This class was updated in another session. Reopen the modal and try again.'),
            ]);
        }
    }
}
