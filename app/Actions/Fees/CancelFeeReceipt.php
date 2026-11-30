<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Actions\Fees\Data\CancelFeeReceiptResult;
use App\Actions\Students\Import\StudentImportColumns;
use App\Enums\FeeChargeKind;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptAllocation;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;

class CancelFeeReceipt
{
    use AuthorizesLockedFeeActions;

    /**
     * Cancel an active fee receipt, reverse paid_paise across its allocated charges, and optionally add a bounce fee.
     *
     * Lock order: fee receipt -> enrollment -> allocated fee charges (in id order).
     */
    public function handle(
        User $actor,
        FeeReceipt $receipt,
        string $reason,
        bool $addBounceCharge = false,
        ?FeeHead $bounceFeeHead = null,
        ?int $bounceAmountPaise = null,
    ): CancelFeeReceiptResult {
        $school = CurrentSchool::getOrFail();

        if ($receipt->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(FeeReceipt::class, [$receipt->id]);
        }

        if ($addBounceCharge && $bounceFeeHead instanceof FeeHead && $bounceFeeHead->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(FeeHead::class, [$bounceFeeHead->id]);
        }

        Gate::forUser($actor)->authorize('cancel', $receipt);

        if ($addBounceCharge) {
            Gate::forUser($actor)->authorize('create', FeeCharge::class);
        }

        $trimmedReason = trim($reason);

        Validator::make(
            [
                'reason' => $trimmedReason,
                'bounce_amount_paise' => $bounceAmountPaise,
            ],
            [
                'reason' => ['required', 'string', 'min:10', 'max:255'],
                'bounce_amount_paise' => $addBounceCharge
                    ? ['required', 'integer', 'min:1', 'max:'.Money::MAX_LINE_PAISE]
                    : ['nullable'],
            ],
            [
                'reason.required' => __('Please provide a cancellation reason.'),
                'reason.min' => __('Cancellation reason must be at least 10 characters.'),
                'reason.max' => __('Cancellation reason may not exceed 255 characters.'),
                'bounce_amount_paise.required' => __('Please enter a bounce charge amount.'),
                'bounce_amount_paise.min' => __('Bounce charge amount must be greater than zero.'),
                'bounce_amount_paise.max' => __('Bounce charge cannot exceed :max.', ['max' => Money::format(Money::MAX_LINE_PAISE)]),
            ],
        )->validate();

        if (StudentImportColumns::startsWithDisallowedFormulaCharacter($trimmedReason)) {
            throw ValidationException::withMessages([
                'reason' => __('Cancellation reason cannot start with = or @.'),
            ]);
        }

        if ($addBounceCharge && ! $bounceFeeHead instanceof FeeHead) {
            throw ValidationException::withMessages([
                'bounce_fee_head_id' => __('Select a fee head for the bounce charge.'),
            ]);
        }

        return DB::transaction(function () use (
            $actor,
            $school,
            $receipt,
            $trimmedReason,
            $addBounceCharge,
            $bounceFeeHead,
            $bounceAmountPaise,
        ): CancelFeeReceiptResult {
            $lockedReceipt = FeeReceipt::query()
                ->whereKey($receipt->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'cancel', $lockedReceipt);

            if ($addBounceCharge) {
                $this->authorizeLockedActor($actor, $school->id, 'create', FeeCharge::class);
            }

            if ($lockedReceipt->isCancelled()) {
                throw ValidationException::withMessages([
                    'receipt' => __('This receipt has already been cancelled.'),
                ]);
            }

            $receiptYear = AcademicYear::query()->findOrFail($lockedReceipt->academic_year_id);

            if ($receiptYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot cancel a receipt recorded in a closed academic year.'),
                ]);
            }

            // Lock enrollment before allocated charges so any bounce-charge insert's FK check matches collection lock order.
            $lockedEnrollment = Enrollment::query()
                ->whereKey($lockedReceipt->enrollment_id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Collection<int, FeeReceiptAllocation> $allocations */
            $allocations = FeeReceiptAllocation::query()
                ->where('fee_receipt_id', $lockedReceipt->id)
                ->orderBy('fee_charge_id')
                ->get();

            $chargeIds = $allocations->pluck('fee_charge_id')->values()->all();

            /** @var Collection<int, FeeCharge> $charges */
            $charges = $chargeIds !== []
                ? FeeCharge::query()
                    ->whereIn('id', $chargeIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                : new Collection;

            $lockedChargesById = $charges->keyBy('id');

            foreach ($allocations as $allocation) {
                /** @var FeeCharge|null $charge */
                $charge = $lockedChargesById->get($allocation->fee_charge_id);

                if (! $charge instanceof FeeCharge) {
                    $exception = new LogicException(sprintf(
                        'Allocated fee charge %s missing while cancelling receipt %s.',
                        $allocation->fee_charge_id,
                        $lockedReceipt->id,
                    ));
                    report($exception);

                    throw $exception;
                }

                if ($charge->paid_paise < $allocation->amount_paise) {
                    $exception = new LogicException(sprintf(
                        'Fee charge %s paid_paise (%d) is below receipt %s allocation (%d).',
                        $charge->id,
                        $charge->paid_paise,
                        $lockedReceipt->id,
                        $allocation->amount_paise,
                    ));
                    report($exception);

                    throw $exception;
                }

                $charge->paid_paise -= $allocation->amount_paise;
                $charge->save();
            }

            $lockedReceipt->cancelled_at = now();
            $lockedReceipt->cancelled_by = $actor->id;
            $lockedReceipt->cancel_reason = $trimmedReason;
            $lockedReceipt->save();

            $bounceCharge = null;

            if ($addBounceCharge && $bounceAmountPaise !== null) {
                $enrollmentYear = $lockedEnrollment->academic_year_id === $receiptYear->id
                    ? $receiptYear
                    : AcademicYear::query()->findOrFail($lockedEnrollment->academic_year_id);

                if ($enrollmentYear->isClosed()) {
                    throw ValidationException::withMessages([
                        'bounce_fee_head_id' => __('Cannot add a bounce charge onto an enrollment in a closed academic year.'),
                    ]);
                }

                $lockedHead = FeeHead::query()
                    ->whereKey($bounceFeeHead->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $lockedHead->is_active) {
                    throw ValidationException::withMessages([
                        'bounce_fee_head_id' => __('Selected bounce charge fee head is inactive.'),
                    ]);
                }

                $bounceCharge = FeeCharge::create([
                    'academic_year_id' => $lockedEnrollment->academic_year_id,
                    'enrollment_id' => $lockedEnrollment->id,
                    'fee_head_id' => $lockedHead->id,
                    'fee_installment_id' => null,
                    'kind' => FeeChargeKind::Manual,
                    'amount_paise' => $bounceAmountPaise,
                    'concession_paise' => 0,
                    'paid_paise' => 0,
                    'due_date' => $school->today()->toDateString(),
                    'description' => mb_substr("Bounce charge ({$lockedReceipt->receipt_number_formatted})", 0, 150),
                    'created_by' => $actor->id,
                ]);
            }

            // Explicit audit entry intentionally omits cheque reference, bank name, and cheque date.
            activity('fee_receipt')
                ->causedBy($actor)
                ->performedOn($lockedReceipt)
                ->event('fee_receipt_cancelled')
                ->withProperties([
                    'fee_receipt_id' => $lockedReceipt->id,
                    'receipt_number' => $lockedReceipt->receipt_number,
                    'receipt_number_formatted' => $lockedReceipt->receipt_number_formatted,
                    'academic_year_id' => $lockedReceipt->academic_year_id,
                    'enrollment_id' => $lockedReceipt->enrollment_id,
                    'amount_paise' => $lockedReceipt->amount_paise,
                    'cancel_reason' => $trimmedReason,
                    'bounce_charge_id' => $bounceCharge?->id,
                    'bounce_amount_paise' => $bounceCharge?->amount_paise,
                ])
                ->log(sprintf(
                    'Fee receipt %s cancelled (%s)',
                    $lockedReceipt->receipt_number_formatted,
                    Money::format($lockedReceipt->amount_paise),
                ));

            return new CancelFeeReceiptResult(
                receipt: $lockedReceipt->refresh(),
                bounceCharge: $bounceCharge,
            );
        });
    }
}
