<?php

namespace App\Actions\Subjects;

use App\Actions\Subjects\Concerns\InteractsWithSubjectActions;
use App\Actions\Subjects\Concerns\ValidatesSubjectPayload;
use App\Enums\SubjectStatus;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Update an existing school subject and its lifecycle status within the active school.
 *
 * @phpstan-import-type SubjectInput from ValidatesSubjectPayload
 */
class UpdateSubject
{
    use InteractsWithSubjectActions, ValidatesSubjectPayload;

    /**
     * Authorize, lock the school and subject rows, validate atomically, and update the subject.
     *
     * @param  SubjectInput  $input
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|Subject>
     * @throws ValidationException
     */
    public function handle(User $actor, Subject $subject, array $input): Subject
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Subject::class);

        if ($subject->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Subject::class, [$subject->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $subject);

        try {
            /** @var array{subject: Subject, saved: bool} $result */
            $result = $this->transactionWithBackoff(function () use ($actor, $school, $subject, $input): array {
                $this->lockSchool($school->id);
                $lockedSubject = $this->lockSchoolSubject($school->id, $subject->id);
                $this->authorizeLockedActor($actor, $school->id, 'update', $lockedSubject);

                $this->ensureExpectedVersion($lockedSubject, $input['expected_version'] ?? null);

                $normalized = $this->normalizeSubjectInput(
                    $input,
                    defaultName: $lockedSubject->name,
                    defaultCode: $lockedSubject->code,
                    defaultKind: $lockedSubject->kind->value,
                    defaultStatus: $lockedSubject->status->value,
                );

                $nameChanged = array_key_exists('name', $input) && $normalized['name'] !== $lockedSubject->name;
                $codeChanged = array_key_exists('code', $input) && $normalized['code'] !== $lockedSubject->code;
                $kindChanged = array_key_exists('kind', $input) && $normalized['kind'] !== $lockedSubject->kind->value;
                $fieldsChanged = $nameChanged || $codeChanged || $kindChanged;

                if ($fieldsChanged) {
                    $checkCodeUniqueness = $codeChanged && $normalized['code'] !== null;

                    $validated = $this->validateNormalizedSubjectPayload(
                        $normalized,
                        allowInactive: true,
                        ignoreSubjectId: $lockedSubject->id,
                        schoolId: $school->id,
                        checkNameUniqueness: $nameChanged,
                        checkCodeUniqueness: $checkCodeUniqueness,
                    );

                    $lockedSubject->fill([
                        'name' => $validated['name'],
                        'code' => $validated['code'],
                        'kind' => $validated['kind'],
                    ]);
                } else {
                    $validated = $this->validateNormalizedSubjectStatusOnly(
                        $normalized,
                        allowInactive: true,
                    );
                }

                $previousStatus = $lockedSubject->status;
                $targetStatus = $validated['status'];
                $statusActuallyChanges = $targetStatus !== $previousStatus;

                $wasSaved = false;

                if ($fieldsChanged && $lockedSubject->isDirty()) {
                    $lockedSubject->save();
                    $wasSaved = true;
                }

                if ($statusActuallyChanges) {
                    $lockedSubject->status = $targetStatus;

                    if ($lockedSubject->isDirty()) {
                        $this->withoutModelLogging($lockedSubject, static function () use ($lockedSubject): void {
                            $lockedSubject->save();
                        });
                        $wasSaved = true;
                    }

                    $this->logStatusChangeActivity($actor, $lockedSubject, $previousStatus, $targetStatus);
                }

                return ['subject' => $lockedSubject, 'saved' => $wasSaved];
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }

        return $result['saved'] ? $result['subject']->refresh() : $result['subject'];
    }

    /**
     * Write the domain activity log entry for an applied lifecycle status transition.
     */
    private function logStatusChangeActivity(
        User $actor,
        Subject $lockedSubject,
        SubjectStatus $fromStatus,
        SubjectStatus $toStatus,
    ): void {
        if ($fromStatus === SubjectStatus::Active && $toStatus === SubjectStatus::Inactive) {
            activity('subject')
                ->causedBy($actor)
                ->performedOn($lockedSubject)
                ->event('subject_inactivated')
                ->log('Subject marked inactive');

            return;
        }

        if ($fromStatus === SubjectStatus::Inactive && $toStatus === SubjectStatus::Active) {
            activity('subject')
                ->causedBy($actor)
                ->performedOn($lockedSubject)
                ->event('subject_activated')
                ->log('Subject marked active');
        }
    }

    /**
     * Reject stale UI saves when another session already modified this subject.
     *
     * @throws ValidationException
     */
    private function ensureExpectedVersion(Subject $lockedSubject, mixed $expectedVersion): void
    {
        if (! is_string($expectedVersion) || $expectedVersion === '') {
            throw ValidationException::withMessages([
                'subject' => __('A valid version token is required to update this subject.'),
            ]);
        }

        if (! hash_equals($lockedSubject->versionToken(), $expectedVersion)) {
            throw ValidationException::withMessages([
                'subject' => __('This subject was updated in another session. Reopen the modal and try again.'),
            ]);
        }
    }
}
