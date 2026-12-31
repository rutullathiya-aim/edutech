<div class="flex flex-col gap-5">
    <flux:heading class="text-xl">{{ __('Fee heads') }}</flux:heading>

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
            <div class="w-full md:w-auto md:ml-auto">
                <flux:button
                    variant="primary"
                    icon="plus"
                    class="w-full md:w-auto"
                    wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Fees\Setup\FeeHeadFormModal::OPEN_CREATE_EVENT) }})"
                    data-test="add-fee-head-button"
                >
                    {{ __('Add fee head') }}
                </flux:button>
            </div>
        </div>

        @if ($this->feeHeads->isEmpty())
            <div class="mt-5 py-10 text-center">
                <flux:heading>{{ __('No fee heads configured yet') }}</flux:heading>
                <flux:text class="mt-1">
                    {{ __('Create fee categories such as Tuition Fee, Admission Fee, and Transport Fee.') }}
                </flux:text>
            </div>
        @else
            <flux:table class="mt-5">
                <flux:table.columns>
                    <flux:table.column>{{ __('Order') }}</flux:table.column>
                    <flux:table.column>{{ __('Fee head') }}</flux:table.column>
                    <flux:table.column>{{ __('Code') }}</flux:table.column>
                    <flux:table.column>{{ __('Kind') }}</flux:table.column>
                    <flux:table.column>{{ __('Applies to') }}</flux:table.column>
                    <flux:table.column>{{ __('Optional') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->feeHeads as $head)
                        @php($isUnused = ($head->structure_lines_count + $head->fee_charges_count + $head->optional_assignments_count) === 0)
                        <flux:table.row :key="'head-'.$head->id" data-test="fee-head-row-{{ $head->id }}">
                            <flux:table.cell>{{ $head->sort_order }}</flux:table.cell>
                            <flux:table.cell variant="strong">{{ $head->name }}</flux:table.cell>
                            <flux:table.cell class="font-mono text-xs">{{ $head->code }}</flux:table.cell>
                            <flux:table.cell>
                                {{ $head->category->label() }}
                                @if ($head->is_refundable)
                                    <flux:badge color="sky" size="sm" class="ms-1 gap-1"><span aria-hidden="true">&#9679;</span> {{ __('Refundable') }}</flux:badge>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                <flux:badge :color="$head->applies_to === \App\Enums\FeeHeadAppliesTo::NewAdmissions ? 'amber' : 'zinc'" size="sm" class="flex gap-1">
                                    <span aria-hidden="true">&#9679;</span> {{ $head->applies_to->label() }}
                                </flux:badge>
                            </flux:table.cell>
                            <flux:table.cell>{{ $head->is_optional ? __('Optional') : __('Mandatory') }}</flux:table.cell>
                            <flux:table.cell>
                                @if ($head->is_active)
                                    <flux:badge color="green" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ __('Active') }}</flux:badge>
                                @else
                                    <flux:badge color="zinc" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ __('Inactive') }}</flux:badge>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:dropdown position="bottom" align="end">
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        icon="ellipsis-vertical"
                                        :aria-label="__('Actions for fee head :name', ['name' => $head->name])"
                                        data-test="fee-head-actions-{{ $head->id }}"
                                    />

                                    <flux:menu>
                                        <flux:menu.item
                                            icon="pencil-square"
                                            wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Fees\Setup\FeeHeadFormModal::OPEN_EDIT_EVENT) }}, { headId: {{ \Illuminate\Support\Js::from($head->id) }} })"
                                            data-test="edit-fee-head-{{ $head->id }}"
                                        >
                                            {{ __('Edit') }}
                                        </flux:menu.item>

                                        <flux:menu.item
                                            :icon="$head->is_active ? 'pause-circle' : 'play-circle'"
                                            wire:click="setHeadActive({{ \Illuminate\Support\Js::from($head->id) }}, {{ $head->is_active ? 'false' : 'true' }})"
                                            data-test="toggle-fee-head-{{ $head->id }}"
                                        >
                                            {{ $head->is_active ? __('Deactivate') : __('Activate') }}
                                        </flux:menu.item>

                                        @if ($isUnused)
                                            <flux:menu.separator />

                                            <flux:menu.item
                                                variant="danger"
                                                icon="trash"
                                                wire:click="confirmDelete({{ \Illuminate\Support\Js::from($head->id) }})"
                                                data-test="delete-fee-head-{{ $head->id }}"
                                            >
                                                {{ __('Delete') }}
                                            </flux:menu.item>
                                        @endif
                                    </flux:menu>
                                </flux:dropdown>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </flux:card>

    <livewire:fees.setup.fee-head-form-modal :key="'fee-head-form-modal'" />

    <flux:modal name="delete-fee-head-modal" wire:model="showDeleteModal" class="w-full max-w-md">
        @if ($showDeleteModal)
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Delete :name?', ['name' => $deletingLabel ?? __('fee head')]) }}</flux:heading>
                    <flux:text class="mt-2">{{ __('This fee head is not used anywhere yet. Deleting it cannot be undone.') }}</flux:text>
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="delete">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="danger" type="button" wire:click="delete" :loading="true" data-test="confirm-delete-fee-head-button">
                        {{ __('Delete fee head') }}
                    </flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>
