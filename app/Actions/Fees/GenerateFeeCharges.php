<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Actions\Fees\Data\GenerateFeeChargesResult;
use App\Enums\FeeChargeKind;
use App\Enums\FeeHeadAppliesTo;
use App\Enums\LeavingReason;
use App\Models\AcademicYear;
use App\Models\ConcessionType;
use App\Models\Enrollment;
use App\Models\EnrollmentConcession;
use App\Models\EnrollmentOptionalHead;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeStructureLine;
use App\Models\SchoolClass;
use App\Models\Section;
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

        return $this->runSync($actor, $academicYear, $schoolClass, $enrollment, authorize: true);
    }

    /**
     * Bring one enrollment's structure charges in line with the fee structure after a student change.
     *
     * Admission, re-admission, a class change, leaving and withdrawal all change what a student owes.
     * The caller has already authorized that student change, and this only applies the school's own
     * fee structure, so the fee permission is not checked here. Nothing happens, and null is returned,
     * when the year is closed or has no fee structure for the student's class.
     */
    public function syncEnrollment(User $actor, Enrollment $enrollment): ?GenerateFeeChargesResult
    {
        $school = CurrentSchool::getOrFail();

        $academicYear = AcademicYear::query()
            ->where('school_id', $school->id)
            ->whereKey($enrollment->academic_year_id)
            ->firstOrFail();

        $this->assertTenantParents($school->id, $academicYear, null, $enrollment);

        if ($academicYear->isClosed() || ! $this->hasStructureFor($academicYear, $enrollment)) {
            return null;
        }

        return $this->runSync($actor, $academicYear, null, $enrollment, authorize: false);
    }

    /**
     * Bill a batch of enrollments, such as an import, from the fee structure in one transaction.
     *
     * Like syncEnrollment(), this applies the school's own fee structure after a student change the caller
     * has already authorized, so the fee permission is not checked. Nothing happens, and null is returned,
     * when there are no enrollments, the year is closed, or the year has no fee structure at all.
     *
     * @param  list<string>  $enrollmentIds
     */
    public function syncEnrollments(User $actor, AcademicYear $academicYear, array $enrollmentIds): ?GenerateFeeChargesResult
    {
        $school = CurrentSchool::getOrFail();

        $this->assertTenantParents($school->id, $academicYear, null, null);

        if ($enrollmentIds === [] || $academicYear->isClosed()) {
            return null;
        }

        $hasStructure = FeeStructureLine::query()
            ->where('academic_year_id', $academicYear->id)
            ->exists();

        if (! $hasStructure) {
            return null;
        }

        return $this->runSync($actor, $academicYear, null, null, authorize: false, enrollmentIds: array_values(array_unique($enrollmentIds)));
    }

    /**
     * Determine whether the enrollment's class has any fee structure lines in the academic year.
     */
    public function hasStructureFor(AcademicYear $academicYear, Enrollment $enrollment): bool
    {
        $classId = Section::query()
            ->where('academic_year_id', $academicYear->id)
            ->whereKey($enrollment->section_id)
            ->value('class_id');

        if (! is_string($classId)) {
            return false;
        }

        return FeeStructureLine::query()
            ->where('academic_year_id', $academicYear->id)
            ->where('class_id', $classId)
            ->exists();
    }

    /**
     * Run the locked sync transaction, re-checking the fee permission against the locked rows when asked to.
     *
     * @param  list<string>|null  $enrollmentIds  Limits the sync to these enrollments when given.
     */
    private function runSync(
        User $actor,
        AcademicYear $academicYear,
        ?SchoolClass $schoolClass,
        ?Enrollment $enrollment,
        bool $authorize,
        ?array $enrollmentIds = null,
    ): GenerateFeeChargesResult {
        $school = CurrentSchool::getOrFail();

        return DB::transaction(function () use ($actor, $school, $academicYear, $schoolClass, $enrollment, $authorize, $enrollmentIds): GenerateFeeChargesResult {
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

            if ($authorize) {
                $this->authorizeLockedActor($actor, $school->id, 'create', FeeCharge::class);
            }

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot sync fee charges for a closed academic year.'),
                ]);
            }

            $plan = $this->planSync($school->id, $lockedYear, $lockedClass, $lockedEnrollment, $actor->id, lock: true, enrollmentIdFilter: $enrollmentIds);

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
     * @param  list<string>|null  $enrollmentIdFilter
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
        ?array $enrollmentIdFilter = null,
    ): array {
        $enrollmentsQuery = Enrollment::query()
            ->where('academic_year_id', $academicYear->id)
            ->when($enrollmentFilter instanceof Enrollment, static function ($query) use ($enrollmentFilter): void {
                $query->whereKey($enrollmentFilter->id);
            })
            ->when($enrollmentIdFilter !== null, static function ($query) use ($enrollmentIdFilter): void {
                $query->whereKey($enrollmentIdFilter);
            })
            ->when($schoolClass instanceof SchoolClass, static function ($query) use ($schoolClass): void {
                $query->whereHas('section', static function ($sectionQuery) use ($schoolClass): void {
                    $sectionQuery->where('class_id', $schoolClass->id);
                });
            })
            ->with([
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
                $schoolClass instanceof SchoolClass || $enrollmentFilter instanceof Enrollment || $enrollmentIdFilter !== null,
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
            // A withdrawn admission owes nothing more: its unpaid charges are cancelled and paid ones are left for a refund.
            if ($enrollment->leaving_reason === LeavingReason::AdmissionWithdrawn) {
                continue;
            }

            $classId = $enrollment->section->class_id;
            $enrolledOn = $enrollment->enrolled_on->startOfDay();
            $leftOn = $enrollment->left_on?->startOfDay();
            $isNewAdmission = $enrollment->is_new_admission;

            $studentConcessions = $enrollment->concessions->map(
                static fn (EnrollmentConcession $assignment): ConcessionType => $assignment->concessionType,
            );

            /** @var array<string, EnrollmentOptionalHead> $optionalByHeadId */
            $optionalByHeadId = [];

            foreach ($enrollment->optionalHeads as $optionalAssignment) {
                $optionalByHeadId[$optionalAssignment->fee_head_id] = $optionalAssignment;
            }

            /** @var array<string, array{head: FeeHead, amount_paise: int}> $carriedOneTimeCharges */
            $carriedOneTimeCharges = [];

            foreach ($installments as $installment) {
                $candidateCharges = $this->candidateCharges(
                    $linesByClassInstHead[$classId][$installment->id] ?? [],
                    $optionalByHeadId,
                    $headsConfiguredInClass[$classId] ?? [],
                    $isNewAdmission,
                );

                // The student joined after this instalment's period ended. Its regular heads are not owed,
                // but one-time heads such as the admission fee move to the student's first instalment.
                if (! $periodEndsByInstallment[$installment->id]->greaterThan($enrolledOn)) {
                    foreach ($candidateCharges as $headId => $candidate) {
                        if ($candidate['head']->applies_to !== FeeHeadAppliesTo::NewAdmissions) {
                            continue;
                        }

                        $carriedOneTimeCharges[$headId] = [
                            'head' => $candidate['head'],
                            'amount_paise' => ($carriedOneTimeCharges[$headId]['amount_paise'] ?? 0) + $candidate['amount_paise'],
                        ];
                    }

                    continue;
                }

                $installmentDueDate = $installment->due_date->startOfDay();

                if ($leftOn instanceof CarbonImmutable && $installmentDueDate->greaterThan($leftOn)) {
                    continue;
                }

                foreach ($carriedOneTimeCharges as $headId => $carried) {
                    $candidateCharges[$headId] = [
                        'head' => $carried['head'],
                        'amount_paise' => ($candidateCharges[$headId]['amount_paise'] ?? 0) + $carried['amount_paise'],
                    ];
                }

                $carriedOneTimeCharges = [];

                // A student who joins after an instalment's due date owes it from the day they joined, not before.
                $chargeDueDate = $installmentDueDate->lessThan($enrolledOn) ? $enrolledOn : $installmentDueDate;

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
                        'due_date' => $chargeDueDate,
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

    /**
     * Work out which heads one instalment bills a student, and for how much, before concessions.
     *
     * @param  array<string, FeeStructureLine>  $classInstallmentLines  The class's structure lines for the instalment, keyed by head ID.
     * @param  array<string, EnrollmentOptionalHead>  $optionalByHeadId  The student's optional head opt-ins, keyed by head ID.
     * @param  array<string, bool>  $headsConfiguredInClass  Heads that have any structure line for the class this year.
     * @return array<string, array{head: FeeHead, amount_paise: int}>
     */
    private function candidateCharges(
        array $classInstallmentLines,
        array $optionalByHeadId,
        array $headsConfiguredInClass,
        bool $isNewAdmission,
    ): array {
        $candidateCharges = [];

        foreach ($classInstallmentLines as $headId => $line) {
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
            if (isset($candidateCharges[$headId]) || isset($headsConfiguredInClass[$headId])) {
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

        return $candidateCharges;
    }
}
