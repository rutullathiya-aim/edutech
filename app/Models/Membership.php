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
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;

/**
 * School membership record linking a User to a School.
 *
 * Intentionally omits ScopedBySchool because authentication and tenant-switching flows
 * (e.g. SetCurrentSchool, User::activeSchools()) look up memberships across schools.
 * Always constrain queries by `school_id` explicitly when operating inside a tenant.
 *
 * @property string $id
 * @property string $school_id
 * @property string $user_id
 * @property MembershipStatus $status
 * @property CarbonImmutable $joined_at
 * @property CarbonImmutable|null $disabled_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read User $user
 * @property-read StaffProfile|null $staffProfile
 */
#[Fillable([
    'joined_at',
])]
class Membership extends Model
{
    /** @use HasFactory<MembershipFactory> */
    use BelongsToSchool, HasFactory, HasUlids;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => MembershipStatus::Active,
    ];

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (Membership $membership): void {
            if (
                $membership->exists
                && $membership->getRawOriginal('status') === MembershipStatus::Disabled->value
                && array_diff(array_keys($membership->getDirty()), ['updated_at']) !== []
            ) {
                // Allow re-activation: status changes to Active and disabled_at is cleared.
                $isReactivating = $membership->isDirty('status')
                    && $membership->status === MembershipStatus::Active
                    && $membership->disabled_at === null
                    && array_diff(array_keys($membership->getDirty()), ['updated_at', 'status', 'disabled_at']) === [];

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
            'joined_at' => 'immutable_datetime',
            'disabled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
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
     * Get the staff profile associated with this membership, if any.
     *
     * Intentionally skips SchoolScope because the DB composite FK `(school_id, membership_id)`
     * and unique `membership_id` mathematically guarantee tenant equality, while allowing
     * callers such as registration and auth flows to traverse `$membership->staffProfile`
     * without an active CurrentSchool context.
     *
     * @return HasOne<StaffProfile, $this>
     */
    public function staffProfile(): HasOne
    {
        return $this->hasOne(StaffProfile::class)
            ->withoutGlobalScope(SchoolScope::class);
    }

    /**
     * Resolve the member's highest-ranking staff role within this membership's school.
     *
     * Delegates to StaffProfile::displayRole() when a staff profile exists so disabled staff
     * still expose their snapshotted role; falls back to the live staff role otherwise.
     */
    public function staffRole(): ?SchoolRole
    {
        $staffProfile = $this->staffProfile;

        if ($staffProfile !== null) {
            if ($staffProfile->isDisabled()) {
                return $staffProfile->displayRole();
            }

            $user = $this->user;

            return $staffProfile->displayRole($user);
        }

        return $this->user->staffRoleForSchool($this->school_id);
    }

    /**
     * Determine whether this membership's user also holds the Parent role in this school.
     */
    public function holdsParentRole(): bool
    {
        return in_array(SchoolRole::Parent, $this->user->rolesForSchool($this->school_id), true);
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
     * Determine whether both the membership and its staff profile are active.
     */
    public function isEffectivelyActiveStaff(): bool
    {
        return $this->isActive() && ($this->staffProfile?->isActive() ?? false);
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
     * Scope a query to memberships where both the membership and its staff profile are active.
     *
     * @param  Builder<Membership>  $query
     */
    public function scopeEffectivelyActiveStaff(Builder $query): void
    {
        $table = $this->getTable();

        $query->where("{$table}.status", MembershipStatus::Active)
            ->whereExists(static function (QueryBuilder $subQuery) use ($table): void {
                $subQuery->selectRaw('1')
                    ->from('staff_profiles')
                    ->whereColumn('staff_profiles.school_id', "{$table}.school_id")
                    ->whereColumn('staff_profiles.membership_id', "{$table}.id")
                    ->where('staff_profiles.status', MembershipStatus::Active->value);
            });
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
            self::constrainSchoolRoleSubQuery(
                $subQuery,
                $roleNames,
                $schoolId,
                "{$table}.user_id",
                "{$table}.school_id",
            );
        });
    }

    /**
     * Constrain an EXISTS subquery against model_has_roles/roles for team- and guard-safe school role matching.
     *
     * Shared by Eloquent scopes and raw directory queries so role-scoping rules never drift.
     *
     * @param  list<string>  $roleNames
     */
    public static function constrainSchoolRoleSubQuery(
        QueryBuilder $subQuery,
        array $roleNames,
        ?string $schoolId,
        string $modelIdColumn,
        ?string $schoolIdColumn = null,
    ): void {
        $userMorphType = (new User)->getMorphClass();
        $guardName = (string) config('auth.defaults.guard', 'web');

        $subQuery->selectRaw('1')
            ->from('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->whereColumn('model_has_roles.model_id', $modelIdColumn)
            ->where('model_has_roles.model_type', $userMorphType)
            ->where('roles.guard_name', $guardName)
            ->whereIn('roles.name', $roleNames);

        if ($schoolId !== null) {
            $subQuery->where('model_has_roles.school_id', $schoolId)
                ->where(static function (QueryBuilder $roleScope) use ($schoolId): void {
                    $roleScope->whereNull('roles.school_id')
                        ->orWhere('roles.school_id', $schoolId);
                });
        } else {
            $subQuery->whereColumn('model_has_roles.school_id', $schoolIdColumn ?? 'memberships.school_id')
                ->where(static function (QueryBuilder $roleScope): void {
                    $roleScope->whereNull('roles.school_id')
                        ->orWhereColumn('roles.school_id', 'model_has_roles.school_id');
                });
        }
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
}
