<?php

namespace App\Models;

use App\Enums\ConcessionKind;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Factories\ConcessionTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * School-scoped discount rule defined as either basis points (10,000 = 100%) or fixed paise per instalment.
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property ConcessionKind $kind
 * @property int $value
 * @property list<string> $fee_head_ids
 * @property bool $is_active
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 */
#[Fillable([
    'name',
    'kind',
    'value',
    'fee_head_ids',
    'is_active',
])]
class ConcessionType extends Model
{
    /** @use HasFactory<ConcessionTypeFactory> */
    use BelongsToSchool, HasFactory, HasUlids, ScopedBySchool;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'fee_head_ids' => '[]',
        'is_active' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ConcessionKind::class,
            'value' => 'integer',
            'fee_head_ids' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Scope query to active concession types.
     *
     * @param  Builder<ConcessionType>  $query
     * @return Builder<ConcessionType>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Determine whether this concession type covers the given fee head ULID.
     */
    public function appliesToFeeHead(string $feeHeadId): bool
    {
        $feeHeadIds = $this->getAttribute('fee_head_ids');

        return is_array($feeHeadIds) && in_array($feeHeadId, $feeHeadIds, true);
    }

    /**
     * Compute the integer concession paise for a single charge amount using half-up whole-rupee rounding for percentages.
     */
    public function calculateDiscountPaise(int $chargeAmountPaise): int
    {
        if ($chargeAmountPaise <= 0 || $this->value <= 0) {
            return 0;
        }

        if ($this->kind === ConcessionKind::FixedPaise) {
            return min($this->value, $chargeAmountPaise);
        }

        // Value is basis points (10,000 = 100%). Round half-up to whole rupees (100 paise = 1,000,000 denominator units).
        $numerator = $chargeAmountPaise * $this->value;
        $roundedRupees = intdiv($numerator + 500_000, 1_000_000);

        return min($roundedRupees * 100, $chargeAmountPaise);
    }

    /**
     * Sum applicable concession paise across multiple concession types for one charge, capped at the charge amount.
     *
     * @param  iterable<ConcessionType>  $concessions
     */
    public static function totalDiscountForCharge(iterable $concessions, int $chargeAmountPaise, string $feeHeadId): int
    {
        if ($chargeAmountPaise <= 0) {
            return 0;
        }

        $total = 0;

        foreach ($concessions as $concessionType) {
            if (! $concessionType->appliesToFeeHead($feeHeadId)) {
                continue;
            }

            $total += $concessionType->calculateDiscountPaise($chargeAmountPaise);

            if ($total >= $chargeAmountPaise) {
                return $chargeAmountPaise;
            }
        }

        return $total;
    }

    /**
     * Get student enrollment assignments linked to this concession type.
     *
     * @return HasMany<EnrollmentConcession, $this>
     */
    public function enrollmentConcessions(): HasMany
    {
        return $this->hasMany(EnrollmentConcession::class);
    }

    /**
     * Format the concession value for display, as a percentage such as "12.5%" or a rupee amount.
     */
    public function formattedValue(): string
    {
        return $this->kind === ConcessionKind::Percent
            ? self::basisPointsToPercentInput($this->value).'%'
            : Money::format($this->value);
    }

    /**
     * Format basis points (100 = 1%) as the shortest percentage input, such as "10" or "12.5".
     */
    public static function basisPointsToPercentInput(int $basisPoints): string
    {
        $whole = intdiv($basisPoints, 100);
        $remainder = $basisPoints % 100;

        if ($remainder === 0) {
            return (string) $whole;
        }

        return $whole.'.'.rtrim(sprintf('%02d', $remainder), '0');
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this persisted concession type state.
     */
    public function versionToken(): string
    {
        return hash('sha256', json_encode([
            (string) ($this->getKey() ?? ''),
            $this->name,
            $this->kind->value,
            $this->value,
            $this->fee_head_ids,
            $this->is_active,
            $this->updated_at?->format('U.u') ?? '',
        ], JSON_THROW_ON_ERROR));
    }
}
