<?php

namespace App\Livewire\Staff\Show;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class RoleAccess extends Component
{
    #[Locked]
    public string $membershipId = '';

    /**
     * Render the Role & Access placeholder tab.
     */
    public function render(): View
    {
        return view('livewire.staff.show.role-access');
    }
}
