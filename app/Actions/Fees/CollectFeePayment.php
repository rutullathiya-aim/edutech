<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Actions\Students\Import\StudentImportColumns;
use App\Enums\PaymentMode;
use App\Events\FeePaymentReceived;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptAllocation;
use App\Models\ReceiptSequence;
use App\Models\School;
use App\Models\User;
use App\Support\IndianDate;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CollectFeePayment
{
    use AuthorizesLockedFeeActions;

    /**
     * Record an idempotent, serialized fee payment against an enrollment's owing charges.
     *
     * Lock order: academic year (shared) -> enrollment -> owing fee charges -> receipt sequence.
     *
     * @param  list<array{fee_charge_id: string, amount_paise: int}>|null  $manualAllocations
     */
    public function handle(
        User $actor,
        Enrollment $enrollment,
        int $amountPaise,
        PaymentMode $paymentMode,
        CarbonInterface|string $paidOn,
        string $idempotencyKey,
        ?array $manualAllocations = null,
        ?string $reference = null,
        ?string $bankName = null,
        CarbonInterface|string|null $chequeDate = null,
        ?string $remarks = null,
    ): FeeReceipt {
        $school = CurrentSchool::getOrFail();

        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        Gate::forUser($actor)->authorize('create', FeeReceipt::class);

        $validated = $this->validateInputs(
            school: $school,
            amountPaise: $amountPaise,
            paymentMode: $paymentMode,
            paidOn: $paidOn,
            idempotencyKey: $idempotencyKey,
            manualAllocations: $manualAllocations,
            reference: $reference,
            bankName: $bankName,
            chequeDate: $chequeDate,
            remarks: $remarks,
        );

        /** @var CarbonImmutable $paidOnDate */
        $paidOnDate = $validated['paid_on'];
        $paidOnStr = $paidOnDate->toDateString();

        /** @var string $trimmedKey */
        $trimmedKey = $validated['idempotency_key'];

        /** @var string|null $cleanReference */
        $cleanReference = $validated['reference'];

        /** @var string|null $cleanBankName */
        $cleanBankName = $validated['bank_name'];

        /** @var CarbonImmutable|null $parsedChequeDate */
        $parsedChequeDate = $validated['cheque_date'];

        /** @var string|null $cleanRemarks */
        $cleanRemarks = $validated['remarks'];

        // Half-open bounds (< next day) match on MySQL.
        $receiptYear = AcademicYear::query()
            ->where('starts_on', '<', $paidOnDate->addDay()->toDateString())
            ->where('ends_on', '>=', $paidOnStr)
            ->first();

        if (! $receiptYear instanceof AcademicYear) {
            throw ValidationException::withMessages([
                'paid_on' => __('Payment date must fall within a configured academic year.'),
            ]);
        }

        if ($receiptYear->isClosed()) {
            throw ValidationException::withMessages([
                'paid_on' => __('Cannot record receipts in a closed academic year.'),
            ]);
        }

        // Provision the sequence row outside the payment transaction so first-receipt concurrency cannot deadlock on gap locks.
        $sequenceTimestamp = now()->format('Y-m-d H:i:s');
        DB::table('receipt_sequences')->insertOrIgnore([
            'id' => strtolower((string) Str::ulid()),
            'school_id' => $school->id,
            'academic_year_id' => $receiptYear->id,
            'last_number' => 0,
            'created_at' => $sequenceTimestamp,
            'updated_at' => $sequenceTimestamp,
        ]);

        return DB::transaction(function () use (
            $actor,
            $school,
            $enrollment,
            $receiptYear,
            $amountPaise,
            $paymentMode,
            $paidOnDate,
            $paidOnStr,
            $trimmedKey,
            $manualAllocations,
            $cleanReference,
            $cleanBankName,
            $parsedChequeDate,
            $cleanRemarks,
        ): FeeReceipt {
            // The year comes first in the canonical fee lock order. A shared lock lets payments run side by side
            // while holding off a concurrent close or date change until this receipt is committed.
            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($receiptYear->id)
                ->sharedLock()
                ->firstOrFail();

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'paid_on' => __('Cannot record receipts in a closed academic year.'),
                ]);
            }

            if ($paidOnStr < $lockedYear->starts_on->toDateString() || $paidOnStr > $lockedYear->ends_on->toDateString()) {
                throw ValidationException::withMessages([
                    'paid_on' => __('Payment date must fall within a configured academic year.'),
                ]);
            }

            $lockedEnrollment = Enrollment::query()
                ->whereKey($enrollment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'create', FeeReceipt::class);

            $existingReceipt = FeeReceipt::query()
                ->where('idempotency_key', $trimmedKey)
                ->with([
                    'allocations.feeCharge.feeHead',
                    'allocations.feeCharge.installment',
                    'academicYear',
                    'enrollment.student',
                    'enrollment.section.schoolClass',
                    'collectedBy:id,name',
                ])
                ->first();

            if ($existingReceipt instanceof FeeReceipt) {
                if ($existingReceipt->enrollment_id !== $lockedEnrollment->id) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => __('This payment submission key has already been used for another student.'),
                    ]);
                }

                if ($existingReceipt->amount_paise !== $amountPaise || $existingReceipt->payment_mode !== $paymentMode) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => __('This payment was already recorded as :receipt for :amount. Reload to start a new payment.', [
                            'receipt' => $existingReceipt->receipt_number_formatted,
                            'amount' => Money::format($existingReceipt->amount_paise),
                        ]),
                    ]);
                }

                return $existingReceipt;
            }

            $today = $school->today();
            $canBackdateAnyOpenYear = Gate::forUser($actor)->allows('backdatePayment', FeeReceipt::class);

            if (! $canBackdateAnyOpenYear) {
                $earliestAllowed = $today->subDays(7);

                if ($paidOnDate->lessThan($earliestAllowed)) {
                    throw ValidationException::withMessages([
                        'paid_on' => __('Payments can only be backdated up to 7 days (:earliest or later).', [
                            'earliest' => IndianDate::format($earliestAllowed),
                        ]),
                    ]);
                }
            }

            /** @var Collection<int, FeeCharge> $owingCharges */
            $owingCharges = FeeCharge::query()
                ->where('enrollment_id', $lockedEnrollment->id)
                ->whereNull('cancelled_at')
                ->whereRaw('(amount_paise - concession_paise - paid_paise) > 0')
                ->with(['feeHead:id,school_id,name,sort_order', 'installment:id,school_id,name,sort_order'])
                ->lockForUpdate()
                ->get()
                ->sortBy(static fn (FeeCharge $charge): string => sprintf(
                    '%s-%05d-%s',
                    $charge->due_date->toDateString(),
                    $charge->feeHead->sort_order,
                    $charge->id,
                ))
                ->values();

            $totalOwed = 0;

            foreach ($owingCharges as $charge) {
                $totalOwed += $charge->owedPaise();
            }

            if ($totalOwed <= 0) {
                throw ValidationException::withMessages([
                    'amount_paise' => __('This enrollment has no outstanding balance to collect.'),
                ]);
            }

            if ($amountPaise > $totalOwed) {
                throw ValidationException::withMessages([
                    'amount_paise' => __('Payment amount (:paid) exceeds balance owed (:owed).', [
                        'paid' => Money::format($amountPaise),
                        'owed' => Money::format($totalOwed),
                    ]),
                ]);
            }

            $allocationPlan = $manualAllocations === null
                ? $this->buildAutoAllocationPlan($owingCharges, $amountPaise)
                : $this->buildManualAllocationPlan($owingCharges, $manualAllocations, $amountPaise);

            $sequence = ReceiptSequence::query()
                ->where('academic_year_id', $receiptYear->id)
                ->lockForUpdate()
                ->firstOrFail();
            $nextNumber = $sequence->last_number + 1;
            $sequence->last_number = $nextNumber;
            $sequence->save();

            $freshSchool = School::query()->findOrFail($school->id);
            $formattedNumber = sprintf('%s/%s/%04d', $freshSchool->receiptPrefix(), $lockedYear->name, $nextNumber);

            $receipt = FeeReceipt::create([
                'academic_year_id' => $receiptYear->id,
                'enrollment_id' => $lockedEnrollment->id,
                'receipt_number' => $nextNumber,
                'receipt_number_formatted' => $formattedNumber,
                'idempotency_key' => $trimmedKey,
                'paid_on' => $paidOnStr,
                'amount_paise' => $amountPaise,
                'payment_mode' => $paymentMode,
                'reference' => $cleanReference,
                'bank_name' => $cleanBankName,
                'cheque_date' => $parsedChequeDate?->toDateString(),
                'remarks' => $cleanRemarks,
                'collected_by' => $actor->id,
            ]);

            foreach ($allocationPlan as $item) {
                $charge = $item['charge'];
                $allocPaise = $item['amount_paise'];

                FeeReceiptAllocation::create([
                    'fee_receipt_id' => $receipt->id,
                    'fee_charge_id' => $charge->id,
                    'amount_paise' => $allocPaise,
                ]);

                $charge->paid_paise += $allocPaise;
                $charge->save();
            }

            // Explicit audit entry intentionally excludes reference, bank name, and cheque date.
            activity('fee_receipt')
                ->causedBy($actor)
                ->performedOn($receipt)
                ->event('fee_receipt_recorded')
                ->withProperties([
                    'fee_receipt_id' => $receipt->id,
                    'receipt_number' => $receipt->receipt_number,
                    'receipt_number_formatted' => $receipt->receipt_number_formatted,
                    'academic_year_id' => $receiptYear->id,
                    'enrollment_id' => $lockedEnrollment->id,
                    'student_id' => $lockedEnrollment->student_id,
                    'amount_paise' => $receipt->amount_paise,
                    'payment_mode' => $paymentMode->value,
                    'paid_on' => $paidOnStr,
                    'allocation_count' => count($allocationPlan),
                ])
                ->log(sprintf(
                    'Fee receipt %s recorded for %s (%s)',
                    $receipt->receipt_number_formatted,
                    Money::format($receipt->amount_paise),
                    $paymentMode->label(),
                ));

            $schoolId = $school->id;
            $receiptId = $receipt->id;
            $enrollmentId = $lockedEnrollment->id;

            DB::afterCommit(static function () use ($schoolId, $receiptId, $enrollmentId): void {
                FeePaymentReceived::dispatch($schoolId, $receiptId, $enrollmentId);
            });

            return $receipt->load([
                'allocations.feeCharge.feeHead',
                'allocations.feeCharge.installment',
                'academicYear',
                'enrollment.student',
                'enrollment.section.schoolClass',
                'collectedBy:id,name',
            ]);
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Validate scalar and mode-conditional receipt inputs before acquiring row locks.
     *
     * @param  list<array{fee_charge_id: string, amount_paise: int}>|null  $manualAllocations
     * @return array{
     *     paid_on: CarbonImmutable,
     *     idempotency_key: string,
     *     reference: string|null,
     *     bank_name: string|null,
     *     cheque_date: CarbonImmutable|null,
     *     remarks: string|null,
     * }
     */
    private function validateInputs(
        School $school,
        int $amountPaise,
        PaymentMode $paymentMode,
        CarbonInterface|string $paidOn,
        string $idempotencyKey,
        ?array $manualAllocations,
        ?string $reference,
        ?string $bankName,
        CarbonInterface|string|null $chequeDate,
        ?string $remarks,
    ): array {
        $rawPaidOn = $paidOn instanceof CarbonInterface ? $paidOn->toDateString() : trim($paidOn);
        $trimmedKey = trim($idempotencyKey);
        $cleanReference = $reference !== null && trim($reference) !== '' ? trim($reference) : null;
        $cleanBankName = $bankName !== null && trim($bankName) !== '' ? trim($bankName) : null;
        $cleanRemarks = $remarks !== null && trim($remarks) !== '' ? trim($remarks) : null;
        $rawChequeDate = $chequeDate instanceof CarbonInterface
            ? $chequeDate->toDateString()
            : ($chequeDate !== null && trim($chequeDate) !== '' ? trim($chequeDate) : null);

        if ($paymentMode === PaymentMode::Cash) {
            $cleanReference = null;
            $cleanBankName = null;
            $rawChequeDate = null;
        } elseif (! $paymentMode->requiresInstrumentDetails()) {
            $rawChequeDate = null;

            if ($paymentMode !== PaymentMode::BankTransfer) {
                $cleanBankName = null;
            }
        }

        Validator::make(
            [
                'amount_paise' => $amountPaise,
                'paid_on' => $rawPaidOn,
                'idempotency_key' => $trimmedKey,
                'reference' => $cleanReference,
                'bank_name' => $cleanBankName,
                'cheque_date' => $rawChequeDate,
                'remarks' => $cleanRemarks,
            ],
            [
                'amount_paise' => ['bail', 'required', 'integer', 'min:1'],
                'paid_on' => ['bail', 'required', 'date_format:Y-m-d'],
                'idempotency_key' => ['bail', 'required', 'string', 'max:64'],
                'reference' => ['bail', $paymentMode->requiresReference() ? 'required' : 'nullable', 'string', 'max:100'],
                'bank_name' => ['bail', $paymentMode->requiresInstrumentDetails() ? 'required' : 'nullable', 'string', 'max:100'],
                'cheque_date' => ['bail', $paymentMode->requiresInstrumentDetails() ? 'required' : 'nullable', 'date_format:Y-m-d'],
                'remarks' => ['bail', 'nullable', 'string', 'max:255'],
            ],
            [
                'amount_paise.min' => __('Payment amount must be greater than zero.'),
                'paid_on.required' => __('Please enter the payment date.'),
                'paid_on.date_format' => __('Payment date must be in YYYY-MM-DD format.'),
                'reference.required' => __('Please enter the :label.', ['label' => $paymentMode->referenceLabel()]),
                'bank_name.required' => __('Please enter the bank name.'),
                'cheque_date.required' => __('Please enter the cheque / DD date.'),
                'cheque_date.date_format' => __('Cheque / DD date must be in YYYY-MM-DD format.'),
            ],
        )->validate();

        foreach ([
            'reference' => $cleanReference,
            'bank_name' => $cleanBankName,
            'remarks' => $cleanRemarks,
        ] as $field => $textValue) {
            if ($textValue !== null && StudentImportColumns::startsWithDisallowedFormulaCharacter($textValue)) {
                throw ValidationException::withMessages([
                    $field => __('Value cannot start with = or @.'),
                ]);
            }
        }

        $parsedPaidOn = CarbonImmutable::createFromFormat('!Y-m-d', $rawPaidOn, IndianDate::TIMEZONE);

        if (! $parsedPaidOn instanceof CarbonImmutable || $parsedPaidOn->toDateString() !== $rawPaidOn) {
            throw ValidationException::withMessages([
                'paid_on' => __('Payment date must be a valid calendar date.'),
            ]);
        }

        if ($parsedPaidOn->greaterThan($school->today())) {
            throw ValidationException::withMessages([
                'paid_on' => __('Payment date cannot be in the future.'),
            ]);
        }

        $parsedChequeDate = null;

        if ($rawChequeDate !== null) {
            $parsedChequeDate = CarbonImmutable::createFromFormat('!Y-m-d', $rawChequeDate, IndianDate::TIMEZONE);

            if (! $parsedChequeDate instanceof CarbonImmutable || $parsedChequeDate->toDateString() !== $rawChequeDate) {
                throw ValidationException::withMessages([
                    'cheque_date' => __('Cheque / DD date must be a valid calendar date.'),
                ]);
            }
        }

        if ($manualAllocations !== null) {
            $seenChargeIds = [];

            foreach ($manualAllocations as $index => $entry) {
                $chargeId = trim($entry['fee_charge_id']);

                if ($chargeId === '') {
                    throw ValidationException::withMessages([
                        "allocations.{$index}" => __('Each allocation line requires a valid fee charge.'),
                    ]);
                }

                if ($entry['amount_paise'] < 0) {
                    throw ValidationException::withMessages([
                        "allocations.{$chargeId}" => __('Allocation amounts cannot be negative.'),
                    ]);
                }

                if (isset($seenChargeIds[$chargeId])) {
                    throw ValidationException::withMessages([
                        'allocations' => __('Duplicate fee charge specified in manual allocations.'),
                    ]);
                }

                $seenChargeIds[$chargeId] = true;
            }
        }

        return [
            'paid_on' => $parsedPaidOn,
            'idempotency_key' => $trimmedKey,
            'reference' => $cleanReference,
            'bank_name' => $cleanBankName,
            'cheque_date' => $parsedChequeDate,
            'remarks' => $cleanRemarks,
        ];
    }

    /**
     * Allocate payment automatically starting from the earliest due charges.
     *
     * @param  Collection<int, FeeCharge>  $owingCharges
     * @return list<array{charge: FeeCharge, amount_paise: int}>
     */
    private function buildAutoAllocationPlan(Collection $owingCharges, int $amountPaise): array
    {
        $remaining = $amountPaise;

        /** @var list<array{charge: FeeCharge, amount_paise: int}> $plan */
        $plan = [];

        foreach ($owingCharges as $charge) {
            if ($remaining <= 0) {
                break;
            }

            $owed = $charge->owedPaise();

            if ($owed <= 0) {
                continue;
            }

            $allocate = min($remaining, $owed);
            $plan[] = [
                'charge' => $charge,
                'amount_paise' => $allocate,
            ];
            $remaining -= $allocate;
        }

        return $plan;
    }

    /**
     * Validate and map manual charge-level allocations so they sum strictly to the payment amount.
     *
     * @param  Collection<int, FeeCharge>  $owingCharges
     * @param  list<array{fee_charge_id: string, amount_paise: int}>  $manualAllocations
     * @return list<array{charge: FeeCharge, amount_paise: int}>
     */
    private function buildManualAllocationPlan(Collection $owingCharges, array $manualAllocations, int $amountPaise): array
    {
        $chargesById = $owingCharges->keyBy('id');

        /** @var list<array{charge: FeeCharge, amount_paise: int}> $plan */
        $plan = [];
        $sum = 0;

        foreach ($manualAllocations as $entry) {
            $allocPaise = $entry['amount_paise'];

            if ($allocPaise === 0) {
                continue;
            }

            $chargeId = trim($entry['fee_charge_id']);

            /** @var FeeCharge|null $charge */
            $charge = $chargesById->get($chargeId);

            if (! $charge instanceof FeeCharge) {
                throw ValidationException::withMessages([
                    "allocations.{$chargeId}" => __('One or more allocated charges are paid, cancelled, or do not belong to this enrollment.'),
                ]);
            }

            $owed = $charge->owedPaise();

            if ($allocPaise > $owed) {
                throw ValidationException::withMessages([
                    "allocations.{$chargeId}" => __('Allocation (:alloc) exceeds charge balance (:owed).', [
                        'alloc' => Money::format($allocPaise),
                        'owed' => Money::format($owed),
                    ]),
                ]);
            }

            $plan[] = [
                'charge' => $charge,
                'amount_paise' => $allocPaise,
            ];
            $sum += $allocPaise;
        }

        if ($plan === [] || $sum !== $amountPaise) {
            throw ValidationException::withMessages([
                'allocations' => __('Allocated total (:allocated) must equal the receipt amount (:total).', [
                    'allocated' => Money::format($sum),
                    'total' => Money::format($amountPaise),
                ]),
            ]);
        }

        return $plan;
    }
}
