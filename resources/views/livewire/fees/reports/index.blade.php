<div class="flex flex-col gap-5">
    @php
        $schoolId = $this->school->id;
        $canCollectFees = $this->canCollectFees;
    @endphp

    <x-dashboard.school-header
        :school="$this->school"
        :academic-year="$this->currentAcademicYear"
        :title="__('Fee reports')"
        :text="__('Day book collections, overdue fee defaulters, class-wise and head-wise collection summaries, and Excel exports.')"
    />

    <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
        <div class="page-tabs min-w-0" x-data="edutechDragScroll" data-test="fee-reports-tabs">
            <flux:navbar scrollable aria-label="{{ __('Fee reports') }}">
                @foreach (\App\Enums\FeeReportTab::cases() as $reportTab)
                    <flux:navbar.item
                        wire:key="report-tab-{{ $reportTab->value }}"
                        :icon="$reportTab->icon()"
                        :current="$activeTab === $reportTab->value"
                        :aria-current="$activeTab === $reportTab->value ? 'page' : null"
                        wire:click="setTab({{ \Illuminate\Support\Js::from($reportTab->value) }})"
                        wire:loading.attr="disabled"
                        wire:target="setTab"
                        data-test="tab-{{ $reportTab->value }}"
                    >
                        {{ $reportTab->label() }}
                    </flux:navbar.item>
                @endforeach
            </flux:navbar>
        </div>

        @if ($canCollectFees)
            <flux:button
                variant="primary"
                icon="currency-rupee"
                class="w-full md:w-auto md:shrink-0"
                :href="route('fees.collect', ['school' => $schoolId])"
                wire:navigate
            >
                {{ __('Collect fees') }}
            </flux:button>
        @endif
    </div>

    <div wire:loading.class="opacity-60 transition-opacity" wire:target="setTab">
        @if ($activeTab === \App\Enums\FeeReportTab::DayBook->value)
            <livewire:fees.reports.day-book :key="'fee-reports-tab-panel-day-book'" />
        @elseif ($activeTab === \App\Enums\FeeReportTab::Defaulters->value)
            <livewire:fees.reports.defaulters :key="'fee-reports-tab-panel-defaulters'" />
        @elseif ($activeTab === \App\Enums\FeeReportTab::ClassSummary->value)
            <livewire:fees.reports.class-summary :key="'fee-reports-tab-panel-class-summary'" />
        @elseif ($activeTab === \App\Enums\FeeReportTab::HeadWise->value)
            <livewire:fees.reports.head-wise :key="'fee-reports-tab-panel-head-wise'" />
        @endif
    </div>
</div>
