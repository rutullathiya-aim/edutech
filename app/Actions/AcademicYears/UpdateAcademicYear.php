<?php

namespace App\Actions\AcademicYears;

use App\Actions\AcademicYears\Concerns\InteractsWithAcademicYearActions;
use App\Actions\AcademicYears\Concerns\ValidatesAcademicYearPayload;
use App\Enums\AcademicYearStatus;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\School;
use App\Models\User;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Update an existing academic year or transition its lifecycle status for the active school.
 *
 * @phpstan-import-type AcademicYearInput from ValidatesAcademicYearPayload
 */
class UpdateAcademicYear
{
    use InteractsWithAcademicYearActions, ValidatesAcademicYearPayload;

    /**
     * Message shown when attempting to rename an academic year that already has linked records.
     */
    public const string LINKED_NAME_LOCKED_MESSAGE = 'Academic year name cannot be changed once sections, enrollments, holidays, attendance, or fee records exist.';

    /**
     * Message shown when attempting to modify a closed academic year.
     */
    public const string CLOSED_YEAR_MESSAGE = 'A closed academic year cannot be edited.';

    /**
     * Years the start date may drift from the locked name once linked records exist.
     *
     * The name cannot change after records reference the year, so an exact match would block every edit or close
     * of a year whose dates were already slightly off; one year of slack allows that without letting dates move far.
     */
    private const int LINKED_START_YEAR_TOLERANCE = 1;

    /**
     * Authorize, lock the school and year rows, enforce linked-data and status rules, and update the academic year.
     *
     * @param  AcademicYearInput  $input
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|AcademicYear>
     * @throws ValidationException
     */
    public function handle(User $actor, AcademicYear $academicYear, array $input): AcademicYear
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', AcademicYear::class);

