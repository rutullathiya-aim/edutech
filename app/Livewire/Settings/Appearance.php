<?php

namespace App\Livewire\Settings;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('Appearance settings')]
class Appearance extends Component
{
    /**
     * Render the appearance settings view.
     */
    public function render(): View
    {
        return view('livewire.settings.appearance');
    }
}
