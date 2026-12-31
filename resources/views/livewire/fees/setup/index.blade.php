<div class="flex flex-col gap-5">
    <x-dashboard.school-header
        :school="$this->school"
        :academic-year="$this->currentAcademicYear"
        :title="__('Fee setup')"
        :text="__('Configure school fee heads, billing instalments, and annual class-wise fee amounts.')"
    />

    <div class="page-tabs" x-data="edutechDragScroll">
        <flux:navbar scrollable aria-label="{{ __('Fee setup sections') }}">
            @foreach (\App\Enums\FeeSetupTab::cases() as $tabOption)
                <flux:navbar.item
                    wire:key="fee-setup-tab-{{ $tabOption->value }}"
                    :icon="$tabOption->icon()"
                    :current="$activeTab === $tabOption->value"
                    :aria-current="$activeTab === $tabOption->value ? 'page' : null"
                    wire:click="setTab({{ \Illuminate\Support\Js::from($tabOption->value) }})"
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
        @if ($activeTab === \App\Enums\FeeSetupTab::Structure->value)
            <livewire:fees.setup.structure :key="'fee-setup-tab-panel-structure'" />
        @elseif ($activeTab === \App\Enums\FeeSetupTab::Heads->value)
            <livewire:fees.setup.heads :key="'fee-setup-tab-panel-heads'" />
        @elseif ($activeTab === \App\Enums\FeeSetupTab::Installments->value)
            <livewire:fees.setup.installments :key="'fee-setup-tab-panel-installments'" />
        @elseif ($activeTab === \App\Enums\FeeSetupTab::Concessions->value)
            <livewire:fees.setup.concessions :key="'fee-setup-tab-panel-concessions'" />
        @elseif ($activeTab === \App\Enums\FeeSetupTab::Receipts->value)
            <livewire:fees.setup.receipts :key="'fee-setup-tab-panel-receipts'" />
        @endif
    </div>
</div>