        if ($academicYear->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(AcademicYear::class, [$academicYear->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $academicYear);

        $requestsCurrent = is_string($input['status'] ?? null)
            && AcademicYearStatus::tryFrom(trim($input['status'])) === AcademicYearStatus::Current;

        try {
            /** @var array{year: AcademicYear, saved: bool} $result */
            $result = $this->transactionWithBackoff(function () use ($actor, $school, $academicYear, $input, $requestsCurrent): array {
                // Canonical lock order: school -> academic_year(s) -> membership.
                $this->lockSchool($school->id);
                $lockedYear = $this->lockAcademicYear($school->id, $academicYear->id);
                $prelockedCurrent = $requestsCurrent && ! $lockedYear->is_current
                    ? $this->lockCurrentAcademicYear($school->id, $lockedYear->id)
                    : null;
                $this->authorizeLockedActor($actor, $school->id, 'update', $lockedYear);

                if ($lockedYear->isClosed()) {
                    throw ValidationException::withMessages([
                        'academic_year' => __(self::CLOSED_YEAR_MESSAGE),
                    ]);
                }

                $this->ensureExpectedVersion($lockedYear, $input['expected_version'] ?? null);

                $normalized = $this->normalizeAcademicYearInput(
                    $input,
                    defaultName: $lockedYear->name,
                    defaultStartsOn: $lockedYear->starts_on->toDateString(),
                    defaultEndsOn: $lockedYear->ends_on->toDateString(),
                    defaultStatus: $lockedYear->status()->value,
                );

                $nameChanged = array_key_exists('name', $input) && $normalized['name'] !== $lockedYear->name;
                $startsOnChanged = array_key_exists('starts_on', $input) && $normalized['starts_on'] !== $lockedYear->starts_on->toDateString();
                $endsOnChanged = array_key_exists('ends_on', $input) && $normalized['ends_on'] !== $lockedYear->ends_on->toDateString();
                $datesOrNameChanged = $nameChanged || $startsOnChanged || $endsOnChanged;

                $requestedStatus = is_string($normalized['status']) ? AcademicYearStatus::tryFrom($normalized['status']) : null;

                if ($requestedStatus === AcademicYearStatus::Closed && $datesOrNameChanged) {
                    throw ValidationException::withMessages([
                        'status' => __('Save name or date changes before closing this academic year.'),
                    ]);
                }

                if ($requestedStatus === AcademicYearStatus::Closed) {
                    $this->ensureCloseConfirmationMatches($lockedYear, $input['close_confirmation'] ?? null);
                }

                if ($datesOrNameChanged) {
                    $currentStartDate = $lockedYear->starts_on->toDateString();
                    $currentEndDate = $lockedYear->ends_on->toDateString();
                    $hasValidStartDate = is_string($normalized['starts_on']) && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $normalized['starts_on']) === 1;
                    $hasValidEndDate = is_string($normalized['ends_on']) && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $normalized['ends_on']) === 1;
                    $datesShrank = ($startsOnChanged && $hasValidStartDate && $normalized['starts_on'] > $currentStartDate)
                        || ($endsOnChanged && $hasValidEndDate && $normalized['ends_on'] < $currentEndDate);
                    $datesExpanded = ($startsOnChanged && $hasValidStartDate && $normalized['starts_on'] < $currentStartDate)
                        || ($endsOnChanged && $hasValidEndDate && $normalized['ends_on'] > $currentEndDate);
                    // Evaluate start-year drift whenever starts_on is syntactically valid so invalid ends_on edits on a drifted linked year keep tolerance = 1.
                    $startsOnMismatchesNameYear = $hasValidStartDate
                        && substr($lockedYear->name, 0, 4) !== substr((string) $normalized['starts_on'], 0, 4);

                    // Skip the 9-table EXISTS query inside lockSchool() on invalid start dates or plain same-year date expansions.
                    $hasLinkedData = (
                        $nameChanged
                        || $startsOnMismatchesNameYear
                        || ($hasValidStartDate && $hasValidEndDate && $datesShrank)
                    )
                        ? $lockedYear->hasLinkedData()
                        : false;

                    if ($nameChanged && $hasLinkedData) {
                        throw ValidationException::withMessages([
                            'name' => __(self::LINKED_NAME_LOCKED_MESSAGE),
                        ]);
                    }

                    $validated = $this->validateNormalizedAcademicYearPayload(
                        $normalized,
                        allowClosed: true,
                        ignoreAcademicYearId: $lockedYear->id,
                        startYearTolerance: $hasLinkedData ? self::LINKED_START_YEAR_TOLERANCE : 0,
                        schoolId: $school->id,
                        checkNameUniqueness: $nameChanged,
                        checkDateOverlap: $datesExpanded,
                    );

                    if ($hasLinkedData) {
                        $this->ensureRecordsStayInsideYear($lockedYear, $validated['starts_on'], $validated['ends_on']);
                    }

                    $lockedYear->fill([
                        'name' => $validated['name'],
                        'starts_on' => $validated['starts_on'],
                        'ends_on' => $validated['ends_on'],
                    ]);
                } else {
                    $validated = $this->validateNormalizedAcademicYearStatusOnly($normalized, allowClosed: true);
                }

                $previousStatus = $lockedYear->status();
                $targetStatus = $validated['status'];
                $statusActuallyChanges = $targetStatus !== $previousStatus;
                $previousCurrentYear = null;
                $wasSaved = false;

                if ($statusActuallyChanges && $targetStatus === AcademicYearStatus::Current) {
                    $this->authorizeForSchool($actor, $school->id, 'makeCurrent', $lockedYear);
                }

                if ($datesOrNameChanged && $lockedYear->isDirty()) {
                    $lockedYear->save();
                    $wasSaved = true;
                }

                if ($statusActuallyChanges) {
                    if ($targetStatus === AcademicYearStatus::Current) {
                        $previousCurrentYear = $this->demotePreviousCurrentYear($lockedYear, $prelockedCurrent);
                    }

                    $this->applyStatusFields($lockedYear, $targetStatus);

                    if ($lockedYear->isDirty()) {
                        $this->withoutModelLogging($lockedYear, static function () use ($lockedYear): void {
                            $lockedYear->save();
                        });
                        $wasSaved = true;
                    }

                    $this->logStatusChangeActivity($actor, $lockedYear, $previousStatus, $targetStatus, $previousCurrentYear);
                }

                return ['year' => $lockedYear, 'saved' => $wasSaved];
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }

        return $result['saved'] ? $result['year']->refresh() : $result['year'];
    }

    /**
     * Apply lifecycle status fields to the locked model before persisting.
     */
    private function applyStatusFields(AcademicYear $lockedYear, AcademicYearStatus $targetStatus): void
    {
        if ($targetStatus === AcademicYearStatus::Open) {
            $lockedYear->is_current = false;

            return;
        }

        if ($targetStatus === AcademicYearStatus::Current) {
            $lockedYear->is_current = true;

            return;
        }

        $lockedYear->is_current = false;
        $lockedYear->closed_at = CarbonImmutable::now();
    }

    /**
     * Write the domain activity log entry for an applied lifecycle status transition.
     */
    private function logStatusChangeActivity(
        User $actor,
        AcademicYear $lockedYear,
        AcademicYearStatus $fromStatus,
        AcademicYearStatus $toStatus,
        ?AcademicYear $previousCurrentYear = null,
    ): void {
        if ($fromStatus === AcademicYearStatus::Current && $toStatus === AcademicYearStatus::Open) {
            activity('academic_year')
                ->causedBy($actor)
                ->performedOn($lockedYear)
                ->event('academic_year_unmarked_current')
                ->log('Academic year unmarked as current');

            return;
        }

        if ($fromStatus !== AcademicYearStatus::Current && $toStatus === AcademicYearStatus::Current) {
            $this->recordMarkedCurrentActivity($actor, $lockedYear, $previousCurrentYear);

            return;
        }

        if ($toStatus === AcademicYearStatus::Closed) {
            activity('academic_year')
                ->causedBy($actor)
                ->performedOn($lockedYear)
                ->event('academic_year_closed')
                ->withProperties([
                    'was_current' => $fromStatus === AcademicYearStatus::Current,
                ])
                ->log('Academic year closed');
        }
    }

    /**
     * Reject stale UI saves when another session already modified this academic year.
     *
     * @throws ValidationException
     */
    private function ensureExpectedVersion(AcademicYear $lockedYear, mixed $expectedVersion): void
    {
        if (! is_string($expectedVersion) || $expectedVersion === '') {
            throw ValidationException::withMessages([
                'academic_year' => __('A valid version token is required to update this academic year.'),
            ]);
        }

        if (! hash_equals($lockedYear->versionToken(), $expectedVersion)) {
            throw ValidationException::withMessages([
                'academic_year' => __('This academic year was updated in another session. Reopen the modal and try again.'),
            ]);
        }
    }

    /**
     * Require exact typed year-name confirmation before permanently closing an academic year.
     *
     * @throws ValidationException
     */
    private function ensureCloseConfirmationMatches(AcademicYear $lockedYear, mixed $confirmation): void
    {
        $typedName = is_string($confirmation) ? trim($confirmation) : '';

        if ($typedName !== $lockedYear->name) {
            throw ValidationException::withMessages([
                'close_confirmation' => __('Type :name exactly to confirm closing this academic year.', [
                    'name' => $lockedYear->name,
                ]),
            ]);
        }
    }

    /**
     * Reject a date change that would push records dated inside the year outside its new range.
     *
     * @throws ValidationException
     */
    private function ensureRecordsStayInsideYear(AcademicYear $lockedYear, string $startsOn, string $endsOn): void
    {
        $errors = [];

        $stranded = $lockedYear->strandedDateBounds($startsOn, $endsOn);

        if ($stranded['earliest_before_start'] instanceof CarbonImmutable) {
            $errors['starts_on'] = __('Start date cannot be after :date, because records already exist on that date.', [
                'date' => IndianDate::format($stranded['earliest_before_start']),
            ]);
        }

        if ($stranded['latest_after_end'] instanceof CarbonImmutable) {
            $errors['ends_on'] = __('End date cannot be before :date, because records already exist on that date.', [
                'date' => IndianDate::format($stranded['latest_after_end']),
            ]);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
