<?php

namespace App\Livewire\Attendance;

use App\Actions\Attendance\Data\ResolvedRegister;
use App\Actions\Attendance\ExportMonthlyRegister;
use App\Actions\Attendance\ResolveRegister;
use App\Actions\Attendance\TakeAttendance;
use App\Enums\AttendanceStatus;
use App\Models\AttendanceSession;
use App\Models\Holiday;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Mobile-first daily section register marking and editing screen.
 *
 * Snapshot state holds only sectionId, date, version, statuses, and remarks — never guardian or sensitive student data.
 *
 * @property-read School $school
 * @property-read Section $section
 * @property-read CarbonImmutable $targetDate
 * @property-read ResolvedRegister $register
 * @property-read AttendanceSession|null $existingSession
 * @property-read bool $canMark
 * @property-read array{holiday_name: string|null, non_working_reason: string|null} $dayBannerContext
 * @property-read string|null $nonWorkingReason
 * @property-read string|null $readOnlyNotice
 * @property-read string|null $savedBySummary
 * @property-read list<AttendanceStatus> $statusOptions
 */
#[Title('Take attendance')]
class Mark extends Component
{
    #[Locked]
    public string $sectionId = '';

    #[Locked]
    public string $date = '';

    #[Locked]
    public int $version = 0;

    /**
     * Map of enrollment ULID => AttendanceStatus backing value (or empty string on unmarked read-only screens).
     *
     * @var array<string, string>
     */
    public array $statuses = [];

    /**
     * Map of enrollment ULID => optional remark string (max 100 chars).
     *
     * @var array<string, string>
     */
    public array $remarks = [];

    private bool $existingSessionLoaded = false;

    private ?AttendanceSession $resolvedExistingSession = null;

    private bool $nonWorkingReasonLoaded = false;

    private ?string $resolvedNonWorkingReason = null;

    private bool $readOnlyNoticeLoaded = false;

    private ?string $resolvedReadOnlyNotice = null;

    private bool $savedBySummaryLoaded = false;

    private ?string $resolvedSavedBySummary = null;

