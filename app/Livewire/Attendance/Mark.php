<?php

namespace App\Livewire\Attendance;

use App\Actions\Attendance\ClearAttendanceRegister;
use App\Actions\Attendance\Data\ResolvedRegister;
use App\Actions\Attendance\ExportMonthlyRegister;
use App\Actions\Attendance\ResolveRegister;
use App\Actions\Attendance\TakeAttendance;
use App\Enums\AttendanceStatus;
use App\Models\Activity;
use App\Models\AttendanceSession;
use App\Models\Holiday;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use App\Queries\AttendanceOverviewQuery;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Daily register for one section: take, edit, clear, and export it, and review its history.
 *
 * Snapshot state holds only the section ID, date, version, statuses, remarks, and the history flag, never guardian or other sensitive student data.
 *
 * @phpstan-type HistoryChange array{student: string, from: string|null, to: string|null, remark_from: string|null, remark_to: string|null, remark_changed: bool}
 * @phpstan-type HistoryEntry array{id: string, event: string, label: string, color: string, causer: string, time: string, counts: array<string, int>, changes: list<HistoryChange>}
 *
 * @property-read School $school
 * @property-read Section $section
 * @property-read CarbonImmutable $targetDate
 * @property-read string $todayStr
 * @property-read ResolvedRegister $register
 * @property-read AttendanceSession|null $existingSession
 * @property-read bool $canManage
 * @property-read bool $canMark
 * @property-read bool $canClear
 * @property-read bool $canExport
 * @property-read array{holiday_name: string|null, non_working_reason: string|null} $dayBannerContext
 * @property-read string|null $nonWorkingReason
 * @property-read string|null $readOnlyNotice
 * @property-read list<AttendanceStatus> $statusOptions
 * @property-read list<HistoryEntry> $historyEntries
 */
#[Title('Take attendance')]
class Mark extends Component
{
    /** Browser event carrying the saved register, so the page resets its unsaved-change tracking. */
    public const string REGISTER_LOADED_EVENT = 'attendance-register-loaded';

    public const string CLEAR_MODAL = 'clear-attendance-register';

    private const int HISTORY_LIMIT = 50;

    #[Locked]
    public string $sectionId = '';

    #[Locked]
    public string $date = '';

    #[Locked]
    public int $version = 0;

    /**
     * Map of enrollment ULID => AttendanceStatus value, or an empty string on unmarked read-only screens.
     *
     * Typed mixed because the client can send any shape. Read it through normalizedStatuses().
     */
    public mixed $statuses = [];

    /**
     * Map of enrollment ULID => optional remark (max 100 characters).
     *
     * Typed mixed because the client can send any shape. Read it through normalizedRemarks().
     */
    public mixed $remarks = [];

    public bool $showHistory = false;

    private bool $existingSessionLoaded = false;

    private ?AttendanceSession $resolvedExistingSession = null;

    private bool $nonWorkingReasonLoaded = false;

    private ?string $resolvedNonWorkingReason = null;

    private bool $readOnlyNoticeLoaded = false;

    private ?string $resolvedReadOnlyNotice = null;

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
     * Validate the route parameters and hydrate the register.
     *
     * The section is looked up within what the user may open, so another teacher's section is a 404 like a missing one.
     */
    public function mount(string $section, string $date): void
    {
        $school = CurrentSchool::getOrFail();
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        if (! Str::isUlid($section) || ! IndianDate::parseDatabaseDate($date) instanceof CarbonImmutable) {
            abort(404);
        }

        $visibleSection = Section::query()
            ->whereKey($section)
            ->where('school_id', $school->id)
            ->when(
                ! $actor->can('manage', AttendanceSession::class),
                static fn ($query) => $query->where('class_teacher_user_id', $actor->id),
            )
            ->first(['id', 'school_id']);

        if (! $visibleSection instanceof Section) {
            abort(404);
        }

        $this->sectionId = $visibleSection->id;
        $this->date = $date;

        $this->hydrateFromRegister($this->register);
    }

