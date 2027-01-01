<?php

namespace Database\Factories;

use App\Enums\MembershipStatus;
use App\Models\Membership;
use App\Models\School;
use App\Models\StaffProfile;
use App\Support\IndianDate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StaffProfile>
 */
class StaffProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'school_id' => function (array $attributes): mixed {
                if (isset($attributes['membership_id']) && is_string($attributes['membership_id'])) {
                    $membership = Membership::query()->find($attributes['membership_id']);

                    if ($membership instanceof Membership) {
                        return $membership->school_id;
                    }
                }

                return School::factory();
            },
            'membership_id' => fn (array $attributes) => Membership::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'status' => MembershipStatus::Active,
            'joined_at' => IndianDate::today()->toDateString(),
            'disabled_at' => null,
            'disabled_roles' => null,
        ];
    }

    /**
     * Indicate that the staff profile is active.
     */
    public function active(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => MembershipStatus::Active,
            'disabled_at' => null,
            'disabled_roles' => null,
        ]);
    }

    /**
     * Indicate that the staff profile is disabled with the given snapshot roles.
     *
     * @param  list<string>  $roles
     */
    public function disabled(array $roles = ['Teacher']): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => MembershipStatus::Disabled,
            'disabled_at' => now(),
            'disabled_roles' => array_values(array_unique($roles)),
        ]);
    }
}
