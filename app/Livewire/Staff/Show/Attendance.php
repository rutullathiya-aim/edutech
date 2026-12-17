<?php

namespace App\Livewire\Staff\Show;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Attendance extends Component
{
    #[Locked]
    public string $membershipId = '';

    /**
     * Render the Attendance placeholder tab.
     */
    public function render(): View
    {
        return view('livewire.staff.show.attendance');
    }
}
