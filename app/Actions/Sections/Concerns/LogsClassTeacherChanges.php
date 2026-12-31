<?php

namespace App\Actions\Sections\Concerns;

use App\Models\Section;
use App\Models\User;

/**
 * The section activity log entry for class-teacher changes, shared by every action that changes them.
 */
trait LogsClassTeacherChanges
{
    /**
     * Record a domain-level activity log entry when a section's class teacher is assigned, reassigned, or cleared.
     */
    protected function logClassTeacherChange(User $actor, Section $section, ?string $oldTeacherId, ?string $newTeacherId): void
    {
        activity('section')
            ->causedBy($actor)
            ->performedOn($section)
            ->event('class_teacher_assigned')
            ->withProperties([
                'section_id' => $section->id,
                'academic_year_id' => $section->academic_year_id,
                'old_class_teacher_user_id' => $oldTeacherId,
                'new_class_teacher_user_id' => $newTeacherId,
            ])
            ->log($newTeacherId !== null
                ? "Assigned class teacher for section {$section->name}"
                : "Unassigned class teacher for section {$section->name}");
    }
}
