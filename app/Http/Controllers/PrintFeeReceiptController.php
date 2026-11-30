<?php

namespace App\Http\Controllers;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Models\FeeReceipt;
use App\Models\School;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PrintFeeReceiptController extends Controller
{
    use AuthorizesLockedFeeActions;

    /**
     * Record a print event atomically and render the printable A5 receipt view.
     */
    public function __invoke(Request $request, School $school, FeeReceipt $receipt): View
    {
        $activeSchool = CurrentSchool::getOrFail();

        if ($school->id !== $activeSchool->id || $receipt->school_id !== $activeSchool->id) {
            abort(404);
        }

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        Gate::forUser($actor)->authorize('view', $receipt);

        /** @var array{receipt: FeeReceipt, is_duplicate: bool} $rendered */
        $rendered = DB::transaction(function () use ($request, $actor, $activeSchool, $receipt): array {
            $lockedReceipt = FeeReceipt::query()
                ->whereKey($receipt->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $activeSchool->id, 'view', $lockedReceipt);

            $isDuplicate = $lockedReceipt->print_count > 0 || $request->boolean('duplicate');

            if ($lockedReceipt->first_printed_at === null) {
                $lockedReceipt->first_printed_at = now();
            }

            $lockedReceipt->print_count = $lockedReceipt->print_count + 1;
            $lockedReceipt->save();

            return [
                'receipt' => $lockedReceipt,
                'is_duplicate' => $isDuplicate,
            ];
        });

        $printableReceipt = $rendered['receipt']->load([
            'academicYear:id,name',
            'enrollment.academicYear:id,name',
            'enrollment.student:id,school_id,admission_no,name',
            'enrollment.section:id,school_id,grade_id,name',
            'enrollment.section.grade:id,school_id,name',
            'allocations.feeCharge:id,school_id,fee_head_id,fee_installment_id,due_date',
            'allocations.feeCharge.feeHead:id,school_id,name,code,sort_order',
            'allocations.feeCharge.installment:id,school_id,name,sort_order',
            'collectedBy:id,name',
            'cancelledBy:id,name',
        ]);

        return view('fees.receipt-print', [
            'school' => $activeSchool,
            'receipt' => $printableReceipt,
            'isDuplicate' => $rendered['is_duplicate'],
            'isCancelled' => $printableReceipt->isCancelled(),
            'amountInWords' => Money::inWords($printableReceipt->amount_paise),
        ]);
    }
}
