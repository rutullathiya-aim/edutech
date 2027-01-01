<?php

namespace App\Livewire\Fees;

use App\Actions\Fees\ApplyLateFees;
use App\Actions\Fees\CollectFeePayment;
use App\Actions\Fees\Data\ApplyLateFeesResult;
use App\Concerns\NormalizesFormInput;
use App\Enums\PaymentMode;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeReceipt;
use App\Models\School;
use App\Models\User;
use App\Support\LikePattern;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Keyboard-first fee counter collection screen with automatic oldest-first or manual charge allocation.
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read bool $canBackdateAnyOpenYear
 * @property-read bool $canCancelReceipts
 * @property-read PaymentMode $selectedPaymentMode
 * @property-read Collection<int, Enrollment> $searchEnrollments
 * @property-read Enrollment|null $selectedEnrollment
 * @property-read Collection<int, FeeCharge> $owingCharges
 * @property-read list<array{enrollment_id: string, academic_year_name: string, owed_paise: int}> $otherYearDues
 * @property-read Collection<int, FeeReceipt> $recentReceipts
 * @property-read ApplyLateFeesResult|null $pendingLateFee
 * @property-read bool $canAddLateFees
 * @property-read string $lateFeeAsOfDate
 * @property-read array{total_owed_paise: int, payment_paise: int|null, allocated_paise: int, per_charge: array<string, int>, parse_error: bool} $allocationPreview
 */
#[Title('Collect fees')]
class Collect extends Component
{
    use NormalizesFormInput;

    private const int MAX_SEARCH_LENGTH = 100;

    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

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

    /** Enrollment ULID preselected from the URL. Typed mixed because the query string is client input. */
    #[Url(as: 'enrollment', except: '')]
    public mixed $enrollmentQueryId = '';

    /** Student search text. Not locked because it is bound with wire:model.live. */
    public mixed $search = '';

    /** Payment amount in rupees. Not locked because it is bound with wire:model.live. */
    public mixed $amountInput = '';

    /** 'auto' (oldest due first) or 'manual'. Not locked because it is bound with wire:model.live. */
    public mixed $allocationMode = 'auto';

    /** Manual rupee allocations keyed by fee_charge_id. Not locked because the cells are bound with wire:model.live. */
    public mixed $manualInputs = [];

    /** Payment mode value. Not locked because it is bound with wire:model.live. */
    public mixed $paymentMode = PaymentMode::Cash->value;

    /** Payment date (Y-m-d). Not locked because it is bound with wire:model. */
    public mixed $paidOn = '';

    /** Instrument or transaction reference. Not locked because it is bound with wire:model. */
    public mixed $reference = '';

    /** Bank name. Not locked because it is bound with wire:model. */
    public mixed $bankName = '';

    /** Cheque or DD date (Y-m-d). Not locked because it is bound with wire:model. */
    public mixed $chequeDate = '';

    /** Receipt remarks. Not locked because it is bound with wire:model. */
    public mixed $remarks = '';

    /**
     * Re-authorize fee collection access on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeReceipt::class);
    }

    /**
     * Initialize a fresh locked idempotency key and load the enrollment preselected in the URL, if it exists.
     */
    public function mount(): void
    {
        $this->idempotencyKey = strtolower((string) Str::ulid());
        $this->paidOn = $this->school->today()->toDateString();

        $enrollment = is_string($this->enrollmentQueryId) && Str::isUlid($this->enrollmentQueryId)
            ? Enrollment::query()->find($this->enrollmentQueryId)
            : null;

        if ($enrollment instanceof Enrollment) {
            $this->startCollectionFor($enrollment);
        } else {
            $this->enrollmentQueryId = '';
        }
    }

    /**
     * Bound the search text and drop tampered non-string payloads.
     */
    public function updatedSearch(): void
    {
        $this->search = is_string($this->search) ? mb_substr($this->search, 0, self::MAX_SEARCH_LENGTH) : '';
    }

    /**
     * Seed manual inputs from the current oldest-first allocation when switching to manual allocation mode.
     */
    public function updatedAllocationMode(): void
    {
        if ($this->allocationMode !== 'manual') {
            $this->allocationMode = 'auto';
        }

        if ($this->isManualAllocation()) {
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
        if (! is_array($this->manualInputs)) {
            $this->manualInputs = [];
        }

        if (! $this->isManualAllocation()) {
            return;
        }

        $sum = 0;

        foreach ($this->owingCharges as $charge) {
            $raw = $this->manualInputFor($charge->id);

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
        unset($this->selectedPaymentMode);
        $mode = $this->selectedPaymentMode;
        $this->paymentMode = $mode->value;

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
     * Select an enrollment for fee collection.
     *
     * @throws ModelNotFoundException<Enrollment>
     */
    public function selectEnrollment(mixed $enrollmentId): void
    {
        if (! is_string($enrollmentId) || ! Str::isUlid($enrollmentId)) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollmentId]);
        }

        $this->startCollectionFor(Enrollment::query()->findOrFail($enrollmentId));
    }

