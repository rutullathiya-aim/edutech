<?php

namespace App\Http\Controllers;

use App\Enums\SchoolRole;
use App\Models\FeeReceipt;
use App\Models\School;
use App\Models\User;
use App\Queries\ParentPortalQuery;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class PrintParentFeeReceiptController extends Controller
{
    public function __construct(private readonly ParentPortalQuery $portalQuery) {}

    /**
     * Render the read-only printable A5 fee receipt for an authorized parent without mutating print state.
     */
    public function __invoke(Request $request, School $school, FeeReceipt $receipt): View
    {
        $activeSchool = CurrentSchool::getOrFail();
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        if ($school->id !== $activeSchool->id) {
            abort(404);
        }

        if (! in_array(SchoolRole::Parent, $actor->rolesForSchool($activeSchool->id), true)) {
            abort(403);
        }

        if ($receipt->school_id !== $activeSchool->id) {
            abort(404);
        }

        if (! $this->portalQuery->receiptBelongsToUser($activeSchool->id, $actor, $receipt)) {
            abort(403);
        }

        $printableReceipt = $receipt->load([
            'academicYear:id,name',
            'enrollment.academicYear:id,name',
            'enrollment.student:id,school_id,admission_no,name',
            'enrollment.section:id,school_id,class_id,name',
            'enrollment.section.schoolClass:id,school_id,name',
            'allocations.feeCharge:id,school_id,fee_head_id,fee_installment_id,due_date',
            'allocations.feeCharge.feeHead:id,school_id,name,code,sort_order',
            'allocations.feeCharge.installment:id,school_id,name,sort_order',
        ]);

        return view('fees.receipt-print', [
            'school' => $activeSchool,
            'receipt' => $printableReceipt,
            'isParentView' => true,
            'isDuplicate' => false,
            'isCancelled' => $printableReceipt->isCancelled(),
            'amountInWords' => Money::inWords($printableReceipt->amount_paise),
        ]);
    }
}
