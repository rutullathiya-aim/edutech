<?php

namespace App\Actions\Fees\Reports;

use App\Models\FeeHead;
use App\Models\FeeReceipt;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Split the money collected in a date range by fee head, as the accounts office posts it to ledger heads.
 *
 * Collected is what non-cancelled receipts dated in the range paid towards each head; refunded is what non-cancelled
 * refund vouchers dated in the range paid back against it. The collected total matches the Day Book for the same range.
 */
class GetHeadWiseCollectionReport
{
    /**
     * Maximum inclusive calendar days in one head-wise report: one academic year.
     */
    public const int MAX_DAYS = 366;

    /**
     * Total collections and refunds per fee head for the inclusive date range.
     *
     * @return array{
     *     start_date: string,
     *     end_date: string,
     *     rows: list<array{
     *         fee_head_id: string,
     *         fee_head_name: string,
     *         fee_head_code: string,
     *         category_label: string,
     *         receipts_count: int,
     *         collected_paise: int,
     *         refunded_paise: int,
     *         net_paise: int,
     *     }>,
     *     totals: array{collected_paise: int, refunded_paise: int, net_paise: int},
     * }
     *
     * @throws ValidationException
     */
    public function handle(User $actor, CarbonInterface|string $startDate, CarbonInterface|string $endDate): array
    {
        $school = CurrentSchool::getOrFail();

        Gate::forUser($actor)->authorize('viewAny', FeeReceipt::class);

        [$startStr, $endStr] = $this->parseDateRange($startDate, $endDate);
        $endNextStr = CarbonImmutable::parse($endStr)->addDay()->toDateString();

        $collectedByHead = DB::table('fee_receipt_allocations')
            ->join('fee_receipts', 'fee_receipts.id', '=', 'fee_receipt_allocations.fee_receipt_id')
            ->join('fee_charges', 'fee_charges.id', '=', 'fee_receipt_allocations.fee_charge_id')
            ->where('fee_receipt_allocations.school_id', $school->id)
            ->where('fee_receipts.school_id', $school->id)
            ->whereNull('fee_receipts.cancelled_at')
            ->where('fee_receipts.paid_on', '>=', $startStr)
            ->where('fee_receipts.paid_on', '<', $endNextStr)
            ->groupBy('fee_charges.fee_head_id')
            ->selectRaw('fee_charges.fee_head_id, COUNT(DISTINCT fee_receipts.id) as receipts_count, COALESCE(SUM(fee_receipt_allocations.amount_paise), 0) as collected_paise')
            ->get()
            ->keyBy('fee_head_id');

        $refundedByHead = DB::table('fee_refund_lines')
            ->join('fee_refunds', 'fee_refunds.id', '=', 'fee_refund_lines.fee_refund_id')
            ->join('fee_charges', 'fee_charges.id', '=', 'fee_refund_lines.fee_charge_id')
            ->where('fee_refund_lines.school_id', $school->id)
            ->where('fee_refunds.school_id', $school->id)
            ->whereNull('fee_refunds.cancelled_at')
            ->where('fee_refunds.refunded_on', '>=', $startStr)
            ->where('fee_refunds.refunded_on', '<', $endNextStr)
            ->groupBy('fee_charges.fee_head_id')
            ->selectRaw('fee_charges.fee_head_id, COALESCE(SUM(fee_refund_lines.amount_paise), 0) as refunded_paise')
            ->get()
            ->keyBy('fee_head_id');

        $headIdsWithMoney = $collectedByHead->keys()->merge($refundedByHead->keys())->map(static fn (mixed $id): string => (string) $id)->unique()->values()->all();

        $feeHeads = FeeHead::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $school->id)
            ->where(static function ($query) use ($headIdsWithMoney): void {
                $query->where('is_active', true)->orWhereIn('id', $headIdsWithMoney);
            })
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'school_id', 'name', 'code', 'category', 'sort_order']);

        $rows = [];
        $totalCollected = 0;
        $totalRefunded = 0;

        foreach ($feeHeads as $feeHead) {
            $collected = $collectedByHead->get($feeHead->id);
            $refunded = $refundedByHead->get($feeHead->id);
            $collectedPaise = $collected !== null ? (int) $collected->collected_paise : 0;
            $refundedPaise = $refunded !== null ? (int) $refunded->refunded_paise : 0;

            $rows[] = [
                'fee_head_id' => $feeHead->id,
                'fee_head_name' => $feeHead->name,
                'fee_head_code' => $feeHead->code,
                'category_label' => $feeHead->category->label(),
                'receipts_count' => $collected !== null ? (int) $collected->receipts_count : 0,
                'collected_paise' => $collectedPaise,
                'refunded_paise' => $refundedPaise,
                'net_paise' => $collectedPaise - $refundedPaise,
            ];

            $totalCollected += $collectedPaise;
            $totalRefunded += $refundedPaise;
        }

        return [
            'start_date' => $startStr,
            'end_date' => $endStr,
            'rows' => $rows,
            'totals' => [
                'collected_paise' => $totalCollected,
                'refunded_paise' => $totalRefunded,
                'net_paise' => $totalCollected - $totalRefunded,
            ],
        ];
    }

    /**
     * Validate YYYY-MM-DD bounds and the one-year range limit.
     *
     * @return array{0: string, 1: string}
     *
     * @throws ValidationException
     */
    private function parseDateRange(CarbonInterface|string $startDate, CarbonInterface|string $endDate): array
    {
        $rawStart = $startDate instanceof CarbonInterface ? $startDate->toDateString() : trim($startDate);
        $rawEnd = $endDate instanceof CarbonInterface ? $endDate->toDateString() : trim($endDate);

        Validator::make(
            ['start_date' => $rawStart, 'end_date' => $rawEnd],
            ['start_date' => ['bail', 'required', 'date_format:Y-m-d'], 'end_date' => ['bail', 'required', 'date_format:Y-m-d']],
            [
                'start_date.required' => __('Please choose a from date.'),
                'end_date.required' => __('Please choose a to date.'),
                'start_date.date_format' => __('From date must be in YYYY-MM-DD format.'),
                'end_date.date_format' => __('To date must be in YYYY-MM-DD format.'),
            ],
        )->validate();

        $start = CarbonImmutable::createFromFormat('!Y-m-d', $rawStart);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $rawEnd);

        if (! $start instanceof CarbonImmutable || $start->toDateString() !== $rawStart) {
            throw ValidationException::withMessages(['start_date' => __('Please choose a valid from date.')]);
        }

        if (! $end instanceof CarbonImmutable || $end->toDateString() !== $rawEnd) {
            throw ValidationException::withMessages(['end_date' => __('Please choose a valid to date.')]);
        }

        if ($start->greaterThan($end)) {
            throw ValidationException::withMessages(['end_date' => __('End date must be on or after the start date.')]);
        }

        if (((int) $start->diffInDays($end)) + 1 > self::MAX_DAYS) {
            throw ValidationException::withMessages([
                'end_date' => __('The head-wise collection report covers up to :days days (one year).', ['days' => self::MAX_DAYS]),
            ]);
        }

        return [$rawStart, $rawEnd];
    }
}
