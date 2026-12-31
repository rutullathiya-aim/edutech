<?php

namespace App\Models;

use App\Enums\FeeHeadAppliesTo;
use App\Enums\FeeHeadCategory;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\FeeHeadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * School-scoped billable fee category (e.g. Tuition, Admission, Transport).
 *
 * Per-model activity logging is omitted so Save/Delete actions record explicit audited summaries.
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string $code
 * @property FeeHeadAppliesTo $applies_to
 * @property FeeHeadCategory $category
 * @property bool $is_optional
 * @property bool $is_refundable
 * @property int $sort_order
 * @property bool $is_active
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 */
#[Fillable([
    'name',
    'code',
    'applies_to',
    'category',
    'is_optional',
    'is_refundable',
    'sort_order',
    'is_active',
])]
class FeeHead extends Model
{
    /** @use HasFactory<FeeHeadFactory> */
    use BelongsToSchool, HasFactory, HasUlids, ScopedBySchool;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'applies_to' => FeeHeadAppliesTo::All->value,
        'category' => FeeHeadCategory::Other->value,
        'is_optional' => false,
        'is_refundable' => false,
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
            'applies_to' => FeeHeadAppliesTo::class,
            'category' => FeeHeadCategory::class,
            'is_optional' => 'boolean',
            'is_refundable' => 'boolean',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Find the active head that late fees added at the fee counter are charged under, if the school has one.
     */
    public static function defaultLateFeeHead(): ?self
    {
        return self::query()
            ->active()
            ->where('category', FeeHeadCategory::LateFee)
            ->orderBy('sort_order')
            ->first();
    }

    /**
     * Scope query to active fee heads only.
     *
     * @param  Builder<FeeHead>  $query
     * @return Builder<FeeHead>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Order fee heads by configured sort order and name.
     *
     * @param  Builder<FeeHead>  $query
     * @return Builder<FeeHead>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    /**
     * Get the fee structure lines configured for this fee head.
     *
     * @return HasMany<FeeStructureLine, $this>
     */
    public function structureLines(): HasMany
    {
        return $this->hasMany(FeeStructureLine::class);
    }

    /**
     * Get generated or manual charges linked to this fee head.
     *
     * @return HasMany<FeeCharge, $this>
     */
    public function feeCharges(): HasMany
    {
        return $this->hasMany(FeeCharge::class);
    }

    /**
     * Get student optional head assignments linked to this fee head.
     *
     * @return HasMany<EnrollmentOptionalHead, $this>
     */
    public function optionalAssignments(): HasMany
    {
        return $this->hasMany(EnrollmentOptionalHead::class);
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this persisted fee head state.
     */
    public function versionToken(): string
    {
        return hash('sha256', json_encode([
            (string) ($this->getKey() ?? ''),
            $this->name,
            $this->code,
            $this->applies_to->value,
            $this->category->value,
            $this->is_optional,
            $this->is_refundable,
            $this->sort_order,
            $this->is_active,
            $this->updated_at?->format('U.u') ?? '',
        ], JSON_THROW_ON_ERROR));
    }
}
