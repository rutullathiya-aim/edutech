<div class="flex flex-col gap-6">
    <flux:heading class="!text-xl">{{ __('Academic years') }}</flux:heading>

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-4">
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

        <flux:table class="mt-5">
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
                        <flux:table.cell>
                            <div class="flex items-center gap-1.5">
                                <flux:icon.calendar-days variant="mini" class="text-[var(--color-accent)]" />
                                <span>{{ \App\Support\IndianDate::format($academicYear->starts_on) }}</span>
                            </div>
                        </flux:table.cell>
                        <flux:table.cell>
                            <div class="flex items-center gap-1.5">
                                <flux:icon.calendar-days variant="mini" class="text-[var(--color-accent)]" />
                                <span>{{ \App\Support\IndianDate::format($academicYear->ends_on) }}</span>
                            </div>
                        </flux:table.cell>
                        <flux:table.cell>
                            @php($yearStatus = $academicYear->status())
                            <div class="flex items-center gap-2">
                                @if ($yearStatus === \App\Enums\AcademicYearStatus::Current)
                                    <flux:badge color="green" size="sm">&#9679; {{ $yearStatus->label() }}</flux:badge>
                                @elseif ($yearStatus === \App\Enums\AcademicYearStatus::Closed)
                                    <flux:badge color="zinc" size="sm">&#9679; {{ $yearStatus->label() }}</flux:badge>
                                @else
                                    <flux:badge color="sky" size="sm">&#9679; {{ $yearStatus->label() }}</flux:badge>
                                    @endif
                            </div>
                        </flux:table.cell>

                        @if ($this->canActOnRows)
                            <flux:table.cell align="end">
                                @if (! $academicYear->isClosed())
                                    @can('update', $academicYear)
                                        <flux:button size="sm" variant="primary" wire:click="openEditModal({{ \Illuminate\Support\Js::from($academicYear->id) }})" :aria-label="__('Edit academic year :name', ['name' => $academicYear->name])" data-test="edit-academic-year-{{ $academicYear->id }}" icon="pencil-square">{{ __('Edit') }}</flux:button>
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
        <flux:modal name="academic-year-form-modal" wire:model="showFormModal" class="w-full max-w-lg">
            @if ($showFormModal)
                <form
                    wire:submit="save"
                    data-school-today="{{ $this->schoolTodayDate }}"
                    x-data="{
                        formEl: null,
                        saving: false,
                        _unsub: null,
                        currentStatus: @js(\App\Enums\AcademicYearStatus::Current->value),
                        endedWarningTemplate: @js(__('This academic year ended on :date. Confirm only if you intentionally want a past year selected by default.', ['date' => '__DATE__'])),
                        init() {
                            this.formEl = this.$el;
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
                        isEndedWarningVisible() {
                            const status = String($wire.form.status ?? '');
                            const endsOn = String($wire.form.ends_on ?? '');
                            const today = String(this.formEl?.dataset.schoolToday ?? '');
                            if (status !== this.currentStatus || !/^\d{4}-\d{2}-\d{2}$/.test(endsOn) || !/^\d{4}-\d{2}-\d{2}$/.test(today)) {
                                return false;
                            }
                            return endsOn < today;
                        },
                        endedWarningHeading() {
                            const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String($wire.form.ends_on ?? ''));
                            if (!match) {
                                return '';
                            }
                            return this.endedWarningTemplate.replace('__DATE__', `${match[3]}/${match[2]}/${match[1]}`);
                        },
                    }"
                    class="space-y-6"
                >
                    <div>
                        <flux:heading size="lg">{{ $editingId !== null ? __('Edit academic year') : __('Add academic year') }}</flux:heading>
                        <flux:subheading>{{ __('Use the YYYY-YY format (for example, 2027-28). Dates cannot overlap an existing year.') }}</flux:subheading>
                    </div>

                    <div class="flex flex-col gap-4">
                        <div>
                            <flux:input wire:model="form.name" :label="__('Academic year name')" type="text" placeholder="2027-28" :disabled="$isNameLocked || $this->isClosingSelected" required />

                            @if ($isNameLocked)
                                <flux:text class="mt-2 text-xs" data-test="name-locked-hint">{{ __('Name is locked because records already exist in this academic year.') }}</flux:text>
                            @endif
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-date-picker wire:model="form.starts_on" :label="__('Start date')" :disabled="$this->isClosingSelected" required />
                            <x-date-picker wire:model="form.ends_on" :label="__('End date')" :disabled="$this->isClosingSelected" required />
                        </div>

                        <flux:select wire:model.live="form.status" :label="__('Status')" required data-test="academic-year-status-select">
                            @foreach ($this->statusOptions as $statusOption)
                                <flux:select.option :value="$statusOption->value" wire:key="academic-year-status-{{ $statusOption->value }}">{{ $statusOption->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        @if ($this->willSwitchCurrentYear)
                            <flux:callout variant="warning" icon="exclamation-triangle" data-test="current-year-warning" :heading="__('This changes the default academic year across the dashboard, students, attendance, fee setup, and reports.')"/>
                        @endif

                        @php($endedWarningDate = $this->endedWarningDate)

                        @if ($endedWarningDate !== null)
                            <div wire:key="ended-year-warning-server" x-show="isEndedWarningVisible()">
                                <flux:callout variant="warning" icon="exclamation-triangle" data-test="ended-year-warning">
                                    <flux:callout.heading>
                                        <span x-text="endedWarningHeading()">{{ __('This academic year ended on :date. Confirm only if you intentionally want a past year selected by default.', ['date' => $endedWarningDate]) }}</span>
                                    </flux:callout.heading>
                                </flux:callout>
                            </div>
                        @else
                            <div wire:key="ended-year-warning-client" x-show="isEndedWarningVisible()" style="display: none">
                                <template x-if="isEndedWarningVisible()">
                                    <flux:callout variant="warning" icon="exclamation-triangle" data-test="ended-year-warning-live">
                                        <flux:callout.heading>
                                            <span x-text="endedWarningHeading()"></span>
                                        </flux:callout.heading>
                                    </flux:callout>
                                </template>
                            </div>
                        @endif

                        @if ($this->isClosingSelected)
                            @if ($discardedPendingEditsOnClose)
                                <flux:callout variant="info" icon="information-circle" data-test="close-discarded-edits-hint" :heading="__('Unsaved name or date edits were reset so closing only changes the year status.')"/>
                            @endif

                            <flux:callout variant="danger" icon="exclamation-triangle" data-test="close-year-warning" :heading="__('Closing :name is permanent and makes this academic year read-only.', ['name' => $editingOriginalName])" :text="$editingWasCurrent ? __('Because this is the current academic year, closing it will leave the school with no current academic year until another one is marked current.') : __('Once closed, this academic year cannot be reopened or edited.')"/>

                            <flux:input wire:model="form.close_confirmation" :label="__('Type :name to confirm closing', ['name' => $editingOriginalName])" :placeholder="$editingOriginalName" type="text" autocomplete="off" data-test="close-confirmation-input" required />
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
                            x-bind:disabled="saving || ($wire.form.status === {{ \Illuminate\Support\Js::from(\App\Enums\AcademicYearStatus::Closed->value) }} && String($wire.form.close_confirmation ?? '').trim() !== String($wire.editingOriginalName ?? ''))"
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
