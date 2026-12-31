<?php

namespace App\Livewire\Dashboards;

use App\Enums\SchoolRole;
use App\Livewire\Dashboards\Concerns\AuthorizesDashboardRole;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Dashboard for students.
 *
 * Not built yet: until it is, its view shows the general dashboard, so students keep
 * the welcome card they saw before.
 */
class Student extends Component
{
    use AuthorizesDashboardRole;

    /**
     * Allow only a Student of the current school, on every request.
     */
    public function boot(): void
    {
        $this->ensureUserHoldsRole(SchoolRole::Student);
    }

    /**
     * Render the student dashboard view.
     */
    public function render(): View
    {
        return view('livewire.dashboards.student');
    }
}
