<?php

namespace App\Livewire\Staff\Show;

use App\Enums\SchoolRole;
use App\Models\Membership;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Overview tab displaying personal, employment, contact, and access summaries for a staff member.
 *
 * @property-read School $school
 * @property-read Membership $membership
 * @property-read SchoolRole|null $staffRole
 * @property-read list<string> $permissionModules
 */
class Overview extends Component
{
    #[Locked]
    public string $membershipId = '';

    private ?Membership $resolvedMembership = null;

    /**
     * Re-authorize staff viewing access on every Livewire request.
     */
    public function boot(): void
    {
        if ($schoolId = CurrentSchool::id()) {
            setPermissionsTeamId($schoolId);
        }

        if ($this->membershipId !== '') {
            $this->authorize('view', $this->membership);
        }
    }

    /**
     * Mount the overview tab, reusing the parent component's loaded Membership to avoid duplicate queries.
     */
    public function mount(Membership $membership): void
    {
        if ($membership->school_id !== $this->school->id) {
            abort(404);
        }

        $this->membershipId = $membership->id;
        $this->resolvedMembership = $membership;
        unset($this->membership);

        $this->authorize('view', $this->membership);
    }

    /**
     * Resolve the active tenant school.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Load the staff membership and full user profile for the overview tab.
     */
    #[Computed]
    public function membership(): Membership
    {
        if ($this->resolvedMembership instanceof Membership && $this->resolvedMembership->id === $this->membershipId) {
            return $this->resolvedMembership;
        }

        $membership = Membership::query()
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
            ->where('school_id', $this->school->id)
            ->whereKey($this->membershipId)
            ->with([
                'user:id,name,email,mobile,avatar_path,gender,date_of_birth,blood_group,address_line,city,state,pincode,last_login_at',
                'user.roles',
            ])
            ->firstOrFail();

        $membership->user->unsetRelation('permissions');

        return $this->resolvedMembership = $membership;
    }

    /**
     * Resolve the staff member's highest-ranking role in the current school.
     */
    #[Computed]
    public function staffRole(): ?SchoolRole
    {
        return $this->membership->staffRole();
    }

    /**
     * Resolve human-readable access modules granted to the viewed staff member in this school.
     *
     * @return list<string>
     */
    #[Computed]
    public function permissionModules(): array
    {
        $schoolId = $this->school->id;
        $user = $this->membership->user;

        $previousTeamId = getPermissionsTeamId();
        setPermissionsTeamId($schoolId);

        try {
            $user->unsetRelation('permissions');
            $permissionNames = $user->getAllPermissions()->pluck('name')->all();
        } finally {
            setPermissionsTeamId($previousTeamId);
            $user->unsetRelation('permissions');
        }

        if ($permissionNames === []) {
            return [];
        }

        $moduleMap = [
            'students' => __('Students'),
            'academics' => __('Academics'),
            'academic_years' => __('Academics'),
            'classes' => __('Academics'),
            'sections' => __('Academics'),
            'subjects' => __('Academics'),
            'attendance' => __('Attendance'),
            'fees' => __('Fees'),
            'staff' => __('Staff'),
        ];

        $modules = [];

        foreach ($permissionNames as $name) {
            if (! is_string($name)) {
                continue;
            }

            $prefix = Str::before($name, '.');
            $label = $moduleMap[$prefix] ?? null;

            if ($label !== null && ! in_array($label, $modules, true)) {
                $modules[] = $label;
            }
        }

        return $modules;
    }

    /**
     * Render the overview cards.
     */
    public function render(): View
    {
        return view('livewire.staff.show.overview');
    }
}
