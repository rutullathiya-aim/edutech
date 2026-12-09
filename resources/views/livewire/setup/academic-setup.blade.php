<div class="flex w-full flex-1 flex-col gap-6">
    <x-dashboard.school-header
        :school="$this->school"
        :academic-year="$this->currentAcademicYear"
        :title="__('Academics')"
        :text="__('Manage academic years, classes, sections, subjects, curriculum, and holidays.')"
    />
    <div class="border-b border-zinc-200 dark:border-zinc-700 -mt-4">
        <flux:navbar scrollable aria-label="{{ __('Academic setup sections') }}" class="academic-setup-tabs py-0!">
            @foreach ($this->visibleTabs as $tabOption)
                <flux:navbar.item
                    wire:key="academic-setup-tab-{{ $tabOption->value }}"
                    :icon="$tabOption->icon()"
                    :current="$activeTab === $tabOption->value"
                    :aria-current="$activeTab === $tabOption->value ? 'page' : null"
                    wire:click="setTab('{{ $tabOption->value }}')"
                    wire:loading.attr="disabled"
                    wire:target="setTab"
                    data-test="tab-{{ $tabOption->value }}"
                >
                    {{ $tabOption->label() }}
                </flux:navbar.item>
            @endforeach
        </flux:navbar>
    </div>

    @if ($activeTab === \App\Enums\AcademicSetupTab::AcademicYears->value)
        <livewire:setup.academic-years :key="'academic-tab-academic-years'" />
    @elseif ($activeTab === \App\Enums\AcademicSetupTab::Classes->value)
        <livewire:setup.classes :key="'academic-tab-classes'" />
    @elseif ($activeTab === \App\Enums\AcademicSetupTab::Sections->value)
        <livewire:setup.sections :key="'academic-tab-sections'" />
    @elseif ($activeTab === \App\Enums\AcademicSetupTab::Subjects->value)
        <livewire:setup.subjects :key="'academic-tab-subjects'" />
    @elseif ($activeTab === \App\Enums\AcademicSetupTab::Curriculum->value)
        <livewire:setup.curriculum :key="'academic-tab-curriculum'" />
    @elseif ($activeTab === \App\Enums\AcademicSetupTab::Holidays->value)
        <livewire:setup.holidays :key="'academic-tab-holidays'" />
    @elseif ($activeTab === \App\Enums\AcademicSetupTab::Policies->value)
        <flux:card wire:key="academic-tab-policies" class="p-5">
            <flux:text>{{ __('Dummy academic policies content goes here.') }}</flux:text>
        </flux:card>
    @elseif ($activeTab === \App\Enums\AcademicSetupTab::Settings->value)
        <flux:card wire:key="academic-tab-settings" class="p-5">
            <flux:text>{{ __('Dummy academic settings content goes here.') }}</flux:text>
        </flux:card>
    @endif
</div>
