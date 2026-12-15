<div class="flex flex-col gap-6">
    <flux:heading class="!text-xl">{{ __('Classes') }}</flux:heading>

    <flux:card class="flex flex-col gap-6 p-5">
        <div class="flex flex-col md:flex-row md:items-center gap-4">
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
                <flux:table.column>{{ __('Class') }}</flux:table.column>
                <flux:table.column>{{ __('Short name') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                @if ($this->canActOnRows)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->filteredClasses as $schoolClass)
                    <flux:table.row :key="$schoolClass->id">
                        <flux:table.cell variant="strong">{{ $schoolClass->name }}</flux:table.cell>
                        <flux:table.cell>{{ filled($schoolClass->short_name) ? $schoolClass->short_name : '—' }}</flux:table.cell>
                        <flux:table.cell>
                            @php($classStatus = $schoolClass->status)
                            <div class="flex items-center gap-2">
                                @if ($classStatus === \App\Enums\SchoolClassStatus::Inactive)
                                    <flux:badge color="zinc" size="sm">{{ $classStatus->label() }}</flux:badge>
                                @else
                                    <flux:badge color="green" size="sm">{{ $classStatus->label() }}</flux:badge>
                                @endif
                            </div>
                        </flux:table.cell>

                        @if ($this->canActOnRows)
                            <flux:table.cell align="end">
                                @can('update', $schoolClass)
                                    <flux:button size="sm" variant="primary" wire:click="openEditModal(@js($schoolClass->id))" :aria-label="__('Edit class :name', ['name' => $schoolClass->name])" data-test="edit-class-{{ $schoolClass->id }}" icon="pencil-square">{{ __('Edit') }}</flux:button>
                                @endcan
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-classes'" data-test="empty-classes-row">
                        <flux:table.cell :colspan="$this->canActOnRows ? 4 : 3" align="center">
                            {{ __('No class found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if ($this->canManage)
        <flux:modal name="class-form-modal" wire:model="showFormModal" class="w-full max-w-lg">
            @if ($showFormModal)
                <form
                    wire:submit="save"
                    x-data="{
                        saving: false,
                        _unsub: null,
                        init() {
                            this._unsub = $wire.intercept('save', ({ action, onFinish }) => {
                                if (this.saving) {
                                    action.cancel();
                                    return;
                                }
                                this.saving = true;
                                onFinish(() => {
                                    this.saving = false;
                                });
                            });
                        },
                        destroy() {
                            this._unsub?.();
                        },
                    }"
                    class="space-y-6"
                >
                    <div>
                        <flux:heading size="lg">{{ $editingId !== null ? __('Edit class') : __('Add class') }}</flux:heading>
                        <flux:subheading>{{ __('Class names must be unique per school. Use a short name for display in timetables and reports.') }}</flux:subheading>
                    </div>

                    <div class="flex flex-col gap-4">
                        <div>
                            <flux:input wire:model="form.name" :label="__('Class name')" type="text" placeholder="Class 5" :readonly="$isNameLocked" required />

                            @if ($isNameLocked)
                                <flux:text class="mt-2 text-xs" data-test="name-locked-hint">{{ __('Name is locked because sections, subject assignments, or fee structure lines already exist for this class.') }}</flux:text>
                            @endif
                        </div>

                        <flux:input wire:model="form.short_name" :label="__('Short name (optional)')" type="text" placeholder="5" />

                        <div>
                            <flux:input
                                wire:model="form.sort_order"
                                :label="$editingId !== null ? __('Sort order') : __('Sort order (optional)')"
                                type="number"
                                :min="\App\Models\SchoolClass::MIN_SORT_ORDER"
                                :max="\App\Models\SchoolClass::MAX_SORT_ORDER"
                                step="1"
                                :placeholder="$editingId === null ? __('Auto-assign next order') : '1'"
                                :required="$editingId !== null"
                                data-test="class-sort-order-input"
                            />

                            <flux:text class="mt-2 text-xs" data-test="sort-order-hint">
                                {{ $editingId !== null
                                    ? __('Using an existing number automatically shifts other classes to keep the order unique.')
                                    : __('Leave blank to add this class at the end, or enter a number to insert and shift existing classes.') }}
                            </flux:text>
                        </div>

                        @if ($editingId !== null)
                            <flux:select wire:model.live="form.status" :label="__('Status')" required data-test="class-status-select">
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

                        <flux:button
                            variant="primary"
                            type="submit"
                            wire:loading.attr="disabled"
                            wire:target="save"
                            x-bind:disabled="saving"
                            data-test="save-class-button"
                        >
                            {{ $editingId !== null ? __('Update class') : __('Save class') }}
                        </flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    @endif
</div>