    /**
     * Normalize client-sent statuses so a tampered payload cannot break rendering.
     */
    public function updatedStatuses(): void
    {
        $this->statuses = $this->normalizedStatuses();
    }

    /**
     * Normalize client-sent remarks so a tampered payload cannot break rendering.
     */
    public function updatedRemarks(): void
    {
        $this->remarks = $this->normalizedRemarks();
    }

    /**
     * Save or update the register, optionally opening the next section that still needs its register.
     */
    public function save(TakeAttendance $takeAttendance, mixed $openNext = false): void
    {
        $actor = $this->actor();

        try {
            // Pass no session so the Gate checks existence itself; TakeAttendance re-authorizes against the locked row.
            $this->authorize('mark', [AttendanceSession::class, $this->section, $this->targetDate]);

            $takeAttendance->handle(
                actor: $actor,
                section: $this->section,
                date: $this->targetDate,
                statuses: $this->normalizedStatuses(),
                expectedVersion: $this->version,
                remarks: $this->normalizedRemarks(),
            );
        } catch (AuthorizationException) {
            $this->showSavedRegister();
            Flux::toast(variant: 'danger', text: __('You can no longer edit this register. Your changes were not saved.'));

            return;
        } catch (ModelNotFoundException) {
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This section or academic year no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $this->showValidationErrors($exception);

            return;
        }

        $nextUrl = $openNext === true && $this->canManage ? $this->nextUnmarkedSectionUrl() : null;

        $this->showSavedRegister($nextUrl);

        if ($openNext === true && $this->canManage && $nextUrl === null) {
            Flux::toast(variant: 'success', text: __('Attendance saved. Every section with students is marked for this date.'));

            return;
        }

        Flux::toast(variant: 'success', text: __('Attendance saved.'));
    }

    /**
     * Reload the latest saved register, discarding unsaved changes (used after version conflicts).
     */
    public function reloadRegister(): void
    {
        $this->showSavedRegister();
    }

    /**
     * Delete the saved register for this date, for example one taken on the wrong day.
     */
    public function clearRegister(ClearAttendanceRegister $clearAttendanceRegister): void
    {
        $actor = $this->actor();

        try {
            $clearAttendanceRegister->handle($actor, $this->section, $this->targetDate, $this->version);
        } catch (AuthorizationException) {
            Flux::modal(self::CLEAR_MODAL)->close();
            $this->showSavedRegister();
            Flux::toast(variant: 'danger', text: __('You can no longer clear this register.'));

            return;
        } catch (ModelNotFoundException) {
            Flux::modal(self::CLEAR_MODAL)->close();
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This section or academic year no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            Flux::modal(self::CLEAR_MODAL)->close();
            $this->showValidationErrors($exception);

            return;
        }

        Flux::modal(self::CLEAR_MODAL)->close();
        $this->showSavedRegister();
        Flux::toast(variant: 'success', text: __('Register cleared.'));
    }

    /**
     * Open the register's change history.
     */
    public function openHistory(): void
    {
        $this->showHistory = true;
        unset($this->historyEntries);
    }

