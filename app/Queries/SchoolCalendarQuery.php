<?php

namespace App\Queries;

use App\Models\Holiday;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Support\SchoolCalendar;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Working-day lookups for a school: declared holidays and its weekly offs.
 */
final readonly class SchoolCalendarQuery
{
    /**
     * Load the school's calendar for the inclusive range in a constant number of queries.
     */
    public function forRange(School $school, string $start, string $end): SchoolCalendar
    {
        $rangeStart = CarbonImmutable::createFromFormat('!Y-m-d', $start);
        $rangeEnd = CarbonImmutable::createFromFormat('!Y-m-d', $end);

        if (! $rangeStart instanceof CarbonImmutable || ! $rangeEnd instanceof CarbonImmutable || $start > $end) {
            return new SchoolCalendar($school, []);
        }

        $holidays = Holiday::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $school->id)
            ->overlappingRange($start, $end)
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get(['id', 'school_id', 'starts_on', 'ends_on', 'name']);

        $holidayRows = [];

        foreach ($holidays as $holiday) {
            $holidayRows[] = [
                'starts_on' => $holiday->starts_on->toDateString(),
                'ends_on' => $holiday->ends_on->toDateString(),
                'name' => $holiday->name,
            ];
        }

        return new SchoolCalendar($school, $holidayRows);
    }

    /**
     * Load the school's calendar for a single date.
     */
    public function forDate(School $school, CarbonInterface $date): SchoolCalendar
    {
        $dateString = $date->format('Y-m-d');

        return $this->forRange($school, $dateString, $dateString);
    }

    /**
     * Describe why the date is not a working day, or null on a working day.
     */
    public function nonWorkingReason(School $school, CarbonInterface $date): ?string
    {
        return $this->forDate($school, $date)->nonWorkingReason($date->format('Y-m-d'));
    }
}
