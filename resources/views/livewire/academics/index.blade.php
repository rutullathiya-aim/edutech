<div class="flex w-full flex-1 flex-col gap-6">
    <x-dashboard.school-header
        :school="$this->school"
        :academic-year="$this->currentAcademicYear"
        :title="__('Academics')"
        :text="__('Manage academic years, classes, sections, subjects, curriculum, and holidays.')"
    />
    <div class="border-b border-zinc-200 dark:border-zinc-700 -mt-4">
        <flux:navbar scrollable aria-label="{{ __('Academics sections') }}" class="academics-tabs py-0!">
            @foreach ($this->visibleTabs as $tabOption)
                <flux:navbar.item
                    wire:key="academics-tab-{{ $tabOption->value }}"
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

    @if ($activeTab === \App\Enums\AcademicsTab::AcademicYears->value)
        <livewire:academics.academic-years :key="'academics-tab-panel-academic-years'" />
    @elseif ($activeTab === \App\Enums\AcademicsTab::Classes->value)
        <livewire:academics.classes :key="'academics-tab-panel-classes'" />
    @elseif ($activeTab === \App\Enums\AcademicsTab::Sections->value)
        <livewire:academics.sections :key="'academics-tab-panel-sections'" />
    @elseif ($activeTab === \App\Enums\AcademicsTab::Subjects->value)
        <livewire:academics.subjects :key="'academics-tab-panel-subjects'" />
    @elseif ($activeTab === \App\Enums\AcademicsTab::Curriculum->value)
        <livewire:academics.curriculum :key="'academics-tab-panel-curriculum'" />
    @elseif ($activeTab === \App\Enums\AcademicsTab::Holidays->value)
        <livewire:academics.holidays :key="'academics-tab-panel-holidays'" />
    @endif
</div>
