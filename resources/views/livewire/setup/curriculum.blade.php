<div class="mx-auto flex w-full max-w-5xl flex-1 flex-col gap-6 py-4">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div class="space-y-1">
            <flux:heading size="xl">{{ __('Class curriculum') }}</flux:heading>
            <flux:subheading>{{ __('Assign subjects to each class and configure optional status and report order.') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($this->canManageCurriculum)
                <flux:button
                    variant="primary"
                    wire:click="saveCurriculum"
                    data-test="save-curriculum-button"
                >
                    {{ __('Save curriculum') }}
                </flux:button>
            @endif
        </div>
    </div>

    <flux:card class="space-y-6 p-6">
        @if ($this->activeClasses->isEmpty())
            <div class="py-10 text-center">
                <flux:heading>{{ __('No active classes available') }}</flux:heading>
                <flux:text class="mt-1">
                    {{ __('Create or activate at least one class before assigning curriculum subjects.') }}
                </flux:text>
            </div>
        @elseif ($this->activeSubjects->isEmpty())
            <div class="py-10 text-center">
                <flux:heading>{{ __('No active subjects available') }}</flux:heading>
                <flux:text class="mt-1">
                    {{ __('Add active subjects in the Subjects tab before configuring a class curriculum.') }}
                </flux:text>
            </div>
        @else
            <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div class="w-full max-w-xs">
                    <flux:select
                        wire:model.live="selectedClassId"
                        :label="__('Class')"
                        data-test="curriculum-class-select"
                    >
                        @foreach ($this->activeClasses as $classOption)
                            <flux:select.option :value="$classOption->id" wire:key="curriculum-class-{{ $classOption->id }}">
                                {{ $classOption->name }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            </div>

            @if ($errors->any())
                <flux:callout
                    variant="danger"
                    icon="exclamation-triangle"
                    :heading="$errors->first()"
                />
            @endif

            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Include') }}</flux:table.column>
                    <flux:table.column>{{ __('Subject') }}</flux:table.column>
                    <flux:table.column>{{ __('Category') }}</flux:table.column>
                    @if ($this->canManageCurriculum)
                        <flux:table.column>{{ __('Optional') }}</flux:table.column>
                        <flux:table.column>{{ __('Report order') }}</flux:table.column>
                    @endif
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->activeSubjects as $subject)
                        <flux:table.row :key="$subject->id">
                            <flux:table.cell>
                                @if ($this->canManageCurriculum)
                                    <flux:checkbox
                                        wire:model="curriculumRows.{{ $subject->id }}.enabled"
                                        :aria-label="__('Include :subject', ['subject' => $subject->name])"
                                        data-test="curriculum-enable-{{ $subject->id }}"
                                    />
                                @else
                                    @if ($this->curriculumRows[$subject->id]['enabled'] ?? false)
                                        <flux:badge color="green" size="sm">{{ __('Included') }}</flux:badge>
                                    @else
                                        <flux:badge color="zinc" size="sm">{{ __('Not included') }}</flux:badge>
                                    @endif
                                @endif
                            </flux:table.cell>

                            <flux:table.cell variant="strong">
                                <div>{{ $subject->name }}</div>
                                @if ($subject->code !== null)
                                    <div class="text-xs font-normal text-zinc-500">{{ $subject->code }}</div>
                                @endif
                            </flux:table.cell>

                            <flux:table.cell>
                                <flux:badge
                                    :color="$subject->kind === \App\Enums\SubjectKind::Scholastic ? 'sky' : 'purple'"
                                    size="sm"
                                >
                                    {{ $subject->kind->label() }}
                                </flux:badge>
                            </flux:table.cell>

                            @if ($this->canManageCurriculum)
                                <flux:table.cell>
                                    <flux:switch
                                        wire:model="curriculumRows.{{ $subject->id }}.is_optional"
                                        :aria-label="__('Optional :subject', ['subject' => $subject->name])"
                                        data-test="curriculum-optional-{{ $subject->id }}"
                                    />
                                </flux:table.cell>

                                <flux:table.cell class="w-32">
                                    <flux:input
                                        wire:model="curriculumRows.{{ $subject->id }}.sort_order"
                                        type="number"
                                        min="0"
                                        max="200"
                                        :aria-label="__('Order for :subject', ['subject' => $subject->name])"
                                        data-test="curriculum-order-{{ $subject->id }}"
                                    />
                                </flux:table.cell>
                            @endif
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </flux:card>
</div>