<?php

namespace Database\Factories;

use App\Models\FeeCharge;
use App\Models\FeeRefund;
use App\Models\FeeRefundLine;
use App\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FeeRefundLine>
 */
class FeeRefundLineFactory extends Factory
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
            'fee_refund_id' => fn (array $attributes) => FeeRefund::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'fee_charge_id' => fn (array $attributes) => FeeCharge::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'amount_paise' => 500_000,
        ];
    }
}