    /**
     * Re-read balances and receipts after a receipt on this screen was cancelled or found already cancelled.
     */
    #[On(CancelReceiptModal::RECEIPT_CANCELLED_EVENT)]
    public function refreshAfterReceiptCancelled(): void
    {
        $this->clearEnrollmentCaches();
        unset($this->searchEnrollments);
        $this->prefillRemainingBalance();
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

        if ($this->isManualAllocation()) {
            $filled = [];

            foreach ($this->owingCharges as $charge) {
                $filled[$charge->id] = Money::toRupeeInput($charge->owedPaise());
            }

            $this->manualInputs = $filled;
        }

        unset($this->allocationPreview);
    }

    /**
     * Add the late fees the selected student owes as of the payment date, under the school's late fee head.
     */
    public function addLateFee(ApplyLateFees $applyLateFees): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('create', FeeCharge::class);

        $enrollment = $this->selectedEnrollment;

        if (! $enrollment instanceof Enrollment) {
            return;
        }

        try {
            $result = $applyLateFees->handleForEnrollment($actor, $enrollment, $this->lateFeeAsOfDate);
        } catch (ValidationException $exception) {
            Flux::toast(variant: 'danger', text: collect($exception->errors())->flatten()->first() ?? __('Late fees could not be added.'));

            return;
        }

        $this->clearEnrollmentCaches();
        $this->prefillRemainingBalance();

        if (! $result->hasChanges()) {
            Flux::toast(text: __('No late fee is due for this student.'));

            return;
        }

        Flux::toast(variant: 'success', text: __('Late fee of :amount added.', ['amount' => Money::format($result->totalAmountPaise)]));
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

        $enrollment = $this->selectedEnrollment;

        if (! $enrollment instanceof Enrollment) {
            throw ValidationException::withMessages([
                'search' => __('Select a student enrollment first.'),
            ]);
        }

        $amountPaise = $this->paiseInput(
            $this->amountInput,
            'amountInput',
            __('Enter a valid payment amount in rupees (e.g. 5000 or 5,000.50).'),
        );

        $manualAllocations = null;

