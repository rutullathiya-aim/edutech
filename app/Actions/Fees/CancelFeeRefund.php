<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeRefund;
use App\Models\FeeRefundLine;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Support\Money;
use App\Support\Spreadsheet;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Cancel a refund voucher recorded by mistake, so the refunded amounts count as still held by the school.
 *
 * Lock order: academic year -> enrollment -> refund -> refunded fee charges (by id).
 */
class CancelFeeRefund
{
    use AuthorizesLockedFeeActions;

    /**
     * Cancel an active refund and take its lines off the refunded charges.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(User $actor, FeeRefund $refund, string $reason): FeeRefund
    {
        $school = CurrentSchool::getOrFail();

        if ($refund->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(FeeRefund::class, [$refund->id]);
        }

        Gate::forUser($actor)->authorize('cancel', $refund);

        $trimmedReason = trim($reason);

        Validator::make(
            ['reason' => $trimmedReason],
            ['reason' => ['bail', 'required', 'string', 'min:10', 'max:255']],
            [
                'reason.required' => __('Please provide a cancellation reason.'),
                'reason.min' => __('Cancellation reason must be at least 10 characters.'),
                'reason.max' => __('Cancellation reason may not exceed 255 characters.'),
            ],
        )->validate();

        if (Spreadsheet::startsWithDisallowedFormulaCharacter($trimmedReason)) {
            throw ValidationException::withMessages([
                'reason' => __('Cancellation reason cannot start with = or @.'),
            ]);
        }

        return DB::transaction(function () use ($actor, $school, $refund, $trimmedReason): FeeRefund {
            $lockedYear = AcademicYear::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->whereKey($refund->academic_year_id)
                ->lockForUpdate()
                ->firstOrFail();

            Enrollment::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->whereKey($refund->enrollment_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedRefund = FeeRefund::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->whereKey($refund->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'cancel', $lockedRefund);

            if ($lockedRefund->isCancelled()) {
                throw ValidationException::withMessages([
                    'refund' => __('This refund has already been cancelled.'),
                ]);
            }

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'refund' => __('A refund recorded in a closed academic year cannot be cancelled.'),
                ]);
            }

            $lines = FeeRefundLine::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('fee_refund_id', $lockedRefund->id)
                ->get();

            $chargesById = FeeCharge::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->whereIn('id', $lines->pluck('fee_charge_id')->all())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($lines as $line) {
                /** @var FeeCharge|null $charge */
                $charge = $chargesById->get($line->fee_charge_id);

                if ($charge === null || $charge->refunded_paise < $line->amount_paise) {
                    $exception = new LogicException(sprintf('Refund %s line for charge %s does not match the charge refunded amount.', $lockedRefund->id, $line->fee_charge_id));
                    report($exception);

                    throw $exception;
                }

                $charge->refunded_paise -= $line->amount_paise;
                $charge->save();
            }

            $lockedRefund->cancelled_at = now();
            $lockedRefund->cancelled_by = $actor->id;
            $lockedRefund->cancel_reason = $trimmedReason;
            $lockedRefund->save();

            activity('fee_refund')
                ->causedBy($actor)
                ->performedOn($lockedRefund)
                ->event('fee_refund_cancelled')
                ->withProperties([
                    'fee_refund_id' => $lockedRefund->id,
                    'refund_number_formatted' => $lockedRefund->refund_number_formatted,
                    'academic_year_id' => $lockedRefund->academic_year_id,
                    'enrollment_id' => $lockedRefund->enrollment_id,
                    'amount_paise' => $lockedRefund->amount_paise,
                    'cancel_reason' => $trimmedReason,
                ])
                ->log(sprintf('Fee refund %s cancelled (%s)', $lockedRefund->refund_number_formatted, Money::format($lockedRefund->amount_paise)));

            return $lockedRefund->refresh();
        }, self::TRANSACTION_ATTEMPTS);
    }
}
