<?php

namespace Database\Factories;

use App\Enums\ConcessionKind;
use App\Models\ConcessionType;
use App\Models\FeeHead;
use App\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConcessionType>
 */
class ConcessionTypeFactory extends Factory
{
    private static int $sequence = 1;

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
            'name' => "Concession {$seq}",
            'kind' => ConcessionKind::Percent,
            'value' => 1000,
            'fee_head_ids' => function (array $attributes): array {
                $head = FeeHead::factory()->state([
                    'school_id' => $attributes['school_id'],
                ])->create();

                return [$head->id];
            },
            'is_active' => true,
        ];
    }
}
