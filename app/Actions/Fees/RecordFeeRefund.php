<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Enums\PaymentMode;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeRefund;
use App\Models\FeeRefundLine;
use App\Models\ReceiptSequence;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Support\Money;
use App\Support\Spreadsheet;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Pay money back to a student against charges they paid, such as a caution deposit at TC time or fees after a withdrawal.
 *
 * The refunded charges stay paid: the refund is recorded beside them, so dues do not reopen. A charge can be refunded up
 * to what was paid on it, less earlier refunds. The voucher is numbered in the academic year of the refund date.
 *
 * Lock order: academic year (shared) -> enrollment -> refunded fee charges (by id) -> receipt sequence.
 */
class RecordFeeRefund
{
    use AuthorizesLockedFeeActions;

    /**
     * Record an idempotent refund voucher for one enrollment.
     *
     * @param  list<array{fee_charge_id: string, amount_paise: int}>  $lines
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(
        User $actor,
        Enrollment $enrollment,
        array $lines,
        PaymentMode $paymentMode,
        CarbonInterface|string $refundedOn,
        string $idempotencyKey,
        ?string $reference,
        string $reason,
    ): FeeRefund {
        $school = CurrentSchool::getOrFail();

        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        Gate::forUser($actor)->authorize('create', FeeRefund::class);

        $validated = $this->validateInputs($school, $lines, $paymentMode, $refundedOn, $idempotencyKey, $reference, $reason);
        $refundedOnDate = $validated['refunded_on'];
        $refundedOnText = $refundedOnDate->toDateString();

        // Half-open bounds (< next day) match on MySQL.
        $refundYear = AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $school->id)
            ->where('starts_on', '<', $refundedOnDate->addDay()->toDateString())
            ->where('ends_on', '>=', $refundedOnText)
            ->first();

        if (! $refundYear instanceof AcademicYear) {
            throw ValidationException::withMessages([
                'refunded_on' => __('The refund date must fall within an academic year.'),
            ]);
        }

        // Provision the sequence row outside the transaction, as receipts do, so the first refund cannot deadlock on gap locks.
        $sequenceTimestamp = now()->format('Y-m-d H:i:s');
        DB::table('receipt_sequences')->insertOrIgnore([
            'id' => strtolower((string) Str::ulid()),
            'school_id' => $school->id,
            'academic_year_id' => $refundYear->id,
            'last_number' => 0,
            'last_refund_number' => 0,
            'created_at' => $sequenceTimestamp,
            'updated_at' => $sequenceTimestamp,
        ]);

        return DB::transaction(function () use ($actor, $school, $enrollment, $refundYear, $paymentMode, $refundedOnText, $validated): FeeRefund {
            $lockedYear = AcademicYear::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->whereKey($refundYear->id)
                ->sharedLock()
                ->firstOrFail();

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'refunded_on' => __('Refunds cannot be recorded in a closed academic year.'),
                ]);
            }

            $lockedEnrollment = Enrollment::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->whereKey($enrollment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'create', FeeRefund::class);

            $existingRefund = FeeRefund::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('idempotency_key', $validated['idempotency_key'])
                ->first();

            if ($existingRefund instanceof FeeRefund) {
                if ($existingRefund->enrollment_id !== $lockedEnrollment->id || $existingRefund->amount_paise !== $validated['total_paise']) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => __('This refund was already recorded as :voucher. Reload to start a new refund.', [
                            'voucher' => $existingRefund->refund_number_formatted,
                        ]),
                    ]);
                }

                return $existingRefund->load('lines.feeCharge.feeHead');
            }

            $chargesById = FeeCharge::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('enrollment_id', $lockedEnrollment->id)
                ->whereIn('id', array_keys($validated['amounts_by_charge']))
                ->whereNull('cancelled_at')
                ->with('feeHead:id,school_id,name')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $errors = [];

            foreach ($validated['amounts_by_charge'] as $chargeId => $amountPaise) {
                /** @var FeeCharge|null $charge */
                $charge = $chargesById->get($chargeId);

