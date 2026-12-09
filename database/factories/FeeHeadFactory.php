<?php

namespace Database\Factories;

use App\Enums\FeeHeadAppliesTo;
use App\Models\FeeHead;
use App\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FeeHead>
 */
class FeeHeadFactory extends Factory
{
    private static int $sequence = 1;

    /**
     * Reset deterministic fee head sequence counter.
     */
    public static function resetSequence(): void
    {
        self::$sequence = 1;
    }

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $seq = self::$sequence++;

        return [
            'school_id' => School::factory(),
            'name' => "Fee Head {$seq}",
            'code' => "FH{$seq}",
            'applies_to' => FeeHeadAppliesTo::All,
            'is_optional' => false,
            'sort_order' => $seq,
            'is_active' => true,
        ];
    }

    /**
     * Mark the fee head as applying only to new admissions.
     */
    public function newAdmissionsOnly(): static
    {
        return $this->state(fn (array $attributes): array => [
            'applies_to' => FeeHeadAppliesTo::NewAdmissions,
        ]);
    }

    /**
     * Mark the fee head as optional (assigned explicitly per student).
     */
    public function optional(): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_optional' => true,
        ]);
    }

    /**
     * Mark the fee head as inactive.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_active' => false,
        ]);
    }
}
