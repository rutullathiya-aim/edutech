<?php

namespace App\Http\Controllers;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Models\FeeReceipt;
use App\Models\School;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PrintFeeReceiptController extends Controller
{
    use AuthorizesLockedFeeActions;

    /**
     * Render the read-only printable A5 fee receipt without mutating print state.
     *
     * The route checks `viewAny` before this runs and passes the raw receipt ID, so the lookup's 404 only reaches
     * staff who may view receipts at all.
     */
    public function show(Request $request, School $school, string $receipt): View
    {
        [$activeSchool, $actor, $receipt] = $this->resolveViewableReceipt($request, $school, $receipt);

        $printableReceipt = $receipt->load([
            'academicYear:id,name',
            'enrollment.academicYear:id,name',
            'enrollment.student:id,school_id,admission_no,name',
            'enrollment.section:id,school_id,class_id,name',
            'enrollment.section.schoolClass:id,school_id,name',
            'allocations.feeCharge:id,school_id,fee_head_id,fee_installment_id,due_date',
            'allocations.feeCharge.feeHead:id,school_id,name,code,sort_order',
            'allocations.feeCharge.installment:id,school_id,name,sort_order',
            'collectedBy:id,name',
            'cancelledBy:id,name',
        ]);

        $isDuplicate = $printableReceipt->print_count > 0 || $request->boolean('duplicate');

        return view('fees.receipt-print', [
            'school' => $activeSchool,
            'receipt' => $printableReceipt,
            'isDuplicate' => $isDuplicate,
            'isCancelled' => $printableReceipt->isCancelled(),
            'amountInWords' => Money::inWords($printableReceipt->amount_paise),
        ]);
    }

    /**
     * Atomically record a confirmed receipt print via CSRF-protected POST before opening browser print dialog.
     */
    public function recordPrint(Request $request, School $school, string $receipt): JsonResponse
    {
        [$activeSchool, $actor, $receipt] = $this->resolveViewableReceipt($request, $school, $receipt);

        /** @var array{print_count: int, was_already_printed: bool} $state */
        $state = DB::transaction(function () use ($actor, $activeSchool, $receipt): array {
            $lockedReceipt = FeeReceipt::query()
                ->where('school_id', $activeSchool->id)
                ->whereKey($receipt->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $activeSchool->id, 'view', $lockedReceipt);

            $wasAlreadyPrinted = $lockedReceipt->print_count > 0;

            if ($lockedReceipt->first_printed_at === null) {
                $lockedReceipt->first_printed_at = now();
            }

            $lockedReceipt->print_count = $lockedReceipt->print_count + 1;
            $lockedReceipt->save();

            return [
                'print_count' => $lockedReceipt->print_count,
                'was_already_printed' => $wasAlreadyPrinted,
            ];
        }, self::TRANSACTION_ATTEMPTS);

        return response()->json($state);
    }

    /**
     * Resolve the active school, the signed-in actor, and a receipt of that school the actor may view.
     *
     * @return array{0: School, 1: User, 2: FeeReceipt}
     */
    private function resolveViewableReceipt(Request $request, School $school, string $receiptId): array
    {
        $activeSchool = CurrentSchool::getOrFail();

        if ($school->id !== $activeSchool->id) {
            abort(404);
        }

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $receipt = FeeReceipt::query()
            ->where('school_id', $activeSchool->id)
            ->findOrFail($receiptId);

        Gate::forUser($actor)->authorize('view', $receipt);

        return [$activeSchool, $actor, $receipt];
    }
}
