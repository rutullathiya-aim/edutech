<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Actions\Fees\Data\ApplyLateFeesResult;
use App\Enums\FeeChargeKind;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\School;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ApplyLateFees
{
    use AuthorizesLockedFeeActions;

    /**
     * Preview how many overdue instalment late fees would be generated without writing rows.
     */
    public function preview(
        User $actor,
        AcademicYear $academicYear,
        CarbonInterface|string $asOfDate,
        FeeHead $lateFeeHead,
        ?FeeInstallment $installment = null,
    ): ApplyLateFeesResult {
        $school = CurrentSchool::getOrFail();

        $this->assertTenantParents($school->id, $academicYear, $lateFeeHead, $installment);
        Gate::forUser($actor)->authorize('create', FeeCharge::class);

        $asOf = $this->parseAsOfDate($school, $asOfDate);

        if ($academicYear->isClosed()) {
            throw ValidationException::withMessages([
                'academic_year_id' => __('Cannot apply late fees in a closed academic year.'),
            ]);
        }

        if (! $lateFeeHead->is_active) {
            throw ValidationException::withMessages([
                'fee_head_id' => __('Selected late fee head is inactive.'),
            ]);
        }

        $planned = $this->planLateFees($school->id, $academicYear, $asOf, $lateFeeHead, $installment, $actor->id, lock: false);

        return $planned['result'];
    }

    /**
     * Generate late-fee charges manually for overdue unpaid instalments inside a year-first locked transaction.
     */
    public function handle(
        User $actor,
        AcademicYear $academicYear,
        CarbonInterface|string $asOfDate,
        FeeHead $lateFeeHead,
        ?FeeInstallment $installment = null,
    ): ApplyLateFeesResult {
        $school = CurrentSchool::getOrFail();

        $this->assertTenantParents($school->id, $academicYear, $lateFeeHead, $installment);
        Gate::forUser($actor)->authorize('create', FeeCharge::class);

        $asOf = $this->parseAsOfDate($school, $asOfDate);

        return DB::transaction(function () use ($actor, $school, $academicYear, $asOf, $lateFeeHead, $installment): ApplyLateFeesResult {
            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($academicYear->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedHead = FeeHead::query()
                ->whereKey($lateFeeHead->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedInstallment = $installment instanceof FeeInstallment
                ? FeeInstallment::query()->where('academic_year_id', $lockedYear->id)->whereKey($installment->id)->lockForUpdate()->firstOrFail()
                : null;

            $this->authorizeLockedActor($actor, $school->id, 'create', FeeCharge::class);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot apply late fees in a closed academic year.'),
                ]);
            }

            if (! $lockedHead->is_active) {
                throw ValidationException::withMessages([
                    'fee_head_id' => __('Selected late fee head is inactive.'),
                ]);
            }

            $plan = $this->planLateFees($school->id, $lockedYear, $asOf, $lockedHead, $lockedInstallment, $actor->id, lock: true);

            $result = $this->writePlan($plan);

            if (! $result->hasChanges()) {
                return $result;
            }

            activity('fee_charge')
                ->causedBy($actor)
                ->performedOn($lockedYear)
                ->event('late_fees_applied')
                ->withProperties([
                    'academic_year_id' => $lockedYear->id,
                    'fee_head_id' => $lockedHead->id,
                    'fee_installment_id' => $lockedInstallment?->id,
                    'as_of_date' => $asOf->toDateString(),
                    'charges_created' => $result->chargesCreated,
                    'charges_updated' => $result->chargesUpdated,
                    'students_affected' => $result->studentsAffected,
                    'total_amount_paise' => $result->totalAmountPaise,
                    'skipped_existing_count' => $result->skippedExistingCount,
                ])
                ->log(sprintf(
                    'Applied %d late %s totaling %s for %d %s',
                    $result->chargesCreated,
                    $result->chargesCreated === 1 ? 'fee' : 'fees',
                    Money::format($result->totalAmountPaise),
                    $result->studentsAffected,
                    $result->studentsAffected === 1 ? 'student' : 'students',
                ));

            return $result;
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Validate tenant ownership and academic-year consistency for parent records.
     */
    private function assertTenantParents(
        string $schoolId,
        AcademicYear $academicYear,
        FeeHead $lateFeeHead,
        ?FeeInstallment $installment,
    ): void {
        if ($academicYear->school_id !== $schoolId) {
            throw (new ModelNotFoundException)->setModel(AcademicYear::class, [$academicYear->id]);
        }

        if ($lateFeeHead->school_id !== $schoolId) {
            throw (new ModelNotFoundException)->setModel(FeeHead::class, [$lateFeeHead->id]);
        }

        if ($installment instanceof FeeInstallment) {
            if ($installment->school_id !== $schoolId) {
                throw (new ModelNotFoundException)->setModel(FeeInstallment::class, [$installment->id]);
            }

            if ($installment->academic_year_id !== $academicYear->id) {
                throw ValidationException::withMessages([
                    'fee_installment_id' => __('Selected instalment does not belong to this academic year.'),
                ]);
            }
        }
    }

    /**
     * Parse as-of date strictly in India Standard Time and forbid future dates.
     */
    private function parseAsOfDate(School $school, CarbonInterface|string $asOfDate): CarbonImmutable
    {
        $rawDate = $asOfDate instanceof CarbonInterface ? $asOfDate->toDateString() : trim($asOfDate);

        Validator::make(
            ['as_of_date' => $rawDate],
            ['as_of_date' => ['bail', 'required', 'date_format:Y-m-d']],
            [
                'as_of_date.required' => __('Please choose the as-of date.'),
                'as_of_date.date_format' => __('Date must be in YYYY-MM-DD format.'),
            ],
        )->validate();

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $rawDate);

        if (! $parsed instanceof CarbonImmutable || $parsed->toDateString() !== $rawDate) {
            throw ValidationException::withMessages([
                'as_of_date' => __('Please enter a valid calendar date.'),
            ]);
        }

        if ($parsed->greaterThan($school->today())) {
            throw ValidationException::withMessages([
                'as_of_date' => __('Late fees cannot be applied for a future date.'),
            ]);
        }

        return $parsed;
    }

    /**
     * Preview the late fee one student owes now, for the fee counter, using the school's late fee head.
     *
     * Returns null when the school has no active late fee head, so the counter can explain why.
     */
    public function previewForEnrollment(User $actor, Enrollment $enrollment, CarbonInterface|string $asOfDate): ?ApplyLateFeesResult
    {
        $school = CurrentSchool::getOrFail();

        $academicYear = $this->resolveEnrollmentYear($school, $enrollment);
        Gate::forUser($actor)->authorize('create', FeeCharge::class);

        $asOf = $this->parseAsOfDate($school, $asOfDate);
        $lateFeeHead = FeeHead::defaultLateFeeHead();

        if (! $lateFeeHead instanceof FeeHead || $academicYear->isClosed()) {
            return null;
        }

        return $this->planLateFees($school->id, $academicYear, $asOf, $lateFeeHead, null, $actor->id, lock: false, enrollmentId: $enrollment->id)['result'];
    }

    /**
     * Add or raise the late fees one student owes as of a date, at the fee counter, using the school's late fee head.
     *
     * @throws ValidationException
     */
    public function handleForEnrollment(User $actor, Enrollment $enrollment, CarbonInterface|string $asOfDate): ApplyLateFeesResult
    {
        $school = CurrentSchool::getOrFail();

        $academicYear = $this->resolveEnrollmentYear($school, $enrollment);
        Gate::forUser($actor)->authorize('create', FeeCharge::class);

        $asOf = $this->parseAsOfDate($school, $asOfDate);

        return DB::transaction(function () use ($actor, $school, $academicYear, $enrollment, $asOf): ApplyLateFeesResult {
            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($academicYear->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'create', FeeCharge::class);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot apply late fees in a closed academic year.'),
                ]);
            }

            $lateFeeHead = FeeHead::defaultLateFeeHead();

            if (! $lateFeeHead instanceof FeeHead) {
                throw ValidationException::withMessages([
                    'fee_head_id' => __('Add an active fee head of the kind "Late fee" in Fees setup to charge late fees at the counter.'),
                ]);
            }

            $plan = $this->planLateFees($school->id, $lockedYear, $asOf, $lateFeeHead, null, $actor->id, lock: true, enrollmentId: $enrollment->id);
            $result = $this->writePlan($plan);

            if ($result->hasChanges()) {
                activity('fee_charge')
                    ->causedBy($actor)
                    ->performedOn($enrollment)
                    ->event('late_fees_applied')
                    ->withProperties([
                        'academic_year_id' => $lockedYear->id,
                        'enrollment_id' => $enrollment->id,
                        'fee_head_id' => $lateFeeHead->id,
                        'as_of_date' => $asOf->toDateString(),
                        'charges_created' => $result->chargesCreated,
                        'charges_updated' => $result->chargesUpdated,
                        'total_amount_paise' => $result->totalAmountPaise,
                    ])
                    ->log(sprintf('Applied late fees of %s at the fee counter', Money::format($result->totalAmountPaise)));
            }

            return $result;
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Load the enrollment's academic year, refusing an enrollment from another school.
     */
    private function resolveEnrollmentYear(School $school, Enrollment $enrollment): AcademicYear
    {
        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        return AcademicYear::query()
            ->where('school_id', $school->id)
            ->whereKey($enrollment->academic_year_id)
            ->firstOrFail();
    }

    /**
     * Insert the planned late fee charges and raise the planned existing ones.
     *
     * @param  array{rows: list<array<string, int|string|null>>, raises: list<array{charge: FeeCharge, amount_paise: int, due_date: CarbonImmutable}>, result: ApplyLateFeesResult}  $plan
     */
    private function writePlan(array $plan): ApplyLateFeesResult
    {
        foreach (array_chunk($plan['rows'], 50) as $chunk) {
            DB::table('fee_charges')->insert($chunk);
        }

        foreach ($plan['raises'] as $raise) {
            $raise['charge']->amount_paise = $raise['amount_paise'];
            $raise['charge']->due_date = $raise['due_date'];
            $raise['charge']->save();
        }

        return $plan['result'];
    }

    /**
     * Plan late fee charges for overdue unpaid instalments.
     *
     * Each student owes one late fee per instalment, counted from the date their instalment charges fell
     * due (a student who joined late has a later due date). A late fee that grows by the day or month and
     * is still unpaid is raised to its current amount; a paid or waived (cancelled) late fee is left alone.
     *
     * @return array{rows: list<array<string, int|string|null>>, raises: list<array{charge: FeeCharge, amount_paise: int, due_date: CarbonImmutable}>, result: ApplyLateFeesResult}
     */
    private function planLateFees(
        string $schoolId,
        AcademicYear $academicYear,
        CarbonImmutable $asOfDate,
        FeeHead $lateFeeHead,
        ?FeeInstallment $installmentFilter,
        string $actorId,
        bool $lock,
        ?string $enrollmentId = null,
    ): array {
        $emptyPlan = [
            'rows' => [],
            'raises' => [],
            'result' => new ApplyLateFeesResult(0, 0, 0, 0),
        ];

        $installmentsQuery = FeeInstallment::query()
            ->where('academic_year_id', $academicYear->id)
            ->where('late_fee_paise', '>', 0)
            ->when($installmentFilter instanceof FeeInstallment, static function ($query) use ($installmentFilter): void {
                $query->whereKey($installmentFilter->id);
            })
            ->ordered();

        if ($lock) {
            $installmentsQuery->lockForUpdate();
        }

        /** @var Collection<int, FeeInstallment> $lateFeeInstallments */
        $lateFeeInstallments = $installmentsQuery->get();

        if ($lateFeeInstallments->isEmpty()) {
            return $emptyPlan;
        }

        $installmentsById = $lateFeeInstallments->keyBy('id');
        $installmentIds = $lateFeeInstallments->pluck('id')->all();

        /** @var list<string> $candidateEnrollmentIds */
        $candidateEnrollmentIds = FeeCharge::query()
            ->where('academic_year_id', $academicYear->id)
            ->where('kind', FeeChargeKind::Structure)
            ->whereIn('fee_installment_id', $installmentIds)
            ->when($enrollmentId !== null, static function ($query) use ($enrollmentId): void {
                $query->where('enrollment_id', $enrollmentId);
            })
            ->whereNull('cancelled_at')
            ->whereDate('due_date', '<', $asOfDate->toDateString())
            ->whereRaw('(amount_paise - concession_paise - paid_paise) > 0')
            ->distinct()
            ->orderBy('enrollment_id')
            ->pluck('enrollment_id')
            ->all();

        if ($candidateEnrollmentIds === []) {
            return $emptyPlan;
        }

        if ($lock) {
            // Canonical lock order: year (already locked) -> enrollments ordered by id -> charges ordered by id.
            Enrollment::query()
                ->where('school_id', $schoolId)
                ->where('academic_year_id', $academicYear->id)
                ->whereIn('id', $candidateEnrollmentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
        }

        $owingChargesQuery = FeeCharge::query()
            ->where('academic_year_id', $academicYear->id)
            ->where('kind', FeeChargeKind::Structure)
            ->whereIn('enrollment_id', $candidateEnrollmentIds)
            ->whereIn('fee_installment_id', $installmentIds)
            ->whereNull('cancelled_at')
            ->whereRaw('(amount_paise - concession_paise - paid_paise) > 0')
            ->select(['id', 'enrollment_id', 'fee_installment_id', 'due_date'])
            ->orderBy('id');

        if ($lock) {
            $owingChargesQuery->lockForUpdate();
        }

        /** @var array<string, array{enrollment_id: string, installment: FeeInstallment, due_date: CarbonImmutable}> $owedByKey */
        $owedByKey = [];

        foreach ($owingChargesQuery->get() as $owingCharge) {
            $installment = $owingCharge->fee_installment_id !== null ? $installmentsById->get($owingCharge->fee_installment_id) : null;

            if (! $installment instanceof FeeInstallment) {
                continue;
            }

            $key = "{$owingCharge->enrollment_id}|{$installment->id}";
            $dueDate = $owingCharge->due_date->startOfDay();

            if (! isset($owedByKey[$key]) || $dueDate->lessThan($owedByKey[$key]['due_date'])) {
                $owedByKey[$key] = [
                    'enrollment_id' => $owingCharge->enrollment_id,
                    'installment' => $installment,
                    'due_date' => $dueDate,
                ];
            }
        }

        $existingLateQuery = FeeCharge::query()
            ->where('academic_year_id', $academicYear->id)
            ->where('kind', FeeChargeKind::LateFee)
            ->whereIn('enrollment_id', $candidateEnrollmentIds)
            ->whereIn('fee_installment_id', $installmentIds)
            ->orderBy('id');

        if ($lock) {
            $existingLateQuery->lockForUpdate();
        }

        /** @var array<string, FeeCharge> $existingLateByKey */
        $existingLateByKey = [];

        foreach ($existingLateQuery->get() as $existingLate) {
            $existingLateByKey["{$existingLate->enrollment_id}|{$existingLate->fee_installment_id}"] ??= $existingLate;
        }

        $asOfStr = $asOfDate->toDateString();
        $timestamp = now()->format('Y-m-d H:i:s');

        /** @var list<array<string, int|string|null>> $rows */
        $rows = [];

        /** @var list<array{charge: FeeCharge, amount_paise: int, due_date: CarbonImmutable}> $raises */
        $raises = [];

        /** @var array<string, bool> $affectedEnrollmentIds */
        $affectedEnrollmentIds = [];
        $totalAmount = 0;
        $skippedExisting = 0;

        foreach ($owedByKey as $key => $owed) {
            $installment = $owed['installment'];
            $lateFeePaise = $installment->lateFeeFor($owed['due_date'], $asOfDate);

            if ($lateFeePaise <= 0) {
                continue;
            }

            $existingLate = $existingLateByKey[$key] ?? null;

            if ($existingLate instanceof FeeCharge) {
                $canRaise = ! $existingLate->isCancelled()
                    && $existingLate->paid_paise === 0
                    && $existingLate->amount_paise < $lateFeePaise;

                if (! $canRaise) {
                    $skippedExisting++;

                    continue;
                }

                $raises[] = [
                    'charge' => $existingLate,
                    'amount_paise' => $lateFeePaise,
                    'due_date' => $asOfDate,
                ];

                $affectedEnrollmentIds[$owed['enrollment_id']] = true;
                $totalAmount += $lateFeePaise - $existingLate->amount_paise;

                continue;
            }

            $rows[] = [
                'id' => strtolower((string) Str::ulid()),
                'school_id' => $schoolId,
                'academic_year_id' => $academicYear->id,
                'enrollment_id' => $owed['enrollment_id'],
                'fee_head_id' => $lateFeeHead->id,
                'fee_installment_id' => $installment->id,
                'kind' => FeeChargeKind::LateFee->value,
                'amount_paise' => $lateFeePaise,
                'concession_paise' => 0,
                'paid_paise' => 0,
                'due_date' => $asOfStr,
                'description' => mb_substr("Late fee ({$installment->name})", 0, 150),
                'cancelled_at' => null,
                'cancelled_by' => null,
                'cancel_reason' => null,
                'created_by' => $actorId,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];

            $affectedEnrollmentIds[$owed['enrollment_id']] = true;
            $totalAmount += $lateFeePaise;
        }

        return [
            'rows' => $rows,
            'raises' => $raises,
            'result' => new ApplyLateFeesResult(
                chargesCreated: count($rows),
                studentsAffected: count($affectedEnrollmentIds),
                totalAmountPaise: $totalAmount,
                skippedExistingCount: $skippedExisting,
                chargesUpdated: count($raises),
            ),
        ];
    }
}