                if ($charge === null) {
                    $errors["lines.{$chargeId}"] = __('This charge cannot be refunded: it was cancelled or belongs to another student.');
                } elseif ($amountPaise > $charge->refundablePaise()) {
                    $errors["lines.{$chargeId}"] = __('At most :amount of :head can be refunded.', [
                        'amount' => Money::format($charge->refundablePaise()),
                        'head' => $charge->feeHead->name,
                    ]);
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $sequence = ReceiptSequence::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('academic_year_id', $lockedYear->id)
                ->lockForUpdate()
                ->firstOrFail();
            $nextNumber = $sequence->last_refund_number + 1;
            $sequence->last_refund_number = $nextNumber;
            $sequence->save();

            $freshSchool = School::query()->findOrFail($school->id);

            $refund = FeeRefund::create([
                'academic_year_id' => $lockedYear->id,
                'enrollment_id' => $lockedEnrollment->id,
                'refund_number' => $nextNumber,
                'refund_number_formatted' => sprintf('%s/RF/%s/%04d', $freshSchool->receiptPrefix(), $lockedYear->name, $nextNumber),
                'idempotency_key' => $validated['idempotency_key'],
                'refunded_on' => $refundedOnText,
                'amount_paise' => $validated['total_paise'],
                'payment_mode' => $paymentMode,
                'reference' => $validated['reference'],
                'reason' => $validated['reason'],
                'refunded_by' => $actor->id,
            ]);

            foreach ($validated['amounts_by_charge'] as $chargeId => $amountPaise) {
                /** @var FeeCharge $charge */
                $charge = $chargesById->get($chargeId);

                FeeRefundLine::create([
                    'fee_refund_id' => $refund->id,
                    'fee_charge_id' => $charge->id,
                    'amount_paise' => $amountPaise,
                ]);

                $charge->refunded_paise += $amountPaise;
                $charge->save();
            }

            // The audit entry leaves out the payment reference, as receipt entries do.
            activity('fee_refund')
                ->causedBy($actor)
                ->performedOn($refund)
                ->event('fee_refund_recorded')
                ->withProperties([
                    'fee_refund_id' => $refund->id,
                    'refund_number_formatted' => $refund->refund_number_formatted,
                    'academic_year_id' => $lockedYear->id,
                    'enrollment_id' => $lockedEnrollment->id,
                    'student_id' => $lockedEnrollment->student_id,
                    'amount_paise' => $refund->amount_paise,
                    'payment_mode' => $paymentMode->value,
                    'refunded_on' => $refundedOnText,
                    'reason' => $refund->reason,
                    'line_count' => count($validated['amounts_by_charge']),
                ])
                ->log(sprintf('Fee refund %s recorded (%s)', $refund->refund_number_formatted, Money::format($refund->amount_paise)));

            return $refund->load('lines.feeCharge.feeHead');
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Validate the refund details and lines before any row is locked.
     *
     * @param  list<array{fee_charge_id: string, amount_paise: int}>  $lines
     * @return array{refunded_on: CarbonImmutable, idempotency_key: string, reference: string|null, reason: string, amounts_by_charge: array<string, int>, total_paise: int}
     *
     * @throws ValidationException
     */
    private function validateInputs(
        School $school,
        array $lines,
        PaymentMode $paymentMode,
        CarbonInterface|string $refundedOn,
        string $idempotencyKey,
        ?string $reference,
        string $reason,
    ): array {
        $rawRefundedOn = $refundedOn instanceof CarbonInterface ? $refundedOn->toDateString() : trim($refundedOn);
        $trimmedKey = trim($idempotencyKey);
        $cleanReference = $paymentMode === PaymentMode::Cash || $reference === null || trim($reference) === '' ? null : trim($reference);
        $trimmedReason = trim($reason);

        Validator::make(
            [
                'refunded_on' => $rawRefundedOn,
                'idempotency_key' => $trimmedKey,
                'reference' => $cleanReference,
                'reason' => $trimmedReason,
            ],
            [
                'refunded_on' => ['bail', 'required', 'date_format:Y-m-d'],
                'idempotency_key' => ['bail', 'required', 'string', 'max:64'],
                'reference' => ['bail', $paymentMode->requiresReference() ? 'required' : 'nullable', 'string', 'max:100'],
                'reason' => ['bail', 'required', 'string', 'min:5', 'max:255'],
            ],
            [
                'refunded_on.required' => __('Please enter the refund date.'),
                'refunded_on.date_format' => __('Refund date must be in YYYY-MM-DD format.'),
                'reference.required' => __('Please enter the :label.', ['label' => $paymentMode->referenceLabel()]),
                'reason.required' => __('Please give the reason for this refund.'),
                'reason.min' => __('The reason must be at least 5 characters.'),
                'reason.max' => __('The reason may not exceed 255 characters.'),
            ],
        )->validate();

        foreach (['reference' => $cleanReference, 'reason' => $trimmedReason] as $field => $textValue) {
            if ($textValue !== null && Spreadsheet::startsWithDisallowedFormulaCharacter($textValue)) {
                throw ValidationException::withMessages([
                    $field => __('Value cannot start with = or @.'),
                ]);
            }
        }

        $parsedRefundedOn = CarbonImmutable::createFromFormat('!Y-m-d', $rawRefundedOn);

        if (! $parsedRefundedOn instanceof CarbonImmutable || $parsedRefundedOn->toDateString() !== $rawRefundedOn) {
            throw ValidationException::withMessages([
                'refunded_on' => __('Refund date must be a valid calendar date.'),
            ]);
        }

        if ($parsedRefundedOn->greaterThan($school->today())) {
            throw ValidationException::withMessages([
                'refunded_on' => __('Refund date cannot be in the future.'),
            ]);
        }

        $amountsByCharge = [];
        $seenChargeIds = [];

        foreach ($lines as $line) {
            $chargeId = trim($line['fee_charge_id']);

            if (! Str::isUlid($chargeId) || $line['amount_paise'] < 0 || isset($seenChargeIds[$chargeId])) {
                throw ValidationException::withMessages([
                    'lines' => __('The refund lines could not be read. Reload and try again.'),
                ]);
            }

            $seenChargeIds[$chargeId] = true;

            if ($line['amount_paise'] > 0) {
                $amountsByCharge[$chargeId] = $line['amount_paise'];
            }
        }

        if ($amountsByCharge === []) {
            throw ValidationException::withMessages([
                'lines' => __('Enter the amount to refund against at least one charge.'),
            ]);
        }

        return [
            'refunded_on' => $parsedRefundedOn,
            'idempotency_key' => $trimmedKey,
            'reference' => $cleanReference,
            'reason' => $trimmedReason,
            'amounts_by_charge' => $amountsByCharge,
            'total_paise' => array_sum($amountsByCharge),
        ];
    }
}
