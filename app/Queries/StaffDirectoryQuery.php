<?php

namespace App\Queries;

use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Support\IndianDate;
use App\Support\LikePattern;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Database-level directory query and aggregate stats for a school's staff & open invitations.
 *
 * @phpstan-type StaffRow array{
 *     key: string,
 *     row_test: string,
 *     name: string,
 *     email: string|null,
 *     mobile: string|null,
 *     role: SchoolRole|null,
 *     joined_label: string,
 *     membership: Membership|null,
 *     invitation: Invitation|null,
 *     is_current_user: bool,
 * }
 */
final readonly class StaffDirectoryQuery
{
    /**
     * Paginate filtered memberships and open invitations at the SQL level, hydrating only current-page rows.
     *
     * @param  (callable(int): void)|null  $onPageClamped
     * @return LengthAwarePaginator<int, StaffRow>
     */
    public function paginate(
        string $schoolId,
        string $search,
        ?SchoolRole $roleFilter,
        ?MembershipStatus $statusFilter,
        bool $pendingOnly,
        int $page,
        int $perPage,
        ?callable $onPageClamped = null,
    ): LengthAwarePaginator {
        $likePattern = LikePattern::escaped(mb_strtolower(trim($search)));

        $includeMemberships = ! $pendingOnly;
        $includeInvitations = ! $statusFilter instanceof MembershipStatus;

        $baseQuery = match (true) {
            $includeMemberships && $includeInvitations => $this->membershipIndexQuery($schoolId, $likePattern, $roleFilter, $statusFilter)
                ->unionAll($this->invitationIndexQuery($schoolId, $likePattern, $roleFilter)),
            $includeMemberships => $this->membershipIndexQuery($schoolId, $likePattern, $roleFilter, $statusFilter),
            default => $this->invitationIndexQuery($schoolId, $likePattern, $roleFilter),
        };

        $total = DB::query()->fromSub($baseQuery, 'staff_entries')->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $currentPage = max(1, min($page, $lastPage));

        if ($currentPage !== $page && $onPageClamped !== null) {
            $onPageClamped($currentPage);
        }

        if ($total === 0) {
            return new LengthAwarePaginator(
                [],
                0,
                $perPage,
                $currentPage,
                ['path' => LengthAwarePaginator::resolveCurrentPath()],
            );
        }

        /** @var Collection<int, object{row_type: string, record_id: string}> $entries */
        $entries = DB::query()
            ->fromSub($baseQuery, 'staff_entries')
            ->orderBy('source_group')
            ->orderBy('sort_asc')
            ->orderBy('id_asc')
            ->orderByDesc('sort_desc')
            ->orderByDesc('id_desc')
            ->forPage($currentPage, $perPage)
            ->get(['row_type', 'record_id']);

        $membershipIds = $entries
            ->where('row_type', 'membership')
            ->pluck('record_id')
            ->values()
            ->all();

        $invitationIds = $entries
            ->where('row_type', 'invitation')
            ->pluck('record_id')
            ->values()
            ->all();

        /** @var Collection<string, Membership> $membershipsById */
        $membershipsById = $membershipIds === []
            ? collect()
            : Membership::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->select([
                    'id',
                    'school_id',
                    'user_id',
                    'staff_code',
                    'status',
                    'joined_at',
                    'disabled_at',
                    'updated_at',
                ])
                ->where('school_id', $schoolId)
                ->whereIn('id', $membershipIds)
                ->with(['user:id,name,email,mobile,avatar_path', 'user.roles'])
                ->get()
                ->keyBy('id');

        /** @var Collection<string, Invitation> $invitationsById */
        $invitationsById = $invitationIds === []
            ? collect()
            : Invitation::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->select([
                    'id',
                    'school_id',
                    'name',
                    'email',
                    'mobile',
                    'role',
                    'expires_at',
                    'accepted_at',
                    'revoked_at',
                ])
                ->where('school_id', $schoolId)
                ->whereIn('id', $invitationIds)
                ->get()
                ->keyBy('id');

        $rows = [];
        $currentAuthId = auth()->id();

        foreach ($entries as $entry) {
            if ($entry->row_type === 'membership') {
                $membership = $membershipsById->get($entry->record_id);
                if (! $membership instanceof Membership) {
                    continue;
                }

                $email = $membership->user->email;
                $mobile = $membership->user->mobile;

                $rows[] = [
                    'key' => 'membership-'.$membership->id,
                    'row_test' => 'staff-row-'.$membership->id,
                    'name' => $membership->user->name,
                    'email' => $email !== null && trim($email) !== '' ? trim($email) : null,
                    'mobile' => $mobile !== null && trim($mobile) !== '' ? trim($mobile) : null,
                    'role' => $membership->staffRole(),
                    'joined_label' => $membership->joined_at->timezone(IndianDate::TIMEZONE)->format('d M Y'),
                    'membership' => $membership,
                    'invitation' => null,
                    'is_current_user' => $currentAuthId === $membership->user_id,
                ];
            } else {
                $invitation = $invitationsById->get($entry->record_id);
                if (! $invitation instanceof Invitation) {
                    continue;
                }

                $email = $invitation->email;
                $mobile = $invitation->mobile;

                $rows[] = [
                    'key' => 'invitation-'.$invitation->id,
                    'row_test' => 'invitation-row-'.$invitation->id,
                    'name' => $invitation->name,
                    'email' => $email !== null && trim($email) !== '' ? trim($email) : null,
                    'mobile' => $mobile !== null && trim($mobile) !== '' ? trim($mobile) : null,
                    'role' => $invitation->role,
                    'joined_label' => '—',
                    'membership' => null,
                    'invitation' => $invitation,
                    'is_current_user' => false,
                ];
            }
        }

        return new LengthAwarePaginator(
            $rows,
            $total,
            $perPage,
            $currentPage,
            ['path' => LengthAwarePaginator::resolveCurrentPath()],
        );
    }

    /**
     * Compute staff summary metrics using SQL aggregate queries without hydrating User or Role models.
     *
     * @return array{total_count: int, active_count: int, disabled_count: int, pending_invitations: int}
     */
    public function stats(string $schoolId): array
    {
        /** @var object{total_count: mixed, active_count: mixed, disabled_count: mixed}|null $membershipStats */
        $membershipStats = Membership::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->withSchoolRole(SchoolRole::staffCases(), $schoolId)
            ->toBase()
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as active_count', [MembershipStatus::Active->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as disabled_count', [MembershipStatus::Disabled->value])
            ->first();

        $pendingInvitations = Invitation::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->pending()
            ->count();

        return [
            'total_count' => (int) ($membershipStats->total_count ?? 0),
            'active_count' => (int) ($membershipStats->active_count ?? 0),
            'disabled_count' => (int) ($membershipStats->disabled_count ?? 0),
            'pending_invitations' => $pendingInvitations,
        ];
    }

    /**
     * Build the lightweight index query for school staff memberships.
     */
    private function membershipIndexQuery(
        string $schoolId,
        ?string $likePattern,
        ?SchoolRole $roleFilter,
        ?MembershipStatus $statusFilter,
    ): QueryBuilder {
        $roles = $roleFilter instanceof SchoolRole ? [$roleFilter] : SchoolRole::staffCases();
        $roleNames = array_map(static fn (SchoolRole $role): string => $role->value, $roles);

        $query = DB::table('memberships')
            ->where('memberships.school_id', $schoolId)
            ->whereExists(function (QueryBuilder $subQuery) use ($roleNames, $schoolId): void {
                $subQuery->selectRaw('1')
                    ->from('model_has_roles')
                    ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                    ->whereColumn('model_has_roles.model_id', 'memberships.user_id')
                    ->where('model_has_roles.model_type', User::class)
                    ->where('model_has_roles.school_id', $schoolId)
                    ->whereIn('roles.name', $roleNames);
            })
            ->selectRaw('0 as source_group')
            ->selectRaw("'membership' as row_type")
            ->selectRaw('memberships.id as record_id')
            ->selectRaw('memberships.joined_at as sort_asc')
            ->selectRaw('NULL as sort_desc')
            ->selectRaw('memberships.id as id_asc')
            ->selectRaw("'' as id_desc");

        if ($statusFilter instanceof MembershipStatus) {
            $query->where('memberships.status', $statusFilter->value);
        }

        if ($likePattern !== null) {
            $query->join('users', 'users.id', '=', 'memberships.user_id')
                ->where(function (QueryBuilder $subQuery) use ($likePattern): void {
                    $subQuery->whereRaw("LOWER(users.name) LIKE ? ESCAPE '!'", [$likePattern])
                        ->orWhereRaw("LOWER(COALESCE(memberships.staff_code, '')) LIKE ? ESCAPE '!'", [$likePattern])
                        ->orWhereRaw("LOWER(COALESCE(users.email, '')) LIKE ? ESCAPE '!'", [$likePattern])
                        ->orWhereRaw("LOWER(COALESCE(users.mobile, '')) LIKE ? ESCAPE '!'", [$likePattern]);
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
        ?SchoolRole $roleFilter,
    ): QueryBuilder {
        $query = DB::table('invitations')
            ->where('school_id', $schoolId)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->selectRaw('1 as source_group')
            ->selectRaw("'invitation' as row_type")
            ->selectRaw('invitations.id as record_id')
            ->selectRaw('NULL as sort_asc')
            ->selectRaw('invitations.created_at as sort_desc')
            ->selectRaw("'' as id_asc")
            ->selectRaw('invitations.id as id_desc');

        if ($roleFilter instanceof SchoolRole) {
            $query->where('role', $roleFilter->value);
        }

        if ($likePattern !== null) {
            $query->where(function (QueryBuilder $subQuery) use ($likePattern): void {
                $subQuery->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$likePattern])
                    ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE ? ESCAPE '!'", [$likePattern])
                    ->orWhereRaw("LOWER(COALESCE(mobile, '')) LIKE ? ESCAPE '!'", [$likePattern]);
            });
        }

        return $query;
    }
}
