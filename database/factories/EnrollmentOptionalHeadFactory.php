<?php

namespace Database\Factories;

use App\Models\Enrollment;
use App\Models\EnrollmentOptionalHead;
use App\Models\FeeHead;
use App\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EnrollmentOptionalHead>
 */
class EnrollmentOptionalHeadFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            'enrollment_id' => fn (array $attributes) => Enrollment::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'fee_head_id' => fn (array $attributes) => FeeHead::factory()->optional()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'amount_paise' => null,
        ];
    }
}
