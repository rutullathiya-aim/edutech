<?php

namespace App\Livewire\Staff\Show;

use App\Actions\Staff\DisableMembership;
use App\Actions\Staff\EnableMembership;
use App\Enums\SchoolRole;
use App\Enums\StaffTab;
use App\Livewire\Staff\Concerns\InteractsWithStaffModal;
use App\Models\Membership;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Tabbed shell and summary header for viewing and managing an individual staff membership.
 *
 * @property-read School $school
 * @property-read Membership $membership
 * @property-read SchoolRole|null $staffRole
 * @property-read bool $canCreate
 * @property-read bool $canManage
 * @property-read list<SchoolRole> $assignableRoles
 * @property-read list<StaffTab> $tabs
 */
#[Title('Staff details')]
class Index extends Component
{
    use InteractsWithStaffModal;

    #[Locked]
    public string $membershipId = '';

    #[Locked]
    #[Url(as: 'tab', keep: true, history: false)]
    public string $activeTab = StaffTab::Overview->value;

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
     * Mount the component for the requested staff membership.
     */
    public function mount(Membership $membership): void
    {
        if ($membership->school_id !== $this->school->id) {
            abort(404);
        }

        $this->membershipId = $membership->id;
        unset($this->membership);

        $this->authorize('view', $this->membership);

        $this->activeTab = StaffTab::resolve(request()->query('tab', $this->activeTab))->value;
    }

    /**
     * Switch the active detail tab.
     */
    public function setTab(mixed $tab): void
    {
        $this->activeTab = StaffTab::resolve($tab)->value;
    }

    /**
     * Disable this active staff membership from the detail header menu.
     */
    public function disableMember(DisableMembership $disableMembership): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $disableMembership->handle($actor, $this->membership);
        } catch (ModelNotFoundException) {
            Flux::toast(variant: 'danger', text: __('This staff member is no longer available.'));

            return;
        } catch (ValidationException $exception) {
            $message = $exception->validator->errors()->first() ?: __('Unable to disable this staff member.');
            Flux::toast(variant: 'danger', text: $message);

            return;
        }

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Staff member disabled.'));
    }

    /**
     * Re-enable this disabled staff membership from the detail header menu.
     */
    public function enableMember(EnableMembership $enableMembership): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $enableMembership->handle($actor, $this->membership);
        } catch (ModelNotFoundException) {
            Flux::toast(variant: 'danger', text: __('This staff member is no longer available.'));

            return;
        } catch (ValidationException $exception) {
            $message = $exception->validator->errors()->first() ?: __('Unable to re-enable this staff member.');
            Flux::toast(variant: 'danger', text: $message);

            return;
        }

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Staff member re-enabled.'));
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
     * Load the staff membership and summary user attributes for the current school.
     */
    #[Computed]
    public function membership(): Membership
    {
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

        return $membership;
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
     * Staff creation happens on the directory page, not on an individual member's detail view.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return false;
    }

    /**
     * Determine whether the authenticated user may edit or toggle this staff membership.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('update', $this->membership) ?? false;
    }

    /**
     * Return the roles the current actor may assign in the edit modal.
     *
     * @return list<SchoolRole>
     */
    #[Computed]
    public function assignableRoles(): array
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            return [];
        }

        $actorRole = $actor->staffRoleForSchool($this->school->id);

        return $actorRole !== null ? SchoolRole::assignableBy($actorRole) : [];
    }

    /**
     * Get the ordered tabs for the staff detail view.
     *
     * @return list<StaffTab>
     */
    #[Computed]
    public function tabs(): array
    {
        return StaffTab::cases();
    }

    /**
     * Render the staff details shell view.
     */
    public function render(): View
    {
        return view('livewire.staff.show.index');
    }

    /**
     * Clear computed caches after updating or toggling the staff membership.
     */
    protected function clearComputedCaches(): void
    {
        unset(
            $this->membership,
            $this->staffRole,
            $this->canManage,
            $this->assignableRoles,
        );

        DB::connection()->getQueryLog();
    }
}
