<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <flux:text class="max-w-3xl text-sm text-zinc-600 dark:text-zinc-400">
            {{ __('Configure percentage or fixed concessions per student and fee head. Deactivating a concession prevents new assignments, while students who already have it assigned continue to receive it.') }}
        </flux:text>

        <flux:button
            variant="primary"
            icon="plus"
            wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Fees\Setup\ConcessionFormModal::OPEN_CREATE_EVENT) }})"
            data-test="add-concession-button"
        >
            {{ __('Add concession') }}
        </flux:button>
    </div>

    <flux:card class="p-6">
        @if ($this->concessionTypes->isEmpty())
            <div class="py-10 text-center">
                <flux:heading>{{ __('No concession rules defined yet') }}</flux:heading>
                <flux:text class="mt-1">
                    {{ __('Add concessions such as RTE Exemption (100%) or Sibling Discount (10%).') }}
                </flux:text>
            </div>
        @else
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Concession') }}</flux:table.column>
                    <flux:table.column>{{ __('Type') }}</flux:table.column>
                    <flux:table.column>{{ __('Value') }}</flux:table.column>
                    <flux:table.column>{{ __('Covered fee heads') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->concessionTypes as $concession)
                        <flux:table.row :key="'conc-'.$concession->id" data-test="concession-row-{{ $concession->id }}">
                            <flux:table.cell variant="strong">{{ $concession->name }}</flux:table.cell>
                            <flux:table.cell>{{ $concession->kind->label() }}</flux:table.cell>
                            <flux:table.cell>{{ $concession->formattedValue() }}</flux:table.cell>
                            <flux:table.cell>
                                <div class="flex flex-wrap gap-1">
                                    @foreach ($concession->fee_head_ids as $headId)
                                        <flux:badge size="sm" color="zinc" wire:key="conc-{{ $concession->id }}-head-{{ $headId }}">
                                            {{ $this->feeHeadNames->get($headId, __('Unknown')) }}
                                        </flux:badge>
                                    @endforeach
                                </div>
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($concession->is_active)
                                    <flux:badge color="green" size="sm"><span aria-hidden="true">&#9679;</span> {{ __('Active') }}</flux:badge>
                                @else
                                    <flux:badge color="zinc" size="sm"><span aria-hidden="true">&#9679;</span> {{ __('Inactive') }}</flux:badge>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:dropdown position="bottom" align="end">
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        icon="ellipsis-vertical"
                                        :aria-label="__('Actions for concession :name', ['name' => $concession->name])"
                                        data-test="concession-actions-{{ $concession->id }}"
                                    />

                                    <flux:menu>
                                        <flux:menu.item
                                            icon="pencil-square"
                                            wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Fees\Setup\ConcessionFormModal::OPEN_EDIT_EVENT) }}, { concessionTypeId: {{ \Illuminate\Support\Js::from($concession->id) }} })"
                                            data-test="edit-concession-{{ $concession->id }}"
                                        >
                                            {{ __('Edit') }}
                                        </flux:menu.item>

                                        <flux:menu.item
                                            :icon="$concession->is_active ? 'pause-circle' : 'play-circle'"
                                            wire:click="setConcessionActive({{ \Illuminate\Support\Js::from($concession->id) }}, {{ $concession->is_active ? 'false' : 'true' }})"
                                            data-test="toggle-concession-{{ $concession->id }}"
                                        >
                                            {{ $concession->is_active ? __('Deactivate') : __('Activate') }}
                                        </flux:menu.item>
                                    </flux:menu>
                                </flux:dropdown>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </flux:card>

    <livewire:fees.setup.concession-form-modal :key="'concession-form-modal'" />
</div>
