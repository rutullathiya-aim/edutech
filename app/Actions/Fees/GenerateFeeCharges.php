<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Actions\Fees\Data\GenerateFeeChargesResult;
use App\Enums\FeeChargeKind;
use App\Enums\FeeHeadAppliesTo;
use App\Models\AcademicYear;
use App\Models\ConcessionType;
use App\Models\Enrollment;
use App\Models\EnrollmentOptionalHead;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeStructureLine;
use App\Models\Grade;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GenerateFeeCharges
{
    use AuthorizesLockedFeeActions;

    /**
     * Calculate how many charges and totals would be created without writing to the database.
     */
    public function preview(User $actor, AcademicYear $academicYear, ?Grade $grade = null): GenerateFeeChargesResult
    {
        $school = CurrentSchool::getOrFail();

        $this->assertTenantParents($school->id, $academicYear, $grade);
        Gate::forUser($actor)->authorize('create', FeeCharge::class);

        if ($academicYear->isClosed()) {
            throw ValidationException::withMessages([
                'academic_year_id' => __('Cannot generate fee charges for a closed academic year.'),
            ]);
        }

        $planned = $this->planPendingCharges($school->id, $academicYear, $grade, $actor->id, lock: false);

        return $planned['result'];
    }

    /**
     * Generate missing student structure fee charges idempotently inside a year-first locked transaction.
     */
    public function handle(User $actor, AcademicYear $academicYear, ?Grade $grade = null): GenerateFeeChargesResult
    {
        $school = CurrentSchool::getOrFail();

        $this->assertTenantParents($school->id, $academicYear, $grade);
        Gate::forUser($actor)->authorize('create', FeeCharge::class);

        return DB::transaction(function () use ($actor, $school, $academicYear, $grade): GenerateFeeChargesResult {
            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($academicYear->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedGrade = $grade instanceof Grade
                ? Grade::query()->where('school_id', $school->id)->whereKey($grade->id)->lockForUpdate()->firstOrFail()
                : null;

            $this->authorizeLockedActor($actor, $school->id, 'create', FeeCharge::class);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot generate fee charges for a closed academic year.'),
                ]);
            }

            $planned = $this->planPendingCharges($school->id, $lockedYear, $lockedGrade, $actor->id, lock: true);

            /** @var list<array<string, int|string|null>> $rows */
            $rows = $planned['rows'];
            $result = $planned['result'];

            if ($rows === []) {
                return $result;
            }

            foreach (array_chunk($rows, 50) as $chunk) {
                DB::table('fee_charges')->insert($chunk);
            }

            activity('fee_charge')
                ->causedBy($actor)
                ->performedOn($lockedYear)
                ->event('fee_charges_generated')
                ->withProperties([
                    'academic_year_id' => $lockedYear->id,
                    'academic_year_name' => $lockedYear->name,
                    'grade_id' => $lockedGrade?->id,
                    'grade_name' => $lockedGrade?->name,
                    'charges_created' => $result->chargesCreated,
                    'students_affected' => $result->studentsAffected,
                    'gross_amount_paise' => $result->grossAmountPaise,
                    'concession_amount_paise' => $result->concessionAmountPaise,
                    'net_amount_paise' => $result->netAmountPaise,
                ])
                ->log(sprintf(
                    '%d %s, %s, for %d %s',
                    $result->chargesCreated,
                    $result->chargesCreated === 1 ? 'charge' : 'charges',
                    Money::format($result->netAmountPaise),
                    $result->studentsAffected,
                    $result->studentsAffected === 1 ? 'student' : 'students',
                ));

            return $result;
        });
    }

    /**
     * Validate that the academic year and optional grade belong to the active school.
     */
    private function assertTenantParents(string $schoolId, AcademicYear $academicYear, ?Grade $grade): void
    {
        if ($academicYear->school_id !== $schoolId) {
            throw (new ModelNotFoundException)->setModel(AcademicYear::class, [$academicYear->id]);
        }

        if ($grade instanceof Grade && $grade->school_id !== $schoolId) {
            throw (new ModelNotFoundException)->setModel(Grade::class, [$grade->id]);
        }
    }

    /**
     * Compute pending batch insert rows and aggregate summary metrics for preview or execution.
     *
     * @return array{rows: list<array<string, int|string|null>>, result: GenerateFeeChargesResult}
     */
    private function planPendingCharges(
        string $schoolId,
        AcademicYear $academicYear,
        ?Grade $grade,
        string $actorId,
        bool $lock,
    ): array {
        $installmentsQuery = FeeInstallment::query()
            ->where('academic_year_id', $academicYear->id)
            ->ordered();

        if ($lock) {
            $installmentsQuery->lockForUpdate();
        }

        /** @var Collection<int, FeeInstallment> $installments */
        $installments = $installmentsQuery->get();

        $structureQuery = FeeStructureLine::query()
            ->where('academic_year_id', $academicYear->id)
            ->when($grade instanceof Grade, static function ($query) use ($grade): void {
                $query->where('grade_id', $grade->id);
            })
            ->with('feeHead');

        if ($lock) {
            $structureQuery->lockForUpdate();
        }

        /** @var Collection<int, FeeStructureLine> $structureLines */
        $structureLines = $structureQuery->get();

        /** @var array<string, array<string, array<string, FeeStructureLine>>> $linesByGradeInstHead */
        $linesByGradeInstHead = [];

        /** @var array<string, array<string, bool>> $headsConfiguredInGrade */
        $headsConfiguredInGrade = [];

        foreach ($structureLines as $line) {
            $linesByGradeInstHead[$line->grade_id][$line->fee_installment_id][$line->fee_head_id] = $line;
            $headsConfiguredInGrade[$line->grade_id][$line->fee_head_id] = true;
        }

        $enrollmentsQuery = Enrollment::query()
            ->where('academic_year_id', $academicYear->id)
            ->when($grade instanceof Grade, static function ($query) use ($grade): void {
                $query->whereHas('section', static function ($sectionQuery) use ($grade): void {
                    $sectionQuery->where('grade_id', $grade->id);
                });
            })
            ->with([
                'student',
                'section',
                'concessions.concessionType',
                'optionalHeads.feeHead',
            ]);

        if ($lock) {
            $enrollmentsQuery->lockForUpdate();
        }

        /** @var Collection<int, Enrollment> $enrollments */
        $enrollments = $enrollmentsQuery->get();

        $existingKeysQuery = FeeCharge::query()
            ->where('academic_year_id', $academicYear->id)
            ->where('kind', FeeChargeKind::Structure)
            ->select(['enrollment_id', 'fee_head_id', 'fee_installment_id']);

        if ($lock) {
            $existingKeysQuery->lockForUpdate();
        }

        /** @var array<string, bool> $existingKeys */
        $existingKeys = [];

        foreach ($existingKeysQuery->get() as $existingCharge) {
            if ($existingCharge->fee_installment_id === null) {
                continue;
            }

            $existingKeys["{$existingCharge->enrollment_id}|{$existingCharge->fee_head_id}|{$existingCharge->fee_installment_id}"] = true;
        }

        if ($installments->isEmpty() || $enrollments->isEmpty()) {
            return [
                'rows' => [],
                'result' => new GenerateFeeChargesResult(
                    chargesCreated: 0,
                    studentsAffected: 0,
                    grossAmountPaise: 0,
                    concessionAmountPaise: 0,
                    netAmountPaise: 0,
                ),
            ];
        }

        /** @var array<string, CarbonImmutable> $periodEndsByInstallment */
        $periodEndsByInstallment = [];

        foreach ($installments as $installment) {
            $periodEndsByInstallment[$installment->id] = $installment->periodEndDate($installments, $academicYear);
        }

        $yearStart = $academicYear->starts_on->startOfDay();
        $yearEnd = $academicYear->ends_on->startOfDay();
        $timestamp = now()->format('Y-m-d H:i:s');

        /** @var list<array<string, int|string|null>> $rows */
        $rows = [];

        /** @var array<string, bool> $affectedEnrollmentIds */
        $affectedEnrollmentIds = [];
        $grossTotal = 0;
        $concessionTotal = 0;
        $netTotal = 0;

        foreach ($enrollments as $enrollment) {
            $gradeId = $enrollment->section->grade_id;
            $enrolledOn = $enrollment->enrolled_on->startOfDay();
            $leftOn = $enrollment->left_on?->startOfDay();
            $admissionDate = $enrollment->student->admission_date->startOfDay();
            $isNewAdmission = $admissionDate->betweenIncluded($yearStart, $yearEnd);

            /** @var list<ConcessionType> $studentConcessions */
            $studentConcessions = [];

            foreach ($enrollment->concessions as $assignment) {
                $studentConcessions[] = $assignment->concessionType;
            }

            /** @var array<string, EnrollmentOptionalHead> $optionalByHeadId */
            $optionalByHeadId = [];

            foreach ($enrollment->optionalHeads as $optionalAssignment) {
                $optionalByHeadId[$optionalAssignment->fee_head_id] = $optionalAssignment;
            }

            foreach ($installments as $installment) {
                $periodEnd = $periodEndsByInstallment[$installment->id];

                if (! $periodEnd->greaterThan($enrolledOn)) {
                    continue;
                }

                $installmentDueDate = $installment->due_date->startOfDay();

                if ($leftOn instanceof CarbonImmutable && $installmentDueDate->greaterThan($leftOn)) {
                    continue;
                }

                $gradeInstLines = $linesByGradeInstHead[$gradeId][$installment->id] ?? [];

                /** @var array<string, array{head: FeeHead, amount_paise: int}> $candidateCharges */
                $candidateCharges = [];

                foreach ($gradeInstLines as $headId => $line) {
                    $head = $line->feeHead;

                    if ($line->amount_paise <= 0) {
                        continue;
                    }

                    if ($head->applies_to === FeeHeadAppliesTo::NewAdmissions && ! $isNewAdmission) {
                        continue;
                    }

                    $amountPaise = $line->amount_paise;

                    if ($head->is_optional) {
                        $optionalAssignment = $optionalByHeadId[$headId] ?? null;

                        if (! $optionalAssignment instanceof EnrollmentOptionalHead) {
                            continue;
                        }

                        if ($optionalAssignment->amount_paise !== null) {
                            $amountPaise = $optionalAssignment->amount_paise;
                        }
                    }

                    if ($amountPaise > 0) {
                        $candidateCharges[$headId] = [
                            'head' => $head,
                            'amount_paise' => $amountPaise,
                        ];
                    }
                }

                // Optional heads assigned with a direct override also apply when no grade structure row exists at all for that head.
                foreach ($optionalByHeadId as $headId => $optionalAssignment) {
                    if (isset($candidateCharges[$headId]) || isset($headsConfiguredInGrade[$gradeId][$headId])) {
                        continue;
                    }

                    $head = $optionalAssignment->feeHead;

                    if (! $head->is_optional || $optionalAssignment->amount_paise === null || $optionalAssignment->amount_paise <= 0) {
                        continue;
                    }

                    if ($head->applies_to === FeeHeadAppliesTo::NewAdmissions && ! $isNewAdmission) {
                        continue;
                    }

                    $candidateCharges[$headId] = [
                        'head' => $head,
                        'amount_paise' => $optionalAssignment->amount_paise,
                    ];
                }

                foreach ($candidateCharges as $headId => $candidate) {
                    $key = "{$enrollment->id}|{$headId}|{$installment->id}";

                    if (isset($existingKeys[$key])) {
                        continue;
                    }

                    $existingKeys[$key] = true;

                    $amountPaise = $candidate['amount_paise'];
                    $concessionPaise = ConcessionType::totalDiscountForCharge($studentConcessions, $amountPaise, $headId);
                    $netPaise = $amountPaise - $concessionPaise;

                    $rows[] = [
                        'id' => strtolower((string) Str::ulid()),
                        'school_id' => $schoolId,
                        'academic_year_id' => $academicYear->id,
                        'enrollment_id' => $enrollment->id,
                        'fee_head_id' => $headId,
                        'fee_installment_id' => $installment->id,
                        'kind' => FeeChargeKind::Structure->value,
                        'amount_paise' => $amountPaise,
                        'concession_paise' => $concessionPaise,
                        'paid_paise' => 0,
                        'due_date' => $installmentDueDate->toDateString(),
                        'description' => null,
                        'cancelled_at' => null,
                        'cancelled_by' => null,
                        'cancel_reason' => null,
                        'created_by' => $actorId,
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ];

                    $affectedEnrollmentIds[$enrollment->id] = true;
                    $grossTotal += $amountPaise;
                    $concessionTotal += $concessionPaise;
                    $netTotal += $netPaise;
                }
            }
        }

        return [
            'rows' => $rows,
            'result' => new GenerateFeeChargesResult(
                chargesCreated: count($rows),
                studentsAffected: count($affectedEnrollmentIds),
                grossAmountPaise: $grossTotal,
                concessionAmountPaise: $concessionTotal,
                netAmountPaise: $netTotal,
            ),
        ];
    }
}
