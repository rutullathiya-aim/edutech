<?php

namespace Database\Factories;

use App\Models\GradeScale;
use App\Models\GradeScaleBand;
use App\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GradeScaleBand>
 */
class GradeScaleBandFactory extends Factory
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
            'grade_scale_id' => fn (array $attributes) => GradeScale::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'grade' => 'A',
            'min_percent' => '0.00',
        ];
    }
}
