<?php

namespace App\Livewire;

use App\Enums\SchoolRole;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The school dashboard page: shows the dashboard for the signed-in user's role.
 *
 * Each role's dashboard is its own component in App\Livewire\Dashboards, so this page
 * only picks one and gives it the page frame.
 *
 * @property-read string $roleDashboard
 */
#[Title('Dashboard')]
class Dashboard extends Component
{
    /**
     * Pick the dashboard component for the user's highest-ranked role in this school.
     *
     * Owners and Admins share the admin dashboard, so an Owner who also teaches gets it.
     * A member without a school role gets the general dashboard, which shows whatever
     * their permissions allow.
     */
    #[Computed]
    public function roleDashboard(): string
    {
        $user = auth()->user();

        $highestRole = $user instanceof User
            ? ($user->rolesForSchool(CurrentSchool::idOrFail())[0] ?? null)
            : null;

        return match ($highestRole) {
            SchoolRole::Owner, SchoolRole::Admin => 'dashboards.admin',
            SchoolRole::Accountant => 'dashboards.accountant',
            SchoolRole::Teacher => 'dashboards.teacher',
            SchoolRole::Parent => 'dashboards.guardian',
            SchoolRole::Student => 'dashboards.student',
            null => 'dashboards.general',
        };
    }

    /**
     * Render the dashboard page.
     */
    public function render(): View
    {
        return view('livewire.dashboard');
    }
}
