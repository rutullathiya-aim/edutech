<?php

namespace App\Livewire\Fees;

use App\Actions\Fees\CollectFeePayment;
use App\Actions\Fees\Data\CancelFeeReceiptResult;
use App\Enums\PaymentMode;
use App\Livewire\Fees\Concerns\InteractsWithReceiptCancellation;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeReceipt;
use App\Models\School;
use App\Models\User;
use App\Support\LikePattern;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Keyboard-first fee counter collection screen with automatic oldest-first or manual charge allocation.
 *
 * @property-read School $school
 * @property-read bool $canBackdateAnyOpenYear
 * @property-read bool $canCancelReceipts
 * @property-read Collection<int, Enrollment> $searchEnrollments
 * @property-read Enrollment|null $selectedEnrollment
 * @property-read Collection<int, FeeCharge> $owingCharges
 * @property-read Collection<int, FeeReceipt> $recentReceipts
 * @property-read Collection<int, FeeHead> $activeFeeHeads
 * @property-read bool $canAddBounceChargeOnCancel
 * @property-read array{total_owed_paise: int, payment_paise: int|null, allocated_paise: int, per_charge: array<string, int>, parse_error: bool} $allocationPreview
 */
#[Title('Collect fees')]
class Collect extends Component
{
    use InteractsWithReceiptCancellation;

    #[Locked]
    public string $idempotencyKey = '';

    #[Locked]
    public string $selectedEnrollmentId = '';

    #[Locked]
    public ?string $lastReceiptId = null;

    #[Locked]
    public ?string $lastReceiptNumber = null;

    #[Locked]
    public ?int $lastReceiptAmountPaise = null;

    #[Url(as: 'enrollment')]
    public string $enrollmentQueryId = '';

    public string $search = '';

    public string $amountInput = '';

    public string $allocationMode = 'auto';

    /**
     * Manual rupee allocations keyed by fee_charge_id.
     *
     * @var array<string, string>
     */
    public array $manualInputs = [];

    public string $paymentMode = PaymentMode::Cash->value;

    public string $paidOn = '';

    public string $reference = '';

    public string $bankName = '';

    public string $chequeDate = '';

    public string $remarks = '';

    /**
     * Re-authorize fee collection access on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeReceipt::class);
    }

    /**
     * Authorize collection access, initialize a fresh locked idempotency key, and load optional preselected enrollment.
     */
    public function mount(): void
    {
        $this->idempotencyKey = strtolower((string) Str::ulid());
        $this->paidOn = $this->school->today()->toDateString();

        if ($this->enrollmentQueryId !== '' && Str::isUlid($this->enrollmentQueryId)) {
            $enrollment = Enrollment::query()->find($this->enrollmentQueryId);

            if ($enrollment instanceof Enrollment) {
                $this->selectEnrollment($enrollment->id);
            }
        }
    }

    /**
     * Seed manual inputs from the current oldest-first allocation when switching to manual allocation mode.
     */
    public function updatedAllocationMode(): void
    {
        if (! in_array($this->allocationMode, ['auto', 'manual'], true)) {
            $this->allocationMode = 'auto';
        }

        if ($this->allocationMode === 'manual') {
            $preview = $this->allocationPreview['per_charge'];
            $seeded = [];

            foreach ($this->owingCharges as $charge) {
                $paise = $preview[$charge->id] ?? 0;
                $seeded[$charge->id] = $paise > 0 ? Money::toRupeeInput($paise) : '';
            }

            $this->manualInputs = $seeded;
        }

        unset($this->allocationPreview);
    }

    /**
     * Recalculate total payment amount cleanly when manual per-charge inputs are edited.
     */
    public function updatedManualInputs(): void
    {
        if ($this->allocationMode !== 'manual') {
            return;
        }

        $sum = 0;

        foreach ($this->owingCharges as $charge) {
            $raw = trim((string) ($this->manualInputs[$charge->id] ?? ''));

            if ($raw === '') {
                continue;
            }

            try {
                $sum += Money::toPaise($raw);
            } catch (InvalidArgumentException) {
                unset($this->allocationPreview);

                return;
            }
        }

        $this->amountInput = $sum > 0 ? Money::toRupeeInput($sum) : '';
        unset($this->allocationPreview);
    }

    /**
     * Clear irrelevant conditional mode fields cleanly when changing payment mode.
     */
    public function updatedPaymentMode(): void
    {
        $mode = PaymentMode::tryFrom($this->paymentMode) ?? PaymentMode::Cash;

        if ($mode === PaymentMode::Cash) {
            $this->reference = '';
            $this->bankName = '';
            $this->chequeDate = '';
        } elseif (! $mode->requiresInstrumentDetails()) {
            $this->chequeDate = '';

            if ($mode !== PaymentMode::BankTransfer) {
                $this->bankName = '';
            }
        }

        $this->resetValidation(['reference', 'bankName', 'chequeDate']);
    }

