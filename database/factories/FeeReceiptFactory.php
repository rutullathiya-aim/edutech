<?php

namespace Database\Factories;

use App\Enums\PaymentMode;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeReceipt;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<FeeReceipt>
 */
class FeeReceiptFactory extends Factory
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
            'receipt_number' => 1,
            'receipt_number_formatted' => 'REC/2026-27/0001',
            'idempotency_key' => strtolower((string) Str::ulid()),
            'paid_on' => '2026-04-10',
            'amount_paise' => 500_000,
            'payment_mode' => PaymentMode::Cash,
            'reference' => null,
            'bank_name' => null,
            'cheque_date' => null,
            'remarks' => null,
            'collected_by' => User::factory(),
        ];
    }
}
