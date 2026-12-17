<?php

namespace App\Models;

use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Scopes\SchoolScope;
use Carbon\CarbonImmutable;
use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property string $id
 * @property string $school_id
 * @property string $user_id
 * @property string|null $staff_code
 * @property MembershipStatus $status
 * @property CarbonImmutable $joined_at
 * @property CarbonImmutable|null $disabled_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read User $user
 */
#[Fillable([
    'staff_code',
    'joined_at',
])]
class Membership extends Model
{
    /** @use HasFactory<MembershipFactory> */
    use BelongsToSchool, HasFactory, HasUlids, LogsActivity;

    /**
     * Relations whose tables reference a membership; linked records prevent email changes once they exist.
     *
     * A schema test fails when a table gains a membership_id column without being listed here.
     *
     * @var list<string>
     */
    public const array LINKED_RELATIONS = [
        'attendanceSessions',
        'feeReceipts',
        'taughtSections',
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => MembershipStatus::Active,
    ];

    /**
     * Memoized result of hasLinkedData() to avoid duplicate queries per request.
     *
     * @var bool|null
     */
    protected $hasLinkedDataMemo = null;

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::creating(function (Membership $membership): void {
            if (
                trim((string) ($membership->staff_code ?? '')) === ''
                && is_string($membership->school_id)
                && $membership->school_id !== ''
            ) {
                $membership->staff_code = self::generateNextStaffCode($membership->school_id);
            }
        });

        static::saving(function (Membership $membership): void {
            if (
                $membership->exists
                && $membership->getOriginal('disabled_at') !== null
                && array_diff(array_keys($membership->getDirty()), ['updated_at']) !== []
            ) {
                // Allow re-activation: status changes to Active and disabled_at is cleared
                $isReactivating = $membership->isDirty('status')
                    && $membership->status === MembershipStatus::Active
                    && $membership->isDirty('disabled_at')
                    && $membership->disabled_at === null
                    && count(array_diff(array_keys($membership->getDirty()), ['updated_at', 'status', 'disabled_at'])) === 0;

                if (! $isReactivating) {
                    throw new LogicException('A disabled membership cannot be modified.');
                }
            }
        });

