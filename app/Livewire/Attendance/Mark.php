<?php

namespace App\Livewire\Attendance;

use App\Actions\Attendance\Data\ResolvedRegister;
use App\Actions\Attendance\ResolveRegister;
use App\Actions\Attendance\TakeAttendance;
use App\Enums\AttendanceStatus;
use App\Models\AttendanceSession;
use App\Models\Holiday;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Mobile-first daily section register marking and editing screen.
 *
 * Snapshot state holds only sectionId, date, version, statuses, and remarks — never guardian or sensitive student data.
 *
 * @property-read School $school
 * @property-read string $timezone
 * @property-read Section $section
 * @property-read CarbonImmutable $targetDate
 * @property-read ResolvedRegister $register
 * @property-read AttendanceSession|null $existingSession
 * @property-read bool $canMark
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
     * Map of enrollment ULID => AttendanceStatus backing value.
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

    private bool $holidayLoaded = false;

    private ?string $resolvedHolidayName = null;

    /**
     * Validate route parameters, enforce register viewing access, and hydrate initial form state.
     */
    public function mount(Section $section, string $date, ResolveRegister $resolveRegister): void
    {
        $school = CurrentSchool::getOrFail();

        if ($section->school_id !== $school->id) {
            abort(404);
        }

        $timezone = $school->timezone !== '' ? $school->timezone : 'Asia/Kolkata';
        $parsedDate = CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone);

        if (! $parsedDate instanceof CarbonImmutable || $parsedDate->format('Y-m-d') !== $date) {
            abort(404);
        }

        $actor = auth()->user();

        if (! $actor instanceof User || ! $actor->can('viewAny', AttendanceSession::class)) {
            abort(403);
        }

        $canManage = $actor->can('manage', AttendanceSession::class);

        if (! $canManage && $section->class_teacher_user_id !== $actor->id) {
            abort(403);
        }

        $this->sectionId = $section->id;
        $this->date = $date;

        $register = $resolveRegister->handle($section, $parsedDate);
        $this->hydrateFromRegister($register);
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
     * Get the school's configured timezone.
     */
    #[Computed]
    public function timezone(): string
    {
        return $this->school->timezone !== '' ? $this->school->timezone : 'Asia/Kolkata';
    }

    /**
     * Load the locked section with its grade, academic year, and class teacher.
     */
    #[Computed]
    public function section(): Section
    {
        return Section::query()
            ->with(['grade:id,name', 'academicYear', 'classTeacher:id,name'])
            ->whereKey($this->sectionId)
            ->firstOrFail();
    }

    /**
     * Get the parsed start-of-day CarbonImmutable for the locked calendar date.
     */
    #[Computed]
    public function targetDate(): CarbonImmutable
    {
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $this->date, $this->timezone);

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
     * Get the already-saved attendance session, if any.
     */
    #[Computed]
    public function existingSession(): ?AttendanceSession
    {
        return $this->register->session?->loadMissing('updatedBy:id,name');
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
     * Show the "no attendance" non-working day banner only when no session exists for that date.
     */
    #[Computed]
    public function nonWorkingReason(): ?string
    {
        if ($this->existingSession instanceof AttendanceSession) {
            return null;
        }

        if ($this->school->isWeeklyOff($this->targetDate)) {
            $reason = __(':day: no attendance', ['day' => $this->targetDate->format('l')]);

            return is_string($reason) ? $reason : null;
        }

        $holidayName = $this->holidayName();

        if ($holidayName !== null) {
            $reason = __(':holiday: no attendance', ['holiday' => $holidayName]);

            return is_string($reason) ? $reason : null;
        }

        return null;
    }

    /**
     * Look up and memoize any holiday name on the locked calendar date.
     */
    private function holidayName(): ?string
    {
        if (! $this->holidayLoaded) {
            $name = Holiday::query()
                ->whereDate('date', $this->date)
                ->value('name');

            $this->resolvedHolidayName = is_string($name) && $name !== '' ? $name : null;
            $this->holidayLoaded = true;
        }

        return $this->resolvedHolidayName;
    }

    /**
     * Provide an explanatory notice when viewing a register in read-only mode.
     */
    #[Computed]
    public function readOnlyNotice(): ?string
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
     * Format the "Saved by {name} at {time}" indicator when a session exists.
     */
    #[Computed]
    public function savedBySummary(): ?string
    {
        $session = $this->existingSession;

        if (! $session instanceof AttendanceSession) {
            return null;
        }

        $name = $session->updatedBy->name;
        $time = ($session->updated_at ?? $session->taken_at)->timezone($this->timezone)->format('g:i A');

        return __('Saved by :name at :time', [
            'name' => $name,
            'time' => $time,
        ]);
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
     * Save or update the section's attendance register using TakeAttendance.
     */
    public function save(TakeAttendance $takeAttendance, ResolveRegister $resolveRegister): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $section = $this->section;
        $targetDate = $this->targetDate;

        $this->authorize('mark', [AttendanceSession::class, $section, $targetDate, $this->existingSession]);

        $takeAttendance->handle(
            actor: $actor,
            section: $section,
            date: $targetDate,
            statuses: $this->statuses,
            expectedVersion: $this->version,
            remarks: $this->remarks,
        );

        $this->resetValidation();
        $this->clearCachedRegisterState();

        $freshRegister = $resolveRegister->handle($section, $targetDate);
        $this->hydrateFromRegister($freshRegister);

        Flux::toast(
            variant: 'success',
            text: __('Attendance saved.'),
        );
    }

    /**
     * Reload the latest server register state (used after optimistic-lock version conflicts).
     */
    public function reloadRegister(ResolveRegister $resolveRegister): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User || ! $actor->can('viewAny', AttendanceSession::class)) {
            abort(403);
        }

        if (! $actor->can('manage', AttendanceSession::class) && $this->section->class_teacher_user_id !== $actor->id) {
            abort(403);
        }

        $this->resetValidation();
        $this->clearCachedRegisterState();

        $freshRegister = $resolveRegister->handle($this->section, $this->targetDate);
        $this->hydrateFromRegister($freshRegister);
    }

    /**
     * Hydrate statuses, remarks, and locked version from a resolved register.
     */
    private function hydrateFromRegister(ResolvedRegister $register): void
    {
        $this->version = $register->version;

        $statuses = [];
        $remarks = [];

        foreach ($register->rows as $row) {
            $statuses[$row->enrollmentId] = ($row->status ?? AttendanceStatus::Present)->value;
            $remarks[$row->enrollmentId] = $row->remark ?? '';
        }

        $this->statuses = $statuses;
        $this->remarks = $remarks;
    }

    /**
     * Forget computed properties before hydrating fresh register data.
     */
    private function clearCachedRegisterState(): void
    {
        $this->holidayLoaded = false;
        $this->resolvedHolidayName = null;

        unset(
            $this->register,
            $this->existingSession,
            $this->canMark,
            $this->nonWorkingReason,
            $this->readOnlyNotice,
            $this->savedBySummary,
        );
    }

    public function render(): View
    {
        return view('livewire.attendance.mark');
    }
}
