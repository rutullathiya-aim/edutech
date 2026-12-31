<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Actions\Fees\Data\SaveFeeStructureResult;
use App\Enums\FeeChargeKind;
use App\Models\AcademicYear;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeStructureLine;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SaveFeeStructure
{
    use AuthorizesLockedFeeActions;

    /**
     * Replace a class's fee structure grid for an open academic year atomically, storing only positive amounts.
     *
     * When `expectedVersion` is given (the setup screen always sends it), the save is refused if the grid changed since it was read.
     *
     * @param  list<array{fee_head_id: string, fee_installment_id: string, amount_paise: int}>  $lines
     */
    public function handle(
        User $actor,
        AcademicYear $academicYear,
        SchoolClass $schoolClass,
        array $lines,
        ?string $expectedVersion = null,
    ): SaveFeeStructureResult {
        $school = CurrentSchool::getOrFail();

        if ($academicYear->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(AcademicYear::class, [$academicYear->id]);
        }

        if ($schoolClass->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(SchoolClass::class, [$schoolClass->id]);
        }

        Gate::forUser($actor)->authorize('create', FeeStructureLine::class);

        /** @var array<string, array{fee_head_id: string, fee_installment_id: string, amount_paise: int}> $submittedMap */
        $submittedMap = [];

        foreach ($lines as $index => $line) {
            $headId = $line['fee_head_id'];
            $installmentId = $line['fee_installment_id'];
            $amountPaise = $line['amount_paise'];

            if ($headId === '' || $installmentId === '') {
                throw ValidationException::withMessages([
                    "lines.{$index}" => __('Each structure entry requires a valid fee head and instalment.'),
                ]);
            }

            if ($amountPaise < 0) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => __('Fee amounts must be non-negative integers in paise.'),
                ]);
            }

            if ($amountPaise > Money::MAX_LINE_PAISE) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => __('Fee amount cannot exceed :max.', ['max' => Money::format(Money::MAX_LINE_PAISE)]),
                ]);
            }

            $key = "{$headId}|{$installmentId}";

            if (isset($submittedMap[$key])) {
                throw ValidationException::withMessages([
                    'lines' => __('Duplicate fee head and instalment combination submitted.'),
                ]);
            }

            $submittedMap[$key] = [
                'fee_head_id' => $headId,
                'fee_installment_id' => $installmentId,
                'amount_paise' => $amountPaise,
            ];
        }

        return DB::transaction(function () use ($actor, $school, $academicYear, $schoolClass, $submittedMap, $expectedVersion): SaveFeeStructureResult {
            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($academicYear->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedClass = SchoolClass::query()
                ->where('school_id', $school->id)
                ->whereKey($schoolClass->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'create', FeeStructureLine::class);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Fee structure cannot be changed for a closed academic year.'),
                ]);
            }

            $chargeStats = DB::table('fee_charges as fc')
                ->join('enrollments as e', static function ($join): void {
                    $join->on('e.id', '=', 'fc.enrollment_id')
                        ->on('e.school_id', '=', 'fc.school_id');
                })
                ->join('sections as s', static function ($join): void {
                    $join->on('s.id', '=', 'e.section_id')
                        ->on('s.school_id', '=', 'fc.school_id');
                })
                ->where('fc.school_id', $school->id)
                ->where('fc.academic_year_id', $lockedYear->id)
                ->where('s.class_id', $lockedClass->id)
                ->where('fc.kind', FeeChargeKind::Structure->value)
                ->whereNull('fc.cancelled_at')
                ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(CASE WHEN fc.paid_paise > 0 THEN 1 ELSE 0 END), 0) as paid_count')
                ->first();

            $totalStructureCharges = (int) ($chargeStats->total_count ?? 0);
            $paidStructureCharges = (int) ($chargeStats->paid_count ?? 0);

            if ($paidStructureCharges > 0) {
                throw ValidationException::withMessages([
                    'lines' => __('Cannot edit fee structure once payments have been recorded against charges for this class and year.'),
                ]);
            }

            $existingLines = FeeStructureLine::query()
                ->where('academic_year_id', $lockedYear->id)
                ->where('class_id', $lockedClass->id)
                ->lockForUpdate()
                ->get();

            if ($expectedVersion !== null) {
                $this->ensureExpectedVersion(
                    FeeStructureLine::gridVersionToken($existingLines),
                    $expectedVersion,
                    'fee_structure',
                    __('This fee structure was changed in another session. Review the latest amounts and save again.'),
                );
            }

            /** @var array<string, FeeStructureLine> $existingByKey */
            $existingByKey = [];
            $oldTotalPaise = 0;

            foreach ($existingLines as $existingLine) {
                $key = "{$existingLine->fee_head_id}|{$existingLine->fee_installment_id}";
                $existingByKey[$key] = $existingLine;
                $oldTotalPaise += $existingLine->amount_paise;
            }

            // Positive lines are persisted; zero amounts mean "not charged" and are removed/omitted.
            $positiveSubmitted = array_filter(
                $submittedMap,
                static fn (array $entry): bool => $entry['amount_paise'] > 0,
            );

            $headIds = array_values(array_unique(array_column($submittedMap, 'fee_head_id')));
            $installmentIds = array_values(array_unique(array_column($submittedMap, 'fee_installment_id')));

            $headsById = $headIds !== []
                ? FeeHead::query()->whereIn('id', $headIds)->get()->keyBy('id')
                : collect();

            $installmentsById = $installmentIds !== []
                ? FeeInstallment::query()
                    ->where('academic_year_id', $lockedYear->id)
                    ->whereIn('id', $installmentIds)
                    ->get()
                    ->keyBy('id')
                : collect();

            foreach ($submittedMap as $key => $entry) {
                /** @var FeeHead|null $head */
                $head = $headsById->get($entry['fee_head_id']);

                if (! $head instanceof FeeHead) {
                    throw ValidationException::withMessages([
                        'lines' => __('One or more selected fee heads do not belong to this school.'),
                    ]);
                }

                if ($entry['amount_paise'] > 0 && ! $head->is_active && ! isset($existingByKey[$key])) {
                    throw ValidationException::withMessages([
                        'lines' => __("Fee head ':head' is inactive and cannot be added.", ['head' => $head->name]),
                    ]);
                }

                if (! $installmentsById->has($entry['fee_installment_id'])) {
                    throw ValidationException::withMessages([
                        'lines' => __('One or more selected instalments do not belong to this academic year.'),
                    ]);
                }
            }

            foreach ($existingByKey as $key => $existingLine) {
                if (! isset($positiveSubmitted[$key])) {
                    $existingLine->delete();
                }
            }

            $newTotalPaise = 0;

            foreach ($positiveSubmitted as $key => $entry) {
                $newTotalPaise += $entry['amount_paise'];
                $existingLine = $existingByKey[$key] ?? null;

                if ($existingLine instanceof FeeStructureLine) {
                    if ($existingLine->amount_paise !== $entry['amount_paise']) {
                        $existingLine->amount_paise = $entry['amount_paise'];
                        $existingLine->save();
                    }

                    continue;
                }

                FeeStructureLine::create([
                    'academic_year_id' => $lockedYear->id,
                    'class_id' => $lockedClass->id,
                    'fee_head_id' => $entry['fee_head_id'],
                    'fee_installment_id' => $entry['fee_installment_id'],
                    'amount_paise' => $entry['amount_paise'],
                ]);
            }

            $changed = $this->didGridChange($existingByKey, $positiveSubmitted);

            if ($changed) {
                activity('fee_setup')
                    ->causedBy($actor)
                    ->performedOn($lockedClass)
                    ->event('fee_structure_saved')
                    ->withProperties([
                        'academic_year_id' => $lockedYear->id,
                        'academic_year_name' => $lockedYear->name,
                        'class_id' => $lockedClass->id,
                        'class_name' => $lockedClass->name,
                        'old_total_paise' => $oldTotalPaise,
                        'new_total_paise' => $newTotalPaise,
                        'line_count' => count($positiveSubmitted),
                    ])
                    ->log('Fee structure saved');
            }

            return new SaveFeeStructureResult(
                oldTotalPaise: $oldTotalPaise,
                newTotalPaise: $newTotalPaise,
                lineCount: count($positiveSubmitted),
                changed: $changed,
                hasUnpaidStructureCharges: $totalStructureCharges > 0,
            );
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Determine whether any (head, instalment) amount differed between existing DB rows and positive submissions.
     *
     * @param  array<string, FeeStructureLine>  $existingByKey
     * @param  array<string, array{fee_head_id: string, fee_installment_id: string, amount_paise: int}>  $positiveSubmitted
     */
    private function didGridChange(array $existingByKey, array $positiveSubmitted): bool
    {
        if (count($existingByKey) !== count($positiveSubmitted)) {
            return true;
        }

        foreach ($positiveSubmitted as $key => $entry) {
            $existing = $existingByKey[$key] ?? null;

            if (! $existing instanceof FeeStructureLine || $existing->amount_paise !== $entry['amount_paise']) {
                return true;
            }
        }

        return false;
    }
}
