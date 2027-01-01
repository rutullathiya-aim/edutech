<?php

namespace App\Enums;

enum AttendanceStatus: string
{
    /**
     * Default minimum attendance percentage (the common CBSE 75% rule), used until a school sets its own.
     */
    public const float MINIMUM_PERCENTAGE = 75.0;

    case Present = 'present';
    case Absent = 'absent';
    case Late = 'late';
    case HalfDay = 'half_day';
    case Leave = 'leave';

    /**
     * Get the human-readable label for this attendance status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Present => __('Present'),
            self::Absent => __('Absent'),
            self::Late => __('Late'),
            self::HalfDay => __('Half day'),
            self::Leave => __('Leave'),
        };
    }

    /**
     * Get the compact register pill label (P/A/L/H/LV) for mobile attendance buttons and exports.
     */
    public function shortLabel(): string
    {
        return match ($this) {
            self::Present => 'P',
            self::Absent => 'A',
            self::Late => 'L',
            self::HalfDay => 'H',
            self::Leave => 'LV',
        };
    }

    /**
     * Get the Flux colour used for this status on badges, register buttons, and charts.
     */
    public function badgeColor(): string
    {
        return match ($this) {
            self::Present => 'emerald',
            self::Absent => 'rose',
            self::Late => 'amber',
            self::HalfDay => 'sky',
            self::Leave => 'violet',
        };
    }

    /**
     * Get the icon name shown beside this status in summaries.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Present => 'user-check',
            self::Absent => 'user-x',
            self::Late => 'alarm-clock',
            self::HalfDay => 'chart-pie',
            self::Leave => 'calendar-off',
        };
    }

    /**
     * Get the statuses that mean a student was not fully present, in register order.
     *
     * @return list<self>
     */
    public static function notPresentCases(): array
    {
        return [self::Absent, self::Late, self::HalfDay, self::Leave];
    }

    /**
     * Get the weight toward attended days for CBSE attendance percentage calculation.
     */
    public function presenceWeight(): float
    {
        return match ($this) {
            self::Present, self::Late => 1.0,
            self::HalfDay => 0.5,
            self::Absent, self::Leave => 0.0,
        };
    }

    /**
     * Determine whether this status contributes positively to attended days.
     */
    public function countsAsPresent(): bool
    {
        return $this->presenceWeight() > 0.0;
    }

    /**
     * Calculate the CBSE-weighted attendance percentage (1 decimal place) from aggregate counts, or null when unmarked.
     */
    public static function weightedPercentage(
        int $present,
        int $absent,
        int $late,
        int $halfDay,
        int $leave,
    ): ?float {
        $daysMarked = $present + $absent + $late + $halfDay + $leave;

        if ($daysMarked <= 0) {
            return null;
        }

        $weightedPresent = ($present * self::Present->presenceWeight())
            + ($absent * self::Absent->presenceWeight())
            + ($late * self::Late->presenceWeight())
            + ($halfDay * self::HalfDay->presenceWeight())
            + ($leave * self::Leave->presenceWeight());

        return round(($weightedPresent / $daysMarked) * 100, 1);
    }
}
