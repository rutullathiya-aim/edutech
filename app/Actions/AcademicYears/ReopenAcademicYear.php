<?php

namespace App\Actions\AcademicYears;

use App\Actions\AcademicYears\Concerns\InteractsWithAcademicYearActions;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\School;
use App\Models\User;
use App\Support\IndianDate;
use App\Support\Spreadsheet;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Reopen a closed academic year so its records can be corrected, such as a fee receipt missed at year end.
 *
 * Only the Owner may do this. The year comes back as an open year, not the current one, and the reason is kept in the
 * activity log beside the date it had been closed on.
 */
class ReopenAcademicYear
{
    use InteractsWithAcademicYearActions;

    /**
     * Shortest reason accepted for reopening a year.
     */
    public const int MIN_REASON_LENGTH = 10;

    /**
     * Reopen the closed year after checking the version the Owner saw.
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|AcademicYear>
     * @throws ValidationException
     */
    public function handle(User $actor, AcademicYear $academicYear, string $reason, mixed $expectedVersion): AcademicYear
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'reopen', AcademicYear::class);

        if ($academicYear->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(AcademicYear::class, [$academicYear->id]);
        }

        $trimmedReason = trim($reason);

        Validator::make(
            ['reason' => $trimmedReason],
            ['reason' => ['bail', 'required', 'string', 'min:'.self::MIN_REASON_LENGTH, 'max:255']],
            [
                'reason.required' => __('Please give the reason for reopening this academic year.'),
                'reason.min' => __('The reason must be at least :min characters.', ['min' => self::MIN_REASON_LENGTH]),
                'reason.max' => __('The reason may not exceed 255 characters.'),
            ],
        )->validate();

        if (Spreadsheet::startsWithDisallowedFormulaCharacter($trimmedReason)) {
            throw ValidationException::withMessages(['reason' => __('Value cannot start with = or @.')]);
        }

        /** @var AcademicYear $reopenedYear */
        $reopenedYear = $this->transactionWithBackoff(function () use ($actor, $school, $academicYear, $trimmedReason, $expectedVersion): AcademicYear {
            $this->lockSchool($school->id);
            $lockedYear = $this->lockAcademicYear($school->id, $academicYear->id);
            $this->authorizeLockedActor($actor, $school->id, 'reopen', $lockedYear);

            if (! is_string($expectedVersion) || ! hash_equals($lockedYear->versionToken(), $expectedVersion)) {
                throw ValidationException::withMessages([
                    'academic_year' => __('This academic year was updated in another session. Reopen the modal and try again.'),
                ]);
            }

            if (! $lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year' => __('This academic year is not closed.'),
                ]);
            }

            $closedAt = $lockedYear->closed_at;
            $lockedYear->closed_at = null;

            $this->withoutModelLogging($lockedYear, static function () use ($lockedYear): void {
                AcademicYear::whileReopening(static fn (): bool => $lockedYear->save());
            });

            activity('academic_year')
                ->causedBy($actor)
                ->performedOn($lockedYear)
                ->event('academic_year_reopened')
                ->withProperties([
                    'reason' => $trimmedReason,
                    'closed_at' => $closedAt?->toIso8601String(),
                ])
                ->log(sprintf('Academic year reopened (it had been closed on %s)', $closedAt !== null ? IndianDate::format($closedAt) : '—'));

            return $lockedYear;
        });

        return $reopenedYear->refresh();
    }
}