    /**
     * Select an enrollment for fee collection and initialize a fresh form token and full-balance default.
     */
    public function selectEnrollment(mixed $enrollmentId): void
    {
        if (! is_string($enrollmentId) || ! Str::isUlid($enrollmentId)) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollmentId]);
        }

        $enrollment = Enrollment::query()->findOrFail($enrollmentId);

        $this->resetValidation();
        $this->selectedEnrollmentId = $enrollment->id;
        $this->idempotencyKey = strtolower((string) Str::ulid());
        $this->allocationMode = 'auto';
        $this->manualInputs = [];
        $this->lastReceiptId = null;
        $this->lastReceiptNumber = null;
        $this->lastReceiptAmountPaise = null;

        $this->clearEnrollmentCaches();

        $totalOwed = 0;

        foreach ($this->owingCharges as $charge) {
            $totalOwed += $charge->owedPaise();
        }

        $this->amountInput = $totalOwed > 0 ? Money::toRupeeInput($totalOwed) : '';
    }

    /**
     * Select the top matching search result cleanly when pressing Enter in the search box.
     */
    public function selectFirstSearchResult(): void
    {
        $first = $this->searchEnrollments->first();

        if ($first instanceof Enrollment) {
            $this->selectEnrollment($first->id);
        }
    }

    /**
     * Prefill the full outstanding balance into the payment amount input.
     */
    public function fillFullBalance(): void
    {
        $totalOwed = $this->allocationPreview['total_owed_paise'];
        $this->amountInput = $totalOwed > 0 ? Money::toRupeeInput($totalOwed) : '';

        if ($this->allocationMode === 'manual') {
            foreach ($this->owingCharges as $charge) {
                $this->manualInputs[$charge->id] = Money::toRupeeInput($charge->owedPaise());
            }
        }

        unset($this->allocationPreview);
    }

    /**
     * Record a fee payment via CollectFeePayment using the form's locked idempotency key.
     */
    public function collectPayment(CollectFeePayment $collectFeePayment): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('create', FeeReceipt::class);

        $enrollment = $this->selectedEnrollment;

        if (! $enrollment instanceof Enrollment) {
            throw ValidationException::withMessages([
                'search' => __('Select a student enrollment first.'),
            ]);
        }

        $rawAmount = trim($this->amountInput);

        try {
            $amountPaise = Money::toPaise($rawAmount);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'amountInput' => __('Enter a valid payment amount in rupees (e.g. 5000 or 5,000.50).'),
            ]);
        }

        $mode = PaymentMode::tryFrom($this->paymentMode) ?? PaymentMode::Cash;

        $manualAllocations = null;

        if ($this->allocationMode === 'manual') {
            $manualAllocations = [];

            foreach ($this->owingCharges as $charge) {
                $rawCell = trim((string) ($this->manualInputs[$charge->id] ?? ''));

                if ($rawCell === '') {
                    continue;
                }

                try {
                    $cellPaise = Money::toPaise($rawCell);
                } catch (InvalidArgumentException) {
                    throw ValidationException::withMessages([
                        "manualInputs.{$charge->id}" => __('Enter a valid rupee amount.'),
                    ]);
                }

                if ($cellPaise > 0) {
                    $manualAllocations[] = [
                        'fee_charge_id' => $charge->id,
                        'amount_paise' => $cellPaise,
                    ];
                }
            }
        }

        try {
            $receipt = $collectFeePayment->handle(
                actor: $actor,
                enrollment: $enrollment,
                amountPaise: $amountPaise,
                paymentMode: $mode,
                paidOn: $this->paidOn,
                idempotencyKey: $this->idempotencyKey,
                manualAllocations: $manualAllocations,
                reference: $this->reference !== '' ? $this->reference : null,
                bankName: $this->bankName !== '' ? $this->bankName : null,
                chequeDate: $this->chequeDate !== '' ? $this->chequeDate : null,
                remarks: $this->remarks !== '' ? $this->remarks : null,
            );
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                if (str_starts_with($key, 'allocations.')) {
                    $chargeId = substr($key, strlen('allocations.'));
                    $mapped["manualInputs.{$chargeId}"] = $messages;

                    continue;
                }

                $targetKey = match ($key) {
                    'amount_paise' => 'amountInput',
                    'paid_on' => 'paidOn',
                    'payment_mode' => 'paymentMode',
                    'bank_name' => 'bankName',
                    'cheque_date' => 'chequeDate',
                    default => $key,
                };
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->lastReceiptId = $receipt->id;
        $this->lastReceiptNumber = $receipt->receipt_number_formatted;
        $this->lastReceiptAmountPaise = $receipt->amount_paise;
        $this->idempotencyKey = strtolower((string) Str::ulid());
        $this->allocationMode = 'auto';
        $this->manualInputs = [];
        $this->reference = '';
        $this->bankName = '';
        $this->chequeDate = '';
        $this->remarks = '';

        $this->clearEnrollmentCaches();
        unset($this->searchEnrollments);

        $remainingOwed = 0;

        foreach ($this->owingCharges as $charge) {
            $remainingOwed += $charge->owedPaise();
        }

        $this->amountInput = $remainingOwed > 0 ? Money::toRupeeInput($remainingOwed) : '';

        Flux::toast(
            variant: 'success',
            text: __('Receipt :number recorded (:amount).', [
                'number' => $receipt->receipt_number_formatted,
                'amount' => Money::format($receipt->amount_paise),
            ]),
        );
    }

    /**
     * Resolve the active tenant school.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Determine whether the actor may backdate receipts beyond 7 days into any open academic year.
     */
    #[Computed]
    public function canBackdateAnyOpenYear(): bool
    {
        return auth()->user()?->can('backdatePayment', FeeReceipt::class) ?? false;
    }

    /**
     * Search student enrollments with computed pending fee balance (ordering owing arrears first).
     *
     * @return Collection<int, Enrollment>
     */
    #[Computed]
    public function searchEnrollments(): Collection
    {
        $like = LikePattern::escaped($this->search);

        return Enrollment::query()
            ->select('enrollments.*')
            ->addSelect([
                'balance_paise' => FeeCharge::query()
                    ->selectRaw('COALESCE(SUM(amount_paise - concession_paise - paid_paise), 0)')
                    ->whereColumn('fee_charges.enrollment_id', 'enrollments.id')
                    ->whereNull('fee_charges.cancelled_at'),
            ])
            ->when($like !== null, static function ($query) use ($like): void {
                $query->whereHas('student', static function ($studentQuery) use ($like): void {
                    $studentQuery->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("admission_no LIKE ? ESCAPE '!'", [$like]);
                });
            })
            ->with([
                'student:id,school_id,admission_no,name',
                'academicYear:id,school_id,name,is_current,starts_on',
                'section:id,school_id,class_id,name',
                'section.schoolClass:id,school_id,name,sort_order',
            ])
            ->join('academic_years as ay_sort', static function ($join): void {
                $join->on('ay_sort.id', '=', 'enrollments.academic_year_id')
                    ->on('ay_sort.school_id', '=', 'enrollments.school_id');
            })
            ->join('students as st_sort', static function ($join): void {
                $join->on('st_sort.id', '=', 'enrollments.student_id')
                    ->on('st_sort.school_id', '=', 'enrollments.school_id');
            })
            ->orderByRaw('CASE WHEN COALESCE((SELECT SUM(fc.amount_paise - fc.concession_paise - fc.paid_paise) FROM fee_charges fc WHERE fc.enrollment_id = enrollments.id AND fc.cancelled_at IS NULL), 0) > 0 THEN 0 ELSE 1 END')
            ->orderBy('ay_sort.starts_on')
            ->orderBy('st_sort.name')
            ->limit(10)
            ->get();
    }

    /**
     * Resolve the currently selected student enrollment record.
     */
    #[Computed]
    public function selectedEnrollment(): ?Enrollment
    {
        if ($this->selectedEnrollmentId === '' || ! Str::isUlid($this->selectedEnrollmentId)) {
            return null;
        }

        return Enrollment::query()
            ->with([
                'student:id,school_id,admission_no,name',
                'academicYear:id,school_id,name,is_current,closed_at,starts_on',
                'section:id,school_id,class_id,name',
                'section.schoolClass:id,school_id,name',
            ])
            ->find($this->selectedEnrollmentId);
    }

    /**
     * Load owing fee charges on the selected enrollment ordered oldest-due-first.
     *
     * @return Collection<int, FeeCharge>
     */
    #[Computed]
    public function owingCharges(): Collection
    {
        $enrollment = $this->selectedEnrollment;

        if (! $enrollment instanceof Enrollment) {
            return new Collection;
        }

        return FeeCharge::query()
            ->where('enrollment_id', $enrollment->id)
            ->whereNull('cancelled_at')
            ->whereRaw('(amount_paise - concession_paise - paid_paise) > 0')
            ->with([
                'feeHead:id,school_id,name,code,sort_order',
                'installment:id,school_id,name,sort_order',
            ])
            ->get()
            ->sortBy(static fn (FeeCharge $charge): string => sprintf(
                '%s-%05d-%s',
                $charge->due_date->toDateString(),
                $charge->feeHead->sort_order,
                $charge->id,
            ))
            ->values();
    }

    /**
     * Load the most recent receipts issued for the selected enrollment.
     *
     * @return Collection<int, FeeReceipt>
     */
    #[Computed]
    public function recentReceipts(): Collection
    {
        $enrollment = $this->selectedEnrollment;

        if (! $enrollment instanceof Enrollment) {
            return new Collection;
        }

        return FeeReceipt::query()
            ->where('enrollment_id', $enrollment->id)
            ->with(['collectedBy:id,name', 'academicYear:id,name,closed_at'])
            ->orderByDesc('paid_on')
            ->orderByDesc('receipt_number')
            ->limit(10)
            ->get();
    }

    /**
     * Compute live per-charge allocation preview and totals for the receipt form.
     *
     * @return array{
     *     total_owed_paise: int,
     *     payment_paise: int|null,
     *     allocated_paise: int,
     *     per_charge: array<string, int>,
     *     parse_error: bool,
     * }
     */
    #[Computed]
    public function allocationPreview(): array
    {
        $totalOwed = 0;

        foreach ($this->owingCharges as $charge) {
            $totalOwed += $charge->owedPaise();
        }

        $paymentPaise = null;
        $parseError = false;
        $trimmedAmount = trim($this->amountInput);

        if ($trimmedAmount !== '') {
            try {
                $paymentPaise = Money::toPaise($trimmedAmount);
            } catch (InvalidArgumentException) {
                $parseError = true;
            }
        }

        /** @var array<string, int> $perCharge */
        $perCharge = [];
        $allocatedTotal = 0;

        if ($this->allocationMode === 'manual') {
            foreach ($this->owingCharges as $charge) {
                $raw = trim((string) ($this->manualInputs[$charge->id] ?? ''));

                if ($raw === '') {
                    $perCharge[$charge->id] = 0;

                    continue;
                }

                try {
                    $paise = Money::toPaise($raw);
                } catch (InvalidArgumentException) {
                    $parseError = true;
                    $paise = 0;
                }

                $perCharge[$charge->id] = $paise;
                $allocatedTotal += $paise;
            }
        } elseif ($paymentPaise !== null && $paymentPaise > 0) {
            $remaining = min($paymentPaise, $totalOwed);

            foreach ($this->owingCharges as $charge) {
                if ($remaining <= 0) {
                    $perCharge[$charge->id] = 0;

                    continue;
                }

                $allocate = min($remaining, $charge->owedPaise());
                $perCharge[$charge->id] = $allocate;
                $allocatedTotal += $allocate;
                $remaining -= $allocate;
            }
        }

        return [
            'total_owed_paise' => $totalOwed,
            'payment_paise' => $paymentPaise,
            'allocated_paise' => $allocatedTotal,
            'per_charge' => $perCharge,
            'parse_error' => $parseError,
        ];
    }

    /**
     * Render the fee collection screen.
     */
    public function render(): View
    {
        return view('livewire.fees.collect');
    }

    /**
     * Restrict receipt cancellation lookup to receipts belonging to the selected enrollment when active.
     *
     * @throws ModelNotFoundException<FeeReceipt>
     */
    protected function findCancellableReceiptOrFail(mixed $receiptId): FeeReceipt
    {
        if (! is_string($receiptId) || ! Str::isUlid($receiptId)) {
            throw (new ModelNotFoundException)->setModel(FeeReceipt::class, [$receiptId]);
        }

        return FeeReceipt::query()
            ->when(
                $this->selectedEnrollmentId !== '',
                fn ($query) => $query->where('enrollment_id', $this->selectedEnrollmentId),
            )
            ->findOrFail($receiptId);
    }

    /**
     * Refresh owing balances and receipt list after cancelling a receipt.
     */
    protected function afterReceiptCancelled(CancelFeeReceiptResult $result): void
    {
        $this->clearEnrollmentCaches();
        unset($this->searchEnrollments);

        $remainingOwed = 0;

        foreach ($this->owingCharges as $charge) {
            $remainingOwed += $charge->owedPaise();
        }

        $this->amountInput = $remainingOwed > 0 ? Money::toRupeeInput($remainingOwed) : '';
    }

    /**
     * Clear enrollment-scoped computed caches cleanly after selection or payment mutations.
     */
    private function clearEnrollmentCaches(): void
    {
        unset($this->selectedEnrollment, $this->owingCharges, $this->recentReceipts, $this->allocationPreview);
    }
}
