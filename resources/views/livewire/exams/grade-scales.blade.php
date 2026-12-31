<div class="flex flex-col gap-5">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <flux:heading class="text-xl!">{{ __('Grade scales') }}</flux:heading>
            <flux:text class="mt-1 max-w-2xl">
                {{ __('A grade scale turns a percentage into a grade. Each class in an exam uses one scale, and new exam classes start with the default scale.') }}
            </flux:text>
        </div>

        @if ($this->canCreate && $this->scales->isNotEmpty())
            <flux:button
                variant="primary"
                icon="plus"
                wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Exams\GradeScaleFormModal::OPEN_CREATE_EVENT) }})"
                class="w-full sm:w-auto"
                data-test="add-grade-scale-button"
            >
                {{ __('Add scale') }}
            </flux:button>
        @endif
    </div>

    @if ($this->scales->isEmpty())
        <flux:card class="flex flex-col items-center gap-4 py-10 text-center" data-test="grade-scales-empty">
            <flux:icon.chart-bar class="size-10 text-zinc-400" />
            <div>
                <flux:heading size="lg">{{ __('No grade scales yet') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Start with the CBSE scale (A1 to E), or make your own.') }}</flux:text>
            </div>

            @if ($this->canCreate)
                <div class="flex flex-col gap-2 sm:flex-row">
                    <flux:button
                        variant="primary"
                        icon="sparkles"
                        wire:click="addStandardScale"
                        wire:loading.attr="disabled"
                        wire:target="addStandardScale"
                        data-test="add-standard-grade-scale-button"
                    >
                        {{ __('Add the CBSE scale') }}
                    </flux:button>
                    <flux:button
                        icon="plus"
                        wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Exams\GradeScaleFormModal::OPEN_CREATE_EVENT) }})"
                        data-test="create-grade-scale-button"
                    >
                        {{ __('Make my own scale') }}
                    </flux:button>
                </div>
            @endif
        </flux:card>
    @else
        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($this->scales as $scale)
                <flux:card wire:key="grade-scale-{{ $scale->id }}" class="flex flex-col gap-4" data-test="grade-scale-card-{{ $scale->id }}">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <flux:heading size="lg" class="truncate">{{ $scale->name }}</flux:heading>
                                @if ($scale->is_default)
                                    <flux:badge color="green" size="sm" data-test="grade-scale-default-badge">{{ __('Default') }}</flux:badge>
                                @endif
                            </div>
                            <flux:text class="mt-1 text-sm">
                                @if ($scale->exams_count > 0)
                                    {{ trans_choice('Used by :count exam|Used by :count exams', $scale->exams_count, ['count' => $scale->exams_count]) }}
                                @else
                                    {{ __('Not used by any exam yet') }}
                                @endif
                            </flux:text>
                        </div>

                        @if ($this->canManage)
                            @php($canDeleteScale = ! $scale->is_default && $scale->exams_count === 0)
                            <flux:dropdown position="bottom" align="end">
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    icon="ellipsis-vertical"
                                    :aria-label="__('Actions for grade scale :name', ['name' => $scale->name])"
                                    data-test="grade-scale-actions-{{ $scale->id }}"
                                />

                                <flux:menu>
                                    <flux:menu.item
                                        icon="pencil-square"
                                        wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Exams\GradeScaleFormModal::OPEN_EDIT_EVENT) }}, { scaleId: {{ \Illuminate\Support\Js::from($scale->id) }} })"
                                        data-test="edit-grade-scale-{{ $scale->id }}"
                                    >
                                        {{ __('Edit') }}
                                    </flux:menu.item>

                                    @unless ($scale->is_default)
                                        <flux:menu.item
                                            icon="star"
                                            wire:click="makeDefault({{ \Illuminate\Support\Js::from($scale->id) }})"
                                            data-test="make-default-grade-scale-{{ $scale->id }}"
                                        >
                                            {{ __('Make default') }}
                                        </flux:menu.item>
                                    @endunless

                                    @if ($canDeleteScale)
                                        <flux:menu.separator />
                                        <flux:menu.item
                                            variant="danger"
                                            icon="trash"
                                            wire:click="confirmDelete({{ \Illuminate\Support\Js::from($scale->id) }})"
                                            data-test="delete-grade-scale-{{ $scale->id }}"
                                        >
                                            {{ __('Delete') }}
                                        </flux:menu.item>
                                    @endif
                                </flux:menu>
                            </flux:dropdown>
                        @endif
                    </div>

                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Grade') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Percentage') }}</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($scale->bands as $band)
                                @php($higherBand = $loop->first ? null : $scale->bands[$loop->index - 1])
                                <flux:table.row :key="$band->id" data-test="grade-scale-band-row-{{ $band->id }}">
                                    <flux:table.cell variant="strong">{{ $band->grade }}</flux:table.cell>
                                    <flux:table.cell align="end" class="tabular-nums">
                                        @if ($higherBand === null)
                                            {{ __(':min% and above', ['min' => \App\Support\CompactDecimal::format($band->min_percent)]) }}
                                        @else
                                            {{ __(':min% to below :max%', ['min' => \App\Support\CompactDecimal::format($band->min_percent), 'max' => \App\Support\CompactDecimal::format($higherBand->min_percent)]) }}
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </flux:card>
            @endforeach
        </div>

        @if ($this->canCreate && ! $this->hasStandardScale)
            <div>
                <flux:button
                    size="sm"
                    variant="ghost"
                    icon="sparkles"
                    wire:click="addStandardScale"
                    wire:loading.attr="disabled"
                    wire:target="addStandardScale"
                    data-test="add-standard-grade-scale-button"
                >
                    {{ __('Add the CBSE scale') }}
                </flux:button>
            </div>
        @endif
    @endif

    @if ($this->canManage)
        <livewire:exams.grade-scale-form-modal :key="'grade-scale-form-modal'" />

        <flux:modal
            name="delete-grade-scale-modal"
            wire:model="showDeleteModal"
            class="w-full max-w-md"
        >
            @if ($showDeleteModal)
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">
                            {{ $deletingName !== null ? __('Delete :name?', ['name' => $deletingName]) : __('Delete grade scale?') }}
                        </flux:heading>
                        <flux:text class="mt-2">
                            {{ __('This removes the scale and its grades. This cannot be undone.') }}
                        </flux:text>
                    </div>

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="delete">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button
                            variant="danger"
                            type="button"
                            wire:click="delete"
                            wire:loading.attr="disabled"
                            wire:target="delete"
                            data-test="confirm-delete-grade-scale-button"
                        >
                            {{ __('Delete scale') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>
    @endif
</div>
