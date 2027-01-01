<?php

namespace App\Support;

use App\Models\School;
use Carbon\CarbonImmutable;

/**
 * Working-day answers for one school over a date range, from holidays loaded once.
 *
 * A date is not a working day when a holiday covers it or when it is one of the school's weekly offs.
 */
final readonly class SchoolCalendar
{
    /**
     * @param  list<array{starts_on: string, ends_on: string, name: string}>  $holidays
     */
    public function __construct(
        private School $school,
        private array $holidays,
    ) {}

    /**
     * Get the name of the holiday covering the date, or null.
     */
    public function holidayName(string $date): ?string
    {
        foreach ($this->holidays as $holiday) {
            if ($holiday['starts_on'] <= $date && $holiday['ends_on'] >= $date) {
                return $holiday['name'];
            }
        }

        return null;
    }

    /**
     * Describe why the date is not a working day, such as a holiday name or "Sunday", or null on a working day.
     */
    public function nonWorkingReason(string $date): ?string
    {
        $holidayName = $this->holidayName($date);

        if ($holidayName !== null) {
            return $holidayName;
        }

        $parsedDate = CarbonImmutable::createFromFormat('!Y-m-d', $date);

        return $parsedDate instanceof CarbonImmutable ? $this->school->weeklyOffLabel($parsedDate) : null;
    }

    /**
     * Determine whether the date is a working day.
     */
    public function isWorkingDay(string $date): bool
    {
        return $this->nonWorkingReason($date) === null;
    }

    /**
     * Count the working days in the inclusive range, which should lie within the loaded range.
     */
    public function workingDayCount(string $start, string $end): int
    {
        $cursor = CarbonImmutable::createFromFormat('!Y-m-d', $start);
        $last = CarbonImmutable::createFromFormat('!Y-m-d', $end);

        if (! $cursor instanceof CarbonImmutable || ! $last instanceof CarbonImmutable || $start > $end) {
            return 0;
        }

        $count = 0;

        while ($cursor->lessThanOrEqualTo($last)) {
            if ($this->isWorkingDay($cursor->toDateString())) {
                $count++;
            }

            $cursor = $cursor->addDay();
        }

        return $count;
    }
}
