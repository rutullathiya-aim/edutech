<?php

namespace App\Enums;

enum StaffTab: string
{
    case Overview = 'overview';
    case RoleAccess = 'role-access';
    case AssignedClasses = 'assigned-classes';
    case Attendance = 'attendance';
    case Documents = 'documents';
    case ActivityLog = 'activity-log';

    /**
     * Get the default tab shown when no valid tab is specified.
     */
    public static function default(): self
    {
        return self::Overview;
    }

    /**
     * Resolve a valid tab case or fall back to Overview.
     */
    public static function resolve(mixed $tab): self
    {
        if ($tab instanceof self) {
            return $tab;
        }

        if (! is_string($tab)) {
            return self::default();
        }

        return self::tryFrom(strtolower(trim($tab))) ?? self::default();
    }

    /**
     * Get the display label for the tab.
     */
    public function label(): string
    {
        return match ($this) {
            self::Overview => __('Overview'),
            self::RoleAccess => __('Role & Access'),
            self::AssignedClasses => __('Assigned Classes'),
            self::Attendance => __('Attendance'),
            self::Documents => __('Documents'),
            self::ActivityLog => __('Activity Log'),
        };
    }

    /**
     * Get the Heroicon name for the tab.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Overview => 'home',
            self::RoleAccess => 'shield-check',
            self::AssignedClasses => 'users',
            self::Attendance => 'calendar',
            self::Documents => 'document-text',
            self::ActivityLog => 'clock',
        };
    }
}
