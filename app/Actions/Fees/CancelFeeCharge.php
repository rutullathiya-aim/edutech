<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Actions\Students\Import\StudentImportColumns;
use App\Models\AcademicYear;
use App\Models\FeeCharge;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CancelFeeCharge
{
    use AuthorizesLockedFeeActions;

    /**
     * Cancel an unpaid fee charge inside a year-first locked transaction.
     */
    public function handle(User $actor, FeeCharge $feeCharge, string $reason): FeeCharge
    {
        $school = CurrentSchool::getOrFail();

        if ($feeCharge->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(FeeCharge::class, [$feeCharge->id]);
        }

        Gate::forUser($actor)->authorize('delete', $feeCharge);

        $trimmedReason = trim($reason);

        Validator::make(
            ['reason' => $trimmedReason],
            ['reason' => ['bail', 'required', 'string', 'min:5', 'max:255']],
            [
                'reason.required' => __('Please provide a cancellation reason.'),
                'reason.min' => __('Cancellation reason must be at least 5 characters.'),
                'reason.max' => __('Cancellation reason may not exceed 255 characters.'),
            ],
        )->validate();

        if (StudentImportColumns::startsWithDisallowedFormulaCharacter($trimmedReason)) {
            throw ValidationException::withMessages([
                'reason' => __('Cancellation reason cannot start with = or @.'),
            ]);
        }

        $academicYearId = FeeCharge::query()
            ->whereKey($feeCharge->id)
            ->value('academic_year_id');

        if (! is_string($academicYearId)) {
            throw (new ModelNotFoundException)->setModel(FeeCharge::class, [$feeCharge->id]);
        }

        return DB::transaction(function () use ($actor, $school, $academicYearId, $feeCharge, $trimmedReason): FeeCharge {
            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($academicYearId)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedCharge = FeeCharge::query()
                ->where('academic_year_id', $lockedYear->id)
                ->whereKey($feeCharge->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'delete', $lockedCharge);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot cancel charges in a closed academic year.'),
                ]);
            }

            if ($lockedCharge->isCancelled()) {
                throw ValidationException::withMessages([
                    'fee_charge' => __('This fee charge is already cancelled.'),
                ]);
            }

            if ($lockedCharge->paid_paise > 0) {
                throw ValidationException::withMessages([
                    'fee_charge' => __('Cannot cancel a charge once payments have been recorded against it. Cancel the receipt first.'),
                ]);
            }

            $lockedCharge->cancelled_at = now();
            $lockedCharge->cancelled_by = $actor->id;
            $lockedCharge->cancel_reason = $trimmedReason;
            $lockedCharge->save();

            activity('fee_charge')
                ->causedBy($actor)
                ->performedOn($lockedCharge)
                ->event('fee_charge_cancelled')
                ->withProperties([
                    'fee_charge_id' => $lockedCharge->id,
                    'enrollment_id' => $lockedCharge->enrollment_id,
                    'academic_year_id' => $lockedYear->id,
                    'fee_head_id' => $lockedCharge->fee_head_id,
                    'amount_paise' => $lockedCharge->amount_paise,
                    'cancel_reason' => $trimmedReason,
                ])
                ->log(sprintf('Fee charge cancelled (%s)', Money::format($lockedCharge->amount_paise)));

            return $lockedCharge->refresh();
        }, self::TRANSACTION_ATTEMPTS);
    }
}
