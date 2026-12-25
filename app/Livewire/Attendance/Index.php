<?php

namespace App\Livewire\Attendance;

use App\Enums\AttendanceTab;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\School;
use App\Queries\AttendanceOverviewQuery;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Tabbed attendance home: today's headline numbers above the daily, absentee, monthly register, and report tabs.
 *
 * @phpstan-import-type DayContext from AttendanceOverviewQuery
 * @phpstan-import-type DaySummary from AttendanceOverviewQuery
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read DayContext $todayContext
 * @property-read DaySummary $todaySummary
 * @property-read int $expectedRegisters
 */
#[Title('Attendance')]
class Index extends Component
{
    /**
     * Active tab slug kept in sync with the URL query string.
     *
     * Requires `history: false` while `#[Locked]` is present: `#[Url]` applies `?tab=` server-side during mount(),
     * whereas `history: true` pushes history entries that replay client updates against the locked property on Back/Forward.
     */
    #[Locked]
    #[Url(as: 'tab', keep: true, history: false)]
    public string $activeTab = AttendanceTab::Daily->value;

    /** Tracks null lookups because Livewire's computed cache would otherwise re-query null within a request. */
    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

    /**
     * Re-authorize attendance access on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', AttendanceSession::class);
    }

    /**
     * Normalize the initial tab query parameter.
     */
    public function mount(): void
    {
        $this->activeTab = AttendanceTab::resolve($this->activeTab)->value;
    }

    /**
     * Switch the visible tab, falling back to the default tab for unknown or tampered input.
     *
     * Selecting the tab that is already open skips the re-render.
     */
    public function setTab(mixed $tab): void
    {
        $resolvedTab = AttendanceTab::resolve($tab)->value;

        if ($resolvedTab === $this->activeTab) {
            $this->skipRender();

            return;
        }

        $this->activeTab = $resolvedTab;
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
     * Load the current academic year for the header, caching null lookups within the request.
     */
    #[Computed]
    public function currentAcademicYear(): ?AcademicYear
    {
        if (! $this->currentAcademicYearLoaded) {
            $this->resolvedCurrentAcademicYear = AcademicYear::query()
                ->current()
                ->first(['id', 'name']);
            $this->currentAcademicYearLoaded = true;
        }

        return $this->resolvedCurrentAcademicYear;
    }

    /**
     * Resolve the academic year covering today and whether today is a holiday or weekly off.
     *
     * @return DayContext
     */
    #[Computed]
    public function todayContext(): array
    {
        return app(AttendanceOverviewQuery::class)->dayContext($this->school, $this->school->today()->toDateString());
    }

    /**
     * Total today's registers, limited to the teacher's own sections for class teachers.
     *
     * @return DaySummary
     */
    #[Computed]
    public function todaySummary(): array
    {
        $query = app(AttendanceOverviewQuery::class);
        $academicYear = $this->todayContext['academic_year'];

        if (! $academicYear instanceof AcademicYear) {
            return $query->summarize([]);
        }

        $classTeacherUserId = auth()->user()?->can('manage', AttendanceSession::class) ? null : auth()->id();

        return $query->summarize($query->sectionRows(
            $this->school,
            $academicYear,
            $this->school->today()->toDateString(),
            is_string($classTeacherUserId) ? $classTeacherUserId : null,
        ));
    }

    /**
     * Count the registers expected today: every section except those with no students and no register.
     */
    #[Computed]
    public function expectedRegisters(): int
    {
        return $this->todaySummary['total_sections'] - $this->todaySummary['empty_sections'];
    }

    /**
     * Render the attendance shell page.
     */
    public function render(): View
    {
        return view('livewire.attendance.index');
    }
}
