<?php

namespace App\Enums;

enum SchoolPermission: string
{
    case AcademicYearsView = 'academic_years.view';
    case AcademicYearsManage = 'academic_years.manage';
    case AcademicYearsReopen = 'academic_years.reopen';
    case AcademicsView = 'academics.view';
    case ClassesView = 'classes.view';
    case ClassesManage = 'classes.manage';
    case SectionsView = 'sections.view';
    case SectionsManage = 'sections.manage';
    case SubjectsView = 'subjects.view';
    case SubjectsManage = 'subjects.manage';
    case StaffView = 'staff.view';
    case StaffManage = 'staff.manage';
    case StudentsView = 'students.view';
    case StudentsManage = 'students.manage';
    case StudentsViewSensitive = 'students.view_sensitive';
    case StudentsCorrectIdentity = 'students.correct_identity';
    case AttendanceView = 'attendance.view';
    case AttendanceMark = 'attendance.mark';
    case AttendanceManage = 'attendance.manage';
    case FeesView = 'fees.view';
    case FeesCollect = 'fees.collect';
    case FeesManage = 'fees.manage';
    case FeesCancel = 'fees.cancel';
    case FeesCharges = 'fees.charges';
    case FeesRefund = 'fees.refund';
    case ExamsView = 'exams.view';
    case ExamsManage = 'exams.manage';
    case ExamsEnterMarks = 'exams.enter_marks';

    /**
     * Get the human-readable module label that owns this permission.
     */
    public function moduleLabel(): string
    {
        return match ($this) {
            self::AcademicsView,
            self::AcademicYearsView,
            self::AcademicYearsManage,
            self::AcademicYearsReopen,
            self::ClassesView,
            self::ClassesManage,
            self::SectionsView,
            self::SectionsManage,
            self::SubjectsView,
            self::SubjectsManage => __('Academics'),
            self::StaffView,
            self::StaffManage => __('Staff'),
            self::StudentsView,
            self::StudentsManage,
            self::StudentsViewSensitive,
            self::StudentsCorrectIdentity => __('Students'),
            self::AttendanceView,
            self::AttendanceMark,
            self::AttendanceManage => __('Attendance'),
            self::FeesView,
            self::FeesCollect,
            self::FeesManage,
            self::FeesCancel,
            self::FeesCharges,
            self::FeesRefund => __('Fees'),
            self::ExamsView,
            self::ExamsManage,
            self::ExamsEnterMarks => __('Exams'),
        };
    }
}
