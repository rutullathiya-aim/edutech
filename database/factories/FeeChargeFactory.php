<?php

namespace Database\Factories;

use App\Enums\FeeChargeKind;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeInstallment;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FeeCharge>
 */
class FeeChargeFactory extends Factory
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
            'enrollment_id' => fn (array $attributes) => Enrollment::factory()->state([
                'school_id' => $attributes['school_id'],
                'academic_year_id' => $attributes['academic_year_id'],
            ]),
            'fee_head_id' => fn (array $attributes) => FeeHead::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'fee_installment_id' => fn (array $attributes) => FeeInstallment::factory()->state([
                'school_id' => $attributes['school_id'],
                'academic_year_id' => $attributes['academic_year_id'],
            ]),
            'kind' => FeeChargeKind::Structure,
            'amount_paise' => 500_000,
            'concession_paise' => 0,
            'paid_paise' => 0,
            'due_date' => '2026-04-10',
            'description' => null,
            'created_by' => User::factory(),
        ];
    }
}
