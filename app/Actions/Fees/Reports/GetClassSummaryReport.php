<?php

namespace App\Actions\Fees\Reports;

use App\Models\AcademicYear;
use App\Models\FeeCharge;
use App\Models\SchoolClass;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class GetClassSummaryReport
{
    /**
     * Summarize fee demand, concession, collection, outstanding balance, and collection % per class.
     *
     * Previous years' dues are what students enrolled in each class this year still owe from earlier academic years. They
     * are shown apart and are not part of this year's demand, outstanding or collection %.
     *
     * @return array{
     *     academic_year_name: string,
     *     rows: list<array{
     *         class_id: string,
     *         class_name: string,
     *         students_count: int,
     *         demanded_paise: int,
     *         concession_paise: int,
     *         net_demanded_paise: int,
     *         collected_paise: int,
     *         outstanding_paise: int,
     *         previous_years_paise: int,
     *         collection_percentage: float|null,
     *     }>,
     *     totals: array{
     *         students_count: int,
     *         demanded_paise: int,
     *         concession_paise: int,
     *         net_demanded_paise: int,
     *         collected_paise: int,
     *         outstanding_paise: int,
     *         previous_years_paise: int,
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

        $classes = SchoolClass::query()
            ->where(static function ($query) use ($academicYear): void {
                $query->active()
                    ->orWhereHas('sections', static function ($sectionQuery) use ($academicYear): void {
                        $sectionQuery->where('academic_year_id', $academicYear->id);
                    });
            })
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'sort_order']);

        $aggregatesByClass = DB::table('fee_charges')
            ->join('enrollments', 'enrollments.id', '=', 'fee_charges.enrollment_id')
            ->join('sections', 'sections.id', '=', 'enrollments.section_id')
            ->where('fee_charges.school_id', $school->id)
            ->where('fee_charges.academic_year_id', $academicYear->id)
            ->whereNull('fee_charges.cancelled_at')
            ->groupBy('sections.class_id')
            ->selectRaw('sections.class_id, COUNT(DISTINCT fee_charges.enrollment_id) as students_count, COALESCE(SUM(fee_charges.amount_paise), 0) as demanded_paise, COALESCE(SUM(fee_charges.concession_paise), 0) as concession_paise, COALESCE(SUM(fee_charges.paid_paise), 0) as collected_paise, COALESCE(SUM(fee_charges.amount_paise - fee_charges.concession_paise - fee_charges.paid_paise), 0) as outstanding_paise')
            ->get()
            ->keyBy('class_id');

        $previousYearsByClass = DB::table('fee_charges')
            ->join('enrollments as charge_enrollments', 'charge_enrollments.id', '=', 'fee_charges.enrollment_id')
            ->join('academic_years as charge_years', 'charge_years.id', '=', 'fee_charges.academic_year_id')
            ->join('enrollments', static function ($join) use ($school, $academicYear): void {
                $join->on('enrollments.student_id', '=', 'charge_enrollments.student_id')
                    ->where('enrollments.school_id', '=', $school->id)
                    ->where('enrollments.academic_year_id', '=', $academicYear->id);
            })
            ->join('sections', 'sections.id', '=', 'enrollments.section_id')
            ->where('fee_charges.school_id', $school->id)
            ->where('charge_years.school_id', $school->id)
            ->where('charge_years.starts_on', '<', $academicYear->starts_on->toDateString())
            ->whereNull('fee_charges.cancelled_at')
            ->whereRaw('(fee_charges.amount_paise - fee_charges.concession_paise - fee_charges.paid_paise) > 0')
            ->groupBy('sections.class_id')
            ->selectRaw('sections.class_id, COALESCE(SUM(fee_charges.amount_paise - fee_charges.concession_paise - fee_charges.paid_paise), 0) as previous_years_paise')
            ->get()
            ->keyBy('class_id');

        $rows = [];
        $totalStudents = 0;
        $totalDemanded = 0;
        $totalConcession = 0;
        $totalNetDemanded = 0;
        $totalCollected = 0;
        $totalOutstanding = 0;
        $totalPreviousYears = 0;

        foreach ($classes as $schoolClass) {
            $agg = $aggregatesByClass->get($schoolClass->id);
            $studentsCount = $agg !== null ? (int) $agg->students_count : 0;
            $demandedPaise = $agg !== null ? (int) $agg->demanded_paise : 0;
            $concessionPaise = $agg !== null ? (int) $agg->concession_paise : 0;
            $netDemandedPaise = $demandedPaise - $concessionPaise;
            $collectedPaise = $agg !== null ? (int) $agg->collected_paise : 0;
            $outstandingPaise = $agg !== null ? (int) $agg->outstanding_paise : 0;
            $previousYears = $previousYearsByClass->get($schoolClass->id);
            $previousYearsPaise = $previousYears !== null ? (int) $previousYears->previous_years_paise : 0;

            $collectionPercentage = $netDemandedPaise > 0
                ? round(($collectedPaise * 100) / $netDemandedPaise, 1)
                : null;

            $rows[] = [
                'class_id' => $schoolClass->id,
                'class_name' => $schoolClass->name,
                'students_count' => $studentsCount,
                'demanded_paise' => $demandedPaise,
                'concession_paise' => $concessionPaise,
                'net_demanded_paise' => $netDemandedPaise,
                'collected_paise' => $collectedPaise,
                'outstanding_paise' => $outstandingPaise,
                'previous_years_paise' => $previousYearsPaise,
                'collection_percentage' => $collectionPercentage,
            ];

            $totalStudents += $studentsCount;
            $totalDemanded += $demandedPaise;
            $totalConcession += $concessionPaise;
            $totalNetDemanded += $netDemandedPaise;
            $totalCollected += $collectedPaise;
            $totalOutstanding += $outstandingPaise;
            $totalPreviousYears += $previousYearsPaise;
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
                'previous_years_paise' => $totalPreviousYears,
                'collection_percentage' => $totalPercentage,
            ],
        ];
    }
}