        if ($this->isManualAllocation()) {
            $manualAllocations = [];

            foreach ($this->owingCharges as $charge) {
                $rawCell = $this->manualInputFor($charge->id);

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
                paymentMode: $this->selectedPaymentMode,
                paidOn: $this->stringInput($this->paidOn),
                idempotencyKey: $this->idempotencyKey,
                manualAllocations: $manualAllocations,
                reference: $this->optionalTextInput($this->reference),
                bankName: $this->optionalTextInput($this->bankName),
                chequeDate: $this->optionalTextInput($this->chequeDate),
                remarks: $this->optionalTextInput($this->remarks),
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
        $this->prefillRemainingBalance();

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
     * Load the current academic year for the header, caching null lookups within the request.
     */
    #[Computed]
    public function currentAcademicYear(): ?AcademicYear
    {
        if (! $this->currentAcademicYearLoaded) {
            $this->resolvedCurrentAcademicYear = AcademicYear::query()
                ->current()
                ->first(['id', 'name']);
            $this->currentAcademicYearLoaded = true;
        }

        return $this->resolvedCurrentAcademicYear;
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
     * Determine whether the signed-in user may cancel fee receipts.
     */
    #[Computed]
    public function canCancelReceipts(): bool
    {
        return auth()->user()?->can('cancel', FeeReceipt::class) ?? false;
    }

    /**
     * Resolve the chosen payment mode, falling back to cash for a tampered value.
     */
    #[Computed]
    public function selectedPaymentMode(): PaymentMode
    {
        return is_string($this->paymentMode)
            ? (PaymentMode::tryFrom($this->paymentMode) ?? PaymentMode::Cash)
            : PaymentMode::Cash;
    }

    /**
     * Search student enrollments with their pending fee balance, owing enrollments first. A blank search runs no query.
     *
     * @return Collection<int, Enrollment>
     */
    #[Computed]
    public function searchEnrollments(): Collection
    {
        $like = LikePattern::escaped($this->stringInput($this->search));

        if ($like === null) {
            return new Collection;
        }

        return Enrollment::query()
            ->select('enrollments.*')
            ->addSelect([
                'balance_paise' => FeeCharge::query()
                    ->selectRaw('COALESCE(SUM(amount_paise - concession_paise - paid_paise), 0)')
                    ->whereColumn('fee_charges.enrollment_id', 'enrollments.id')
                    ->whereNull('fee_charges.cancelled_at'),
            ])
            ->whereHas('student', static function ($studentQuery) use ($like): void {
                $studentQuery->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("admission_no LIKE ? ESCAPE '!'", [$like]);
            })
            ->with([
                'student:id,school_id,admission_no,name,photo_path',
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
            ->orderByRaw('balance_paise > 0 DESC')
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
                'student:id,school_id,admission_no,name,photo_path',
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
     * List what the selected student still owes on enrollments of other academic years, oldest year first, so the
     * counter can collect arrears without searching again.
     *
     * @return list<array{enrollment_id: string, academic_year_name: string, owed_paise: int}>
     */
    #[Computed]
    public function otherYearDues(): array
    {
        $enrollment = $this->selectedEnrollment;

        if (! $enrollment instanceof Enrollment) {
            return [];
        }

        $owedRows = FeeCharge::query()
            ->join('enrollments', 'enrollments.id', '=', 'fee_charges.enrollment_id')
            ->join('academic_years', 'academic_years.id', '=', 'fee_charges.academic_year_id')
            ->where('enrollments.school_id', $enrollment->school_id)
            ->where('academic_years.school_id', $enrollment->school_id)
            ->where('enrollments.student_id', $enrollment->student_id)
            ->where('fee_charges.enrollment_id', '<>', $enrollment->id)
            ->whereNull('fee_charges.cancelled_at')
            ->groupBy('fee_charges.enrollment_id', 'academic_years.name', 'academic_years.starts_on')
            ->havingRaw('SUM(fee_charges.amount_paise - fee_charges.concession_paise - fee_charges.paid_paise) > 0')
            ->orderBy('academic_years.starts_on')
            ->selectRaw('fee_charges.enrollment_id, academic_years.name as academic_year_name, SUM(fee_charges.amount_paise - fee_charges.concession_paise - fee_charges.paid_paise) as owed_paise')
            ->toBase()
            ->get();

        $dues = [];

        foreach ($owedRows as $row) {
            $dues[] = [
                'enrollment_id' => (string) $row->enrollment_id,
                'academic_year_name' => (string) $row->academic_year_name,
                'owed_paise' => (int) $row->owed_paise,
            ];
        }

        return $dues;
    }

    /**
     * Determine whether the signed-in user may add late fees at the counter.
     */
    #[Computed]
    public function canAddLateFees(): bool
    {
        return auth()->user()?->can('create', FeeCharge::class) ?? false;
    }

    /**
     * The date late fees are measured to: the payment date when it is a valid past date, otherwise today.
     */
    #[Computed]
    public function lateFeeAsOfDate(): string
    {
        $today = $this->school->today();
        $paidOn = is_string($this->paidOn) ? trim($this->paidOn) : '';
        $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidOn) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $paidOn) : null;

        if (! $parsed instanceof CarbonImmutable || $parsed->toDateString() !== $paidOn || $parsed->greaterThan($today)) {
            return $today->toDateString();
        }

        return $paidOn;
    }

    /**
     * Preview the late fee the selected student owes but has not been charged yet, for the counter notice.
     *
     * Null when the user cannot add late fees, nothing is due, or the school has no late fee head.
     */
    #[Computed]
    public function pendingLateFee(): ?ApplyLateFeesResult
    {
        $actor = auth()->user();
        $enrollment = $this->selectedEnrollment;

        if (! $actor instanceof User || ! $enrollment instanceof Enrollment || ! $this->canAddLateFees) {
            return null;
        }

        $result = app(ApplyLateFees::class)->previewForEnrollment($actor, $enrollment, $this->lateFeeAsOfDate);

        return $result instanceof ApplyLateFeesResult && $result->hasChanges() ? $result : null;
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
        $trimmedAmount = trim($this->stringInput($this->amountInput));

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

        if ($this->isManualAllocation()) {
            foreach ($this->owingCharges as $charge) {
                $raw = $this->manualInputFor($charge->id);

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
     * Make an enrollment the collection target with a fresh form token and its full balance as the default amount.
     */
    private function startCollectionFor(Enrollment $enrollment): void
    {
        $this->resetValidation();
        $this->selectedEnrollmentId = $enrollment->id;
        $this->idempotencyKey = strtolower((string) Str::ulid());
        $this->allocationMode = 'auto';
        $this->manualInputs = [];
        $this->lastReceiptId = null;
        $this->lastReceiptNumber = null;
        $this->lastReceiptAmountPaise = null;

        $this->clearEnrollmentCaches();
        $this->prefillRemainingBalance();
    }

    /**
     * Put the selected enrollment's remaining balance into the amount input.
     */
    private function prefillRemainingBalance(): void
    {
        $remainingOwed = 0;

        foreach ($this->owingCharges as $charge) {
            $remainingOwed += $charge->owedPaise();
        }

        $this->amountInput = $remainingOwed > 0 ? Money::toRupeeInput($remainingOwed) : '';
    }

    /**
     * Determine whether the payment is allocated per charge by hand.
     */
    private function isManualAllocation(): bool
    {
        return $this->allocationMode === 'manual';
    }

    /**
     * Read one manual allocation cell as trimmed text.
     */
    private function manualInputFor(string $chargeId): string
    {
        $value = is_array($this->manualInputs) ? ($this->manualInputs[$chargeId] ?? '') : '';

        return trim($this->stringInput($value));
    }

    /**
     * Read an optional text input, turning blanks into null.
     */
    private function optionalTextInput(mixed $value): ?string
    {
        $text = $this->stringInput($value);

        return $text !== '' ? $text : null;
    }

    /**
     * Clear enrollment-scoped computed caches cleanly after selection or payment mutations.
     */
    private function clearEnrollmentCaches(): void
    {
        unset($this->selectedEnrollment, $this->owingCharges, $this->otherYearDues, $this->recentReceipts, $this->allocationPreview, $this->pendingLateFee, $this->lateFeeAsOfDate);
    }
}
