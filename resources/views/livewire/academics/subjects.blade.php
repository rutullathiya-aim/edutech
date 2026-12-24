<div class="flex flex-col gap-6">
    <flux:heading class="!text-xl">{{ __('Subjects') }}</flux:heading>

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-4 flex-wrap">
            <div class="w-full md:w-64">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search subject or code...')"
                    icon="magnifying-glass"
                    clearable
                    data-test="subjects-search"
                />
            </div>

            <div class="w-full md:w-48">
                <flux:select wire:model.live="kindFilter" data-test="subjects-kind-filter" :aria-label="__('Filter by category')">
                    <flux:select.option value="">{{ __('All categories') }}</flux:select.option>
                    @foreach (\App\Enums\SubjectKind::cases() as $kindOption)
                        <flux:select.option :value="$kindOption->value" wire:key="subjects-filter-kind-{{ $kindOption->value }}">
                            {{ $kindOption->label() }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="w-full md:w-44">
                <flux:select wire:model.live="statusFilter" data-test="subjects-status-filter" :aria-label="__('Filter by status')">
                    <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                    @foreach (\App\Enums\SubjectStatus::cases() as $statusOption)
                        <flux:select.option :value="$statusOption->value" wire:key="subjects-filter-status-{{ $statusOption->value }}">
                            {{ $statusOption->label() }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->hasActiveFilters)
                <div class="w-full md:w-auto">
                    <flux:button wire:click="resetFilters" icon="arrow-path" class="w-full md:w-auto text-zinc-700 dark:text-zinc-300 font-normal" data-test="reset-subjects-filters">{{ __('Reset') }}</flux:button>
                </div>
            @endif

            @if ($this->canCreate)
                <div class="w-full md:w-auto md:ml-auto">
                    <flux:button variant="primary" wire:click="openCreateModal" icon="plus" class="w-full md:w-auto" data-test="add-subject-button">{{ __('Add subject') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table class="mt-5">
            <flux:table.columns>
                <flux:table.column>{{ __('Subject') }}</flux:table.column>
                <flux:table.column>{{ __('Code') }}</flux:table.column>
                <flux:table.column>{{ __('Category') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                @if ($this->canActOnRows)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->filteredSubjects as $subject)
                    <flux:table.row :key="$subject->id" data-test="subject-row-{{ $subject->id }}">
                        <flux:table.cell variant="strong">{{ $subject->name }}</flux:table.cell>
                        <flux:table.cell>{{ filled($subject->code) ? $subject->code : '—' }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge :color="$subject->kind->badgeColor()" size="sm">
                                {{ $subject->kind->label() }}
                            </flux:badge>
                        </flux:table.cell>
                        <flux:table.cell>
                            @php($subjectStatus = $subject->status)
                            <flux:badge :color="$subjectStatus->badgeColor()" size="sm">
                                {{ $subjectStatus->label() }}
                            </flux:badge>
                        </flux:table.cell>

                        @if ($this->canActOnRows)
                            <flux:table.cell align="end">
                                @can('update', $subject)
                                    <flux:button
                                        size="sm"
                                        variant="primary"
                                        wire:click="openEditModal({{ \Illuminate\Support\Js::from($subject->id) }})"
                                        :aria-label="__('Edit subject :name', ['name' => $subject->name])"
                                        data-test="edit-subject-{{ $subject->id }}"
                                        icon="pencil-square"
                                    >
                                        {{ __('Edit') }}
                                    </flux:button>
                                @endcan
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-subjects'" data-test="empty-subjects-row">
                        <flux:table.cell :colspan="$this->canActOnRows ? 5 : 4" align="center">
                            {{ __('No subject found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if ($this->canManage)
        <flux:modal name="subject-form-modal" wire:model="showFormModal" class="w-full max-w-lg">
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
                        <flux:heading size="lg">{{ $editingId !== null ? __('Edit subject') : __('Add subject') }}</flux:heading>
                        <flux:subheading>{{ __('Subject names and optional codes must be unique per school.') }}</flux:subheading>
                    </div>

                    <div class="flex flex-col gap-4">
                        <flux:input
                            wire:model="form.name"
                            :label="__('Subject name')"
                            type="text"
                            maxlength="60"
                            placeholder="Mathematics"
                            required
                            data-test="subject-name-input"
                        />

                        <div class="grid gap-4 sm:grid-cols-2">
                            <flux:input
                                wire:model="form.code"
                                :label="__('Subject code (optional)')"
                                type="text"
                                maxlength="20"
                                placeholder="041"
                                data-test="subject-code-input"
                            />

                            <flux:select
                                wire:model="form.kind"
                                :label="__('Category')"
                                required
                                data-test="subject-kind-select"
                            >
                                @foreach ($this->subjectKinds as $subjectKind)
                                    <flux:select.option :value="$subjectKind->value" wire:key="subject-kind-{{ $subjectKind->value }}">
                                        {{ $subjectKind->label() }}
                                    </flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>

                        @if ($editingId !== null)
                            <flux:select
                                wire:model.live="form.status"
                                :label="__('Status')"
                                required
                                data-test="subject-status-select"
                            >
                                @foreach ($this->statusOptions as $statusOption)
                                    <flux:select.option :value="$statusOption->value" wire:key="subject-status-{{ $statusOption->value }}">
                                        {{ $statusOption->label() }}
                                    </flux:select.option>
                                @endforeach
                            </flux:select>
                        @endif

                        @if ($this->willInactivateSubject)
                            <flux:callout
                                variant="warning"
                                icon="exclamation-triangle"
                                data-test="inactivate-subject-warning"
                                :heading="__('Marking :name as inactive prevents using it in active setup.', ['name' => $editingOriginalName])"
                                :text="__('Existing records will remain intact, and you can mark this subject active again anytime.')"
                            />
                        @endif
                    </div>

                    <flux:error name="form.subject" />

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
                            data-test="save-subject-button"
                        >
                            {{ $editingId !== null ? __('Update subject') : __('Save subject') }}
                        </flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    @endif
</div>
