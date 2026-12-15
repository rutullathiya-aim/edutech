<?php

namespace App\Livewire\Dashboards;

use App\Enums\SchoolRole;
use App\Livewire\Dashboards\Concerns\AuthorizesDashboardRole;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Dashboard for parents and guardians (the Parent role).
 *
 * Named Guardian because PHP does not allow a class called Parent. Not built yet: until
 * it is, its view shows the general dashboard, so parents keep the welcome card they saw before.
 */
class Guardian extends Component
{
    use AuthorizesDashboardRole;

    /**
     * Allow only a Parent of the current school, on every request.
     */
    public function boot(): void
    {
        $this->ensureUserHoldsRole(SchoolRole::Parent);
    }

    /**
     * Render the parent dashboard view.
     */
    public function render(): View
    {
        return view('livewire.dashboards.guardian');
    }
}