        static::deleting(function (Membership $membership): void {
            if (! $membership->isActive()) {
                throw new LogicException('A disabled membership cannot be deleted.');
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
            'joined_at' => 'datetime',
            'disabled_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Generate the next sequential STF-XXXX code for the given school.
     */
    public static function generateNextStaffCode(string $schoolId): string
    {
        $codes = self::query()
            ->where('school_id', $schoolId)
            ->whereNotNull('staff_code')
            ->pluck('staff_code');

        $maxNumber = 0;

        foreach ($codes as $code) {
            if (is_string($code) && preg_match('/^STF-(\d+)$/i', trim($code), $matches) === 1) {
                $maxNumber = max($maxNumber, (int) $matches[1]);
            }
        }

        return 'STF-'.str_pad((string) ($maxNumber + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * Configure activity logging options for the membership.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('membership')
            ->logOnly(['status', 'user_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get the user that the membership belongs to.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get all attendance sessions taken by this staff member.
     *
     * @return HasMany<AttendanceSession, $this>
     */
    public function attendanceSessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class, 'taken_by', 'user_id');
    }

    /**
     * Get all fee receipts collected by this staff member.
     *
     * @return HasMany<FeeReceipt, $this>
     */
    public function feeReceipts(): HasMany
    {
        return $this->hasMany(FeeReceipt::class, 'collected_by', 'user_id');
    }

    /**
     * Get all sections where this staff member is the class teacher.
     *
     * @return HasMany<Section, $this>
     */
    public function taughtSections(): HasMany
    {
        return $this->hasMany(Section::class, 'class_teacher_user_id', 'user_id');
    }

    /**
     * Resolve the member's highest-ranking staff role within this membership's school.
     */
    public function staffRole(): ?SchoolRole
    {
        $user = $this->relationLoaded('user') ? $this->user : $this->user()->first();

        return $user instanceof User
            ? $user->staffRoleForSchool($this->school_id)
            : null;
    }

    /**
     * Determine if the membership is active.
     */
    public function isActive(): bool
    {
        return $this->status === MembershipStatus::Active;
    }

    /**
     * Determine if the membership has been disabled.
     */
    public function isDisabled(): bool
    {
        return $this->status === MembershipStatus::Disabled;
    }

    /**
     * Scope a query to only include active memberships.
     *
     * @param  Builder<Membership>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', MembershipStatus::Active);
    }

    /**
     * Scope a query to memberships whose user holds at least one of the given roles in a school.
     *
     * @param  Builder<Membership>  $query
     * @param  list<SchoolRole|string>|SchoolRole  $roles
     */
    public function scopeWithSchoolRole(Builder $query, array|SchoolRole $roles, ?string $schoolId = null): void
    {
        $roleList = is_array($roles) ? $roles : [$roles];
        $roleNames = array_map(
            static fn (SchoolRole|string $role): string => $role instanceof SchoolRole ? $role->value : $role,
            $roleList,
        );

        if ($roleNames === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $table = $this->getTable();

        $query->whereExists(static function (QueryBuilder $subQuery) use ($roleNames, $schoolId, $table): void {
            $subQuery->selectRaw('1')
                ->from('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->whereColumn('model_has_roles.model_id', "{$table}.user_id")
                ->where('model_has_roles.model_type', User::class)
                ->whereIn('roles.name', $roleNames);

            if ($schoolId !== null) {
                $subQuery->where('model_has_roles.school_id', $schoolId);
            } else {
                $subQuery->whereColumn('model_has_roles.school_id', "{$table}.school_id");
            }
        });
    }

    /**
     * Disable the membership.
     */
    public function disable(): void
    {
        $this->status = MembershipStatus::Disabled;
        $this->disabled_at = CarbonImmutable::now();
        $this->save();
    }

    /**
     * Re-activate the membership.
     */
    public function activate(): void
    {
        $this->status = MembershipStatus::Active;
        $this->disabled_at = null;
        $this->save();
    }

    /**
     * Get the derived lifecycle status of the membership.
     */
    public function status(): MembershipStatus
    {
        return $this->status;
    }

    /**
     * Determine whether any school data already references this membership in a single short-circuiting query.
     * Result is memoized per model instance to avoid duplicate queries in the same request.
     * Memo is cleared on refresh() to prevent stale results.
     */
    public function hasLinkedData(): bool
    {
        if (! $this->exists || $this->getKey() === null) {
            return false;
        }

        if (isset($this->hasLinkedDataMemo)) {
            return $this->hasLinkedDataMemo;
        }

        $clauses = [];
        $bindings = [];

        foreach (self::LINKED_RELATIONS as $relation) {
            $subQuery = $this->linkedRecords($relation)
                ->selectRaw('1')
                ->limit(1)
                ->toBase();

            $clauses[] = 'EXISTS ('.$subQuery->toSql().')';
            array_push($bindings, ...$subQuery->getBindings());
        }

        /** @var object{has_linked_data?: mixed}|null $row */
        $row = $this->getConnection()->selectOne(
            'SELECT ('.implode(' OR ', $clauses).') AS has_linked_data',
            $bindings,
        );

        return $this->hasLinkedDataMemo = (bool) ($row->has_linked_data ?? false);
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this persisted membership state.
     */
    public function versionToken(): string
    {
        return hash('sha256', implode('|', [
            (string) ($this->getKey() ?? ''),
            $this->user_id,
            $this->staff_code ?? '',
            $this->joined_at->format('U.u'),
            $this->status->value,
            $this->updated_at?->format('U.u') ?? '',
        ]));
    }

    /**
     * Refresh the model from the database, clearing any memoized state.
     */
    public function refresh(): static
    {
        $this->hasLinkedDataMemo = null;

        return parent::refresh();
    }

    /**
     * Refresh the model for update (lock for update), clearing any memoized state.
     */
    public function refreshForUpdate(): static
    {
        $this->hasLinkedDataMemo = null;

        return parent::refreshForUpdate();
    }

    /**
     * Get the query for one of the membership-linked relations listed in LINKED_RELATIONS.
     *
     * @return HasMany<Model, $this>
     */
    private function linkedRecords(string $relation): HasMany
    {
        /** @var HasMany<Model, $this> $records */
        $records = $this->{$relation}();
        $schoolId = $this->getAttribute('school_id');

        if (is_string($schoolId) && $schoolId !== '') {
            $records->withoutGlobalScope(SchoolScope::class)
                ->where($records->getRelated()->qualifyColumn('school_id'), $schoolId);
        }

        return $records;
    }
}
