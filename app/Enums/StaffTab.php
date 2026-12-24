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
     * Resolve a valid, built tab case or fall back to Overview.
     */
    public static function resolve(mixed $tab): self
    {
        if (is_string($tab)) {
            $tab = self::tryFrom(strtolower(trim($tab)));
        }

        if (! $tab instanceof self || ! $tab->isAvailable()) {
            return self::default();
        }

        return $tab;
    }

    /**
     * Return the tabs whose panels are built, in navigation order.
     *
     * @return list<self>
     */
    public static function available(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $tab): bool => $tab->isAvailable(),
        ));
    }

    /**
     * Determine whether the tab's panel is built; unbuilt tabs stay hidden until their feature ships.
     */
    public function isAvailable(): bool
    {
        return match ($this) {
            self::Overview => true,
            default => false,
        };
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
