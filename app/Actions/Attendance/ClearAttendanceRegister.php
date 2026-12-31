<?php

namespace App\Actions\Attendance;

use App\Concerns\InteractsWithTenantActions;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ClearAttendanceRegister
{
    use InteractsWithTenantActions;

    /**
     * Delete a section's register for one date, with every student record on it, and log what was removed.
     *
     * Lets a manager undo a register taken by mistake, which also frees the date for a holiday.
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<Section|AcademicYear|School>
     * @throws ValidationException
     */
    public function handle(User $actor, Section $section, CarbonInterface $date, int $expectedVersion): void
    {
        $school = CurrentSchool::getOrFail();

        // Enforce attendance.manage (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manage', AttendanceSession::class);

        if ($section->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
        }

        $dateStr = $date->format('Y-m-d');

        $this->transactionWithBackoff(function () use ($actor, $school, $section, $dateStr, $expectedVersion): void {
            // Canonical lock order: school -> academic_year -> section -> attendance session.
            $this->lockSchool($school->id);
            $this->ensureActiveMember($actor, $school->id);

            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($section->academic_year_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedSection = Section::query()
                ->where('school_id', $school->id)
                ->whereKey($section->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedSection->setRelation('academicYear', $lockedYear);

            $lockedSession = AttendanceSession::query()
                ->where('school_id', $school->id)
                ->where('section_id', $lockedSection->id)
                ->where('date', $dateStr)
                ->lockForUpdate()
                ->first();

            if (! $lockedSession instanceof AttendanceSession) {
                throw ValidationException::withMessages([
                    'version' => __('This register was already cleared. Reload to see the latest.'),
                ]);
            }

            Gate::forUser($actor)->authorize('clear', [AttendanceSession::class, $lockedSection, $lockedSession]);

            if ($lockedSession->version !== $expectedVersion) {
                throw ValidationException::withMessages([
                    'version' => __('This register changed since you opened it. Reload to see the latest before clearing it.'),
                ]);
            }

            $properties = [
                'section_id' => $lockedSection->id,
                'academic_year_id' => $lockedSection->academic_year_id,
                'date' => $dateStr,
                'counts' => [
                    'present' => $lockedSession->present_count,
                    'absent' => $lockedSession->absent_count,
                    'late' => $lockedSession->late_count,
                    'half_day' => $lockedSession->half_day_count,
                    'leave' => $lockedSession->leave_count,
                ],
            ];

            // Student records go with the session through the cascading foreign key.
            $lockedSession->delete();

            activity('attendance')
                ->causedBy($actor)
                ->performedOn($lockedSession)
                ->event('attendance_cleared')
                ->withProperties($properties)
                ->log('Attendance register cleared');
        });
    }
}
