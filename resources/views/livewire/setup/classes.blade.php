<div class="flex flex-col gap-6">
    @php($classStats = $this->stats)

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" data-test="classes-stats">
        <x-dashboard.stat-card
            :label="__('Total classes')"
            :value="number_format($classStats['total_count'])"
            icon="academic-cap"
            tone="violet"
            data-test="stat-total-classes"
        />

        <x-dashboard.stat-card
            :label="__('Active classes')"
            :value="number_format($classStats['active_count'])"
            icon="check-circle"
            tone="emerald"
            data-test="stat-active-classes"
        />

        <x-dashboard.stat-card
            :label="__('Inactive classes')"
            :value="number_format($classStats['inactive_count'])"
            icon="pause-circle"
            tone="amber"
            data-test="stat-inactive-classes"
        />
    </div>

    <flux:card class="space-y-5 p-5">
        <div class="flex flex-col md:flex-row md:items-center gap-4 mb-6">
            <div class="w-full md:w-72">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search class...')"
                    icon="magnifying-glass"
                    clearable
                    data-test="classes-search"
                />
            </div>

            <div class="w-full md:w-72">
                <flux:select wire:model.live="statusFilter" data-test="classes-status-filter" :aria-label="__('Filter by status')">
                    <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                    @foreach (\App\Enums\SchoolClassStatus::cases() as $statusOption)
                        <flux:select.option :value="$statusOption->value" wire:key="classes-filter-status-{{ $statusOption->value }}">
                            {{ $statusOption->label() }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->hasActiveFilters)
                <div class="w-full md:w-auto">
                    <flux:button wire:click="resetFilters" icon="arrow-path" class="w-full md:w-auto text-zinc-700 dark:text-zinc-300 font-normal" data-test="reset-classes-filters">{{ __('Reset') }}</flux:button>
                </div>
            @endif

            @if ($this->canCreate)
                <div class="w-full md:w-auto md:ml-auto">
                    <flux:button variant="primary" wire:click="openCreateModal" icon="plus" class="w-full md:w-auto" data-test="add-class-button">{{ __('Add class') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Order') }}</flux:table.column>
                <flux:table.column>{{ __('Class') }}</flux:table.column>
                <flux:table.column>{{ __('Short name') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                @if ($this->canActOnRows)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows :wire:sort="$this->canReorder ? 'reorder' : false">
                @forelse ($this->filteredClasses as $schoolClass)
                    <flux:table.row :key="$schoolClass->id" :wire:sort:item="$this->canReorder ? $schoolClass->id : false">
                        <flux:table.cell>
                            <div class="flex items-center gap-2">
                                @if ($this->canReorder)
                                    <button type="button" wire:sort:handle aria-label="{{ __('Drag to reorder :name', ['name' => $schoolClass->name]) }}" title="{{ __('Drag to reorder') }}" data-test="drag-class-{{ $schoolClass->id }}">
                                        <flux:icon.grip-vertical class="size-4" />
                                    </button>
                                @endif
                                <span class="tabular-nums">{{ $schoolClass->sort_order }}</span>
                            </div>
                        </flux:table.cell>
                        <flux:table.cell variant="strong">{{ $schoolClass->name }}</flux:table.cell>
                        <flux:table.cell>{{ $schoolClass->short_name ?? '—' }}</flux:table.cell>
                        <flux:table.cell>
                            <div class="flex items-center gap-2">
                                @if ($schoolClass->isInactive())
                                    <flux:badge color="zinc" size="sm">{{ __('Inactive') }}</flux:badge>
                                @else
                                    <flux:badge color="green" size="sm">{{ __('Active') }}</flux:badge>
                                @endif
                            </div>
                        </flux:table.cell>

                        @if ($this->canActOnRows)
                            <flux:table.cell align="end">
                                @can('update', $schoolClass)
                                    <flux:button size="sm" variant="primary" wire:sort:ignore wire:click="openEditModal(@js($schoolClass->id))" :aria-label="__('Edit class :name', ['name' => $schoolClass->name])" data-test="edit-class-{{ $schoolClass->id }}" icon="pencil-square">{{ __('Edit') }}</flux:button>
                                @endcan
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-classes'" data-test="empty-classes-row">
                        <flux:table.cell :colspan="$this->canActOnRows ? 5 : 4" align="center">
                            {{ __('No class found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if ($this->canManage)
        <flux:modal name="class-form-modal" wire:model="showFormModal" class="max-w-lg">
            @if ($showFormModal)
                <form wire:submit="save" class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ $editingId !== null ? __('Edit class') : __('Add class') }}</flux:heading>
                        <flux:subheading>{{ __('Class names must be unique per school. Use a short name for display in timetables and reports.') }}</flux:subheading>
                    </div>

                    <div class="space-y-4">
                        <div>
                            <flux:input wire:model="form.name" :label="__('Class name')" type="text" placeholder="Class 5" :readonly="$isNameLocked" required />

                            @if ($isNameLocked)
                                <flux:text class="mt-2 text-xs" data-test="name-locked-hint">{{ __('Name is locked because sections, subject assignments, or fee structure lines already exist for this class.') }}</flux:text>
                            @endif
                        </div>

                        <flux:input wire:model="form.short_name" :label="__('Short name (optional)')" type="text" placeholder="5" />

                        @if ($editingId !== null)
                            <flux:select wire:model.live="form.status" :label="__('Status')" data-test="class-status-select">
                                @foreach ($this->statusOptions as $statusOption)
                                    <flux:select.option :value="$statusOption->value" wire:key="class-status-{{ $statusOption->value }}">{{ $statusOption->label() }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endif

                        @if ($this->willInactivateClass)
                            <flux:callout variant="warning" icon="exclamation-triangle" data-test="inactivate-class-warning" :heading="__('Marking :name as inactive prevents new assignments.', ['name' => $editingOriginalName])" :text="__('Existing sections, curriculum subjects, and fee structure lines will remain intact, and you can mark this class active again anytime.')"/>
                        @endif
                    </div>

                    <flux:error name="form.school_class" />

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button variant="primary" type="submit" data-test="save-class-button">
                            {{ $editingId !== null ? __('Update class') : __('Save class') }}
                        </flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    @endif
</div>
