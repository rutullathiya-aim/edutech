<?php

namespace Database\Factories;

use App\Models\ExamPaper;
use App\Models\ExamPaperComponent;
use App\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExamPaperComponent>
 */
class ExamPaperComponentFactory extends Factory
{
    private static int $sequence = 1;

    /**
     * Reset the sequential component counter for deterministic tests.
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
            'exam_paper_id' => fn (array $attributes) => ExamPaper::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'name' => "Part {$index}",
            'max_marks' => 100,
            'sort_order' => $index,
        ];
    }
}
