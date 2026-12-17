<?php

namespace App\Livewire\Staff\Show;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class AssignedClasses extends Component
{
    #[Locked]
    public string $membershipId = '';

    /**
     * Render the Assigned Classes placeholder tab.
     */
    public function render(): View
    {
        return view('livewire.staff.show.assigned-classes');
    }
}
