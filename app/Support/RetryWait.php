<?php

namespace App\Support;

use Carbon\CarbonInterval;

/**
 * Words a rate-limit wait for people, such as "1 minute" or "1 hour 5 minutes".
 */
final class RetryWait
{
    /**
     * Describe how long to wait, rounded up to whole minutes and never less than one minute.
     */
    public static function describe(int $seconds): string
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return CarbonInterval::hours(intdiv($minutes, 60))
            ->minutes($minutes % 60)
            ->forHumans(['parts' => 2]);
    }
}
