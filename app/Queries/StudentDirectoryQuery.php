<?php

namespace App\Queries;

use App\Enums\StudentStatus;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Support\LikePattern;
use App\Support\MobileNumber;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Database-level directory query and aggregate stats for a school's students.
 */
final readonly class StudentDirectoryQuery
{
    /**
     * Paginate filtered school students at the SQL level, hydrating only current-page non-sensitive rows.
     *
     * @param  (callable(int): void)|null  $onPageClamped
     * @return LengthAwarePaginator<int, Student>
     */
    public function paginate(
        string $schoolId,
        string $search,
        ?string $academicYearId,
        ?string $classId,
        ?string $sectionId,
        ?StudentStatus $statusFilter,
        int $page,
        int $perPage,
        ?callable $onPageClamped = null,
    ): LengthAwarePaginator {
        $trimmedSearch = trim($search);
        $likePattern = LikePattern::escaped(mb_strtolower($trimmedSearch));
        $mobileLikePattern = $this->resolveMobileLikePattern($trimmedSearch);

        $baseQuery = $this->filteredIndexQuery(
            schoolId: $schoolId,
            academicYearId: $academicYearId,
            classId: $classId,
            sectionId: $sectionId,
            statusFilter: $statusFilter,
            likePattern: $likePattern,
            mobileLikePattern: $mobileLikePattern,
        );

        $total = (clone $baseQuery)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $currentPage = max(1, min($page, $lastPage));

        if ($currentPage !== $page && $onPageClamped !== null) {
            $onPageClamped($currentPage);
        }

        if ($total === 0) {
            return new LengthAwarePaginator(
                [],
                0,
                $perPage,
                $currentPage,
                ['path' => LengthAwarePaginator::resolveCurrentPath()],
            );
        }

        /** @var list<string> $studentIds */
        $studentIds = (clone $baseQuery)
            ->orderBy('students.name')
            ->orderBy('students.id')
            ->forPage($currentPage, $perPage)
            ->pluck('students.id')
            ->all();

        /** @var Collection<string, Student> $studentsById */
        $studentsById = Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->select([
                'id',
                'school_id',
                'admission_no',
                'admission_date',
                'name',
                'gender',
                'status',
            ])
            ->where('school_id', $schoolId)
            ->whereIn('id', $studentIds)
            ->with([
                'enrollments' => static function ($query) use ($academicYearId, $schoolId): void {
                    $query->withoutGlobalScope(SchoolScope::class)
                        ->select([
                            'id',
                            'school_id',
                            'student_id',
                            'academic_year_id',
                            'section_id',
                            'roll_number',
                            'status',
                        ])
                        ->where('school_id', $schoolId);

                    if ($academicYearId !== null) {
                        $query->where('academic_year_id', $academicYearId);
                    }

                    $query->with([
                        'academicYear:id,school_id,is_current,starts_on',
                        'section:id,school_id,class_id,academic_year_id,name',
                        'section.schoolClass:id,school_id,name,sort_order',
                    ]);
                },
                'studentGuardians' => static function ($query) use ($schoolId): void {
                    $query->withoutGlobalScope(SchoolScope::class)
                        ->select(['id', 'school_id', 'student_id', 'guardian_id', 'is_primary'])
                        ->where('school_id', $schoolId)
                        ->where('is_primary', true)
                        ->with('guardian:id,school_id,name,mobile');
                },
            ])
            ->get()
            ->keyBy('id');

        $orderedStudents = [];

        foreach ($studentIds as $studentId) {
            $student = $studentsById->get($studentId);

            if ($student instanceof Student) {
                $orderedStudents[] = $student;
            }
        }

        return new LengthAwarePaginator(
            $orderedStudents,
            $total,
            $perPage,
            $currentPage,
            ['path' => LengthAwarePaginator::resolveCurrentPath()],
        );
    }

    /**
     * Compute student lifecycle metrics via SQL aggregate queries without hydrating models.
     *
     * @return array{total_count: int, active_count: int, passed_out_count: int, left_count: int}
     */
    public function stats(string $schoolId): array
    {
        /** @var object{total_count: mixed, active_count: mixed, passed_out_count: mixed, left_count: mixed}|null $studentStats */
        $studentStats = Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->toBase()
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as active_count', [StudentStatus::Active->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as passed_out_count', [StudentStatus::PassedOut->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as left_count', [StudentStatus::Left->value])
            ->first();

        return [
            'total_count' => (int) ($studentStats->total_count ?? 0),
            'active_count' => (int) ($studentStats->active_count ?? 0),
            'passed_out_count' => (int) ($studentStats->passed_out_count ?? 0),
            'left_count' => (int) ($studentStats->left_count ?? 0),
        ];
    }

    /**
     * Build the lightweight index query for filtered school students using flat indexed EXISTS subqueries.
     */
    private function filteredIndexQuery(
        string $schoolId,
        ?string $academicYearId,
        ?string $classId,
        ?string $sectionId,
        ?StudentStatus $statusFilter,
        ?string $likePattern,
        ?string $mobileLikePattern,
    ): QueryBuilder {
        $query = DB::table('students')
            ->where('students.school_id', $schoolId);

        if ($academicYearId !== null || $classId !== null || $sectionId !== null) {
            $query->whereExists(static function (QueryBuilder $enrollmentQuery) use ($schoolId, $academicYearId, $classId, $sectionId): void {
                $enrollmentQuery->selectRaw('1')
                    ->from('enrollments')
                    ->where('enrollments.school_id', $schoolId)
                    ->whereColumn('enrollments.student_id', 'students.id');

                if ($academicYearId !== null) {
                    $enrollmentQuery->where('enrollments.academic_year_id', $academicYearId);
                }

                if ($sectionId !== null) {
                    $enrollmentQuery->where('enrollments.section_id', $sectionId);
                } elseif ($classId !== null) {
                    $enrollmentQuery->join('sections', 'sections.id', '=', 'enrollments.section_id')
                        ->where('sections.school_id', $schoolId)
                        ->where('sections.class_id', $classId);
                }
            });
        }

        if ($statusFilter instanceof StudentStatus) {
            $query->where('students.status', $statusFilter->value);
        }

        if ($likePattern !== null || $mobileLikePattern !== null) {
            $query->where(static function (QueryBuilder $searchQuery) use ($schoolId, $likePattern, $mobileLikePattern): void {
                if ($likePattern !== null) {
                    $searchQuery->whereRaw("LOWER(students.name) LIKE ? ESCAPE '!'", [$likePattern])
                        ->orWhereRaw("LOWER(students.admission_no) LIKE ? ESCAPE '!'", [$likePattern]);
                }

                if ($mobileLikePattern !== null) {
                    $method = $likePattern !== null ? 'orWhereExists' : 'whereExists';
                    $searchQuery->{$method}(static function (QueryBuilder $guardianQuery) use ($schoolId, $mobileLikePattern): void {
                        $guardianQuery->selectRaw('1')
                            ->from('student_guardian')
                            ->join('guardians', 'guardians.id', '=', 'student_guardian.guardian_id')
                            ->where('student_guardian.school_id', $schoolId)
                            ->where('guardians.school_id', $schoolId)
                            ->whereColumn('student_guardian.student_id', 'students.id')
                            ->whereRaw("guardians.mobile LIKE ? ESCAPE '!'", [$mobileLikePattern]);
                    });
                }
            });
        }

        return $query;
    }

    /**
     * Normalize user mobile search input before escaping for LIKE lookup on guardians.mobile.
     */
    private function resolveMobileLikePattern(string $trimmedSearch): ?string
    {
        if ($trimmedSearch === '') {
            return null;
        }

        $normalized = MobileNumber::normalize($trimmedSearch);

        if ($normalized !== null && MobileNumber::isValid($normalized)) {
            return LikePattern::escaped($normalized);
        }

        $digits = preg_replace('/\D+/', '', $trimmedSearch);

        if (is_string($digits) && strlen($digits) >= 4) {
            return LikePattern::escaped($digits);
        }

        return null;
    }
}
