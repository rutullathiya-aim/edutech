<?php

namespace Database\Factories;

use App\Models\ConcessionType;
use App\Models\Enrollment;
use App\Models\EnrollmentConcession;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EnrollmentConcession>
 */
class EnrollmentConcessionFactory extends Factory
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
            'concession_type_id' => fn (array $attributes) => ConcessionType::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'reason' => 'Sibling enrolled in school',
            'approved_by' => User::factory(),
        ];
    }
}
