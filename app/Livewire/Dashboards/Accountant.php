<?php

namespace App\Livewire\Dashboards;

use App\Enums\SchoolRole;
use App\Livewire\Dashboards\Concerns\AuthorizesDashboardRole;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Dashboard for accountants.
 *
 * Not built yet: until it is, its view shows the general dashboard, so accountants keep
 * the fee tiles and setup counts they saw before.
 */
class Accountant extends Component
{
    use AuthorizesDashboardRole;

    /**
     * Allow only an Accountant of the current school, on every request.
     */
    public function boot(): void
    {
        $this->ensureUserHoldsRole(SchoolRole::Accountant);
    }

    /**
     * Render the accountant dashboard view.
     */
    public function render(): View
    {
        return view('livewire.dashboards.accountant');
    }
}
