<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Models\FeeHead;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class DeleteFeeHead
{
    use AuthorizesLockedFeeActions;

    /**
     * Delete an unused fee head; refuses deletion once referenced in any fee structure or charge.
     */
    public function handle(User $actor, FeeHead $feeHead): void
    {
        $school = CurrentSchool::getOrFail();

        if ($feeHead->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(FeeHead::class, [$feeHead->id]);
        }

        Gate::forUser($actor)->authorize('delete', $feeHead);

        DB::transaction(function () use ($actor, $school, $feeHead): void {
            $lockedHead = FeeHead::query()
                ->whereKey($feeHead->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'delete', $lockedHead);

            if ($lockedHead->structureLines()->exists()) {
                throw ValidationException::withMessages([
                    'fee_head' => __('This fee head is already used in a fee structure. Deactivate it instead.'),
                ]);
            }

            if ($lockedHead->feeCharges()->exists() || $lockedHead->optionalAssignments()->exists()) {
                throw ValidationException::withMessages([
                    'fee_head' => __('This fee head is already assigned to students or charges. Deactivate it instead.'),
                ]);
            }

            $snapshot = [
                'fee_head_id' => $lockedHead->id,
                'name' => $lockedHead->name,
                'code' => $lockedHead->code,
            ];

            $lockedHead->delete();

            activity('fee_setup')
                ->causedBy($actor)
                ->withProperties($snapshot)
                ->event('fee_head_deleted')
                ->log('Fee head deleted');
        }, self::TRANSACTION_ATTEMPTS);
    }
}
