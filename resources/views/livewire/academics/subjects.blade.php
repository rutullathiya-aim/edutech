<div class="flex flex-col gap-6">
    <flux:heading class="!text-xl">{{ __('Subjects') }}</flux:heading>

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-4 flex-wrap">
            <div class="w-full md:w-64">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search subject or code...')"
                    :aria-label="__('Search subjects')"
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
                    <flux:button variant="primary" wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\SubjectFormModal::OPEN_CREATE_EVENT) }})" icon="plus" class="w-full md:w-auto" data-test="add-subject-button">{{ __('Add subject') }}</flux:button>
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
                                @if ($this->rowActions[$subject->id]['update'] ?? false)
                                    <flux:button
                                        size="sm"
                                        variant="primary"
                                        wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\SubjectFormModal::OPEN_EDIT_EVENT) }}, { subjectId: {{ \Illuminate\Support\Js::from($subject->id) }} })"
                                        :aria-label="__('Edit subject :name', ['name' => $subject->name])"
                                        data-test="edit-subject-{{ $subject->id }}"
                                        icon="pencil-square"
                                    >
                                        {{ __('Edit') }}
                                    </flux:button>
                                @endif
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
        <livewire:academics.subject-form-modal :key="'subject-form-modal'" />
    @endif
</div>
