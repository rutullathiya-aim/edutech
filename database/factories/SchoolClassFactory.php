<?php

namespace Database\Factories;

use App\Enums\SchoolClassStatus;
use App\Models\School;
use App\Models\SchoolClass;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SchoolClass>
 */
class SchoolClassFactory extends Factory
{
    private static int $sortOrderSequence = 1;

    /**
     * Reset the sequential sort order counter for deterministic tests.
     */
    public static function resetSequence(): void
    {
        self::$sortOrderSequence = 1;
    }

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $order = self::$sortOrderSequence++;

        return [
            'school_id' => School::factory(),
            'name' => "Class {$order}",
            'short_name' => "C{$order}",
            'sort_order' => $order,
            'status' => SchoolClassStatus::Active->value,
        ];
    }

    /**
     * Indicate that the class is inactive.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => SchoolClassStatus::Inactive->value,
        ]);
    }
}
