<?php

namespace App\Models;

use App\Casts\NormalizedEmail;
use App\Casts\NormalizedMobile;
use App\Enums\BloodGroup;
use App\Enums\Gender;
use App\Enums\IndianState;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property string $id
 * @property string $name
 * @property string|null $email
 * @property CarbonInterface|null $email_verified_at
 * @property string|null $mobile
 * @property CarbonInterface|null $mobile_verified_at
 * @property string|null $avatar_path
 * @property Gender|null $gender
 * @property CarbonImmutable|null $date_of_birth
 * @property BloodGroup|null $blood_group
 * @property string|null $address_line
 * @property string|null $city
 * @property IndianState|null $state
 * @property string|null $pincode
 * @property string|null $password
 * @property bool $is_platform_admin
 * @property CarbonImmutable|null $last_login_at
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property CarbonInterface|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
#[Fillable([
    'name',
    'email',
    'password',
    'mobile',
    'avatar_path',
    'gender',
    'date_of_birth',
    'blood_group',
    'address_line',
    'city',
    'state',
    'pincode',
])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, HasUlids, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::updated(function (User $user): void {
            if ($user->wasChanged('email')) {
                activity('profile')
                    ->causedBy(auth()->user() ?? $user)
                    ->performedOn($user)
                    ->event('email_changed')
                    ->withProperties([
                        'old' => $user->getOriginal('email'),
                        'new' => $user->email,
                    ])
                    ->log('Email address updated');
            }

            if ($user->wasChanged('mobile')) {
                activity('profile')
                    ->causedBy(auth()->user() ?? $user)
                    ->performedOn($user)
                    ->event('mobile_changed')
                    ->withProperties([
                        'old' => $user->getOriginal('mobile'),
                        'new' => $user->mobile,
                    ])
                    ->log('Mobile number updated');
            }
        });

        static::deleting(function (User $user): void {
            activity('account')
                ->causedBy(auth()->user() ?? $user)
                ->performedOn($user)
                ->event('account_deleted')
                ->log('User account deleted');
        });
    }

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'avatar_path' => null,
        'gender' => null,
        'date_of_birth' => null,
        'blood_group' => null,
        'address_line' => null,
        'city' => null,
        'state' => null,
        'pincode' => null,
        'last_login_at' => null,
        'is_platform_admin' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email' => NormalizedEmail::class,
            'mobile' => NormalizedMobile::class,
            'email_verified_at' => 'datetime',
            'mobile_verified_at' => 'datetime',
            'gender' => Gender::class,
            'date_of_birth' => 'immutable_date',
            'blood_group' => BloodGroup::class,
            'state' => IndianState::class,
            'last_login_at' => 'immutable_datetime',
            'password' => 'hashed',
            'is_platform_admin' => 'boolean',
        ];
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }

    /**
     * Get the public URL for the user's profile avatar when set.
     */
    public function avatarUrl(): ?string
    {
        return filled($this->avatar_path)
            ? Storage::disk('public')->url($this->avatar_path)
            : null;
    }

    /**
     * Format the user's structured address into a readable single-line summary.
     */
    public function fullAddress(): ?string
    {
        $parts = array_values(array_filter([
            $this->address_line,
            $this->city,
            $this->state?->value,
            $this->pincode,
        ], static fn (mixed $part): bool => is_string($part) && trim($part) !== ''));

        return $parts !== [] ? implode(', ', $parts) : null;
    }

    /**
     * Get all memberships for the user.
     *
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * Get all invitations sent by the user.
     *
     * @return HasMany<Invitation, $this>
     */
    public function sentInvitations(): HasMany
    {
        return $this->hasMany(Invitation::class, 'invited_by');
    }

    /**
     * Get all schools the user belongs to (read-only: create memberships via the Membership model).
     *
     * @return BelongsToMany<School, $this>
     */
    public function schools(): BelongsToMany
    {
        return $this->belongsToMany(School::class, 'memberships')
            ->withPivot(['id', 'status', 'joined_at', 'disabled_at'])
            ->withTimestamps();
    }

    /**
     * Get all active schools the user has an active membership in.
     *
     * Excludes suspended, cancelled, expired-trial, and soft-deleted schools,
     * as well as disabled memberships.
     *
     * @return BelongsToMany<School, $this>
     */
    public function activeSchools(): BelongsToMany
    {
        return $this->schools()
            ->wherePivot('status', MembershipStatus::Active)
            ->active();
    }

    /**
     * Get the user's active schools ordered by name, memoized for the current request.
     *
     * @return Collection<int, School>
     */
    public function cachedActiveSchools(): Collection
    {
        return once(fn (): Collection => $this->activeSchools()->orderBy('schools.name')->get());
    }

    /**
     * Determine if the user has any school memberships (active or disabled).
     */
    public function hasAnyMembership(): bool
    {
        return $this->memberships()->exists();
    }

    /**
     * Resolve the user's highest-ranking staff role for the given school, if any.
     */
    public function staffRoleForSchool(string $schoolId): ?SchoolRole
    {
        return self::resolveHighestStaffRole($this->spatieRolesForSchool($schoolId));
    }

    /**
     * Resolve every school role the user holds in the given school, highest rank first.
     *
     * Role names that are not a SchoolRole are ignored.
     *
     * @return list<SchoolRole>
     */
    public function rolesForSchool(string $schoolId): array
    {
        $schoolRoles = [];

        foreach ($this->spatieRolesForSchool($schoolId) as $role) {
            $schoolRole = SchoolRole::tryFrom($role->name);

            if ($schoolRole !== null && ! in_array($schoolRole, $schoolRoles, true)) {
                $schoolRoles[] = $schoolRole;
            }
        }

        usort($schoolRoles, fn (SchoolRole $first, SchoolRole $second): int => $second->rank() <=> $first->rank());

        return $schoolRoles;
    }

    /**
     * Load the user's Spatie roles for the given school without changing the current team.
     *
     * For the current school the roles are loaded onto the user and reused, the same list
     * the permission checks use, so repeated calls in one request cost a single query.
     * Any other school gets a one-off query that leaves the loaded roles alone.
     *
     * @return SupportCollection<int, Role>
     */
    private function spatieRolesForSchool(string $schoolId): SupportCollection
    {
        if (getPermissionsTeamId() === $schoolId) {
            /** @var SupportCollection<int, Role> $roles */
            $roles = $this->roles;

            return $roles;
        }

        $previousTeamId = getPermissionsTeamId();
        setPermissionsTeamId($schoolId);

        try {
            /** @var SupportCollection<int, Role> $roles */
            $roles = $this->roles()->get();
        } finally {
            setPermissionsTeamId($previousTeamId);
        }

        return $roles;
    }

    /**
     * Pick the highest-ranking staff role from a collection of Spatie roles.
     *
     * @param  SupportCollection<int, Role>  $roles
     */
    private static function resolveHighestStaffRole(SupportCollection $roles): ?SchoolRole
    {
        $highestRole = null;

        foreach ($roles as $role) {
            $schoolRole = SchoolRole::tryFrom($role->name);

            if ($schoolRole === null || ! $schoolRole->isStaff()) {
                continue;
            }

            if ($highestRole === null || $schoolRole->rank() > $highestRole->rank()) {
                $highestRole = $schoolRole;
            }
        }

        return $highestRole;
    }

    /**
     * Send the password reset notification.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    /**
     * Send the email verification notification.
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify((new VerifyEmailNotification)->afterCommit());
    }
}
