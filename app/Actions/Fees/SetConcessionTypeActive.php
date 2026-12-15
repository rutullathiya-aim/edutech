<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Models\ConcessionType;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SetConcessionTypeActive
{
    use AuthorizesLockedFeeActions;

    /**
     * Activate or deactivate a concession type inside a locked transaction.
     */
    public function handle(User $actor, ConcessionType $concessionType, bool $isActive): ConcessionType
    {
        $school = CurrentSchool::getOrFail();

        if ($concessionType->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(ConcessionType::class, [$concessionType->id]);
        }

        Gate::forUser($actor)->authorize('update', $concessionType);

        return DB::transaction(function () use ($actor, $school, $concessionType, $isActive): ConcessionType {
            $lockedType = ConcessionType::query()
                ->whereKey($concessionType->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'update', $lockedType);

            if ($lockedType->is_active === $isActive) {
                return $lockedType;
            }

            $lockedType->is_active = $isActive;
            $lockedType->save();

            activity('fee_concession')
                ->causedBy($actor)
                ->performedOn($lockedType)
                ->event($isActive ? 'concession_type_activated' : 'concession_type_deactivated')
                ->withProperties([
                    'name' => $lockedType->name,
                    'is_active' => $isActive,
                ])
                ->log($isActive ? 'Concession type activated' : 'Concession type deactivated');

            return $lockedType->refresh();
        }, self::TRANSACTION_ATTEMPTS);
    }
}
