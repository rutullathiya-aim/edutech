<?php

namespace App\Actions\Subjects\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Models\Scopes\SchoolScope;
use App\Models\Subject;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Shared locking, logging, and constraint-translation helpers for subject actions.
 */
trait InteractsWithSubjectActions
{
    use InteractsWithTenantActions;

    /**
     * Lock one of the school's subjects for update.
     *
     * @throws ModelNotFoundException<Subject>
     */
    protected function lockSchoolSubject(string $schoolId, string $subjectId): Subject
    {
        return Subject::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($subjectId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Run a callback with automatic activity logging suppressed on the given subject while preserving prior state.
     *
     * @param  Closure(): void  $callback
     */
    protected function withoutModelLogging(Subject $subject, Closure $callback): void
    {
        $wasLoggingEnabled = $subject->enableLoggingModelsEvents;
        $subject->disableLogging();

        try {
            $callback();
        } finally {
            if ($wasLoggingEnabled) {
                $subject->enableLogging();
            }
        }
    }

    /**
     * Translate database unique-key conflicts into user-facing validation errors.
     */
    protected function translateUniqueConstraintViolation(UniqueConstraintViolationException $exception): ValidationException
    {
        $message = $exception->getMessage();

        if (str_contains($message, 'subjects_school_code_unique') || str_contains($message, 'code')) {
            return ValidationException::withMessages([
                'code' => __('The subject code has already been taken.'),
            ]);
        }

        return ValidationException::withMessages([
            'name' => __('The subject name has already been taken.'),
        ]);
    }
}
