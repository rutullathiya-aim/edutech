<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Models\AcademicYear;
use App\Models\FeeInstallment;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class DeleteFeeInstallment
{
    use AuthorizesLockedFeeActions;

    /**
     * Delete an unused instalment from an open academic year.
     */
    public function handle(User $actor, FeeInstallment $feeInstallment): void
    {
        $school = CurrentSchool::getOrFail();

        if ($feeInstallment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(FeeInstallment::class, [$feeInstallment->id]);
        }

        Gate::forUser($actor)->authorize('delete', $feeInstallment);

        $academicYearId = FeeInstallment::query()
            ->whereKey($feeInstallment->id)
            ->value('academic_year_id');

        if (! is_string($academicYearId)) {
            throw (new ModelNotFoundException)->setModel(FeeInstallment::class, [$feeInstallment->id]);
        }

        DB::transaction(function () use ($actor, $school, $academicYearId, $feeInstallment): void {
            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($academicYearId)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedInstallment = FeeInstallment::query()
                ->where('academic_year_id', $lockedYear->id)
                ->whereKey($feeInstallment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'delete', $lockedInstallment);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot delete instalments in a closed academic year.'),
                ]);
            }

            if ($lockedInstallment->structureLines()->exists()) {
                throw ValidationException::withMessages([
                    'fee_installment' => __('This instalment is referenced in a class fee structure. Clear its fee amounts first.'),
                ]);
            }

            if ($lockedInstallment->feeCharges()->exists()) {
                throw ValidationException::withMessages([
                    'fee_installment' => __('This instalment already has student fee charges and cannot be deleted.'),
                ]);
            }

            $snapshot = [
                'fee_installment_id' => $lockedInstallment->id,
                'academic_year_id' => $lockedYear->id,
                'name' => $lockedInstallment->name,
                'due_date' => $lockedInstallment->due_date->toDateString(),
            ];

            $lockedInstallment->delete();

            activity('fee_setup')
                ->causedBy($actor)
                ->withProperties($snapshot)
                ->event('fee_installment_deleted')
                ->log('Fee instalment deleted');
        }, self::TRANSACTION_ATTEMPTS);
    }
}
