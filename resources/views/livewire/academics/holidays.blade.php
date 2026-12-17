<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <flux:heading class="!text-xl">{{ __('Holidays') }}</flux:heading>

        @if ($this->academicYears->isNotEmpty())
            <div class="min-w-48">
                <flux:select
                    wire:model.live="academic_year_id"
                    data-test="holiday-year-selector"
                >
                    @foreach ($this->academicYears as $year)
                        <flux:select.option :value="$year->id" wire:key="holiday-year-{{ $year->id }}">
                            {{ $year->name }}@if ($year->is_current) ({{ __('Current') }})@elseif ($year->isClosed()) ({{ __('Closed') }})@endif
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        @endif
    </div>

    @if ($this->isSelectedYearClosed)
        <flux:callout
            variant="warning"
            icon="lock-closed"
            :heading="__('Closed academic year')"
            :text="__('Holidays in a closed academic year are read-only and cannot be added, edited, or removed.')"
            data-test="closed-year-notice"
        />
    @endif

    @if ($errors->has('academic_year_id'))
        <flux:callout
            variant="danger"
            icon="exclamation-triangle"
            :heading="$errors->first('academic_year_id')"
            data-test="holiday-year-error"
        />
    @endif

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-4">
            <div class="w-full md:w-72">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search holiday...')"
                    icon="magnifying-glass"
                    clearable
                    data-test="holidays-search"
                />
            </div>

            <div class="w-full md:w-72">
                <flux:select wire:model.live="typeFilter" data-test="holidays-type-filter" :aria-label="__('Filter by type')">
                    <flux:select.option value="">{{ __('All types') }}</flux:select.option>
                    @foreach (\App\Enums\HolidayType::cases() as $typeOption)
                        <flux:select.option :value="$typeOption->value" wire:key="holidays-filter-type-{{ $typeOption->value }}">
                            {{ $typeOption->label() }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->hasActiveFilters)
                <div class="w-full md:w-auto">
                    <flux:button wire:click="resetFilters" icon="arrow-path" class="w-full md:w-auto text-zinc-700 dark:text-zinc-300 font-normal" data-test="reset-holidays-filters">{{ __('Reset') }}</flux:button>
                </div>
            @endif

            @if ($this->canCreate && $this->selectedAcademicYear && ! $this->isSelectedYearClosed)
                <div class="w-full md:w-auto md:ml-auto">
                    <flux:button variant="primary" wire:click="openCreateModal" icon="plus" class="w-full md:w-auto" data-test="add-holiday-button">{{ __('Add holiday') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Holiday') }}</flux:table.column>
                <flux:table.column>{{ __('Date(s)') }}</flux:table.column>
                <flux:table.column>{{ __('Duration') }}</flux:table.column>
                <flux:table.column>{{ __('Type') }}</flux:table.column>
                @if ($this->canActOnRows && ! $this->isSelectedYearClosed)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->filteredHolidays as $holiday)
                    @php($formattedHolidayDate = $holiday->formattedDateRange())
                    <flux:table.row :key="$holiday->id" data-test="holiday-row-{{ $holiday->id }}">
                        <flux:table.cell variant="strong">{{ $holiday->name }}</flux:table.cell>
                        <flux:table.cell>{{ $formattedHolidayDate }}</flux:table.cell>
                        <flux:table.cell>{{ $holiday->formattedDuration() }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge :color="$holiday->type->badgeColor()" size="sm">{{ $holiday->type->label() }}</flux:badge>
                        </flux:table.cell>

                        @if ($this->canActOnRows && ! $this->isSelectedYearClosed)
                            <flux:table.cell align="end">
                                @php($canUpdateHoliday = auth()->user()?->can('update', $holiday) ?? false)
                                @php($canDeleteHoliday = auth()->user()?->can('delete', $holiday) ?? false)

                                @if ($canUpdateHoliday || $canDeleteHoliday)
                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button
                                            size="sm"
                                            variant="ghost"
                                            icon="ellipsis-vertical"
                                            :aria-label="__('Actions for holiday :name on :date', ['name' => $holiday->name, 'date' => $formattedHolidayDate])"
                                            data-test="holiday-actions-{{ $holiday->id }}"
                                        />

                                        <flux:menu>
                                            @if ($canUpdateHoliday)
                                                <flux:menu.item
                                                    icon="pencil-square"
                                                    wire:click="openEditModal({{ \Illuminate\Support\Js::from($holiday->id) }})"
                                                    data-test="edit-holiday-{{ $holiday->id }}"
                                                >
                                                    {{ __('Edit') }}
                                                </flux:menu.item>
                                            @endif

                                            @if ($canUpdateHoliday && $canDeleteHoliday)
                                                <flux:menu.separator />
                                            @endif

                                            @if ($canDeleteHoliday)
                                                <flux:menu.item
                                                    variant="danger"
                                                    icon="trash"
                                                    wire:click="confirmDelete({{ \Illuminate\Support\Js::from($holiday->id) }})"
                                                    data-test="delete-holiday-{{ $holiday->id }}"
                                                >
                                                    {{ __('Delete') }}
                                                </flux:menu.item>
                                            @endif
                                        </flux:menu>
                                    </flux:dropdown>
                                @endif
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-holidays'" data-test="empty-holidays-row">
                        <flux:table.cell :colspan="($this->canActOnRows && ! $this->isSelectedYearClosed) ? 5 : 4" align="center">
                            {{ __('No holiday found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if (($this->canManage || $this->canDelete) && $this->selectedAcademicYear && ! $this->isSelectedYearClosed)
        <flux:modal
            name="holiday-form-modal"
            wire:model="showFormModal"
            class="w-full max-w-lg"
        >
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
                        <flux:heading size="lg">
                            {{ $editingId !== null ? __('Edit holiday') : __('Add holiday') }}
                        </flux:heading>
                        <flux:subheading>
                            {{ __('Configure the holiday under :year.', ['year' => $this->selectedAcademicYear?->name ?? '']) }}
                        </flux:subheading>
                    </div>

                    <div class="flex flex-col gap-4">
                        <flux:input
                            wire:model="form.name"
                            :label="__('Holiday name')"
                            type="text"
                            maxlength="100"
                            :placeholder="__('For example, Independence Day or Summer Vacation')"
                            required
                            data-test="holiday-name-input"
                        />

                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-date-picker
                                wire:model="form.starts_on"
                                :label="__('From date')"
                                :min="$this->selectedAcademicYear?->starts_on->toDateString()"
                                :max="$this->selectedAcademicYear?->ends_on->toDateString()"
                                required
                                data-test="holiday-starts-on-input"
                            />

                            <x-date-picker
                                wire:model="form.ends_on"
                                :label="__('To date (optional)')"
                                :min="$this->selectedAcademicYear?->starts_on->toDateString()"
                                :max="$this->selectedAcademicYear?->ends_on->toDateString()"
                                data-test="holiday-ends-on-input"
                            />
                        </div>

                        <flux:select
                            wire:model="form.type"
                            :label="__('Type')"
                            required
                            data-test="holiday-type-select"
                        >
                            @foreach (\App\Enums\HolidayType::cases() as $typeOption)
                                <flux:select.option :value="$typeOption->value" wire:key="holiday-form-type-{{ $typeOption->value }}">
                                    {{ $typeOption->label() }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>

                    <flux:error name="form.academic_year_id" />
                    <flux:error name="form.holiday" />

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
                            data-test="save-holiday-button"
                        >
                            {{ $editingId !== null ? __('Update holiday') : __('Save holiday') }}
                        </flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>

        <flux:modal
            name="delete-holiday-modal"
            wire:model="showDeleteModal"
            class="w-full max-w-md"
        >
            @if ($showDeleteModal)
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">
                            {{ $deletingLabel !== null ? __('Delete :holiday?', ['holiday' => $deletingLabel]) : __('Delete holiday?') }}
                        </flux:heading>
                        <flux:text class="mt-2">
                            {{ __('This will remove the holiday from the selected academic year. This cannot be undone.') }}
                        </flux:text>
                    </div>

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button
                            variant="danger"
                            type="button"
                            wire:click="delete"
                            wire:loading.attr="disabled"
                            wire:target="delete"
                            data-test="confirm-delete-holiday-button"
                        >
                            {{ __('Delete holiday') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>
    @endif
</div>
