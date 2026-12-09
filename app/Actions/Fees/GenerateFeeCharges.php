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
use App\Models\SchoolClass;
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
     * Calculate pending creates, updates, reinstatements, cancellations, and skipped paid charges without writing.
     */
    public function preview(
        User $actor,
        AcademicYear $academicYear,
        ?SchoolClass $schoolClass = null,
        ?Enrollment $enrollment = null,
    ): GenerateFeeChargesResult {
        $school = CurrentSchool::getOrFail();

        $this->assertTenantParents($school->id, $academicYear, $schoolClass, $enrollment);
        Gate::forUser($actor)->authorize('create', FeeCharge::class);

        if ($academicYear->isClosed()) {
            throw ValidationException::withMessages([
                'academic_year_id' => __('Cannot sync fee charges for a closed academic year.'),
            ]);
        }

        $planned = $this->planSync($school->id, $academicYear, $schoolClass, $enrollment, $actor->id, lock: false);

        return $planned['result'];
    }

    /**
     * Sync student structure fee charges for an academic year (optionally scoped to one class or enrollment).
     */
    public function handle(
        User $actor,
        AcademicYear $academicYear,
        ?SchoolClass $schoolClass = null,
        ?Enrollment $enrollment = null,
    ): GenerateFeeChargesResult {
        $school = CurrentSchool::getOrFail();

        $this->assertTenantParents($school->id, $academicYear, $schoolClass, $enrollment);
        Gate::forUser($actor)->authorize('create', FeeCharge::class);

        return DB::transaction(function () use ($actor, $school, $academicYear, $schoolClass, $enrollment): GenerateFeeChargesResult {
            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($academicYear->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedClass = $schoolClass instanceof SchoolClass
                ? SchoolClass::query()->where('school_id', $school->id)->whereKey($schoolClass->id)->lockForUpdate()->firstOrFail()
                : null;

            $lockedEnrollment = $enrollment instanceof Enrollment
                ? Enrollment::query()
                    ->where('academic_year_id', $lockedYear->id)
                    ->whereKey($enrollment->id)
                    ->with('section')
                    ->lockForUpdate()
                    ->firstOrFail()
                : null;

            if ($lockedEnrollment instanceof Enrollment && $lockedClass instanceof SchoolClass && $lockedEnrollment->section->class_id !== $lockedClass->id) {
                throw ValidationException::withMessages([
                    'enrollment_id' => __('Selected enrollment does not belong to the chosen class.'),
                ]);
            }

            $this->authorizeLockedActor($actor, $school->id, 'create', FeeCharge::class);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot sync fee charges for a closed academic year.'),
                ]);
            }

            $plan = $this->planSync($school->id, $lockedYear, $lockedClass, $lockedEnrollment, $actor->id, lock: true);

            /** @var list<array<string, int|string|null>> $insertRows */
            $insertRows = $plan['insertRows'];

            /** @var list<array{charge: FeeCharge, amount_paise: int, concession_paise: int, due_date: CarbonImmutable}> $updates */
            $updates = $plan['updates'];

            /** @var list<array{charge: FeeCharge, amount_paise: int, concession_paise: int, due_date: CarbonImmutable}> $reinstates */
            $reinstates = $plan['reinstates'];

            /** @var list<FeeCharge> $cancels */
            $cancels = $plan['cancels'];

            $result = $plan['result'];

            if (! $result->hasChanges()) {
                return $result;
            }

            foreach (array_chunk($insertRows, 50) as $chunk) {
                DB::table('fee_charges')->insert($chunk);
            }

            foreach ($updates as $item) {
                $charge = $item['charge'];
                $charge->amount_paise = $item['amount_paise'];
                $charge->concession_paise = $item['concession_paise'];
                $charge->due_date = $item['due_date'];
                $charge->save();
            }

            foreach ($reinstates as $item) {
                $charge = $item['charge'];
                $charge->cancelled_at = null;
                $charge->cancelled_by = null;
                $charge->cancel_reason = null;
                $charge->amount_paise = $item['amount_paise'];
                $charge->concession_paise = $item['concession_paise'];
                $charge->due_date = $item['due_date'];
                $charge->save();
            }

            $cancelledAt = now();

            foreach ($cancels as $charge) {
                $charge->cancelled_at = $cancelledAt;
                $charge->cancelled_by = $actor->id;
                $charge->cancel_reason = 'Fee structure changed';
                $charge->save();
            }

            activity('fee_charge')
                ->causedBy($actor)
                ->performedOn($lockedEnrollment ?? $lockedYear)
                ->event('fee_charges_synced')
                ->withProperties([
                    'academic_year_id' => $lockedYear->id,
                    'academic_year_name' => $lockedYear->name,
                    'class_id' => $lockedClass?->id,
                    'class_name' => $lockedClass?->name,
                    'enrollment_id' => $lockedEnrollment?->id,
                    'charges_created' => $result->chargesCreated,
                    'charges_updated' => $result->chargesUpdated,
                    'charges_reinstated' => $result->chargesReinstated,
                    'charges_cancelled' => $result->chargesCancelled,
                    'charges_skipped_paid' => $result->chargesSkippedPaid,
                    'students_affected' => $result->studentsAffected,
                    'gross_amount_paise' => $result->grossAmountPaise,
                    'concession_amount_paise' => $result->concessionAmountPaise,
                    'net_amount_paise' => $result->netAmountPaise,
                ])
                ->log(sprintf(
                    '%d created, %d updated, %d reinstated, %d cancelled, %d skipped (paid), %s, for %d %s',
                    $result->chargesCreated,
                    $result->chargesUpdated,
                    $result->chargesReinstated,
                    $result->chargesCancelled,
                    $result->chargesSkippedPaid,
                    Money::format($result->netAmountPaise),
                    $result->studentsAffected,
                    $result->studentsAffected === 1 ? 'student' : 'students',
                ));

            return $result;
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Validate that parent records belong to the active school and target year.
     */
    private function assertTenantParents(
        string $schoolId,
        AcademicYear $academicYear,
        ?SchoolClass $schoolClass,
        ?Enrollment $enrollment,
    ): void {
        if ($academicYear->school_id !== $schoolId) {
            throw (new ModelNotFoundException)->setModel(AcademicYear::class, [$academicYear->id]);
        }

        if ($schoolClass instanceof SchoolClass && $schoolClass->school_id !== $schoolId) {
            throw (new ModelNotFoundException)->setModel(SchoolClass::class, [$schoolClass->id]);
        }

        if ($enrollment instanceof Enrollment) {
            if ($enrollment->school_id !== $schoolId) {
                throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
            }

            if ($enrollment->academic_year_id !== $academicYear->id) {
                throw ValidationException::withMessages([
                    'enrollment_id' => __('Selected enrollment does not belong to this academic year.'),
                ]);
            }
        }
    }

    /**
     * Compute pending creates, updates, reinstatements, cancellations, and skipped paid charges for preview or sync.
     *
     * @return array{
     *     insertRows: list<array<string, int|string|null>>,
     *     updates: list<array{charge: FeeCharge, amount_paise: int, concession_paise: int, due_date: CarbonImmutable}>,
     *     reinstates: list<array{charge: FeeCharge, amount_paise: int, concession_paise: int, due_date: CarbonImmutable}>,
     *     cancels: list<FeeCharge>,
     *     result: GenerateFeeChargesResult,
     * }
     */
    private function planSync(
        string $schoolId,
        AcademicYear $academicYear,
        ?SchoolClass $schoolClass,
        ?Enrollment $enrollmentFilter,
        string $actorId,
        bool $lock,
    ): array {
        $enrollmentsQuery = Enrollment::query()
            ->where('academic_year_id', $academicYear->id)
            ->when($enrollmentFilter instanceof Enrollment, static function ($query) use ($enrollmentFilter): void {
                $query->whereKey($enrollmentFilter->id);
            })
            ->when($schoolClass instanceof SchoolClass, static function ($query) use ($schoolClass): void {
                $query->whereHas('section', static function ($sectionQuery) use ($schoolClass): void {
                    $sectionQuery->where('class_id', $schoolClass->id);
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

        if ($enrollments->isEmpty()) {
            return [
                'insertRows' => [],
                'updates' => [],
                'reinstates' => [],
                'cancels' => [],
                'result' => new GenerateFeeChargesResult(
                    chargesCreated: 0,
                    chargesUpdated: 0,
                    chargesReinstated: 0,
                    chargesCancelled: 0,
                    chargesSkippedPaid: 0,
                    studentsAffected: 0,
                    grossAmountPaise: 0,
                    concessionAmountPaise: 0,
                    netAmountPaise: 0,
                ),
            ];
        }

        $enrollmentIds = $enrollments->pluck('id')->all();
        $targetClassIds = $enrollments
            ->map(static fn (Enrollment $row): string => $row->section->class_id)
            ->unique()
            ->values()
            ->all();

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
            ->whereIn('class_id', $targetClassIds)
            ->with('feeHead');

        if ($lock) {
            $structureQuery->lockForUpdate();
        }

        /** @var Collection<int, FeeStructureLine> $structureLines */
        $structureLines = $structureQuery->get();

        /** @var array<string, array<string, array<string, FeeStructureLine>>> $linesByClassInstHead */
        $linesByClassInstHead = [];

        /** @var array<string, array<string, bool>> $headsConfiguredInClass */
        $headsConfiguredInClass = [];

        foreach ($structureLines as $line) {
            $linesByClassInstHead[$line->class_id][$line->fee_installment_id][$line->fee_head_id] = $line;
            $headsConfiguredInClass[$line->class_id][$line->fee_head_id] = true;
        }

        $existingChargesQuery = FeeCharge::query()
            ->where('academic_year_id', $academicYear->id)
            ->where('kind', FeeChargeKind::Structure)
            ->when(
                $schoolClass instanceof SchoolClass || $enrollmentFilter instanceof Enrollment,
                static function ($query) use ($enrollmentIds): void {
                    $query->whereIn('enrollment_id', $enrollmentIds);
                },
            )
            ->with(['feeHead:id,school_id,name', 'installment:id,school_id,name']);

        if ($lock) {
            $existingChargesQuery->lockForUpdate();
        }

        /** @var Collection<int, FeeCharge> $existingCharges */
        $existingCharges = $existingChargesQuery->get();

        /** @var array<string, FeeCharge> $existingByKey */
        $existingByKey = [];

        foreach ($existingCharges as $existingCharge) {
            if ($existingCharge->fee_installment_id === null) {
                continue;
            }

            $existingByKey["{$existingCharge->enrollment_id}|{$existingCharge->fee_head_id}|{$existingCharge->fee_installment_id}"] = $existingCharge;
        }

        /** @var array<string, CarbonImmutable> $periodEndsByInstallment */
        $periodEndsByInstallment = [];

        foreach ($installments as $installment) {
            $periodEndsByInstallment[$installment->id] = $installment->periodEndDate($installments, $academicYear);
        }

        $yearStart = $academicYear->starts_on->startOfDay();
        $yearEnd = $academicYear->ends_on->startOfDay();

        /** @var array<string, array{
         *     enrollment_id: string,
         *     fee_head_id: string,
         *     fee_installment_id: string,
         *     amount_paise: int,
         *     concession_paise: int,
         *     due_date: CarbonImmutable,
         *     fee_head_name: string,
         *     installment_name: string,
         * }> $plannedByKey
         */
        $plannedByKey = [];

        foreach ($enrollments as $enrollment) {
            $classId = $enrollment->section->class_id;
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

                $classInstLines = $linesByClassInstHead[$classId][$installment->id] ?? [];

                /** @var array<string, array{head: FeeHead, amount_paise: int}> $candidateCharges */
                $candidateCharges = [];

                foreach ($classInstLines as $headId => $line) {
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

                // Optional heads assigned with a direct override also apply when no class structure row exists at all for that head.
                foreach ($optionalByHeadId as $headId => $optionalAssignment) {
                    if (isset($candidateCharges[$headId]) || isset($headsConfiguredInClass[$classId][$headId])) {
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
                    $amountPaise = $candidate['amount_paise'];
                    $concessionPaise = ConcessionType::totalDiscountForCharge($studentConcessions, $amountPaise, $headId);

                    $plannedByKey[$key] = [
                        'enrollment_id' => $enrollment->id,
                        'fee_head_id' => $headId,
                        'fee_installment_id' => $installment->id,
                        'amount_paise' => $amountPaise,
                        'concession_paise' => $concessionPaise,
                        'due_date' => $installmentDueDate,
                        'fee_head_name' => $candidate['head']->name,
                        'installment_name' => $installment->name,
                    ];
                }
            }
        }

        $timestamp = now()->format('Y-m-d H:i:s');

        /** @var list<array<string, int|string|null>> $insertRows */
        $insertRows = [];

        /** @var list<array{charge: FeeCharge, amount_paise: int, concession_paise: int, due_date: CarbonImmutable}> $updates */
        $updates = [];

        /** @var list<array{charge: FeeCharge, amount_paise: int, concession_paise: int, due_date: CarbonImmutable}> $reinstates */
        $reinstates = [];

        /** @var list<FeeCharge> $cancels */
        $cancels = [];

        /** @var list<array{
         *     fee_charge_id: string,
         *     enrollment_id: string,
         *     fee_head_name: string,
         *     installment_name: string|null,
         *     amount_paise: int,
         *     paid_paise: int,
         *     current_concession_paise: int,
         *     planned_amount_paise: int|null,
         *     planned_concession_paise: int|null,
         * }> $skippedPaidCharges
         */
        $skippedPaidCharges = [];

        /** @var array<string, bool> $affectedEnrollmentIds */
        $affectedEnrollmentIds = [];
        $grossTotal = 0;
        $concessionTotal = 0;
        $netTotal = 0;

        foreach ($plannedByKey as $key => $planned) {
            $existing = $existingByKey[$key] ?? null;

            if (! $existing instanceof FeeCharge) {
                $insertRows[] = [
                    'id' => strtolower((string) Str::ulid()),
                    'school_id' => $schoolId,
                    'academic_year_id' => $academicYear->id,
                    'enrollment_id' => $planned['enrollment_id'],
                    'fee_head_id' => $planned['fee_head_id'],
                    'fee_installment_id' => $planned['fee_installment_id'],
                    'kind' => FeeChargeKind::Structure->value,
                    'amount_paise' => $planned['amount_paise'],
                    'concession_paise' => $planned['concession_paise'],
                    'paid_paise' => 0,
                    'due_date' => $planned['due_date']->toDateString(),
                    'description' => null,
                    'cancelled_at' => null,
                    'cancelled_by' => null,
                    'cancel_reason' => null,
                    'created_by' => $actorId,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];

                $affectedEnrollmentIds[$planned['enrollment_id']] = true;
                $grossTotal += $planned['amount_paise'];
                $concessionTotal += $planned['concession_paise'];
                $netTotal += $planned['amount_paise'] - $planned['concession_paise'];

                continue;
            }

            if ($existing->paid_paise > 0) {
                if (
                    $existing->isCancelled()
                    || $existing->amount_paise !== $planned['amount_paise']
                    || $existing->concession_paise !== $planned['concession_paise']
                ) {
                    $skippedPaidCharges[] = [
                        'fee_charge_id' => $existing->id,
                        'enrollment_id' => $existing->enrollment_id,
                        'fee_head_name' => $planned['fee_head_name'],
                        'installment_name' => $planned['installment_name'],
                        'amount_paise' => $existing->amount_paise,
                        'paid_paise' => $existing->paid_paise,
                        'current_concession_paise' => $existing->concession_paise,
                        'planned_amount_paise' => $planned['amount_paise'],
                        'planned_concession_paise' => $planned['concession_paise'],
                    ];
                }

                continue;
            }

            if ($existing->isCancelled()) {
                $reinstates[] = [
                    'charge' => $existing,
                    'amount_paise' => $planned['amount_paise'],
                    'concession_paise' => $planned['concession_paise'],
                    'due_date' => $planned['due_date'],
                ];

                $affectedEnrollmentIds[$planned['enrollment_id']] = true;
                $grossTotal += $planned['amount_paise'];
                $concessionTotal += $planned['concession_paise'];
                $netTotal += $planned['amount_paise'] - $planned['concession_paise'];

                continue;
            }

            if (
                $existing->amount_paise !== $planned['amount_paise']
                || $existing->concession_paise !== $planned['concession_paise']
                || $existing->due_date->toDateString() !== $planned['due_date']->toDateString()
            ) {
                $updates[] = [
                    'charge' => $existing,
                    'amount_paise' => $planned['amount_paise'],
                    'concession_paise' => $planned['concession_paise'],
                    'due_date' => $planned['due_date'],
                ];

                $affectedEnrollmentIds[$planned['enrollment_id']] = true;
                $grossTotal += $planned['amount_paise'];
                $concessionTotal += $planned['concession_paise'];
                $netTotal += $planned['amount_paise'] - $planned['concession_paise'];
            }
        }

        foreach ($existingByKey as $key => $existing) {
            if (isset($plannedByKey[$key]) || $existing->isCancelled()) {
                continue;
            }

            if ($existing->paid_paise > 0) {
                $skippedPaidCharges[] = [
                    'fee_charge_id' => $existing->id,
                    'enrollment_id' => $existing->enrollment_id,
                    'fee_head_name' => $existing->feeHead->name,
                    'installment_name' => $existing->installment?->name,
                    'amount_paise' => $existing->amount_paise,
                    'paid_paise' => $existing->paid_paise,
                    'current_concession_paise' => $existing->concession_paise,
                    'planned_amount_paise' => null,
                    'planned_concession_paise' => null,
                ];

                continue;
            }

            $cancels[] = $existing;
            $affectedEnrollmentIds[$existing->enrollment_id] = true;
        }

        return [
            'insertRows' => $insertRows,
            'updates' => $updates,
            'reinstates' => $reinstates,
            'cancels' => $cancels,
            'result' => new GenerateFeeChargesResult(
                chargesCreated: count($insertRows),
                chargesUpdated: count($updates),
                chargesReinstated: count($reinstates),
                chargesCancelled: count($cancels),
                chargesSkippedPaid: count($skippedPaidCharges),
                studentsAffected: count($affectedEnrollmentIds),
                grossAmountPaise: $grossTotal,
                concessionAmountPaise: $concessionTotal,
                netAmountPaise: $netTotal,
                skippedPaidCharges: $skippedPaidCharges,
            ),
        ];
    }
}
