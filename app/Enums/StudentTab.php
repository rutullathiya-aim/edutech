<?php

namespace App\Enums;

use App\Models\FeeCharge;
use App\Models\User;

enum StudentTab: string
{
    case Overview = 'overview';
    case Guardians = 'guardians';
    case History = 'history';
    case Fees = 'fees';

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
     * Return all student profile tabs the given user is allowed to see, in navigation order.
     *
     * @return list<self>
     */
    public static function visibleTo(User $user): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $tab): bool => $tab->isVisibleTo($user),
        ));
    }

    /**
     * Determine whether the given user can open this tab.
     */
    public function isVisibleTo(User $user): bool
    {
        return match ($this) {
            self::Fees => $user->can('viewAny', FeeCharge::class),
            default => true,
        };
    }

    /**
     * Get the display label for the tab.
     */
    public function label(): string
    {
        return match ($this) {
            self::Overview => __('Overview'),
            self::Guardians => __('Guardians'),
            self::History => __('Enrollment history'),
            self::Fees => __('Fees'),
        };
    }

    /**
     * Get the Heroicon name for the tab.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Overview => 'home',
            self::Guardians => 'users',
            self::History => 'academic-cap',
            self::Fees => 'currency-rupee',
        };
    }
}
