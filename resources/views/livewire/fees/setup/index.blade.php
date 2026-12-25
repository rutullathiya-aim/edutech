<div class="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 py-4">
    <div class="space-y-1">
        <flux:heading size="xl">{{ __('Fee setup') }}</flux:heading>
        <flux:subheading>
            {{ __('Configure school fee heads, billing instalments, and annual class-wise fee amounts.') }}
        </flux:subheading>
    </div>

    <div class="page-tabs">
        <flux:navbar scrollable aria-label="{{ __('Fee setup sections') }}">
            @foreach (\App\Enums\FeeSetupTab::cases() as $tabOption)
                <flux:navbar.item
                    wire:key="fee-setup-tab-{{ $tabOption->value }}"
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
