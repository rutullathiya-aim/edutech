<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\AcademicYear;
use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\ExamPaper;
use App\Models\School;
use App\Models\Section;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Tenant\CurrentSchool;

/**
 * Authorize exam setup, marks entry, and results.
 *
 * Managers set up every exam and may enter any marks. Users who may only enter marks reach the sections they
 * teach: every subject of a section they are class teacher of, and each subject they are assigned to teach.
 */
class ExamPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user may open the Exams area at all.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::ExamsView)
            || $this->canForCurrentSchool($user, SchoolPermission::ExamsManage)
            || $this->canForCurrentSchool($user, SchoolPermission::ExamsEnterMarks);
    }

    /**
     * Determine whether the user can see every exam's setup, marks progress, and results.
     */
    public function viewSetup(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::ExamsView)
            || $this->canForCurrentSchool($user, SchoolPermission::ExamsManage);
    }

    /**
     * Determine whether the user may enter marks in at least the sections they teach.
     */
    public function enterAnyMarks(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::ExamsEnterMarks)
            || $this->canForCurrentSchool($user, SchoolPermission::ExamsManage);
    }

    /**
     * Determine whether the user may set up exams in the current school at all.
     *
     * Checked before resolving a record ID so unauthorized actors get 403 before any 404.
     */
    public function manageAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::ExamsManage);
    }

    /**
     * Determine whether the user can create exams.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::ExamsManage);
    }

    /**
     * Determine whether the user can change a specific exam's setup, lock it, or unlock it.
     */
    public function update(User $user, Exam $exam): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::ExamsManage, $exam->school_id);
    }

    /**
     * Determine whether the user can delete a specific exam.
     */
    public function delete(User $user, Exam $exam): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::ExamsManage, $exam->school_id);
    }

    /**
     * Determine whether the user can see the marks of one paper for one section.
     */
    public function viewMarks(User $user, Exam $exam, Section $section, ExamPaper $paper): bool
    {
        if (! $this->belongTogether($exam, $section, $paper)) {
            return false;
        }

        if ($this->viewSetup($user)) {
            return true;
        }

        return $this->canForCurrentSchool($user, SchoolPermission::ExamsEnterMarks)
            && $this->teaches($user, $section, $paper->subject_id);
    }

    /**
     * Determine whether the user can enter or change the marks of one paper for one section right now.
     *
     * Nobody may change marks once the exam is locked or its academic year is closed.
     */
    public function enterMarks(User $user, Exam $exam, Section $section, ExamPaper $paper): bool
    {
        if (! $this->belongTogether($exam, $section, $paper) || $exam->isLocked()) {
            return false;
        }

        $academicYear = $exam->relationLoaded('academicYear') ? $exam->academicYear : $exam->academicYear()->first();

        if (! $academicYear instanceof AcademicYear || $academicYear->isClosed()) {
            return false;
        }

        $hasActiveMembership = $user->memberships()
            ->where('school_id', $exam->school_id)
            ->active()
            ->exists();

        if (! $hasActiveMembership) {
            return false;
        }

        if ($this->canForSchoolRecord($user, SchoolPermission::ExamsManage, $exam->school_id)) {
            return true;
        }

        return $this->canForSchoolRecord($user, SchoolPermission::ExamsEnterMarks, $exam->school_id)
            && $this->teaches($user, $section, $paper->subject_id);
    }

    /**
     * Determine whether the user can see the results of one section in an exam.
     */
    public function viewResults(User $user, Exam $exam, Section $section): bool
    {
        $school = CurrentSchool::get();

        if (
            ! $school instanceof School
            || $exam->school_id !== $school->id
            || $section->school_id !== $school->id
            || $section->academic_year_id !== $exam->academic_year_id
        ) {
            return false;
        }

        if ($this->viewSetup($user)) {
            return true;
        }

        return $this->canForCurrentSchool($user, SchoolPermission::ExamsEnterMarks)
            && $section->class_teacher_user_id === $user->id;
    }

    /**
     * Determine whether the user is the section's class teacher or teaches the given subject to it.
     */
    private function teaches(User $user, Section $section, string $subjectId): bool
    {
        if ($section->class_teacher_user_id === $user->id) {
            return true;
        }

        return TeachingAssignment::query()
            ->where('school_id', $section->school_id)
            ->where('section_id', $section->id)
            ->where('subject_id', $subjectId)
            ->where('teacher_user_id', $user->id)
            ->exists();
    }

    /**
     * Determine whether the exam, section, and paper are all in the current school and fit together.
     *
     * The paper must belong to the exam, and the section must be in the exam's academic year and in the paper's class.
     */
    private function belongTogether(Exam $exam, Section $section, ExamPaper $paper): bool
    {
        $school = CurrentSchool::get();

        if (
            ! $school instanceof School
            || $exam->school_id !== $school->id
            || $section->school_id !== $school->id
            || $paper->school_id !== $school->id
            || $paper->exam_id !== $exam->id
            || $section->academic_year_id !== $exam->academic_year_id
        ) {
            return false;
        }

        $examClass = $paper->relationLoaded('examClass') ? $paper->examClass : $paper->examClass()->first();

        return $examClass instanceof ExamClass && $examClass->class_id === $section->class_id;
    }
}
