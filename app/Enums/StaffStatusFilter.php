<?php

namespace App\Enums;

enum StaffStatusFilter: string
{
    case Active = 'active';
    case Disabled = 'disabled';
    case Pending = 'pending';
    case Expired = 'expired';

    /**
     * Build select options for the staff directory status filter.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $case): array => [
                'value' => $case->value,
                'label' => $case->label(),
            ],
            self::cases(),
        );
    }

    /**
     * Convert membership-backed filter cases to their MembershipStatus enum value.
     */
    public function toMembershipStatus(): ?MembershipStatus
    {
        return match ($this) {
            self::Active => MembershipStatus::Active,
            self::Disabled => MembershipStatus::Disabled,
            self::Pending, self::Expired => null,
        };
    }

    /**
     * Get the user-facing label for this staff directory filter option.
     */
    public function label(): string
    {
        return match ($this) {
            self::Active => MembershipStatus::Active->label(),
            self::Disabled => MembershipStatus::Disabled->label(),
            self::Pending => __('Pending'),
            self::Expired => __('Expired'),
        };
    }
}
