<?php

namespace App\Enums;

/**
 * Religion as recorded in the admission register, using the UDISE+ list so minority enrollment can be counted.
 */
enum Religion: string
{
    case Hindu = 'hindu';
    case Muslim = 'muslim';
    case Christian = 'christian';
    case Sikh = 'sikh';
    case Buddhist = 'buddhist';
    case Parsi = 'parsi';
    case Jain = 'jain';
    case Other = 'other';

    /**
     * Get the human-readable label for this religion.
     */
    public function label(): string
    {
        return match ($this) {
            self::Hindu => __('Hindu'),
            self::Muslim => __('Muslim'),
            self::Christian => __('Christian'),
            self::Sikh => __('Sikh'),
            self::Buddhist => __('Buddhist'),
            self::Parsi => __('Parsi (Zoroastrian)'),
            self::Jain => __('Jain'),
            self::Other => __('Other'),
        };
    }

    /**
     * Determine whether this religion is one of the six minority communities notified nationally under the NCM Act.
     */
    public function isNotifiedMinority(): bool
    {
        return in_array($this, [self::Muslim, self::Christian, self::Sikh, self::Buddhist, self::Parsi, self::Jain], true);
    }
}
