<?php

namespace App\Queries;

use App\Models\Holiday;
use App\Models\School;
use Carbon\CarbonImmutable;

/**
 * Working-day lookups for a school: declared holidays plus its weekly off days.
 */
final readonly class SchoolCalendarQuery
{
    /**
     * Get every date in the range covered by a declared holiday, in one query.
     *
     * @return array<string, true>
     */
    public function holidayDates(School $school, string $start, string $end): array
    {
        $rangeStart = CarbonImmutable::createFromFormat('!Y-m-d', $start);
        $rangeEnd = CarbonImmutable::createFromFormat('!Y-m-d', $end);

        if (! $rangeStart instanceof CarbonImmutable || ! $rangeEnd instanceof CarbonImmutable || $start > $end) {
            return [];
        }

        $holidays = Holiday::query()
            ->where('school_id', $school->id)
            ->overlappingRange($start, $end)
            ->get(['starts_on', 'ends_on']);

        $dates = [];

        foreach ($holidays as $holiday) {
            $cursor = $holiday->starts_on->greaterThan($rangeStart) ? $holiday->starts_on : $rangeStart;
            $last = $holiday->ends_on->lessThan($rangeEnd) ? $holiday->ends_on : $rangeEnd;

            while ($cursor->lessThanOrEqualTo($last)) {
                $dates[$cursor->toDateString()] = true;
                $cursor = $cursor->addDay();
            }
        }

        return $dates;
    }

    /**
     * Count the days in the range that are neither a weekly off nor a declared holiday.
     */
    public function workingDayCount(School $school, string $start, string $end): int
    {
        $cursor = CarbonImmutable::createFromFormat('!Y-m-d', $start);
        $last = CarbonImmutable::createFromFormat('!Y-m-d', $end);

        if (! $cursor instanceof CarbonImmutable || ! $last instanceof CarbonImmutable || $start > $end) {
            return 0;
        }

        $holidayDates = $this->holidayDates($school, $start, $end);
        $count = 0;

        while ($cursor->lessThanOrEqualTo($last)) {
            if (! $school->isWeeklyOff($cursor) && ! isset($holidayDates[$cursor->toDateString()])) {
                $count++;
            }

            $cursor = $cursor->addDay();
        }

        return $count;
    }
}
