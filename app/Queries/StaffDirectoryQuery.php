<?php

namespace App\Queries;

use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Enums\StaffStatusFilter;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Scopes\SchoolScope;
use App\Models\StaffProfile;
use App\Support\IndianDate;
use App\Support\LikePattern;
use App\Support\MobileNumber;
use App\Support\TenantPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Database-level directory query and aggregate stats for a school's staff & open invitations.
 *
 * @phpstan-type StaffRow array{
 *     key: string,
 *     row_test: string,
 *     name: string,
 *     staff_code: string|null,
 *     email: string|null,
 *     mobile: string|null,
 *     role: SchoolRole|null,
 *     joined_label: string,
 *     membership: Membership|null,
 *     invitation: Invitation|null,
 * }
 */
final readonly class StaffDirectoryQuery
{
    public const string SORT_NAME = 'name';

    public const string SORT_JOINED = 'joined';

    /** @var list<string> */
    public const array SORTABLE_COLUMNS = [
        self::SORT_NAME,
        self::SORT_JOINED,
    ];

    /** @var list<string> */
    private const array HEADER_USER_COLUMNS = [
        'id',
        'name',
        'email',
        'mobile',
        'avatar_path',
    ];

    /** @var list<string> */
    public const array OVERVIEW_USER_COLUMNS = [
        'id',
        'name',
        'email',
        'mobile',
        'avatar_path',
        'gender',
        'date_of_birth',
        'blood_group',
        'address_line',
        'city',
        'state',
        'pincode',
        'last_login_at',
    ];

    /**
     * Paginate the school's staff memberships and open staff invitations as one list, hydrating only the current page.
     *
     * Both sources are merged in one UNION ALL subquery, so the database counts, sorts and slices the combined rows.
     * Sorting by joined date lists staff first and open invitations last (newest first); sorting by name interleaves them.
     *
     * Note for switched-team callers (`getPermissionsTeamId() !== $schoolId`): cached `user.roles`
     * relations are cleared on exit to prevent cross-school leakage, so do not traverse
     * `$row['membership']->user->roles` after this method returns.
     *
     * @return LengthAwarePaginator<int, StaffRow>
     *
     * @throws InvalidArgumentException
     */
    public function paginate(
        string $schoolId,
        string $search,
        ?SchoolRole $roleFilter,
        ?StaffStatusFilter $statusFilter,
        int $page,
        int $perPage,
        string $sortBy = self::SORT_JOINED,
        string $sortDirection = 'asc',
    ): LengthAwarePaginator {
        if ($perPage < 1) {
            throw new InvalidArgumentException('The perPage value must be at least 1.');
        }

        if (! in_array($sortBy, self::SORTABLE_COLUMNS, true)) {
            throw new InvalidArgumentException("Unsupported sort column [{$sortBy}].");
        }

        if (! in_array($sortDirection, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException("Unsupported sort direction [{$sortDirection}].");
        }

        if ($roleFilter instanceof SchoolRole && ! $roleFilter->isStaff()) {
            throw new InvalidArgumentException("Unsupported staff role filter [{$roleFilter->value}].");
        }

        $directory = DB::query()->fromSub(
            $this->directoryRowsQuery($schoolId, $search, $roleFilter, $statusFilter),
            'directory_rows',
        );

        if ($sortBy === self::SORT_NAME) {
            $directory->orderBy('sort_name', $sortDirection)
                ->orderBy('row_type', $sortDirection)
                ->orderBy('record_id', $sortDirection);
        } else {
            // Staff follow the requested joined-date direction; open invitations always come last, newest first.
            $directory->orderByRaw("row_type = 'invitation'")
                ->orderByRaw("CASE WHEN row_type = 'membership' THEN sort_at END {$sortDirection}")
                ->orderByRaw("CASE WHEN row_type = 'membership' THEN record_id END {$sortDirection}")
                ->orderByDesc('sort_at')
                ->orderByDesc('record_id');
        }

        $entries = $directory->paginate($perPage, ['row_type', 'record_id'], 'page', $page);

        /** @var list<object{row_type: string, record_id: string}> $orderedEntries */
        $orderedEntries = $entries->items();

        /** @var list<string> $membershipIds */
        $membershipIds = [];
        /** @var list<string> $invitationIds */
        $invitationIds = [];

        foreach ($orderedEntries as $entry) {
            if ($entry->row_type === 'membership') {
                $membershipIds[] = $entry->record_id;
            } else {
                $invitationIds[] = $entry->record_id;
            }
        }

        /** @var array<string, StaffRow> $membershipRowsById */
        $membershipRowsById = [];
        /** @var array<string, StaffRow> $invitationRowsById */
        $invitationRowsById = [];

        if ($membershipIds !== []) {
            $switchedTeam = getPermissionsTeamId() !== $schoolId;

            $membershipRowsById = TenantPermissions::runForTeamId($schoolId, function () use ($schoolId, $membershipIds, $switchedTeam): array {
                /** @var Collection<string, Membership> $membershipsById */
                $membershipsById = Membership::query()
                    ->select([
                        'id',
                        'school_id',
                        'user_id',
                        'status',
                    ])
                    ->where('school_id', $schoolId)
                    ->whereIn('id', $membershipIds)
                    ->with([
                        'staffProfile' => static function (HasOne $query) use ($schoolId): void {
                            $query->select([
                                'id',
                                'school_id',
                                'membership_id',
                                'staff_code',
                                'status',
                                'joined_at',
                                'disabled_roles',
                            ])->where('school_id', $schoolId);
                        },
                        'user:'.implode(',', self::HEADER_USER_COLUMNS),
                        'user.roles',
                    ])
                    ->get()
                    ->keyBy('id');

                $builtRows = [];

                foreach ($membershipIds as $membershipId) {
                    $membership = $membershipsById->get($membershipId);
                    if (! $membership instanceof Membership) {
                        continue;
                    }

                    $staffProfile = $membership->staffProfile;
                    if (! $staffProfile instanceof StaffProfile) {
                        continue;
                    }

                    $builtRows[$membershipId] = $this->buildMembershipRow($membership, $staffProfile);

                    if ($switchedTeam) {
                        TenantPermissions::clearCachedRelations([$membership->user]);
                    }
                }

                return $builtRows;
            });
        }

        if ($invitationIds !== []) {
            /** @var Collection<string, Invitation> $invitationsById */
            $invitationsById = Invitation::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->select([
                    'id',
                    'school_id',
                    'guardian_id',
                    'name',
                    'email',
                    'mobile',
                    'role',
                    'expires_at',
                    'accepted_at',
                    'revoked_at',
                ])
                ->where('school_id', $schoolId)
                ->open()
                ->forStaff()
                ->whereIn('id', $invitationIds)
                ->get()
                ->keyBy('id');

            foreach ($invitationIds as $invitationId) {
                $invitation = $invitationsById->get($invitationId);
                if (! $invitation instanceof Invitation) {
                    continue;
                }

                $invitationRowsById[$invitationId] = $this->buildInvitationRow($invitation);
            }
        }

        $rows = [];

        foreach ($orderedEntries as $entry) {
            if ($entry->row_type === 'membership' && isset($membershipRowsById[$entry->record_id])) {
                $rows[] = $membershipRowsById[$entry->record_id];
            } elseif ($entry->row_type === 'invitation' && isset($invitationRowsById[$entry->record_id])) {
                $rows[] = $invitationRowsById[$entry->record_id];
            }
        }

        return new LengthAwarePaginator(
            $rows,
            $entries->total(),
            $entries->perPage(),
            $entries->currentPage(),
            $entries->getOptions(),
        );
    }

    /**
     * Compute staff summary metrics with two SQL aggregate queries, without hydrating models.
     *
     * @return array{total_count: int, active_count: int, disabled_count: int, pending_invitations: int}
     */
    public function stats(string $schoolId): array
    {
        /** @var object{total_count: mixed, active_count: mixed, disabled_count: mixed}|null $staffStats */
        $staffStats = DB::table('staff_profiles')
            ->join('memberships', static function (JoinClause $join): void {
                $join->on('memberships.id', '=', 'staff_profiles.membership_id')
                    ->on('memberships.school_id', '=', 'staff_profiles.school_id');
            })
            ->where('staff_profiles.school_id', $schoolId)
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN staff_profiles.status = ? AND memberships.status = ? THEN 1 ELSE 0 END), 0) as active_count',
                [MembershipStatus::Active->value, MembershipStatus::Active->value],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN staff_profiles.status = ? OR memberships.status = ? THEN 1 ELSE 0 END), 0) as disabled_count',
                [MembershipStatus::Disabled->value, MembershipStatus::Disabled->value],
            )
            ->first();

        $pendingInvitations = Invitation::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->pending()
            ->forStaff()
            ->count();

        return [
            'total_count' => (int) ($staffStats->total_count ?? 0),
            'active_count' => (int) ($staffStats->active_count ?? 0),
            'disabled_count' => (int) ($staffStats->disabled_count ?? 0),
            'pending_invitations' => $pendingInvitations,
        ];
    }

    /**
     * Count the school's active staff members, and how many of them hold the given staff role there, in one query.
     *
     * A staff member counts only while both their staff profile and their membership are active.
     *
     * @return array{staff: int, with_role: int}
     */
    public function activeHeadcount(string $schoolId, SchoolRole $role): array
    {
        if (! $role->isStaff()) {
            throw new InvalidArgumentException("Unsupported staff role [{$role->value}].");
        }

        $activeStaff = static fn (): QueryBuilder => DB::table('staff_profiles')
            ->join('memberships', static function (JoinClause $join): void {
                $join->on('memberships.id', '=', 'staff_profiles.membership_id')
                    ->on('memberships.school_id', '=', 'staff_profiles.school_id');
            })
            ->where('staff_profiles.school_id', $schoolId)
            ->where('staff_profiles.status', MembershipStatus::Active->value)
            ->where('memberships.status', MembershipStatus::Active->value);

        $withRole = $activeStaff()
            ->whereExists(static function (QueryBuilder $subQuery) use ($role, $schoolId): void {
                Membership::constrainSchoolRoleSubQuery(
                    $subQuery,
                    [$role->value],
                    $schoolId,
                    'memberships.user_id',
                    'memberships.school_id',
                );
            })
            ->selectRaw('COUNT(*)');

        /** @var object{staff_count: mixed, role_count: mixed}|null $row */
        $row = $activeStaff()
            ->selectRaw('COUNT(*) as staff_count')
            ->selectSub($withRole, 'role_count')
            ->first();

        return [
            'staff' => (int) ($row->staff_count ?? 0),
            'with_role' => (int) ($row->role_count ?? 0),
        ];
    }

    /**
     * Resolve a staff membership strictly scoped to the given school, failing with ModelNotFoundException for non-staff or cross-school IDs.
     *
     * @param  list<string>  $userColumns
     *
     * @throws InvalidArgumentException
     * @throws ModelNotFoundException<Membership>
     */
    public function findStaffMembershipOrFail(
        string $schoolId,
        string $membershipId,
        array $userColumns = ['id', 'name', 'email'],
    ): Membership {
        $safeUserColumns = $this->normalizeUserColumns($userColumns);

        $relations = [
            'staffProfile' => static function (HasOne $query) use ($schoolId): void {
                $query->where('school_id', $schoolId);
            },
            'user:'.implode(',', $safeUserColumns),
            'user.roles',
        ];

        return TenantPermissions::runForTeamId(
            $schoolId,
            static fn (): Membership => Membership::query()
                ->select([
                    'memberships.id',
                    'memberships.school_id',
                    'memberships.user_id',
                    'memberships.status',
                ])
                ->join('staff_profiles', static function (JoinClause $join) use ($schoolId): void {
                    $join->on('staff_profiles.membership_id', '=', 'memberships.id')
                        ->where('staff_profiles.school_id', '=', $schoolId);
                })
                ->where('memberships.school_id', $schoolId)
                ->where('memberships.id', $membershipId)
                ->with($relations)
                ->firstOrFail(),
        );
    }

    /**
     * Resolve a staff invitation strictly scoped to the given school.
     *
     * @throws ModelNotFoundException<Invitation>
     */
    public function findInvitationOrFail(string $schoolId, string $invitationId): Invitation
    {
        return Invitation::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->forStaff()
            ->findOrFail($invitationId);
    }

    /**
     * Build the filtered staff membership and open invitation rows with the shared columns the directory sorts on.
     *
     * Active and Disabled filters list staff only; Pending and Expired filters list invitations only.
     */
    private function directoryRowsQuery(
        string $schoolId,
        string $search,
        ?SchoolRole $roleFilter,
        ?StaffStatusFilter $statusFilter,
    ): QueryBuilder {
        $trimmedSearch = trim($search);
        $likePattern = LikePattern::escaped(mb_strtolower($trimmedSearch));
        $mobileLikePattern = $this->resolveMobileLikePattern($trimmedSearch);
        $membershipStatus = $statusFilter?->toMembershipStatus();

        $memberships = $this->membershipIndexQuery($schoolId, $likePattern, $mobileLikePattern, $roleFilter, $membershipStatus)
            ->select([
                DB::raw("'membership' as row_type"),
                'staff_profiles.membership_id as record_id',
                'users.name as sort_name',
                'staff_profiles.joined_at as sort_at',
            ]);

        $invitations = $this->invitationIndexQuery($schoolId, $likePattern, $mobileLikePattern, $roleFilter, $statusFilter, CarbonImmutable::now())
            ->select([
                DB::raw("'invitation' as row_type"),
                'invitations.id as record_id',
                'invitations.name as sort_name',
                'invitations.created_at as sort_at',
            ]);

        if ($membershipStatus instanceof MembershipStatus) {
            return $memberships;
        }

        if ($statusFilter === StaffStatusFilter::Pending || $statusFilter === StaffStatusFilter::Expired) {
            return $invitations;
        }

        return $memberships->unionAll($invitations);
    }

    /**
     * Format a hydrated staff membership row for the directory table.
     *
     * @return StaffRow
     */
    private function buildMembershipRow(Membership $membership, StaffProfile $staffProfile): array
    {
        return [
            'key' => 'membership-'.$membership->id,
            'row_test' => 'staff-row-'.$membership->id,
            'name' => $membership->user->name,
            'staff_code' => $this->nullableTrim($staffProfile->staff_code),
            'email' => $this->nullableTrim($membership->user->email),
            'mobile' => $this->nullableTrim($membership->user->mobile),
            'role' => $membership->staffRole(),
            'joined_label' => IndianDate::format($staffProfile->joined_at),
            'membership' => $membership,
            'invitation' => null,
        ];
    }

    /**
     * Format a hydrated open invitation row for the directory table.
     *
     * @return StaffRow
     */
    private function buildInvitationRow(Invitation $invitation): array
    {
        return [
            'key' => 'invitation-'.$invitation->id,
            'row_test' => 'invitation-row-'.$invitation->id,
            'name' => $invitation->name,
            'staff_code' => null,
            'email' => $this->nullableTrim($invitation->email),
            'mobile' => $this->nullableTrim($invitation->mobile),
            'role' => $invitation->role,
            'joined_label' => '—',
            'membership' => null,
            'invitation' => $invitation,
        ];
    }

    /**
     * Trim a nullable string and collapse empty strings to null.
     */
    private function nullableTrim(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Build the filtered query for school staff profiles, joined to users for name search and sorting.
     */
    private function membershipIndexQuery(
        string $schoolId,
        ?string $likePattern,
        ?string $mobileLikePattern,
        ?SchoolRole $roleFilter,
        ?MembershipStatus $statusFilter,
    ): QueryBuilder {
        $query = DB::table('staff_profiles')
            ->join('memberships', static function (JoinClause $join): void {
                $join->on('memberships.id', '=', 'staff_profiles.membership_id')
                    ->on('memberships.school_id', '=', 'staff_profiles.school_id');
            })
            ->join('users', 'users.id', '=', 'memberships.user_id')
            ->where('staff_profiles.school_id', $schoolId);

        if ($statusFilter === MembershipStatus::Active) {
            $query->where('staff_profiles.status', MembershipStatus::Active->value)
                ->where('memberships.status', MembershipStatus::Active->value);
        } elseif ($statusFilter === MembershipStatus::Disabled) {
            $query->where(static function (QueryBuilder $disabledQuery): void {
                $disabledQuery->where('staff_profiles.status', MembershipStatus::Disabled->value)
                    ->orWhere('memberships.status', MembershipStatus::Disabled->value);
            });
        }

        if ($roleFilter instanceof SchoolRole) {
            $encodedRole = json_encode($roleFilter->value, JSON_THROW_ON_ERROR);

            $query->where(static function (QueryBuilder $roleQuery) use ($roleFilter, $schoolId, $encodedRole): void {
                $roleQuery->where(static function (QueryBuilder $activeQuery) use ($roleFilter, $schoolId): void {
                    $activeQuery->where('staff_profiles.status', MembershipStatus::Active->value)
                        ->whereExists(static function (QueryBuilder $subQuery) use ($roleFilter, $schoolId): void {
                            Membership::constrainSchoolRoleSubQuery(
                                $subQuery,
                                [$roleFilter->value],
                                $schoolId,
                                'memberships.user_id',
                                'memberships.school_id',
                            );
                        });
                })->orWhere(static function (QueryBuilder $disabledQuery) use ($encodedRole): void {
                    $disabledQuery->where('staff_profiles.status', MembershipStatus::Disabled->value)
                        ->whereRaw('JSON_CONTAINS(staff_profiles.disabled_roles, ?)', [$encodedRole]);
                });
            });
        }

        if ($likePattern !== null || $mobileLikePattern !== null) {
            $query->where(static function (QueryBuilder $subQuery) use ($likePattern, $mobileLikePattern): void {
                if ($likePattern !== null) {
                    $subQuery->whereRaw("users.name LIKE ? ESCAPE '!'", [$likePattern])
                        ->orWhereRaw("staff_profiles.staff_code LIKE ? ESCAPE '!'", [$likePattern])
                        ->orWhereRaw("users.email LIKE ? ESCAPE '!'", [$likePattern])
                        ->orWhereRaw("users.mobile LIKE ? ESCAPE '!'", [$likePattern]);
                }

                if ($mobileLikePattern !== null && $mobileLikePattern !== $likePattern) {
                    $method = $likePattern !== null ? 'orWhereRaw' : 'whereRaw';
                    $subQuery->{$method}("users.mobile LIKE ? ESCAPE '!'", [$mobileLikePattern]);
                }
            });
        }

        return $query;
    }

    /**
     * Build the lightweight index query for open school invitations.
     */
    private function invitationIndexQuery(
        string $schoolId,
        ?string $likePattern,
        ?string $mobileLikePattern,
        ?SchoolRole $roleFilter,
        ?StaffStatusFilter $statusFilter,
        CarbonImmutable $now,
    ): QueryBuilder {
        // Rely on STORED generated column `open_flag = 1` (accepted_at IS NULL AND revoked_at IS NULL)
        // so MySQL can satisfy open-invitation stats and lookups via covering indexes.
        $query = DB::table('invitations')
            ->where('school_id', $schoolId)
            ->where('open_flag', 1)
            ->whereNull('guardian_id')
            ->whereIn('role', SchoolRole::staffValues());

        if ($statusFilter === StaffStatusFilter::Pending) {
            $query->where('expires_at', '>', $now);
        } elseif ($statusFilter === StaffStatusFilter::Expired) {
            $query->where(static function (QueryBuilder $expiredQuery) use ($now): void {
                $expiredQuery->whereNull('expires_at')
                    ->orWhere('expires_at', '<=', $now);
            });
        }

        if ($roleFilter instanceof SchoolRole) {
            $query->where('role', $roleFilter->value);
        }

        if ($likePattern !== null || $mobileLikePattern !== null) {
            $query->where(static function (QueryBuilder $subQuery) use ($likePattern, $mobileLikePattern): void {
                if ($likePattern !== null) {
                    $subQuery->whereRaw("name LIKE ? ESCAPE '!'", [$likePattern])
                        ->orWhereRaw("email LIKE ? ESCAPE '!'", [$likePattern])
                        ->orWhereRaw("mobile LIKE ? ESCAPE '!'", [$likePattern]);
                }

                if ($mobileLikePattern !== null && $mobileLikePattern !== $likePattern) {
                    $method = $likePattern !== null ? 'orWhereRaw' : 'whereRaw';
                    $subQuery->{$method}("mobile LIKE ? ESCAPE '!'", [$mobileLikePattern]);
                }
            });
        }

        return $query;
    }

    /**
     * Normalize user search mobile input before falling back to digits-only LIKE matching on stored +91 numbers.
     */
    private function resolveMobileLikePattern(string $trimmedSearch): ?string
    {
        if ($trimmedSearch === '') {
            return null;
        }

        if (preg_match('/^[0-9\s+\-().]+\z/', $trimmedSearch) !== 1) {
            return null;
        }

        $normalized = MobileNumber::normalize($trimmedSearch);

        if ($normalized !== null && MobileNumber::isValid($normalized)) {
            return LikePattern::escaped($normalized);
        }

        $digits = preg_replace('/\D+/', '', $trimmedSearch);

        if (is_string($digits) && strlen($digits) >= 4) {
            return LikePattern::escaped($digits);
        }

        return null;
    }

    /**
     * Validate requested User columns against the explicit allow-list and always include 'id' for Eloquent matching.
     *
     * @param  list<string>  $userColumns
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    private function normalizeUserColumns(array $userColumns): array
    {
        $disallowed = array_diff($userColumns, self::OVERVIEW_USER_COLUMNS);

        if ($disallowed !== []) {
            throw new InvalidArgumentException(
                'Disallowed user column(s): '.implode(', ', $disallowed),
            );
        }

        return array_values(array_unique(['id', ...$userColumns]));
    }
}