    /**
     * Re-verify attendance viewing and section teacher assignment on every Livewire request.
     */
    public function boot(): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User || ! $actor->can('viewAny', AttendanceSession::class)) {
            abort(403);
        }

        if (
            $this->sectionId !== ''
            && ! $actor->can('manage', AttendanceSession::class)
            && $this->section->class_teacher_user_id !== $actor->id
        ) {
            abort(403);
        }
    }

    /**
     * Validate route parameters, enforce register viewing access, and hydrate initial form state.
     */
    public function mount(Section $section, string $date): void
    {
        $school = CurrentSchool::getOrFail();

        if ($section->school_id !== $school->id) {
            abort(404);
        }

        $parsedDate = CarbonImmutable::createFromFormat('!Y-m-d', $date, IndianDate::TIMEZONE);

        if (! $parsedDate instanceof CarbonImmutable || $parsedDate->format('Y-m-d') !== $date) {
            abort(404);
        }

        $actor = auth()->user();

        if (! $actor instanceof User || ! $actor->can('viewAny', AttendanceSession::class)) {
            abort(403);
        }

        if (! $actor->can('manage', AttendanceSession::class) && $section->class_teacher_user_id !== $actor->id) {
            abort(403);
        }

        $this->sectionId = $section->id;
        $this->date = $date;

        $this->hydrateFromRegister($this->register);
    }

    /**
     * Save or update the section's attendance register using TakeAttendance.
     */
    public function save(TakeAttendance $takeAttendance): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $section = $this->section;
        $targetDate = $this->targetDate;

        // Pass null session so Gate evaluates existence directly; TakeAttendance re-authorizes against the locked row.
        $this->authorize('mark', [AttendanceSession::class, $section, $targetDate]);

        try {
            $takeAttendance->handle(
                actor: $actor,
                section: $section,
                date: $targetDate,
                statuses: $this->statuses,
                expectedVersion: $this->version,
                remarks: $this->remarks,
            );
        } catch (ModelNotFoundException) {
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This section or academic year no longer exists.'));

            return;
        }

        $this->resetValidation();
        $this->clearComputedCaches();

        // Hydrate via computed $this->register so the re-render reuses the same result without extra queries.
        $this->hydrateFromRegister($this->register);

        Flux::toast(
            variant: 'success',
            text: __('Attendance saved.'),
        );
    }

    /**
     * Reload the latest server register state (used after optimistic-lock version conflicts).
     */
    public function reloadRegister(): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User || ! $actor->can('viewAny', AttendanceSession::class)) {
            abort(403);
        }

        if (! $actor->can('manage', AttendanceSession::class) && $this->section->class_teacher_user_id !== $actor->id) {
            abort(403);
        }

        $this->resetValidation();
        $this->clearComputedCaches();

        $this->hydrateFromRegister($this->register);
    }

    /**
     * Export the viewed month's register for this section as an XLSX spreadsheet.
     */
    public function exportMonthlyRegister(ExportMonthlyRegister $exporter): StreamedResponse
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('export', [AttendanceSession::class, $this->section]);

        return $exporter->toDownloadResponse($actor, $this->section, substr($this->date, 0, 7));
    }

    /**
     * Get the current school tenant.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Load the locked section with its class, academic year, and class teacher.
     */
    #[Computed]
    public function section(): Section
    {
        return Section::query()
            ->with(['schoolClass:id,name', 'academicYear', 'classTeacher:id,name'])
            ->whereKey($this->sectionId)
            ->firstOrFail();
    }

    /**
     * Get the parsed start-of-day CarbonImmutable for the locked calendar date.
     */
    #[Computed]
    public function targetDate(): CarbonImmutable
    {
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $this->date, IndianDate::TIMEZONE);

        if (! $parsed instanceof CarbonImmutable) {
            abort(404);
        }

        return $parsed->startOfDay();
    }

    /**
     * Resolve the register rows and session state for this section and date.
     */
    #[Computed]
    public function register(): ResolvedRegister
    {
        return app(ResolveRegister::class)->handle($this->section, $this->targetDate);
    }

    /**
     * Get the already-saved attendance session, memoizing null safely across row loops.
     */
    #[Computed]
    public function existingSession(): ?AttendanceSession
    {
        if (! $this->existingSessionLoaded) {
            $this->resolvedExistingSession = $this->register->session?->loadMissing('updatedBy:id,name');
            $this->existingSessionLoaded = true;
        }

        return $this->resolvedExistingSession;
    }

    /**
     * Determine whether the current user can create or update attendance on this section/date.
     */
    #[Computed]
    public function canMark(): bool
    {
        return auth()->user()?->can('mark', [
            AttendanceSession::class,
            $this->section,
            $this->targetDate,
            $this->existingSession,
        ]) ?? false;
    }

    /**
     * Resolve non-working day metadata once per request (non-null array so #[Computed] caches natively).
     *
     * @return array{holiday_name: string|null, non_working_reason: string|null}
     */
    #[Computed]
    public function dayBannerContext(): array
    {
        if ($this->existingSession instanceof AttendanceSession) {
            return [
                'holiday_name' => null,
                'non_working_reason' => null,
            ];
        }

        if ($this->school->isWeeklyOff($this->targetDate)) {
            $reason = __(':day: no attendance', ['day' => $this->targetDate->format('l')]);

            return [
                'holiday_name' => null,
                'non_working_reason' => is_string($reason) ? $reason : null,
            ];
        }

        $name = Holiday::query()
            ->where('date', $this->date)
            ->value('name');

        $holidayName = is_string($name) && $name !== '' ? $name : null;
        $holidayReason = $holidayName !== null
            ? __(':holiday: no attendance', ['holiday' => $holidayName])
            : null;

        return [
            'holiday_name' => $holidayName,
            'non_working_reason' => is_string($holidayReason) ? $holidayReason : null,
        ];
    }

    /**
     * Show the "no attendance" non-working day banner only when no session exists for that date.
     */
    #[Computed]
    public function nonWorkingReason(): ?string
    {
        if (! $this->nonWorkingReasonLoaded) {
            $this->resolvedNonWorkingReason = $this->dayBannerContext['non_working_reason'];
            $this->nonWorkingReasonLoaded = true;
        }

        return $this->resolvedNonWorkingReason;
    }

    /**
     * Provide an explanatory notice when viewing a register in read-only mode.
     */
    #[Computed]
    public function readOnlyNotice(): ?string
    {
        if (! $this->readOnlyNoticeLoaded) {
            $this->resolvedReadOnlyNotice = $this->computeReadOnlyNotice();
            $this->readOnlyNoticeLoaded = true;
        }

        return $this->resolvedReadOnlyNotice;
    }

    /**
     * Format the "Saved by {name} at {time}" indicator when a session exists.
     */
    #[Computed]
    public function savedBySummary(): ?string
    {
        if (! $this->savedBySummaryLoaded) {
            $session = $this->existingSession;

            if ($session instanceof AttendanceSession) {
                $name = $session->updatedBy->name;
                $time = ($session->updated_at ?? $session->taken_at)->timezone(IndianDate::TIMEZONE)->format('g:i A');

                $this->resolvedSavedBySummary = __('Saved by :name at :time', [
                    'name' => $name,
                    'time' => $time,
                ]);
            } else {
                $this->resolvedSavedBySummary = null;
            }

            $this->savedBySummaryLoaded = true;
        }

        return $this->resolvedSavedBySummary;
    }

    /**
     * Expose ordered status options for rendering large mobile toggle buttons.
     *
     * @return list<AttendanceStatus>
     */
    #[Computed]
    public function statusOptions(): array
    {
        return AttendanceStatus::cases();
    }

    /**
     * Render the daily attendance marking screen.
     */
    public function render(): View
    {
        return view('livewire.attendance.mark');
    }

    /**
     * Compute the read-only explanation banner when marking is disallowed.
     */
    private function computeReadOnlyNotice(): ?string
    {
        if ($this->canMark || $this->nonWorkingReason !== null) {
            return null;
        }

        $academicYear = $this->section->academicYear;

        if ($academicYear->isClosed()) {
            return __('This academic year is closed. Attendance records are read-only.');
        }

        if ($this->date > $this->school->today()->toDateString()) {
            return __('Attendance cannot be marked for a future date.');
        }

        if (
            $this->date < $academicYear->starts_on->toDateString()
            || $this->date > $academicYear->ends_on->toDateString()
        ) {
            return __('This date falls outside the selected academic year.');
        }

        return __('Read-only view. Only School Admins or Owners can edit past attendance.');
    }

    /**
     * Hydrate statuses, remarks, and locked version from a resolved register.
     */
    private function hydrateFromRegister(ResolvedRegister $register): void
    {
        $this->version = $register->version;
        $canMark = $this->canMark;

        $statuses = [];
        $remarks = [];

        foreach ($register->rows as $row) {
            if ($row->status !== null) {
                $statuses[$row->enrollmentId] = $row->status->value;
            } elseif ($canMark) {
                $statuses[$row->enrollmentId] = AttendanceStatus::Present->value;
            } else {
                $statuses[$row->enrollmentId] = '';
            }

            $remarks[$row->enrollmentId] = $row->remark ?? '';
        }

        $this->statuses = $statuses;
        $this->remarks = $remarks;
    }

    /**
     * Forget cached computed state before hydrating fresh register data.
     */
    private function clearComputedCaches(): void
    {
        $this->existingSessionLoaded = false;
        $this->resolvedExistingSession = null;
        $this->nonWorkingReasonLoaded = false;
        $this->resolvedNonWorkingReason = null;
        $this->readOnlyNoticeLoaded = false;
        $this->resolvedReadOnlyNotice = null;
        $this->savedBySummaryLoaded = false;
        $this->resolvedSavedBySummary = null;

        unset(
            $this->register,
            $this->existingSession,
            $this->canMark,
            $this->dayBannerContext,
            $this->nonWorkingReason,
            $this->readOnlyNotice,
            $this->savedBySummary,
        );
    }
}
