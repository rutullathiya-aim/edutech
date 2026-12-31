<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use App\Queries\SchoolCalendarQuery;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class AttendanceSessionPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view attendance sessions in the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::AttendanceView);
    }

    /**
     * Determine whether the user can view a specific attendance session.
     */
    public function view(User $user, AttendanceSession $session): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::AttendanceView, $session->school_id);
    }

    /**
     * Determine whether the user holds full attendance management rights (all sections and past dates).
     */
    public function manage(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::AttendanceManage);
    }

    /**
     * Determine whether the user may mark attendance for at least their own sections.
     */
    public function markAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::AttendanceManage)
            || $this->canForCurrentSchool($user, SchoolPermission::AttendanceMark);
    }

    /**
     * Determine whether the user can mark or edit attendance for a section on the given date.
     *
     * Days that are not working days (holidays and weekly offs) block creating new sessions; existing sessions remain editable by those who manage attendance.
     * Class teachers may go back as many days as the school's edit window allows.
     */
    public function mark(
        User $user,
        Section $section,
        CarbonInterface $date,
        ?AttendanceSession $existingSession = null,
    ): bool {
        $school = CurrentSchool::get();

        if (! $school instanceof School || $section->school_id !== $school->id) {
            return false;
        }

        $hasActiveMembership = $user->memberships()
            ->where('school_id', $section->school_id)
            ->active()
            ->exists();

        if (! $hasActiveMembership) {
            return false;
        }

        $canManage = $this->canForSchoolRecord($user, SchoolPermission::AttendanceManage, $section->school_id);
        $canMarkAssigned = $this->canForSchoolRecord($user, SchoolPermission::AttendanceMark, $section->school_id);

        if (! $canManage && ! $canMarkAssigned) {
            return false;
        }

        $targetDateStr = $date->format('Y-m-d');
        $targetDate = CarbonImmutable::createFromFormat('!Y-m-d', $targetDateStr)->startOfDay();
        $today = $school->today();
        $todayStr = $today->toDateString();

        if ($targetDateStr > $todayStr) {
            return false;
        }

        $academicYear = $section->relationLoaded('academicYear')
            ? $section->academicYear
            : $section->academicYear()->first();

        if (! $academicYear instanceof AcademicYear || $academicYear->isClosed()) {
            return false;
        }

        if (
            $targetDateStr < $academicYear->starts_on->toDateString()
            || $targetDateStr > $academicYear->ends_on->toDateString()
        ) {
            return false;
        }

        $hasExistingSession = $existingSession instanceof AttendanceSession
            ? ($existingSession->school_id === $section->school_id
                && $existingSession->section_id === $section->id
                && $existingSession->date->toDateString() === $targetDateStr)
            : AttendanceSession::query()
                ->where('school_id', $section->school_id)
                ->where('section_id', $section->id)
                ->where('date', $targetDateStr)
                ->exists();

        if (
            ! ($hasExistingSession && $canManage)
            && app(SchoolCalendarQuery::class)->nonWorkingReason($school, $targetDate) !== null
        ) {
            return false;
        }

        if ($canManage) {
            return true;
        }

        $earliestTeacherDateStr = $today->subDays($school->attendanceEditWindowDays())->toDateString();

        return $section->isClassTeacher($user->id)
            && $targetDateStr >= $earliestTeacherDateStr;
    }

    /**
     * Determine whether the user can delete a section's saved register, for example one taken on the wrong date.
     */
    public function clear(User $user, Section $section, AttendanceSession $session): bool
    {
        $school = CurrentSchool::get();

        if (
            ! $school instanceof School
            || $section->school_id !== $school->id
            || $session->school_id !== $school->id
            || $session->section_id !== $section->id
        ) {
            return false;
        }

        if (! $this->canForSchoolRecord($user, SchoolPermission::AttendanceManage, $section->school_id)) {
            return false;
        }

        $hasActiveMembership = $user->memberships()
            ->where('school_id', $section->school_id)
            ->active()
            ->exists();

        if (! $hasActiveMembership) {
            return false;
        }

        $academicYear = $section->relationLoaded('academicYear')
            ? $section->academicYear
            : $section->academicYear()->first();

        return $academicYear instanceof AcademicYear && ! $academicYear->isClosed();
    }

    /**
     * Determine whether the user can export monthly attendance registers for a section.
     */
    public function export(User $user, Section $section): bool
    {
        $school = CurrentSchool::get();

        if (! $school instanceof School || $section->school_id !== $school->id) {
            return false;
        }

        if (! $this->canForSchoolRecord($user, SchoolPermission::AttendanceView, $section->school_id)) {
            return false;
        }

        $hasActiveMembership = $user->memberships()
            ->where('school_id', $section->school_id)
            ->active()
            ->exists();

        if (! $hasActiveMembership) {
            return false;
        }

        if ($this->canForSchoolRecord($user, SchoolPermission::AttendanceManage, $section->school_id)) {
            return true;
        }

        return $section->isClassTeacher($user->id);
    }
}
