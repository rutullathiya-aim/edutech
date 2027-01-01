<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use App\Models\Scopes\SchoolScope;
use Carbon\CarbonImmutable;
use Database\Factories\StaffProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

/**
 * Staff employment lifecycle record linked to a school Membership.
 *
 * Domain events (created, role_changed, staff_updated, membership_disabled, membership_enabled)
 * are logged explicitly to the unified `staff` activity log stream by the Action layer rather
 * than via automatic Eloquent model logging, avoiding fragmented streams and duplicate events.
 *
 * Creating a profile without a `staff_code` (omitted, null, or blank) auto-reserves the next
 * sequential `STF-XXXX` value via {@see self::reserveNextStaffCode()}; the column is NOT NULL.
 *
 * @property string $id
 * @property string $school_id
 * @property string $membership_id
 * @property string $staff_code
 * @property MembershipStatus $status
 * @property CarbonImmutable $joined_at
 * @property string|null $qualification
 * @property CarbonImmutable|null $disabled_at
 * @property array<int, mixed>|null $disabled_roles
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read Membership $membership
 */
#[Fillable([
    'staff_code',
    'joined_at',
    'qualification',
])]
class StaffProfile extends Model
{
    /** @use HasFactory<StaffProfileFactory> */
    use BelongsToSchool, HasFactory, HasUlids, ScopedBySchool;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => MembershipStatus::Active->value,
    ];

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::creating(function (StaffProfile $staffProfile): void {
            $attributes = $staffProfile->getAttributes();
            $schoolId = $attributes['school_id'] ?? null;

            if (
                ($attributes['staff_code'] ?? null) === null
                && is_string($schoolId)
                && $schoolId !== ''
            ) {
                $staffProfile->staff_code = self::reserveNextStaffCode($schoolId);
            }
        });

        static::saving(function (StaffProfile $staffProfile): void {
            if (! $staffProfile->exists) {
                return;
            }

            if ($staffProfile->isDirty('membership_id')) {
                throw new LogicException('The membership_id cannot be changed once a staff profile is created.');
            }

            $dirtyKeys = array_diff(array_keys($staffProfile->getDirty()), ['updated_at']);

            if ($staffProfile->getRawOriginal('status') === MembershipStatus::Disabled->value && $dirtyKeys !== []) {
                $isReactivating = $staffProfile->isDirty('status')
                    && $staffProfile->status === MembershipStatus::Active
                    && $staffProfile->disabled_at === null
                    && $staffProfile->disabled_roles === null
                    && array_diff($dirtyKeys, ['status', 'disabled_at', 'disabled_roles']) === [];

                if (! $isReactivating) {
                    throw new LogicException('A disabled staff profile cannot be modified.');
                }
            }
        });

        static::deleting(function (StaffProfile $staffProfile): void {
            if ($staffProfile->isDisabled()) {
                throw new LogicException('A disabled staff profile cannot be deleted.');
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => MembershipStatus::class,
            'joined_at' => DateOnly::class,
            'disabled_at' => 'immutable_datetime',
            'disabled_roles' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Normalize staff_code on write, storing blank values as null so creation reserves the next code.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function staffCode(): Attribute
    {
        return Attribute::make(
            set: static function (?string $value): ?string {
                if ($value === null) {
                    return null;
                }

                $normalized = self::normalizeStaffCode($value);

                return $normalized !== '' ? $normalized : null;
            },
        );
    }

    /**
     * Canonicalize a staff code: trim, collapse internal whitespace to single spaces, and uppercase.
     *
     * Shared by the model mutator and the update actions so "stf 01" and "STF  01" resolve to the
     * same unique code before validation and storage.
     */
    public static function normalizeStaffCode(string $staffCode): string
    {
        return Str::upper(Str::squish($staffCode));
    }

    /**
     * Atomically reserve and return the next sequential STF-XXXX code for the given school using staff_code_sequences.
     *
     * Uses a per-school row-locked counter so code generation works identically on MySQL and SQLite
     * without MySQL-only regex/MAX scans, and checks batches of candidate codes to skip contiguous
     * manually assigned codes without issuing one EXISTS query per number.
     */
    public static function reserveNextStaffCode(string $schoolId): string
    {
        return DB::transaction(static function () use ($schoolId): string {
            $now = CarbonImmutable::now();
            $batchSize = 100;

            DB::table('staff_code_sequences')->insertOrIgnore([
                'school_id' => $schoolId,
                'last_number' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $sequence = StaffCodeSequence::query()
                ->whereKey($schoolId)
                ->lockForUpdate()
                ->firstOrFail();

            $windowStart = $sequence->last_number + 1;
            $maxBatches = 1000;

            for ($batch = 0; $batch < $maxBatches; $batch++) {
                $candidates = [];
                for ($offset = 0; $offset < $batchSize; $offset++) {
                    $number = $windowStart + $offset;
                    $candidates[$number] = 'STF-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
                }

                /** @var array<string, bool> $takenCodes */
                $takenCodes = array_fill_keys(
                    self::query()
                        ->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->whereIn('staff_code', array_values($candidates))
                        ->pluck('staff_code')
                        ->filter(static fn (mixed $code): bool => is_string($code))
                        ->all(),
                    true,
                );

                foreach ($candidates as $number => $candidate) {
                    if (! isset($takenCodes[$candidate])) {
                        $sequence->last_number = $number;
                        $sequence->save();

                        return $candidate;
                    }
                }

                $windowStart += $batchSize;
            }

            throw new RuntimeException("Unable to allocate a staff code for school [{$schoolId}] after {$maxBatches} batches.");
        });
    }

    /**
     * Get the membership that owns this staff profile.
     *
     * @return BelongsTo<Membership, $this>
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /**
     * Determine if the staff profile is active.
     */
    public function isActive(): bool
    {
        return $this->status === MembershipStatus::Active;
    }

    /**
     * Determine if the staff profile is disabled.
     */
    public function isDisabled(): bool
    {
        return $this->status === MembershipStatus::Disabled;
    }

    /**
     * Disable the staff profile and snapshot the stripped staff role names.
     *
     * @param  list<string>  $roleNames
     *
     * @throws LogicException
     */
    public function disable(array $roleNames): void
    {
        $sanitizedRoles = [];

        foreach ($roleNames as $roleName) {
            $schoolRole = SchoolRole::tryFrom($roleName);

            if ($schoolRole !== null && $schoolRole->isStaff() && ! in_array($schoolRole->value, $sanitizedRoles, true)) {
                $sanitizedRoles[] = $schoolRole->value;
            }
        }

        if ($sanitizedRoles === []) {
            throw new LogicException('Cannot disable a staff profile without at least one valid staff role.');
        }

        $this->status = MembershipStatus::Disabled;
        $this->disabled_at = CarbonImmutable::now();
        $this->disabled_roles = $sanitizedRoles;
        $this->save();
    }

    /**
     * Re-activate the staff profile and clear its disabled snapshot.
     */
    public function activate(): void
    {
        $this->status = MembershipStatus::Active;
        $this->disabled_at = null;
        $this->disabled_roles = null;
        $this->save();
    }

    /**
     * Resolve the highest staff role for display: live role when active, snapshot role when disabled.
     */
    public function displayRole(?User $user = null): ?SchoolRole
    {
        if ($this->isDisabled()) {
            $highestRole = null;

            foreach ($this->disabled_roles ?? [] as $roleName) {
                if (! is_string($roleName)) {
                    continue;
                }

                $schoolRole = SchoolRole::tryFrom($roleName);

                if ($schoolRole === null || ! $schoolRole->isStaff()) {
                    continue;
                }

                if ($highestRole === null || $schoolRole->rank() > $highestRole->rank()) {
                    $highestRole = $schoolRole;
                }
            }

            return $highestRole;
        }

        if ($user === null) {
            $membership = $this->membership;
            $user = $membership->user;
        }

        return $user->staffRoleForSchool($this->school_id);
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this persisted staff profile state.
     *
     * Requires both the owning User and Membership so callers can never silently omit live staff
     * roles or membership status and weaken concurrency detection. Hashes all profile fields and sorted
     * staff role values (detecting any A → B state change within the same second); on precision-0 MySQL
     * TIMESTAMP columns, only a full A → B → A round-trip inside the exact same second collides.
     */
    public function versionToken(User $user, Membership $membership): string
    {
        $roleValues = [];

        if ($this->isDisabled()) {
            foreach ($this->disabled_roles ?? [] as $roleName) {
                if (! is_string($roleName)) {
                    continue;
                }

                $schoolRole = SchoolRole::tryFrom($roleName);

                if ($schoolRole !== null && $schoolRole->isStaff()) {
                    $roleValues[] = $schoolRole->value;
                }
            }
        } else {
            foreach ($user->rolesForSchool($this->school_id) as $schoolRole) {
                if ($schoolRole->isStaff()) {
                    $roleValues[] = $schoolRole->value;
                }
            }
        }

        $roleValues = array_values(array_unique($roleValues));
        sort($roleValues);

        return hash('sha256', json_encode([
            (string) ($this->getKey() ?? ''),
            $this->membership_id,
            $this->staff_code,
            $this->joined_at->toDateString(),
            $this->qualification,
            $this->status->value,
            $membership->status->value,
            $this->disabled_at?->format('U.u') ?? '',
            $this->disabled_roles ?? [],
            $roleValues,
            $this->updated_at?->format('U.u') ?? '',
        ], JSON_THROW_ON_ERROR));
    }
}
