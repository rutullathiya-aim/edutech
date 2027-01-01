<?php

namespace App\Livewire\Attendance\MonthlyAttendance;

use App\Actions\Attendance\ExportMonthlyAttendance;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\Membership;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use App\Queries\AttendanceOverviewQuery;
use App\Queries\MonthlyAttendanceQuery;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Monthly attendance grid for one section, with the XLSX export.
 *
 * Class teachers can open only their own sections.
 *
 * @phpstan-import-type MonthlyRegister from MonthlyAttendanceQuery
 *
 * @property-read School $school
 * @property-read string $currentMonthStr
 * @property-read string $selectedMonth
 * @property-read CarbonImmutable $monthStart
 * @property-read bool $canManage
 * @property-read AcademicYear|null $academicYear
 * @property-read Collection<int, Section> $sectionOptions
 * @property-read Section|null $selectedSection
 * @property-read string|null $classTeacherProfileMembershipId
 * @property-read MonthlyRegister|null $register
 */
class Index extends Component
{
    #[Url(as: 'section', except: '')]
    public mixed $sectionId = '';

    #[Url(except: '')]
    public mixed $month = '';

    /** Tracks null lookups because Livewire's computed cache would otherwise re-query null within a request. */
    private bool $academicYearLoaded = false;

    private ?AcademicYear $resolvedAcademicYear = null;

    /**
     * Re-authorize attendance access on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', AttendanceSession::class);
    }

    /**
     * Normalize the URL-hydrated month and section on initial mount.
     */
    public function mount(): void
    {
        $this->month = $this->normalizeMonth($this->month);
        $this->sectionId = $this->selectedSection->id ?? '';
    }

    /**
     * Keep a valid month no later than the current one, then re-read its sections and grid.
     */
    public function updatedMonth(): void
    {
        $this->month = $this->normalizeMonth($this->month);
        $this->clearMonthCaches();
        $this->sectionId = $this->selectedSection->id ?? '';
    }

    /**
     * Keep only a section the user may open, falling back to the first one, and re-read its grid.
     */
    public function updatedSectionId(): void
    {
        unset($this->selectedSection, $this->register, $this->classTeacherProfileMembershipId);
        $this->sectionId = $this->selectedSection->id ?? '';
    }

    /**
     * Step one month back or forward, never past the current month.
     */
    public function shiftMonth(mixed $months): void
    {
        if (! in_array($months, [-1, 1], true)) {
            return;
        }

        $this->month = $this->normalizeMonth($this->monthStart->addMonthsNoOverflow($months)->format('Y-m'));
        $this->clearMonthCaches();
        $this->sectionId = $this->selectedSection->id ?? '';
    }

    /**
     * Download the selected section's register for the month as an XLSX file.
     */
    public function export(ExportMonthlyAttendance $exporter): ?StreamedResponse
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $section = $this->selectedSection;

        if (! $section instanceof Section) {
            Flux::toast(variant: 'danger', text: __('Choose a section to export.'));

            return null;
        }

        $this->authorize('export', [AttendanceSession::class, $section]);

        try {
            return $exporter->toDownloadResponse($actor, $section, $this->selectedMonth);
        } catch (ValidationException $exception) {
            $message = $exception->validator->errors()->first();
            Flux::toast(variant: 'danger', text: $message !== '' ? $message : __('Unable to export the register.'));

            return null;
        }
    }

    /**
     * Resolve the active tenant school.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Get the current month (Y-m) in the school's timezone.
     */
    #[Computed]
    public function currentMonthStr(): string
    {
        return $this->school->today()->format('Y-m');
    }

    /**
     * Get the normalized register month (Y-m).
     */
    #[Computed]
    public function selectedMonth(): string
    {
        return $this->normalizeMonth($this->month);
    }

    /**
     * Get the first day of the register month.
     */
    #[Computed]
    public function monthStart(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $this->selectedMonth) ?: $this->school->today()->startOfMonth();
    }

    /**
     * Determine whether the user manages attendance for every section.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('manage', AttendanceSession::class) ?? false;
    }

    /**
     * Resolve the academic year overlapping the month, preferring the current year.
     */
    #[Computed]
    public function academicYear(): ?AcademicYear
    {
        if (! $this->academicYearLoaded) {
            $this->resolvedAcademicYear = AcademicYear::query()
                ->where('starts_on', '<=', $this->monthStart->endOfMonth()->toDateString())
                ->where('ends_on', '>=', $this->monthStart->toDateString())
                ->orderByDesc('is_current')
                ->orderByDesc('starts_on')
                ->first();
            $this->academicYearLoaded = true;
        }

        return $this->resolvedAcademicYear;
    }

    /**
     * List the sections whose register the user may open for the month.
     *
     * @return Collection<int, Section>
     */
    #[Computed]
    public function sectionOptions(): Collection
    {
        $academicYear = $this->academicYear;

        if (! $academicYear instanceof AcademicYear) {
            return new Collection;
        }

        $userId = auth()->id();

        return app(AttendanceOverviewQuery::class)->sections(
            $academicYear,
            $this->canManage ? null : (is_string($userId) ? $userId : ''),
        );
    }

    /**
     * Get the chosen section, or the first one offered when none or an unavailable one is chosen.
     */
    #[Computed]
    public function selectedSection(): ?Section
    {
        $sectionId = is_string($this->sectionId) ? trim($this->sectionId) : '';

        return $this->sectionOptions->firstWhere('id', $sectionId) ?? $this->sectionOptions->first();
    }

    /**
     * Get the membership ID of the selected section's class teacher's staff profile, for the profile link.
     *
     * Null when there is no class teacher, they have no staff profile, or the user may not view staff.
     */
    #[Computed]
    public function classTeacherProfileMembershipId(): ?string
    {
        $classTeacherUserId = $this->selectedSection?->class_teacher_user_id;

        if ($classTeacherUserId === null || ! (auth()->user()?->can('viewAny', Membership::class) ?? false)) {
            return null;
        }

        return app(AttendanceOverviewQuery::class)
            ->staffProfileMembershipIds($this->school->id, [$classTeacherUserId])[$classTeacherUserId] ?? null;
    }

    /**
     * Build the selected section's register grid for the month.
     *
     * @return MonthlyRegister|null
     */
    #[Computed]
    public function register(): ?array
    {
        $section = $this->selectedSection;

        if (! $section instanceof Section) {
            return null;
        }

        return app(MonthlyAttendanceQuery::class)->build($this->school, $section, $this->monthStart);
    }

    /**
     * Render the monthly attendance tab.
     */
    public function render(): View
    {
        return view('livewire.attendance.monthly-attendance.index');
    }

    /**
     * Keep a valid Y-m month no later than the current month.
     *
     * Without one, early in a month (days 1-5) it opens last month's register, which is usually still being completed.
     */
    private function normalizeMonth(mixed $value): string
    {
        $currentMonth = $this->currentMonthStr;
        $candidate = is_string($value) ? trim($value) : '';

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $candidate) === 1) {
            return min($candidate, $currentMonth);
        }

        $today = $this->school->today();

        return $today->day <= 5 ? $today->subMonthNoOverflow()->format('Y-m') : $currentMonth;
    }

    /**
     * Forget every month-dependent computed value after the month changes.
     */
    private function clearMonthCaches(): void
    {
        $this->academicYearLoaded = false;
        $this->resolvedAcademicYear = null;

        unset(
            $this->selectedMonth,
            $this->monthStart,
            $this->academicYear,
            $this->sectionOptions,
            $this->selectedSection,
            $this->register,
            $this->classTeacherProfileMembershipId,
        );
    }
}
