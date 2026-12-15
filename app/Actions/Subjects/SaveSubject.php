<?php

namespace App\Actions\Subjects;

use App\Concerns\InteractsWithTenantActions;
use App\Concerns\SubjectValidationRules;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SaveSubject
{
    use InteractsWithTenantActions, SubjectValidationRules;

    /**
     * Validate and create or update a subject within the current school atomically.
     *
     * @param  array<string, mixed>  $input
     */
    public function handle(User $actor, array $input, ?Subject $subject = null): Subject
    {
        $schoolId = CurrentSchool::idOrFail();

        if ($subject instanceof Subject) {
            if ($subject->school_id !== $schoolId) {
                throw (new ModelNotFoundException)->setModel(Subject::class, [$subject->id]);
            }

            Gate::forUser($actor)->authorize('update', $subject);
        } else {
            Gate::forUser($actor)->authorize('create', Subject::class);
        }

        $normalized = $this->normalizeInput($input);

        try {
            return DB::transaction(function () use ($actor, $schoolId, $subject, $normalized): Subject {
                $this->lockSchool($schoolId);
                $this->ensureActiveMember($actor, $schoolId);

                if ($subject instanceof Subject) {
                    $lockedSubject = Subject::query()
                        ->where('school_id', $schoolId)
                        ->whereKey($subject->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    Gate::forUser($actor)->authorize('update', $lockedSubject);

                    /** @var array{name: string, code: string|null, kind: string} $validated */
                    $validated = Validator::make($normalized, $this->subjectRules($lockedSubject->id))->validate();
                    $lockedSubject->update($validated);

                    return $lockedSubject->refresh();
                }

                Gate::forUser($actor)->authorize('create', Subject::class);

                /** @var array{name: string, code: string|null, kind: string} $validated */
                $validated = Validator::make($normalized, $this->subjectRules())->validate();

                return Subject::create($validated)->refresh();
            }, self::TRANSACTION_ATTEMPTS);
        } catch (UniqueConstraintViolationException $exception) {
            $message = $exception->getMessage();

            if (str_contains($message, 'subjects_school_code_unique') || str_contains($message, 'code')) {
                throw ValidationException::withMessages([
                    'code' => __('The subject code has already been taken.'),
                ]);
            }

            throw ValidationException::withMessages([
                'name' => __('The subject name has already been taken.'),
            ]);
        }
    }

    /**
     * Normalize subject payload before validation and persistence.
     *
     * @param  array<string, mixed>  $input
     * @return array{name: mixed, code: mixed, kind: mixed}
     */
    private function normalizeInput(array $input): array
    {
        $rawName = $input['name'] ?? '';
        $rawCode = $input['code'] ?? null;
        $rawKind = $input['kind'] ?? '';

        return [
            'name' => is_string($rawName) ? trim($rawName) : $rawName,
            'code' => is_string($rawCode) ? (trim($rawCode) !== '' ? trim($rawCode) : null) : $rawCode,
            'kind' => is_string($rawKind) ? trim($rawKind) : $rawKind,
        ];
    }
}
