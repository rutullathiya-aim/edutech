<div class="mx-auto flex w-full max-w-5xl flex-1 flex-col gap-6 py-4">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div class="space-y-1">
            <flux:heading size="xl">{{ __('Subjects') }}</flux:heading>
            <flux:subheading>{{ __('Manage scholastic and co-scholastic subjects for your school.') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($this->canCreate)
                <flux:button
                    variant="outline"
                    wire:click="createStandardSubjects"
                    data-test="add-standard-subjects-button"
                >
                    {{ __('Add standard subjects') }}
                </flux:button>

                <flux:button
                    variant="primary"
                    icon="plus"
                    wire:click="openCreateModal"
                    data-test="add-subject-button"
                >
                    {{ __('Add subject') }}
                </flux:button>
            @endif
        </div>
    </div>

    <flux:card class="p-6">
        @if ($this->subjects->isEmpty())
            <div class="py-10 text-center">
                <flux:heading>{{ __('No subjects configured yet') }}</flux:heading>
                <flux:text class="mt-1">
                    {{ __('Add standard subjects or create custom scholastic and co-scholastic subjects for your school.') }}
                </flux:text>
            </div>
        @else
            <flux:table>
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
                    @foreach ($this->subjects as $subject)
                        <flux:table.row :key="$subject->id">
                            <flux:table.cell variant="strong">{{ $subject->name }}</flux:table.cell>
                            <flux:table.cell>{{ $subject->code ?? '—' }}</flux:table.cell>
                            <flux:table.cell>
                                <flux:badge
                                    :color="$subject->kind === \App\Enums\SubjectKind::Scholastic ? 'sky' : 'purple'"
                                    size="sm"
                                >
                                    {{ $subject->kind->label() }}
                                </flux:badge>
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($subject->isArchived())
                                    <flux:badge color="zinc" size="sm">{{ __('Archived') }}</flux:badge>
                                @else
                                    <flux:badge color="green" size="sm">{{ __('Active') }}</flux:badge>
                                @endif
                            </flux:table.cell>

                            @if ($this->canActOnRows)
                                <flux:table.cell align="end">
                                    <div class="flex items-center justify-end gap-2">
                                        @can('update', $subject)
                                            <flux:button
                                                size="sm"
                                                variant="ghost"
                                                wire:click="openEditModal(@js($subject->id))"
                                                data-test="edit-subject-{{ $subject->id }}"
                                            >
                                                {{ __('Edit') }}
                                            </flux:button>
                                        @endcan

                                        @if ($subject->isArchived())
                                            @can('restore', $subject)
                                                <flux:button
                                                    size="sm"
                                                    variant="outline"
                                                    wire:click="restore(@js($subject->id))"
                                                    data-test="restore-subject-{{ $subject->id }}"
                                                >
                                                    {{ __('Restore') }}
                                                </flux:button>
                                            @endcan
                                        @else
                                            @can('archive', $subject)
                                                <flux:button
                                                    size="sm"
                                                    variant="ghost"
                                                    wire:click="archive(@js($subject->id))"
                                                    data-test="archive-subject-{{ $subject->id }}"
                                                >
                                                    {{ __('Archive') }}
                                                </flux:button>
                                            @endcan
                                        @endif
                                    </div>
                                </flux:table.cell>
                            @endif
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </flux:card>

    @if ($this->canCreate || $this->canActOnRows)
        <flux:modal
            name="subject-form-modal"
            wire:model="showFormModal"
            class="max-w-lg"
        >
            <form wire:submit="save" class="space-y-6">
                <div>
                    <flux:heading size="lg">
                        {{ $editingId !== null ? __('Edit subject') : __('Add subject') }}
                    </flux:heading>
                    <flux:subheading>
                        {{ __('Archive subjects rather than deleting to preserve class curriculum and report cards.') }}
                    </flux:subheading>
                </div>

                <div class="space-y-4">
                    <flux:input
                        wire:model="name"
                        :label="__('Subject name')"
                        type="text"
                        placeholder="Mathematics"
                        required
                    />

                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:input
                            wire:model="code"
                            :label="__('Subject code (optional)')"
                            type="text"
                            placeholder="041"
                        />

                        <flux:select
                            wire:model="kind"
                            :label="__('Category')"
                            required
                        >
                            @foreach ($this->subjectKinds as $subjectKind)
                                <flux:select.option :value="$subjectKind->value" wire:key="subject-kind-{{ $subjectKind->value }}">
                                    {{ $subjectKind->label() }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                </div>

                <div class="flex justify-end gap-2">
                    <flux:button variant="filled" type="button" wire:click="cancel">
                        {{ __('Cancel') }}
                    </flux:button>

                    <flux:button variant="primary" type="submit" data-test="save-subject-button">
                        {{ $editingId !== null ? __('Update subject') : __('Save subject') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>
    @endif
</div>