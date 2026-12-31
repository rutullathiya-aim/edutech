<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Casts\NormalizedEmail;
use App\Casts\NormalizedMobile;
use App\Enums\SchoolRole;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use App\Models\Scopes\SchoolScope;
use App\Support\EmailMasker;
use App\Support\MobileMasker;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\InvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * @property string $id
 * @property string $school_id
 * @property string|null $guardian_id
 * @property string $name
 * @property string|null $email
 * @property string|null $mobile
 * @property SchoolRole $role
 * @property string $token_hash
 * @property string|null $invited_by
 * @property CarbonInterface|null $last_sent_at
 * @property int $resend_count
 * @property CarbonInterface|null $expires_at
 * @property CarbonImmutable|null $staff_joined_at
 * @property CarbonInterface|null $accepted_at
 * @property string|null $accepted_by
 * @property CarbonInterface|null $revoked_at
 * @property int|null $open_flag
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read School|null $school
 * @property-read Guardian|null $guardian
 */
#[Fillable([
    'name',
    'email',
    'mobile',
    'role',
    'expires_at',
])]
#[Hidden(['token_hash'])]
class Invitation extends Model
{
    /** @use HasFactory<InvitationFactory> */
    use BelongsToSchool, HasFactory, HasUlids, ScopedBySchool;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'resend_count' => 0,
    ];

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::creating(function (Invitation $invitation): void {
            if (empty($invitation->expires_at)) {
                $days = (int) config('invitations.expiry_days', 7);
                $invitation->expires_at = CarbonImmutable::now()->addDays($days);
            }

            $invitation->last_sent_at ??= CarbonImmutable::now();
        });

        static::saving(function (Invitation $invitation): void {
            if (array_key_exists('name', $invitation->getAttributes())) {
                $invitation->name = trim((string) $invitation->getAttribute('name'));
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
            'email' => NormalizedEmail::class,
            'mobile' => NormalizedMobile::class,
            'role' => SchoolRole::class,
            'last_sent_at' => 'immutable_datetime',
            'resend_count' => 'integer',
            'expires_at' => 'immutable_datetime',
            'staff_joined_at' => DateOnly::class,
            'accepted_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'open_flag' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Get the guardian profile associated with this invitation, if any.
     *
     * @return BelongsTo<Guardian, $this>
     */
    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }

    /**
     * Scope query to only pending invitations.
     *
     * Uses the STORED generated column `open_flag` (1 iff `accepted_at IS NULL AND revoked_at IS NULL`)
     * so MySQL can satisfy open-invitation lookups via covering indexes without clustered-index checks.
     *
     * @param  Builder<Invitation>  $query
     * @return Builder<Invitation>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('open_flag', 1)
            ->where('expires_at', '>', CarbonImmutable::now());
    }

    /**
     * Scope query to open invitations (neither accepted nor revoked, including expired ones).
     *
     * Uses the STORED generated column `open_flag` (1 iff `accepted_at IS NULL AND revoked_at IS NULL`)
     * so aggregate counts can use the `inv_school_open_guardian_role_expires_index` covering index.
     *
     * @param  Builder<Invitation>  $query
     * @return Builder<Invitation>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('open_flag', 1);
    }

    /**
     * Scope query to staff invitations (excludes guardian invitations and non-staff roles).
     *
     * @param  Builder<Invitation>  $query
     * @return Builder<Invitation>
     */
    public function scopeForStaff(Builder $query): Builder
    {
        return $query->whereNull('guardian_id')
            ->whereIn('role', SchoolRole::staffValues());
    }

    /**
     * Check if the invitation is pending.
     */
    public function isPending(): bool
    {
        return $this->accepted_at === null
            && $this->revoked_at === null
            && $this->expires_at !== null
            && $this->expires_at->isFuture();
    }

    /**
     * Determine whether the invitation has already been accepted.
     */
    public function isAccepted(): bool
    {
        return $this->accepted_at !== null;
    }

    /**
     * Determine whether the invitation has been revoked.
     */
    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Determine whether an open invitation has passed its expiry time.
     */
    public function isExpired(): bool
    {
        return ! $this->isAccepted()
            && ! $this->isRevoked()
            && ($this->expires_at === null || ! $this->expires_at->isFuture());
    }

    /**
     * Return the masked version of the invitation's email address.
     */
    public function maskedEmail(): string
    {
        return EmailMasker::mask($this->email);
    }

    /**
     * Return the masked version of the invitation's mobile number.
     */
    public function maskedMobile(): string
    {
        return MobileMasker::mask($this->mobile);
    }

    /**
     * Return the masked contact summary for the invitation.
     */
    public function maskedContact(): string
    {
        $parts = [];

        if ($this->email !== null) {
            $parts[] = $this->maskedEmail();
        }

        if ($this->mobile !== null) {
            $parts[] = $this->maskedMobile();
        }

        return $parts !== [] ? implode(' / ', $parts) : '***';
    }

    /**
     * Accept the invitation.
     *
     * Intentionally non-idempotent: accepting an already accepted, revoked, or expired
     * invitation throws LogicException so duplicate acceptance attempts fail loudly.
     *
     * @throws LogicException
     */
    public function accept(?User $acceptedBy = null, ?CarbonImmutable $acceptedAt = null): void
    {
        if (! $this->isPending()) {
            throw new LogicException('Cannot accept an invitation that is not pending.');
        }

        $this->accepted_at = $acceptedAt ?? CarbonImmutable::now();

        if ($acceptedBy instanceof User) {
            $this->accepted_by = $acceptedBy->id;
        }

        $this->save();
    }

    /**
     * Revoke the invitation.
     *
     * Intentionally idempotent when already revoked so concurrent or repeated revoke
     * requests remain safe; throws LogicException if the invitation was already accepted.
     *
     * @throws LogicException
     */
    public function revoke(): void
    {
        if ($this->accepted_at !== null) {
            throw new LogicException('Cannot revoke an invitation that has already been accepted.');
        }

        if ($this->revoked_at !== null) {
            return;
        }

        $this->revoked_at = CarbonImmutable::now();
        $this->save();
    }

    /**
     * Create a new invitation with a generated token using an explicit attribute allowlist.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: self, 1: string}
     *
     * @throws InvalidArgumentException
     */
    public static function createWithToken(array $attributes): array
    {
        $fillableKeys = ['name', 'email', 'mobile', 'role', 'expires_at'];
        $serverKeys = ['school_id', 'guardian_id', 'invited_by', 'last_sent_at', 'staff_joined_at'];
        $allowedKeys = [...$fillableKeys, ...$serverKeys];

        $unexpectedKeys = array_diff(array_keys($attributes), $allowedKeys);

        if ($unexpectedKeys !== []) {
            throw new InvalidArgumentException(
                'Disallowed attribute(s) passed to Invitation::createWithToken(): '.implode(', ', $unexpectedKeys),
            );
        }

        $rawToken = static::generateToken();

        $invitation = new self;
        $invitation->fill(array_intersect_key($attributes, array_flip($fillableKeys)));

        foreach ($serverKeys as $key) {
            if (array_key_exists($key, $attributes)) {
                $invitation->setAttribute($key, $attributes[$key]);
            }
        }

        $invitation->token_hash = static::hashToken($rawToken);
        $invitation->save();

        return [$invitation, $rawToken];
    }

    /**
     * Find a pending invitation by its SHA-256 token hash.
     *
     * Looking up an invitation by token happens before any tenant school is known,
     * so we explicitly skip the SchoolScope filter by class name, leaving all other scopes intact.
     */
    public static function findPendingByTokenHash(string $tokenHash): ?self
    {
        if (preg_match('/^[a-f0-9]{64}\z/', $tokenHash) !== 1) {
            return null;
        }

        return static::withoutGlobalScope(SchoolScope::class)
            ->pending()
            ->where('token_hash', $tokenHash)
            ->first();
    }

    /**
     * Generate a new cryptographically secure raw token.
     */
    public static function generateToken(): string
    {
        return Str::random(40);
    }

    /**
     * Hash the raw token for storage.
     */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
