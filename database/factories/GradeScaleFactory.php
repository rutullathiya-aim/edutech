<?php

namespace Database\Factories;

use App\Models\GradeScale;
use App\Models\GradeScaleBand;
use App\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GradeScale>
 */
class GradeScaleFactory extends Factory
{
    private static int $sequence = 1;

    /**
     * Reset the sequential scale counter for deterministic tests.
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
            'name' => "Scale {$index}",
            'is_default' => false,
        ];
    }

    /**
     * Make the school's default CBSE scale with its eight standard bands.
     */
    public function standard(): static
    {
        return $this->state([
            'name' => GradeScale::STANDARD_NAME,
            'is_default' => true,
        ])->withBands(GradeScale::STANDARD_BANDS);
    }

    /**
     * Mark the scale as the school's default.
     */
    public function asDefault(): static
    {
        return $this->state([
            'is_default' => true,
        ]);
    }

    /**
     * Give the scale the standard CBSE bands.
     */
    public function withStandardBands(): static
    {
        return $this->withBands(GradeScale::STANDARD_BANDS);
    }

    /**
     * Give the scale the given bands once it is created.
     *
     * @param  list<array{grade: string, min_percent: string}>  $bands
     */
    public function withBands(array $bands): static
    {
        return $this->afterCreating(function (GradeScale $scale) use ($bands): void {
            foreach ($bands as $band) {
                $gradeScaleBand = new GradeScaleBand([
                    'grade_scale_id' => $scale->id,
                    'grade' => $band['grade'],
                    'min_percent' => $band['min_percent'],
                ]);
                $gradeScaleBand->school_id = $scale->school_id;
                $gradeScaleBand->save();
            }
        });
    }
}
