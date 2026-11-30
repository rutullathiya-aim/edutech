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

            /** @var list<array<string, int|string|null>> $rows */
            $rows = $plan['rows'];
            $result = $plan['result'];

            if ($rows === []) {
                return $result;
            }

            foreach (array_chunk($rows, 50) as $chunk) {
                DB::table('fee_charges')->insert($chunk);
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
        });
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
     * Parse as-of date strictly in the school's timezone and forbid future dates.
     */
    private function parseAsOfDate(School $school, CarbonInterface|string $asOfDate): CarbonImmutable
    {
        $rawDate = $asOfDate instanceof CarbonInterface ? $asOfDate->toDateString() : trim($asOfDate);

        Validator::make(
            ['as_of_date' => $rawDate],
            ['as_of_date' => ['required', 'date_format:Y-m-d']],
            [
                'as_of_date.required' => __('Please choose the as-of date.'),
                'as_of_date.date_format' => __('Date must be in YYYY-MM-DD format.'),
            ],
        )->validate();

        $timezone = $school->timezone !== '' ? $school->timezone : 'Asia/Kolkata';
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $rawDate, $timezone);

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
     * Plan batch late-fee inserts for overdue unpaid instalments while skipping any existing late-fee records.
     *
     * @return array{rows: list<array<string, int|string|null>>, result: ApplyLateFeesResult}
     */
    private function planLateFees(
        string $schoolId,
        AcademicYear $academicYear,
        CarbonImmutable $asOfDate,
        FeeHead $lateFeeHead,
        ?FeeInstallment $installmentFilter,
        string $actorId,
        bool $lock,
    ): array {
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

        /** @var Collection<int, FeeInstallment> $overdueInstallments */
        $overdueInstallments = $installmentsQuery->get()
            ->filter(static fn (FeeInstallment $inst): bool => $asOfDate->greaterThan(
                CarbonImmutable::createFromFormat('!Y-m-d', $inst->due_date->toDateString(), $asOfDate->getTimezone())
                    ?->addDays($inst->grace_days) ?? $inst->due_date->addDays($inst->grace_days),
            ))
            ->values();

        if ($overdueInstallments->isEmpty()) {
            return [
                'rows' => [],
                'result' => new ApplyLateFeesResult(0, 0, 0, 0),
            ];
        }

        $installmentsById = $overdueInstallments->keyBy('id');
        $overdueIds = $overdueInstallments->pluck('id')->all();

        /** @var list<string> $candidateEnrollmentIds */
        $candidateEnrollmentIds = FeeCharge::query()
            ->where('academic_year_id', $academicYear->id)
            ->where('kind', FeeChargeKind::Structure)
            ->whereIn('fee_installment_id', $overdueIds)
            ->whereNull('cancelled_at')
            ->whereRaw('(amount_paise - concession_paise - paid_paise) > 0')
            ->distinct()
            ->orderBy('enrollment_id')
            ->pluck('enrollment_id')
            ->all();

        if ($candidateEnrollmentIds === []) {
            return [
                'rows' => [],
                'result' => new ApplyLateFeesResult(0, 0, 0, 0),
            ];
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
            ->whereIn('fee_installment_id', $overdueIds)
            ->whereNull('cancelled_at')
            ->whereRaw('(amount_paise - concession_paise - paid_paise) > 0')
            ->select(['id', 'enrollment_id', 'fee_installment_id'])
            ->orderBy('id');

        if ($lock) {
            $owingChargesQuery->lockForUpdate();
        }

        $owingCharges = $owingChargesQuery->get();

        $existingLateQuery = FeeCharge::query()
            ->where('academic_year_id', $academicYear->id)
            ->where('kind', FeeChargeKind::LateFee)
            ->whereIn('enrollment_id', $candidateEnrollmentIds)
            ->whereIn('fee_installment_id', $overdueIds)
            ->select(['id', 'enrollment_id', 'fee_installment_id'])
            ->orderBy('id');

        if ($lock) {
            $existingLateQuery->lockForUpdate();
        }

        /** @var array<string, bool> $existingLateKeys */
        $existingLateKeys = [];

        foreach ($existingLateQuery->get() as $existingLate) {
            $existingLateKeys["{$existingLate->enrollment_id}|{$existingLate->fee_installment_id}"] = true;
        }

        $asOfStr = $asOfDate->toDateString();
        $timestamp = now()->format('Y-m-d H:i:s');

        /** @var list<array<string, int|string|null>> $rows */
        $rows = [];

        /** @var array<string, bool> $affectedEnrollmentIds */
        $affectedEnrollmentIds = [];

        /** @var array<string, bool> $plannedPairKeys */
        $plannedPairKeys = [];
        $totalAmount = 0;
        $skippedExisting = 0;

        foreach ($owingCharges as $owingCharge) {
            $installmentId = $owingCharge->fee_installment_id;

            if ($installmentId === null) {
                continue;
            }

            $key = "{$owingCharge->enrollment_id}|{$installmentId}";

            if (isset($plannedPairKeys[$key])) {
                continue;
            }

            $plannedPairKeys[$key] = true;

            if (isset($existingLateKeys[$key])) {
                $skippedExisting++;

                continue;
            }

            $existingLateKeys[$key] = true;

            /** @var FeeInstallment|null $inst */
            $inst = $installmentsById->get($installmentId);

            if (! $inst instanceof FeeInstallment) {
                continue;
            }

            $rows[] = [
                'id' => strtolower((string) Str::ulid()),
                'school_id' => $schoolId,
                'academic_year_id' => $academicYear->id,
                'enrollment_id' => $owingCharge->enrollment_id,
                'fee_head_id' => $lateFeeHead->id,
                'fee_installment_id' => $inst->id,
                'kind' => FeeChargeKind::LateFee->value,
                'amount_paise' => $inst->late_fee_paise,
                'concession_paise' => 0,
                'paid_paise' => 0,
                'due_date' => $asOfStr,
                'description' => mb_substr("Late fee ({$inst->name})", 0, 150),
                'cancelled_at' => null,
                'cancelled_by' => null,
                'cancel_reason' => null,
                'created_by' => $actorId,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];

            $affectedEnrollmentIds[$owingCharge->enrollment_id] = true;
            $totalAmount += $inst->late_fee_paise;
        }

        return [
            'rows' => $rows,
            'result' => new ApplyLateFeesResult(
                chargesCreated: count($rows),
                studentsAffected: count($affectedEnrollmentIds),
                totalAmountPaise: $totalAmount,
                skippedExistingCount: $skippedExisting,
            ),
        ];
    }
}
