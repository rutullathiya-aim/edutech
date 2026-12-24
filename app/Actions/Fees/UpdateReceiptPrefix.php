<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Models\FeeHead;
use App\Models\School;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class UpdateReceiptPrefix
{
    use AuthorizesLockedFeeActions;

    /**
     * Persist the school's custom fee receipt prefix (1-10 alphanumeric, dash, or underscore characters).
     */
    public function handle(User $actor, string $prefix): School
    {
        $school = CurrentSchool::getOrFail();

        Gate::forUser($actor)->authorize('create', FeeHead::class);

        $normalized = mb_strtoupper(trim($prefix));

        Validator::make(
            ['receipt_prefix' => $normalized],
            ['receipt_prefix' => ['bail', 'required', 'string', 'max:10', 'regex:/^[A-Za-z0-9_-]+$/']],
            [
                'receipt_prefix.required' => __('Please enter a receipt prefix.'),
                'receipt_prefix.max' => __('Receipt prefix may not exceed 10 characters.'),
                'receipt_prefix.regex' => __('Receipt prefix may only use letters, numbers, hyphens, and underscores.'),
            ],
        )->validate();

        $savedSchool = DB::transaction(function () use ($actor, $school, $normalized): School {
            $lockedSchool = School::query()
                ->whereKey($school->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'create', FeeHead::class);

            $oldPrefix = $lockedSchool->receiptPrefix();

            if ($oldPrefix === $normalized) {
                return $lockedSchool;
            }

            $settings = is_array($lockedSchool->settings) ? $lockedSchool->settings : [];
            $settings['receipt_prefix'] = $normalized;
            $lockedSchool->settings = $settings;
            $lockedSchool->save();

            activity('fee_setup')
                ->causedBy($actor)
                ->performedOn($lockedSchool)
                ->event('receipt_prefix_updated')
                ->withProperties([
                    'old_receipt_prefix' => $oldPrefix,
                    'new_receipt_prefix' => $normalized,
                ])
                ->log('Receipt numbering prefix updated');

            return $lockedSchool->refresh();
        }, self::TRANSACTION_ATTEMPTS);

        CurrentSchool::set($savedSchool);

        return $savedSchool;
    }
}
