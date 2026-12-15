<?php

namespace Database\Factories;

use App\Models\AcademicYear;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\FeeStructureLine;
use App\Models\School;
use App\Models\SchoolClass;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FeeStructureLine>
 */
class FeeStructureLineFactory extends Factory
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
            'academic_year_id' => fn (array $attributes) => AcademicYear::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'class_id' => fn (array $attributes) => SchoolClass::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'fee_head_id' => fn (array $attributes) => FeeHead::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'fee_installment_id' => fn (array $attributes) => FeeInstallment::factory()->state([
                'school_id' => $attributes['school_id'],
                'academic_year_id' => $attributes['academic_year_id'],
            ]),
            'amount_paise' => 500_000,
        ];
    }
}
