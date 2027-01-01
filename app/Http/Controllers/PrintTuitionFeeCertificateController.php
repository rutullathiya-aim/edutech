<?php

namespace App\Http\Controllers;

use App\Actions\Fees\Reports\GetTuitionFeeCertificate;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PrintTuitionFeeCertificateController extends Controller
{
    /**
     * Render the printable tuition fee certificate for one student and financial year.
     *
     * The route checks `viewAny` on fee receipts before this runs, so the student lookup's 404 only reaches fee staff.
     */
    public function show(Request $request, School $school, string $student, string $financialYear, GetTuitionFeeCertificate $getTuitionFeeCertificate): View
    {
        $activeSchool = CurrentSchool::getOrFail();

        if ($school->id !== $activeSchool->id) {
            abort(404);
        }

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $certifiedStudent = Student::query()->where('school_id', $activeSchool->id)->findOrFail($student);

        try {
            $certificate = $getTuitionFeeCertificate->handle($actor, $certifiedStudent, (int) $financialYear);
        } catch (ValidationException) {
            abort(404);
        }

        return view('fees.tuition-certificate-print', [
            'school' => $activeSchool,
            'certificate' => $certificate,
            'amountInWords' => Money::inWords(max(0, $certificate['net_paise'])),
            'issuedOn' => $activeSchool->today(),
        ]);
    }
}
