<?php

namespace Database\Factories;

use App\Models\AcademicYear;
use App\Models\Exam;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Exam>
 */
class ExamFactory extends Factory
{
    private static int $sequence = 1;

    /**
     * Reset the sequential exam counter for deterministic tests.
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
        $index = self::$sequence++;

        return [
            'school_id' => School::factory(),
            'academic_year_id' => fn (array $attributes) => AcademicYear::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'name' => "Exam {$index}",
            'term' => null,
            'locked_at' => null,
            'locked_by' => null,
        ];
    }

    /**
     * Hold the exam in the given academic year.
     */
    public function forYear(AcademicYear $academicYear): static
    {
        return $this->state([
            'school_id' => $academicYear->school_id,
            'academic_year_id' => $academicYear->id,
        ]);
    }

    /**
     * Lock the exam's marks as final, locked by the given user.
     */
    public function locked(User $lockedBy): static
    {
        return $this->state([
            'locked_at' => now(),
            'locked_by' => $lockedBy->id,
        ]);
    }
}