    /**
     * Export the viewed month's register for this section as an XLSX spreadsheet.
     */
    public function exportMonthlyRegister(ExportMonthlyRegister $exporter): ?StreamedResponse
    {
        $actor = $this->actor();

        $this->authorize('export', [AttendanceSession::class, $this->section]);

        try {
            return $exporter->toDownloadResponse($actor, $this->section, substr($this->date, 0, 7));
        } catch (ValidationException $exception) {
            $message = $exception->validator->errors()->first();
            Flux::toast(variant: 'danger', text: $message !== '' ? $message : __('Unable to export the register.'));

            return null;
        }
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
     * Get the parsed start-of-day date for the locked calendar date.
     */
    #[Computed]
    public function targetDate(): CarbonImmutable
    {
        $parsed = IndianDate::parseDatabaseDate($this->date);

        if (! $parsed instanceof CarbonImmutable) {
            abort(404);
        }

        return $parsed;
    }

    /**
     * Get today's date in the school's timezone.
     */
    #[Computed]
    public function todayStr(): string
    {
        return $this->school->today()->toDateString();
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
     * Get the saved session with who took and last edited it, memoizing null safely across row loops.
     */
    #[Computed]
    public function existingSession(): ?AttendanceSession
    {
        if (! $this->existingSessionLoaded) {
            $this->resolvedExistingSession = $this->register->session?->loadMissing(['takenBy:id,name', 'updatedBy:id,name']);
            $this->existingSessionLoaded = true;
        }

        return $this->resolvedExistingSession;
    }

    /**
     * Determine whether the user manages attendance for every section and date.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('manage', AttendanceSession::class) ?? false;
    }

    /**
     * Determine whether the current user can create or update attendance on this section and date.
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
     * Determine whether the current user can delete the saved register.
     */
    #[Computed]
    public function canClear(): bool
    {
        $session = $this->existingSession;

        return $session instanceof AttendanceSession
            && (auth()->user()?->can('clear', [AttendanceSession::class, $this->section, $session]) ?? false);
    }

    /**
     * Determine whether the current user can export this section's monthly register.
     */
    #[Computed]
    public function canExport(): bool
    {
        return auth()->user()?->can('export', [AttendanceSession::class, $this->section]) ?? false;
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
            ->coveringDate($this->date)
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
     * Expose ordered status options for the status controls.
     *
     * @return list<AttendanceStatus>
     */
    #[Computed]
    public function statusOptions(): array
    {
        return AttendanceStatus::cases();
    }

    /**
     * Load who took, edited, or cleared this register, newest first, once the history is opened.
     *
     * @return list<HistoryEntry>
     */
    #[Computed]
    public function historyEntries(): array
    {
        if (! $this->showHistory) {
            return [];
        }

        $activities = Activity::query()
            ->where('school_id', $this->school->id)
            ->where('log_name', 'attendance')
            ->where('subject_type', (new AttendanceSession)->getMorphClass())
            ->where('properties->section_id', $this->sectionId)
            ->where('properties->date', $this->date)
            ->latest()
            ->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get();

        $causerNames = User::query()
            ->whereIn('id', $activities->pluck('causer_id')->filter()->unique()->values())
            ->pluck('name', 'id');

        $studentNames = $this->register->rows->mapWithKeys(
            static fn ($row): array => [$row->enrollmentId => $row->studentName],
        );

        $entries = [];

        foreach ($activities as $activity) {
            $properties = $activity->properties ?? collect();
            $rawCounts = $properties->get('counts');
            $rawChanges = $properties->get('changes');

            $counts = [];

            foreach (AttendanceStatus::cases() as $status) {
                $value = is_array($rawCounts) ? ($rawCounts[$status->value] ?? 0) : 0;
                $counts[$status->value] = is_numeric($value) ? (int) $value : 0;
            }

            $changes = [];

            foreach (is_array($rawChanges) ? $rawChanges : [] as $enrollmentId => $change) {
                if (! is_array($change)) {
                    continue;
                }

                $statusChange = is_array($change['status'] ?? null) ? $change['status'] : null;
                $remarkChange = is_array($change['remark'] ?? null) ? $change['remark'] : null;
                $studentName = $studentNames->get((string) $enrollmentId);

                $changes[] = [
                    'student' => is_string($studentName) ? $studentName : __('A student no longer on this register'),
                    'from' => AttendanceStatus::tryFrom(self::stringOrEmpty($statusChange[0] ?? null))?->label(),
                    'to' => AttendanceStatus::tryFrom(self::stringOrEmpty($statusChange[1] ?? null))?->label(),
                    'remark_from' => self::stringOrNull($remarkChange[0] ?? null),
                    'remark_to' => self::stringOrNull($remarkChange[1] ?? null),
                    'remark_changed' => $remarkChange !== null,
                ];
            }

            [$label, $color] = match ($activity->event) {
                'attendance_taken' => [__('Register taken'), 'emerald'],
                'attendance_updated' => [__('Register edited'), 'sky'],
                'attendance_cleared' => [__('Register cleared'), 'rose'],
                default => [$activity->description, 'zinc'],
            };

            $causerName = $causerNames->get((string) $activity->causer_id);

            $entries[] = [
                'id' => $activity->id,
                'event' => (string) $activity->event,
                'label' => $label,
                'color' => $color,
                'causer' => is_string($causerName) ? $causerName : __('Former staff member'),
                'time' => $activity->created_at?->format('d/m/Y, g:i A') ?? '',
                'counts' => $counts,
                'changes' => $changes,
            ];
        }

        return $entries;
    }

    /**
     * Render the daily attendance marking screen.
     */
    public function render(): View
    {
        return view('livewire.attendance.mark');
    }

    /**
     * Get the signed-in user or stop the request.
     */
    private function actor(): User
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    /**
     * Re-read the saved register and tell the page it is the new baseline for unsaved changes.
     */
    private function showSavedRegister(?string $nextUrl = null): void
    {
        $this->resetValidation();
        $this->clearComputedCaches();
        $this->hydrateFromRegister($this->register);

        $this->dispatch(
            self::REGISTER_LOADED_EVENT,
            statuses: $this->statuses,
            remarks: $this->remarks,
            nextUrl: $nextUrl,
        );
    }

    /**
     * Show a save or clear validation failure. A version conflict also raises a toast, since the banner may be out of view.
     */
    private function showValidationErrors(ValidationException $exception): void
    {
        $this->setErrorBag($exception->validator->errors());
        $this->clearComputedCaches();

        $versionMessage = $exception->validator->errors()->first('version');

        if ($versionMessage !== '') {
            Flux::toast(variant: 'danger', text: $versionMessage);
        }
    }

    /**
     * Find the next section, in class order, that has students but no register on this date.
     */
    private function nextUnmarkedSectionUrl(): ?string
    {
        $academicYear = $this->section->academicYear;
        $rows = app(AttendanceOverviewQuery::class)->sectionRows($this->school, $academicYear, $this->date);

        $currentIndex = null;
        $candidates = [];

        foreach ($rows as $index => $row) {
            if ($row['section']->id === $this->sectionId) {
                $currentIndex = $index;

                continue;
            }

            if (! $row['session'] instanceof AttendanceSession && $row['student_count'] > 0) {
                $candidates[$index] = $row['section']->id;
            }
        }

        if ($candidates === []) {
            return null;
        }

        $nextSectionId = null;

        foreach ($candidates as $index => $sectionId) {
            if ($currentIndex === null || $index > $currentIndex) {
                $nextSectionId = $sectionId;

                break;
            }
        }

        $nextSectionId ??= reset($candidates);

        return route('attendance.mark', [
            'school' => $this->school->id,
            'section' => $nextSectionId,
            'date' => $this->date,
        ]);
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

        if ($this->date > $this->todayStr) {
            return __('Attendance cannot be marked for a future date.');
        }

        if (
            $this->date < $academicYear->starts_on->toDateString()
            || $this->date > $academicYear->ends_on->toDateString()
        ) {
            return __('This date falls outside the selected academic year.');
        }

        if (! $this->canManage && $this->date < $this->todayStr) {
            return __('Read-only view. Only School Admins or Owners can edit past attendance.');
        }

        return __('Read-only view. You cannot edit this register.');
    }

    /**
     * Hydrate statuses, remarks, and the locked version from a resolved register.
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
     * Keep only string enrollment keys with string values.
     *
     * @return array<string, string>
     */
    private function normalizedStatuses(): array
    {
        return self::stringMap($this->statuses);
    }

    /**
     * Keep only string enrollment keys with string values.
     *
     * @return array<string, string>
     */
    private function normalizedRemarks(): array
    {
        return self::stringMap($this->remarks);
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $map = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && is_string($item)) {
                $map[$key] = $item;
            }
        }

        return $map;
    }

    private static function stringOrEmpty(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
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

        unset(
            $this->register,
            $this->existingSession,
            $this->canMark,
            $this->canClear,
            $this->dayBannerContext,
            $this->nonWorkingReason,
            $this->readOnlyNotice,
            $this->historyEntries,
        );
    }
}
