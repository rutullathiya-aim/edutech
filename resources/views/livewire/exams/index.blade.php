<div class="flex flex-col gap-5">
    <x-dashboard.school-header
        :school="$this->school"
        :academic-year="$this->currentAcademicYear"
        :title="__('Exams')"
        :text="__('Set up exams and papers, enter marks, and see results.')"
    />
    <div class="page-tabs" x-data="edutechDragScroll">
        <flux:navbar scrollable aria-label="{{ __('Exams sections') }}">
            @foreach ($this->visibleTabs as $tabOption)
                <flux:navbar.item
                    wire:key="exams-tab-{{ $tabOption->value }}"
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

    <div wire:loading.class="opacity-60 transition-opacity" wire:target="setTab">
        @if ($activeTab === \App\Enums\ExamsTab::Exams->value)
            <livewire:exams.exams-list :key="'exams-tab-panel-exams'" />
        @elseif ($activeTab === \App\Enums\ExamsTab::MarksEntry->value)
            <livewire:exams.marks-entry :key="'exams-tab-panel-marks-entry'" />
        @elseif ($activeTab === \App\Enums\ExamsTab::GradeScales->value)
            <livewire:exams.grade-scales :key="'exams-tab-panel-grade-scales'" />
        @endif
    </div>
</div>
