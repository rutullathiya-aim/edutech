<?php

namespace Database\Factories;

use App\Models\FeeCharge;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptAllocation;
use App\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FeeReceiptAllocation>
 */
class FeeReceiptAllocationFactory extends Factory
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
            'fee_receipt_id' => fn (array $attributes) => FeeReceipt::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'fee_charge_id' => fn (array $attributes) => FeeCharge::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'amount_paise' => 500_000,
        ];
    }
}
