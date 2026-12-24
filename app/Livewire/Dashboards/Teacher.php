<?php

namespace App\Livewire\Dashboards;

use App\Enums\SchoolRole;
use App\Livewire\Dashboards\Concerns\AuthorizesDashboardRole;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Dashboard for teachers.
 *
 * Not built yet: until it is, its view shows the general dashboard, so teachers keep
 * their "Mark today" card and the setup counts they saw before.
 */
class Teacher extends Component
{
    use AuthorizesDashboardRole;

    /**
     * Allow only a Teacher of the current school, on every request.
     */
    public function boot(): void
    {
        $this->ensureUserHoldsRole(SchoolRole::Teacher);
    }

    /**
     * Render the teacher dashboard view.
     */
    public function render(): View
    {
        return view('livewire.dashboards.teacher');
    }
}
