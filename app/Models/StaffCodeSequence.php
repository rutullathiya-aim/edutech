<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-school serialized counter backing atomic sequential STF-XXXX staff code generation.
 *
 * Intentionally omits ScopedBySchool because code generation queries by explicit school_id
 * under row-level locks, including during school registration and invitation acceptance.
 *
 * @property string $school_id
 * @property int $last_number
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 */
#[Fillable([
    'school_id',
    'last_number',
])]
class StaffCodeSequence extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'school_id';

    protected $keyType = 'string';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_number' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Get the school that owns this sequence row.
     *
     * @return BelongsTo<School, $this>
     */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
