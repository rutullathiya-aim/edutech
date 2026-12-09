<div class="flex flex-col gap-6">
    @php($academicYearStats = $this->stats)

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" data-test="academic-years-stats">
        <x-dashboard.stat-card
            :label="__('Total academic years')"
            :value="number_format($academicYearStats['total_count'])"
            icon="calendar-days"
            tone="violet"
            data-test="stat-total-academic-years"
        />

        <x-dashboard.stat-card
            :label="__('Current academic year')"
            :value="$academicYearStats['current_year_name'] ?? '—'"
            icon="check-circle"
            tone="emerald"
            data-test="stat-current-academic-year"
        />

        <x-dashboard.stat-card
            :label="__('Open academic years')"
            :value="number_format($academicYearStats['open_count'])"
            icon="lock-open"
            tone="sky"
            data-test="stat-open-academic-years"
        />
    </div>

    <flux:card class="space-y-5 p-5">
        <div class="flex flex-col md:flex-row md:items-center gap-4 mb-6">
            <div class="w-full md:w-72">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search academic year...')"
                    icon="magnifying-glass"
                    clearable
                    data-test="academic-years-search"
                />
            </div>

            <div class="w-full md:w-72">
                <flux:select wire:model.live="statusFilter" data-test="academic-years-status-filter" :aria-label="__('Filter by status')">
                    <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                    @foreach (\App\Enums\AcademicYearStatus::cases() as $statusOption)
                        <flux:select.option :value="$statusOption->value" wire:key="academic-years-filter-status-{{ $statusOption->value }}">
                            {{ $statusOption->label() }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->hasActiveFilters)
                <div class="w-full md:w-auto">
                    <flux:button wire:click="resetFilters" icon="arrow-path" class="w-full md:w-auto text-zinc-700 dark:text-zinc-300 font-normal" data-test="reset-academic-years-filters">{{ __('Reset') }}</flux:button>
                </div>
            @endif

            @if ($this->canCreate)
                <div class="w-full md:w-auto md:ml-auto">
                    <flux:button variant="primary" wire:click="openCreateModal" icon="plus" class="w-full md:w-auto" data-test="add-academic-year-button">{{ __('Add academic year') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Name') }}</flux:table.column>
                <flux:table.column>{{ __('Starts on') }}</flux:table.column>
                <flux:table.column>{{ __('Ends on') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                @if ($this->canActOnRows)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->filteredAcademicYears as $academicYear)
                    <flux:table.row :key="$academicYear->id">
                        <flux:table.cell variant="strong">{{ $academicYear->name }}</flux:table.cell>
                        <flux:table.cell>{{ \App\Support\IndianDate::format($academicYear->starts_on) }}</flux:table.cell>
                        <flux:table.cell>{{ \App\Support\IndianDate::format($academicYear->ends_on) }}</flux:table.cell>
                        <flux:table.cell>
                            <div class="flex items-center gap-2">
                                @if ($academicYear->is_current)
                                    <flux:badge color="green" size="sm">{{ __('Current') }}</flux:badge>
                                @endif
                                @if ($academicYear->isClosed())
                                    <flux:badge color="zinc" size="sm">{{ __('Closed') }}</flux:badge>
                                @elseif (! $academicYear->is_current)
                                    <flux:badge color="sky" size="sm">{{ __('Open') }}</flux:badge>
                                @endif
                            </div>
                        </flux:table.cell>

                        @if ($this->canActOnRows)
                            <flux:table.cell align="end">
                                @if (! $academicYear->isClosed())
                                    @can('update', $academicYear)
                                        <flux:button size="sm" variant="primary" wire:click="openEditModal(@js($academicYear->id))" :aria-label="__('Edit academic year :name', ['name' => $academicYear->name])" data-test="edit-academic-year-{{ $academicYear->id }}" icon="pencil-square">{{ __('Edit') }}</flux:button>
                                    @endcan
                                @endif
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-academic-years'" data-test="empty-academic-years-row">
                        <flux:table.cell :colspan="$this->canActOnRows ? 5 : 4" align="center">
                            {{ __('No academic year found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if ($this->canManage)
        <flux:modal name="academic-year-form-modal" wire:model="showFormModal" class="max-w-lg">
            @if ($showFormModal)
                <form
                    wire:submit="save"
                    x-data="{ saving: false, _unsub: null, init() { this._unsub = $wire.$interceptMessage('save', ({ onFinish }) => { onFinish(() => { this.saving = false; }); }); }, destroy() { this._unsub?.(); } }"
                    x-on:submit="if (saving) { $event.preventDefault(); return; } saving = true"
                    class="space-y-6"
                >
                    <div>
                        <flux:heading size="lg">{{ $editingId !== null ? __('Edit academic year') : __('Add academic year') }}</flux:heading>
                        <flux:subheading>{{ __('Use the YYYY-YY format (for example, 2027-28). Dates cannot overlap an existing year.') }}</flux:subheading>
                    </div>

                    <div class="space-y-4">
                        <div>
                            <flux:input wire:model="form.name" :label="__('Academic year name')" type="text" placeholder="2027-28" :readonly="$isNameLocked || $this->isClosingSelected" required />

                            @if ($isNameLocked)
                                <flux:text class="mt-2 text-xs" data-test="name-locked-hint">{{ __('Name is locked because records already exist in this academic year.') }}</flux:text>
                            @endif
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <flux:input wire:model="form.starts_on" :label="__('Start date')" type="date" :readonly="$this->isClosingSelected" required/>
                            <flux:input wire:model="form.ends_on" x-data="{ initialEndsOn: $wire.form.ends_on }" x-on:focus="initialEndsOn = $wire.form.ends_on" x-on:blur="if ($wire.form.status === @js(\App\Enums\AcademicYearStatus::Current->value) && $wire.form.ends_on !== initialEndsOn) { initialEndsOn = $wire.form.ends_on; $wire.$refresh(); }" :label="__('End date')" type="date" :readonly="$this->isClosingSelected" required/>
                        </div>

                        <flux:select wire:model.live="form.status" :label="__('Status')" data-test="status-select">
                            @foreach ($this->statusOptions as $statusOption)
                                <flux:select.option :value="$statusOption->value" wire:key="academic-year-status-{{ $statusOption->value }}">{{ $statusOption->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        @if ($this->willSwitchCurrentYear)
                            <flux:callout variant="warning" icon="exclamation-triangle" data-test="current-year-warning" :heading="__('This changes the default academic year across the dashboard, students, attendance, fee setup, and reports.')"/>
                        @endif

                        @php($endedWarningDate = $this->endedWarningDate)

                        @if ($endedWarningDate !== null)
                            <flux:callout variant="warning" icon="exclamation-triangle" data-test="ended-year-warning" :heading="__('This academic year ended on :date. Confirm only if you intentionally want a past year selected by default.', ['date' => $endedWarningDate])"/>
                        @endif

                        @if ($this->isClosingSelected)
                            @if ($discardedPendingEditsOnClose)
                                <flux:callout variant="info" icon="information-circle" data-test="close-discarded-edits-hint" :heading="__('Unsaved name or date edits were reset so closing only changes the year status.')"/>
                            @endif

                            <flux:callout variant="danger" icon="exclamation-triangle" data-test="close-year-warning" :heading="__('Closing :name is permanent and makes this academic year read-only.', ['name' => $editingOriginalName])" :text="$editingWasCurrent ? __('Because this is the current academic year, closing it will leave the school with no current academic year until another one is marked current.') : __('Once closed, this academic year cannot be reopened or edited.')"/>

                            <flux:input wire:model="form.close_confirmation" :label="__('Type :name to confirm closing', ['name' => $editingOriginalName])" :placeholder="$editingOriginalName" type="text" autocomplete="off" data-test="close-confirmation-input" required/>
                        @endif
                    </div>

                    <flux:error name="form.academic_year" />

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button
                            :variant="$this->isClosingSelected ? 'danger' : 'primary'"
                            type="submit"
                            :loading="! $this->isClosingSelected"
                            wire:loading.attr="disabled"
                            wire:target="save"
                            x-bind:disabled="saving || ($wire.form.status === @js(\App\Enums\AcademicYearStatus::Closed->value) && String($wire.form.close_confirmation ?? '').trim() !== String($wire.editingOriginalName ?? ''))"
                            data-test="save-academic-year-button"
                        >
                            @if ($this->isClosingSelected)
                                {{ __('Close academic year') }}
                            @elseif ($editingId !== null)
                                {{ __('Update academic year') }}
                            @else
                                {{ __('Save academic year') }}
                            @endif
                        </flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    @endif
</div>
