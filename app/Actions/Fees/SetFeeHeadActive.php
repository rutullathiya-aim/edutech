<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Models\FeeHead;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SetFeeHeadActive
{
    use AuthorizesLockedFeeActions;

    /**
     * Activate or deactivate a fee head cleanly with explicit auditing.
     */
    public function handle(User $actor, FeeHead $feeHead, bool $isActive): FeeHead
    {
        $school = CurrentSchool::getOrFail();

        if ($feeHead->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(FeeHead::class, [$feeHead->id]);
        }

        Gate::forUser($actor)->authorize('update', $feeHead);

        return DB::transaction(function () use ($actor, $school, $feeHead, $isActive): FeeHead {
            $lockedHead = FeeHead::query()
                ->whereKey($feeHead->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'update', $lockedHead);

            if ($lockedHead->is_active === $isActive) {
                return $lockedHead;
            }

            $lockedHead->is_active = $isActive;
            $lockedHead->save();

            activity('fee_setup')
                ->causedBy($actor)
                ->performedOn($lockedHead)
                ->event($isActive ? 'fee_head_activated' : 'fee_head_deactivated')
                ->withProperties([
                    'name' => $lockedHead->name,
                    'is_active' => $isActive,
                ])
                ->log($isActive ? 'Fee head activated' : 'Fee head deactivated');

            return $lockedHead->refresh();
        }, self::TRANSACTION_ATTEMPTS);
    }
}
