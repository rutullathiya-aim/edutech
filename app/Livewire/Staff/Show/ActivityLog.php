<?php

namespace App\Livewire\Staff\Show;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class ActivityLog extends Component
{
    #[Locked]
    public string $membershipId = '';

    /**
     * Render the Activity Log placeholder tab.
     */
    public function render(): View
    {
        return view('livewire.staff.show.activity-log');
    }
}
