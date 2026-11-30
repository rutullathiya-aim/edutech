<?php

namespace App\Actions\Fees\Reports;

use App\Models\AcademicYear;
use App\Models\FeeCharge;
use App\Models\Grade;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class GetClassSummaryReport
{
    /**
     * Summarize fee demand, concession, collection, outstanding balance, and collection % per grade.
     *
     * @return array{
     *     academic_year_name: string,
     *     rows: list<array{
     *         grade_id: string,
     *         grade_name: string,
     *         students_count: int,
     *         demanded_paise: int,
     *         concession_paise: int,
     *         net_demanded_paise: int,
     *         collected_paise: int,
     *         outstanding_paise: int,
     *         collection_percentage: float|null,
     *     }>,
     *     totals: array{
     *         students_count: int,
     *         demanded_paise: int,
     *         concession_paise: int,
     *         net_demanded_paise: int,
     *         collected_paise: int,
     *         outstanding_paise: int,
     *         collection_percentage: float|null,
     *     },
     * }
     */
    public function handle(User $actor, AcademicYear $academicYear): array
    {
        $school = CurrentSchool::getOrFail();

        if ($academicYear->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(AcademicYear::class, [$academicYear->id]);
        }

        Gate::forUser($actor)->authorize('viewAny', FeeCharge::class);

        $grades = Grade::query()
            ->where(static function ($query) use ($academicYear): void {
                $query->whereNull('archived_at')
                    ->orWhereHas('sections', static function ($sectionQuery) use ($academicYear): void {
                        $sectionQuery->where('academic_year_id', $academicYear->id);
                    });
            })
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'sort_order']);

        $aggregatesByGrade = DB::table('fee_charges')
            ->join('enrollments', 'enrollments.id', '=', 'fee_charges.enrollment_id')
            ->join('sections', 'sections.id', '=', 'enrollments.section_id')
            ->where('fee_charges.school_id', $school->id)
            ->where('fee_charges.academic_year_id', $academicYear->id)
            ->whereNull('fee_charges.cancelled_at')
            ->groupBy('sections.grade_id')
            ->selectRaw('sections.grade_id, COUNT(DISTINCT fee_charges.enrollment_id) as students_count, COALESCE(SUM(fee_charges.amount_paise), 0) as demanded_paise, COALESCE(SUM(fee_charges.concession_paise), 0) as concession_paise, COALESCE(SUM(fee_charges.paid_paise), 0) as collected_paise, COALESCE(SUM(fee_charges.amount_paise - fee_charges.concession_paise - fee_charges.paid_paise), 0) as outstanding_paise')
            ->get()
            ->keyBy('grade_id');

        $rows = [];
        $totalStudents = 0;
        $totalDemanded = 0;
        $totalConcession = 0;
        $totalNetDemanded = 0;
        $totalCollected = 0;
        $totalOutstanding = 0;

        foreach ($grades as $grade) {
            $agg = $aggregatesByGrade->get($grade->id);
            $studentsCount = $agg !== null ? (int) $agg->students_count : 0;
            $demandedPaise = $agg !== null ? (int) $agg->demanded_paise : 0;
            $concessionPaise = $agg !== null ? (int) $agg->concession_paise : 0;
            $netDemandedPaise = $demandedPaise - $concessionPaise;
            $collectedPaise = $agg !== null ? (int) $agg->collected_paise : 0;
            $outstandingPaise = $agg !== null ? (int) $agg->outstanding_paise : 0;

            $collectionPercentage = $netDemandedPaise > 0
                ? round(($collectedPaise * 100) / $netDemandedPaise, 1)
                : null;

            $rows[] = [
                'grade_id' => $grade->id,
                'grade_name' => $grade->name,
                'students_count' => $studentsCount,
                'demanded_paise' => $demandedPaise,
                'concession_paise' => $concessionPaise,
                'net_demanded_paise' => $netDemandedPaise,
                'collected_paise' => $collectedPaise,
                'outstanding_paise' => $outstandingPaise,
                'collection_percentage' => $collectionPercentage,
            ];

            $totalStudents += $studentsCount;
            $totalDemanded += $demandedPaise;
            $totalConcession += $concessionPaise;
            $totalNetDemanded += $netDemandedPaise;
            $totalCollected += $collectedPaise;
            $totalOutstanding += $outstandingPaise;
        }

        $totalPercentage = $totalNetDemanded > 0
            ? round(($totalCollected * 100) / $totalNetDemanded, 1)
            : null;

        return [
            'academic_year_name' => $academicYear->name,
            'rows' => $rows,
            'totals' => [
                'students_count' => $totalStudents,
                'demanded_paise' => $totalDemanded,
                'concession_paise' => $totalConcession,
                'net_demanded_paise' => $totalNetDemanded,
                'collected_paise' => $totalCollected,
                'outstanding_paise' => $totalOutstanding,
                'collection_percentage' => $totalPercentage,
            ],
        ];
    }
}
