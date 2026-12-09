<?php

namespace App\Enums;

enum SchoolPermission: string
{
    case AcademicYearsView = 'academic_years.view';
    case AcademicYearsManage = 'academic_years.manage';
    case AcademicSetupView = 'academic_setup.view';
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
    case StudentsImport = 'students.import';
    case AttendanceView = 'attendance.view';
    case AttendanceMark = 'attendance.mark';
    case AttendanceManage = 'attendance.manage';
    case FeesView = 'fees.view';
    case FeesCollect = 'fees.collect';
    case FeesManage = 'fees.manage';
    case FeesCancel = 'fees.cancel';
}
