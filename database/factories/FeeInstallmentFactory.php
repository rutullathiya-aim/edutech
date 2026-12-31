<?php

namespace Database\Factories;

use App\Enums\LateFeeMode;
use App\Models\AcademicYear;
use App\Models\FeeInstallment;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FeeInstallment>
 */
class FeeInstallmentFactory extends Factory
{
    private static int $sequence = 1;

    /**
     * Reset deterministic instalment sequence counter.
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
            'academic_year_id' => fn (array $attributes) => AcademicYear::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'name' => "Instalment {$seq}",
            'due_date' => function (array $attributes) use ($seq): string {
                if (isset($attributes['academic_year_id']) && is_string($attributes['academic_year_id'])) {
                    $year = AcademicYear::withoutGlobalScope(SchoolScope::class)
                        ->find($attributes['academic_year_id']);

                    if ($year instanceof AcademicYear) {
                        $candidate = $year->starts_on->addDays(($seq - 1) % 300);

                        return ($candidate->greaterThan($year->ends_on) ? $year->ends_on : $candidate)->toDateString();
                    }
                }

                return '2026-04-10';
            },
            'grace_days' => 0,
            'late_fee_paise' => 0,
            'late_fee_mode' => LateFeeMode::Flat,
            'late_fee_cap_paise' => null,
            'sort_order' => $seq,
        ];
    }
}
