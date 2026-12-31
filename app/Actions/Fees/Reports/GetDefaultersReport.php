<?php

namespace App\Actions\Fees\Reports;

use App\Models\AcademicYear;
use App\Models\FeeCharge;
use App\Models\FeeInstallment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class GetDefaultersReport
{
    /**
     * Number of defaulter students displayed per page on screen.
     */
    public const int DEFAULT_PER_PAGE = 50;

    /**
     * List students with unpaid non-cancelled fee charges due by the selected date (still unpaid today).
     *
     * Each row is a student's enrollment in the selected year. It also carries what the student still owes from earlier
     * academic years (shown apart as previous years' dues), so arrears are not lost when a new year starts. Filtering
     * by an instalment narrows the list to that instalment, which leaves earlier years out.
     *
     * Guardian phone numbers are queried and returned strictly when the actor holds students.view_sensitive.
     *
     * @return array{
     *     academic_year_name: string,
     *     as_of_date: string,
     *     can_view_guardian_phone: bool,
     *     defaulters_count: int,
     *     total_outstanding_paise: int,
     *     total_previous_years_paise: int,
     *     rows: list<array{
     *         enrollment_id: string,
     *         student_id: string,
     *         admission_no: string,
     *         photo_path: string|null,
     *         student_name: string,
     *         class_id: string,
     *         class_name: string,
     *         class_sort_order: int,
     *         section_id: string,
     *         section_name: string,
     *         guardian_name: string|null,
     *         guardian_mobile: string|null,
     *         charge_count: int,
     *         earliest_due_date: string,
     *         days_overdue: int,
     *         demanded_paise: int,
     *         concession_paise: int,
     *         paid_paise: int,
     *         outstanding_paise: int,
     *         previous_years_paise: int,
     *         due_items_label: string,
     *     }>,
     *     paginator: LengthAwarePaginator<int, array<string, mixed>>,
     * }
     */
    public function handle(
        User $actor,
        AcademicYear $academicYear,
        CarbonInterface|string $asOfDate,
        ?SchoolClass $schoolClass = null,
        ?Section $section = null,
        ?FeeInstallment $installment = null,
        ?int $perPage = self::DEFAULT_PER_PAGE,
        int $page = 1,
    ): array {
        $school = CurrentSchool::getOrFail();

        $this->assertTenantModels($school->id, $academicYear, $schoolClass, $section, $installment);
        Gate::forUser($actor)->authorize('viewAny', FeeCharge::class);

        $asOf = $this->parseAsOfDate($asOfDate);
        $asOfStr = $asOf->toDateString();
        $asOfNextStr = $asOf->addDay()->toDateString();
        $canViewGuardianPhone = Gate::forUser($actor)->allows('viewSensitive', Student::class);

        $totalsAgg = $this->baseChargesQuery($school->id, $academicYear, $asOfNextStr, $schoolClass, $section, $installment)
            ->selectRaw('COUNT(DISTINCT enrollments.id) as defaulters_count, COALESCE(SUM(fee_charges.amount_paise - fee_charges.concession_paise - fee_charges.paid_paise), 0) as total_outstanding_paise')
            ->selectRaw('COALESCE(SUM(CASE WHEN fee_charges.academic_year_id <> ? THEN fee_charges.amount_paise - fee_charges.concession_paise - fee_charges.paid_paise ELSE 0 END), 0) as total_previous_years_paise', [$academicYear->id])
            ->first();

        $defaultersCount = $totalsAgg !== null && is_numeric($totalsAgg->defaulters_count) ? (int) $totalsAgg->defaulters_count : 0;
        $totalOutstandingPaise = $totalsAgg !== null && is_numeric($totalsAgg->total_outstanding_paise) ? (int) $totalsAgg->total_outstanding_paise : 0;
        $totalPreviousYearsPaise = $totalsAgg !== null && is_numeric($totalsAgg->total_previous_years_paise) ? (int) $totalsAgg->total_previous_years_paise : 0;

        $effectivePerPage = $perPage !== null ? max(1, $perPage) : max(1, $defaultersCount);
        $totalPages = $perPage !== null ? max(1, (int) ceil($defaultersCount / $effectivePerPage)) : 1;
        $safePage = $perPage !== null ? min(max(1, $page), $totalPages) : 1;

        if ($defaultersCount === 0) {
            /** @var LengthAwarePaginator<int, array<string, mixed>> $emptyPaginator */
            $emptyPaginator = new LengthAwarePaginator(
                items: [],
                total: 0,
                perPage: $effectivePerPage,
                currentPage: 1,
                options: [
                    'path' => Paginator::resolveCurrentPath(),
                    'pageName' => 'defaultersPage',
                ],
            );

            return [
                'academic_year_name' => $academicYear->name,
                'as_of_date' => $asOfStr,
                'can_view_guardian_phone' => $canViewGuardianPhone,
                'defaulters_count' => 0,
                'total_outstanding_paise' => 0,
                'total_previous_years_paise' => 0,
                'rows' => [],
                'paginator' => $emptyPaginator,
            ];
        }

        $groupColumns = [
            'enrollments.id',
            'students.id',
            'students.admission_no',
            'students.name',
            'students.photo_path',
            'classes.id',
            'classes.name',
            'classes.sort_order',
            'sections.id',
            'sections.name',
            'guardians.name',
        ];

        $selectParts = [
            'enrollments.id as enrollment_id',
            'students.id as student_id',
            'students.admission_no',
            'students.name as student_name',
            'students.photo_path',
            'classes.id as class_id',
            'classes.name as class_name',
            'classes.sort_order as class_sort_order',
            'sections.id as section_id',
            'sections.name as section_name',
            'guardians.name as guardian_name',
        ];

        if ($canViewGuardianPhone) {
            $groupColumns[] = 'guardians.mobile';
            $selectParts[] = 'guardians.mobile as guardian_mobile';
        }

        $groupedQuery = $this->baseChargesQuery($school->id, $academicYear, $asOfNextStr, $schoolClass, $section, $installment)
            ->leftJoin('student_guardian', static function ($join) use ($school): void {
                $join->on('student_guardian.student_id', '=', 'students.id')
                    ->where('student_guardian.school_id', '=', $school->id)
                    ->where('student_guardian.is_primary', '=', 1);
            })
            ->leftJoin('guardians', 'guardians.id', '=', 'student_guardian.guardian_id')
            ->groupBy($groupColumns)
            ->select($selectParts)
            ->selectRaw('COUNT(*) as charge_count, MIN(fee_charges.due_date) as earliest_due_date, SUM(fee_charges.amount_paise) as demanded_paise, SUM(fee_charges.concession_paise) as concession_paise, SUM(fee_charges.paid_paise) as paid_paise, SUM(fee_charges.amount_paise - fee_charges.concession_paise - fee_charges.paid_paise) as outstanding_paise')
            ->selectRaw('SUM(CASE WHEN fee_charges.academic_year_id <> ? THEN fee_charges.amount_paise - fee_charges.concession_paise - fee_charges.paid_paise ELSE 0 END) as previous_years_paise', [$academicYear->id])
            ->orderByDesc('outstanding_paise')
            ->orderBy('earliest_due_date')
            ->orderBy('classes.sort_order')
            ->orderBy('students.name')
            ->orderBy('enrollments.id');

        if ($perPage !== null) {
            $groupedQuery->limit($effectivePerPage)->offset(($safePage - 1) * $effectivePerPage);
        }

        $groupedRows = $groupedQuery->get();

        /** @var list<string> $enrollmentIds */
        $enrollmentIds = $groupedRows->pluck('enrollment_id')->map(static fn (mixed $id): string => (string) $id)->all();

        /** @var array<string, array<string, bool>> $itemLabelsByEnrollment */
        $itemLabelsByEnrollment = [];

        foreach (array_chunk($enrollmentIds, 500) as $enrollmentChunk) {
            $itemRows = $this->baseChargesQuery($school->id, $academicYear, $asOfNextStr, null, null, $installment)
                ->join('fee_heads', 'fee_heads.id', '=', 'fee_charges.fee_head_id')
                ->leftJoin('fee_installments', 'fee_installments.id', '=', 'fee_charges.fee_installment_id')
                ->whereIn('enrollments.id', $enrollmentChunk)
                ->orderBy('charge_years.starts_on')
                ->orderBy('fee_charges.due_date')
                ->orderBy('fee_heads.sort_order')
                ->select([
                    'enrollments.id as enrollment_id',
                    'fee_charges.academic_year_id as charge_year_id',
                    'charge_years.name as charge_year_name',
                    'fee_heads.name as fee_head_name',
                    'fee_installments.name as installment_name',
                ])
                ->get();

            foreach ($itemRows as $itemRow) {
                $eid = (string) $itemRow->enrollment_id;

                if ((string) $itemRow->charge_year_id !== $academicYear->id) {
                    $label = __(':year dues', ['year' => (string) $itemRow->charge_year_name]);
                } else {
                    $label = $itemRow->installment_name !== null
                        ? (string) $itemRow->installment_name
                        : (string) $itemRow->fee_head_name;
                }

                $itemLabelsByEnrollment[$eid][$label] = true;
            }
        }

        $rows = [];

        foreach ($groupedRows as $groupedRow) {
            $eid = (string) $groupedRow->enrollment_id;
            $earliestDueStr = substr((string) $groupedRow->earliest_due_date, 0, 10);
            $earliestDue = CarbonImmutable::createFromFormat('!Y-m-d', $earliestDueStr);
            $daysOverdue = $earliestDue instanceof CarbonImmutable && $asOf->greaterThan($earliestDue)
                ? (int) $earliestDue->diffInDays($asOf)
                : 0;

            $rows[] = [
                'enrollment_id' => $eid,
                'student_id' => (string) $groupedRow->student_id,
                'admission_no' => (string) $groupedRow->admission_no,
                'student_name' => (string) $groupedRow->student_name,
                'photo_path' => is_string($groupedRow->photo_path) ? $groupedRow->photo_path : null,
                'class_id' => (string) $groupedRow->class_id,
                'class_name' => (string) $groupedRow->class_name,
                'class_sort_order' => (int) $groupedRow->class_sort_order,
                'section_id' => (string) $groupedRow->section_id,
                'section_name' => (string) $groupedRow->section_name,
                'guardian_name' => $groupedRow->guardian_name !== null ? (string) $groupedRow->guardian_name : null,
                'guardian_mobile' => $canViewGuardianPhone && isset($groupedRow->guardian_mobile)
                    ? (string) $groupedRow->guardian_mobile
                    : null,
                'charge_count' => (int) $groupedRow->charge_count,
                'earliest_due_date' => $earliestDueStr,
                'days_overdue' => $daysOverdue,
                'demanded_paise' => (int) $groupedRow->demanded_paise,
                'concession_paise' => (int) $groupedRow->concession_paise,
                'paid_paise' => (int) $groupedRow->paid_paise,
                'outstanding_paise' => (int) $groupedRow->outstanding_paise,
                'previous_years_paise' => (int) $groupedRow->previous_years_paise,
                'due_items_label' => implode(', ', array_keys($itemLabelsByEnrollment[$eid] ?? [])),
            ];
        }

        /** @var LengthAwarePaginator<int, array<string, mixed>> $paginator */
        $paginator = new LengthAwarePaginator(
            items: $rows,
            total: $defaultersCount,
            perPage: $effectivePerPage,
            currentPage: $safePage,
            options: [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'defaultersPage',
            ],
        );

        return [
            'academic_year_name' => $academicYear->name,
            'as_of_date' => $asOfStr,
            'can_view_guardian_phone' => $canViewGuardianPhone,
            'defaulters_count' => $defaultersCount,
            'total_outstanding_paise' => $totalOutstandingPaise,
            'total_previous_years_paise' => $totalPreviousYearsPaise,
            'rows' => $rows,
            'paginator' => $paginator,
        ];
    }

    /**
     * Build the filtered unpaid charge base query due strictly before asOfNextStr (on or before as-of date).
     *
     * The `enrollments` alias is the student's enrollment in the selected year; the charges are that enrollment's and
     * those of the same student's enrollments in earlier years (`charge_enrollments`, `charge_years`).
     */
    private function baseChargesQuery(
        string $schoolId,
        AcademicYear $academicYear,
        string $asOfNextStr,
        ?SchoolClass $schoolClass,
        ?Section $section,
        ?FeeInstallment $installment,
    ): Builder {
        return DB::table('fee_charges')
            ->join('enrollments as charge_enrollments', 'charge_enrollments.id', '=', 'fee_charges.enrollment_id')
            ->join('academic_years as charge_years', 'charge_years.id', '=', 'fee_charges.academic_year_id')
            ->join('enrollments', static function ($join) use ($schoolId, $academicYear): void {
                $join->on('enrollments.student_id', '=', 'charge_enrollments.student_id')
                    ->where('enrollments.school_id', '=', $schoolId)
                    ->where('enrollments.academic_year_id', '=', $academicYear->id);
            })
            ->join('students', 'students.id', '=', 'enrollments.student_id')
            ->join('sections', 'sections.id', '=', 'enrollments.section_id')
            ->join('classes', 'classes.id', '=', 'sections.class_id')
            ->where('fee_charges.school_id', $schoolId)
            ->where('charge_years.school_id', $schoolId)
            ->where('charge_years.starts_on', '<=', $academicYear->starts_on->toDateString())
            ->whereNull('fee_charges.cancelled_at')
            ->where('fee_charges.due_date', '<', $asOfNextStr)
            ->whereRaw('(fee_charges.amount_paise - fee_charges.concession_paise - fee_charges.paid_paise) > 0')
            ->when($schoolClass instanceof SchoolClass, static function (Builder $query) use ($schoolClass): void {
                $query->where('sections.class_id', $schoolClass->id);
            })
            ->when($section instanceof Section, static function (Builder $query) use ($section): void {
                $query->where('enrollments.section_id', $section->id);
            })
            ->when($installment instanceof FeeInstallment, static function (Builder $query) use ($installment): void {
                $query->where('fee_charges.fee_installment_id', $installment->id);
            });
    }

    /**
     * Validate tenant ownership and filter compatibility across optional scope models.
     */
    private function assertTenantModels(
        string $schoolId,
        AcademicYear $academicYear,
        ?SchoolClass $schoolClass,
        ?Section $section,
        ?FeeInstallment $installment,
    ): void {
        if ($academicYear->school_id !== $schoolId) {
            throw (new ModelNotFoundException)->setModel(AcademicYear::class, [$academicYear->id]);
        }

        if ($schoolClass instanceof SchoolClass && $schoolClass->school_id !== $schoolId) {
            throw (new ModelNotFoundException)->setModel(SchoolClass::class, [$schoolClass->id]);
        }

        if ($section instanceof Section) {
            if ($section->school_id !== $schoolId) {
                throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
            }

            if ($section->academic_year_id !== $academicYear->id) {
                throw ValidationException::withMessages([
                    'section_id' => __('Selected section does not belong to this academic year.'),
                ]);
            }

            if ($schoolClass instanceof SchoolClass && $section->class_id !== $schoolClass->id) {
                throw ValidationException::withMessages([
                    'section_id' => __('Selected section does not belong to the chosen class.'),
                ]);
            }
        }

        if ($installment instanceof FeeInstallment) {
            if ($installment->school_id !== $schoolId) {
                throw (new ModelNotFoundException)->setModel(FeeInstallment::class, [$installment->id]);
            }

            if ($installment->academic_year_id !== $academicYear->id) {
                throw ValidationException::withMessages([
                    'fee_installment_id' => __('Selected instalment does not belong to this academic year.'),
                ]);
            }
        }
    }

    /**
     * Parse as-of date strictly in India Standard Time.
     */
    private function parseAsOfDate(CarbonInterface|string $asOfDate): CarbonImmutable
    {
        $rawDate = $asOfDate instanceof CarbonInterface ? $asOfDate->toDateString() : trim($asOfDate);

        Validator::make(
            ['as_of_date' => $rawDate],
            ['as_of_date' => ['bail', 'required', 'date_format:Y-m-d']],
            ['as_of_date.date_format' => __('As-of date must be in YYYY-MM-DD format.')],
        )->validate();

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $rawDate);

        if (! $parsed instanceof CarbonImmutable || $parsed->toDateString() !== $rawDate) {
            throw ValidationException::withMessages([
                'as_of_date' => __('Please choose a valid as-of date.'),
            ]);
        }

        return $parsed;
    }
}
