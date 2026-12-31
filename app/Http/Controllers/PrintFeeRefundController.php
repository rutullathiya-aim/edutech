<?php

namespace App\Http\Controllers;

use App\Models\FeeRefund;
use App\Models\School;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PrintFeeRefundController extends Controller
{
    /**
     * Render the printable refund voucher, which the parent signs on receiving the money.
     *
     * The route checks `viewAny` before this runs and passes the raw refund ID, so the lookup's 404 only reaches staff
     * who may view refunds at all.
     */
    public function show(Request $request, School $school, string $refund): View
    {
        $activeSchool = CurrentSchool::getOrFail();

        if ($school->id !== $activeSchool->id) {
            abort(404);
        }

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $printableRefund = FeeRefund::query()
            ->where('school_id', $activeSchool->id)
            ->with([
                'enrollment.academicYear:id,name',
                'enrollment.student:id,school_id,admission_no,name',
                'enrollment.section:id,school_id,class_id,name',
                'enrollment.section.schoolClass:id,school_id,name',
                'lines.feeCharge:id,school_id,fee_head_id,fee_installment_id,kind,due_date',
                'lines.feeCharge.feeHead:id,school_id,name,code,sort_order',
                'lines.feeCharge.installment:id,school_id,name,sort_order',
                'refundedBy:id,name',
            ])
            ->findOrFail($refund);

        Gate::forUser($actor)->authorize('view', $printableRefund);

        return view('fees.refund-print', [
            'school' => $activeSchool,
            'refund' => $printableRefund,
            'isCancelled' => $printableRefund->isCancelled(),
            'amountInWords' => Money::inWords($printableRefund->amount_paise),
        ]);
    }
}
