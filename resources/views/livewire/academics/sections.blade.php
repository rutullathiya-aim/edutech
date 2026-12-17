<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <flux:heading class="!text-xl">{{ __('Sections') }}</flux:heading>

        @if ($this->academicYears->isNotEmpty())
            <div class="min-w-48">
                <flux:select
                    wire:model.live="academic_year_id"
                    data-test="section-year-selector"
                >
                    @foreach ($this->academicYears as $year)
                        <flux:select.option :value="$year->id" wire:key="year-option-{{ $year->id }}">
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
            :text="__('Sections in a closed academic year are read-only and cannot be added, edited, or deleted.')"
            data-test="closed-year-notice"
        />
    @endif

    @if ($errors->has('academic_year_id'))
        <flux:callout
            variant="danger"
            icon="exclamation-triangle"
            :heading="$errors->first('academic_year_id')"
            data-test="section-year-error"
        />
    @endif

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-4">
            <div class="w-full md:w-72">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search section, class, or room...')"
                    icon="magnifying-glass"
                    clearable
                    data-test="sections-search"
                />
            </div>

            <div class="w-full md:w-72">
                <flux:select
                    wire:model.live="classFilter"
                    :aria-label="__('Filter by class')"
                    data-test="sections-class-filter"
                >
                    <flux:select.option value="">{{ __('All classes') }}</flux:select.option>
                    @foreach ($this->filterClasses as $classFilterOption)
                        <flux:select.option :value="$classFilterOption->id" wire:key="sections-filter-class-{{ $classFilterOption->id }}">
                            {{ $classFilterOption->name }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->hasActiveFilters)
                <div class="w-full md:w-auto">
                    <flux:button wire:click="resetFilters" icon="arrow-path" class="w-full md:w-auto text-zinc-700 dark:text-zinc-300 font-normal" data-test="reset-sections-filters">{{ __('Reset') }}</flux:button>
                </div>
            @endif

            @if ($this->canCreate && $this->selectedAcademicYear && ! $this->isSelectedYearClosed)
                <div class="w-full md:w-auto md:ml-auto">
                    <flux:button variant="primary" wire:click="openCreateModal" icon="plus" class="w-full md:w-auto" data-test="add-section-button">{{ __('Add section') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Class') }}</flux:table.column>
                <flux:table.column>{{ __('Section') }}</flux:table.column>
                <flux:table.column>{{ __('Room') }}</flux:table.column>
                <flux:table.column>{{ __('Capacity') }}</flux:table.column>
                <flux:table.column>{{ __('Class teacher') }}</flux:table.column>
                @if ($this->canActOnRows && ! $this->isSelectedYearClosed)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->filteredSections as $section)
                    @php($teacherDisabled = $section->class_teacher_user_id !== null && ! in_array($section->class_teacher_user_id, $this->activeClassTeacherUserIds, true))
                    <flux:table.row :key="$section->id" data-test="section-row-{{ $section->id }}">
                        <flux:table.cell variant="strong">
                            <div class="flex items-center gap-2">
                                <span>{{ $section->schoolClass->name }}</span>
                                @if ($section->schoolClass->isInactive())
                                    <flux:badge color="zinc" size="sm">{{ __('Inactive') }}</flux:badge>
                                @endif
                            </div>
                        </flux:table.cell>
                        <flux:table.cell variant="strong">{{ $section->name }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($section->room !== null)
                                {{ $section->room }}
                            @else
                                <flux:text variant="subtle" inline>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($section->capacity !== null)
                                {{ $section->capacity }}
                            @else
                                <flux:text variant="subtle" inline>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            <div class="flex flex-wrap items-center gap-2">
                                @if ($section->classTeacher !== null)
                                    <div class="flex items-center gap-2.5">
                                        <flux:avatar size="sm" :src="$section->classTeacher->avatarUrl()" :name="$section->classTeacher->name" color="auto" />
                                        <span>{{ $section->classTeacher->name }}</span>
                                    </div>
                                @else
                                    <flux:text variant="subtle" inline>—</flux:text>
                                @endif

                                @if ($teacherDisabled)
                                    <flux:badge color="amber" size="sm" data-test="teacher-disabled-badge-{{ $section->id }}">
                                        {{ __('Disabled') }}
                                    </flux:badge>
                                @endif
                            </div>
                        </flux:table.cell>

                        @if ($this->canActOnRows && ! $this->isSelectedYearClosed)
                            <flux:table.cell align="end">
                                @php($canUpdateSection = auth()->user()?->can('update', $section) ?? false)
                                @php($canDeleteSection = auth()->user()?->can('delete', $section) ?? false)

                                @if ($canUpdateSection || $canDeleteSection)
                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button
                                            size="sm"
                                            variant="ghost"
                                            icon="ellipsis-vertical"
                                            :aria-label="__('Actions for section :class - :name', ['class' => $section->schoolClass->name, 'name' => $section->name])"
                                            data-test="section-actions-{{ $section->id }}"
                                        />

                                        <flux:menu>
                                            @if ($canUpdateSection)
                                                <flux:menu.item
                                                    icon="pencil-square"
                                                    wire:click="openEditModal({{ \Illuminate\Support\Js::from($section->id) }})"
                                                    data-test="edit-section-{{ $section->id }}"
                                                >
                                                    {{ __('Edit') }}
                                                </flux:menu.item>
                                            @endif

                                            @if ($canUpdateSection && $canDeleteSection)
                                                <flux:menu.separator />
                                            @endif

                                            @if ($canDeleteSection)
                                                <flux:menu.item
                                                    variant="danger"
                                                    icon="trash"
                                                    wire:click="confirmDelete({{ \Illuminate\Support\Js::from($section->id) }})"
                                                    data-test="delete-section-{{ $section->id }}"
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
                    <flux:table.row :key="'empty-sections'" data-test="empty-sections-row">
                        <flux:table.cell :colspan="($this->canActOnRows && ! $this->isSelectedYearClosed) ? 6 : 5" align="center">
                            {{ __('No section found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if (($this->canManage || $this->canDelete) && $this->selectedAcademicYear && ! $this->isSelectedYearClosed)
        <flux:modal
            name="section-form-modal"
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
                            {{ $editingId !== null ? __('Edit section') : __('Add section') }}
                        </flux:heading>
                        <flux:subheading>
                            {{ __('Configure the section under :year.', ['year' => $this->selectedAcademicYear?->name ?? '']) }}
                        </flux:subheading>
                    </div>

                    <div class="flex flex-col gap-4">
                        <div>
                            <flux:select
                                wire:model="form.class_id"
                                :label="__('Class')"
                                :placeholder="__('Select class')"
                                :disabled="$isIdentityLocked"
                                required
                                data-test="section-class-select"
                            >
                                @if (is_string($editingOriginalClassId) && $editingOriginalClassId !== '' && ! $this->activeClasses->contains('id', $editingOriginalClassId))
                                    <flux:select.option :value="$editingOriginalClassId" wire:key="class-option-{{ $editingOriginalClassId }}">
                                        {{ $editingOriginalClassName }} ({{ __('Inactive') }})
                                    </flux:select.option>
                                @endif
                                @foreach ($this->activeClasses as $classOption)
                                    <flux:select.option :value="$classOption->id" wire:key="class-option-{{ $classOption->id }}">
                                        {{ $classOption->name }}
                                    </flux:select.option>
                                @endforeach
                            </flux:select>

                            @if ($isIdentityLocked)
                                <flux:text class="mt-2 text-xs" data-test="identity-locked-hint">{{ __('Class and section name are locked because student enrollments or attendance records already exist.') }}</flux:text>
                            @endif
                        </div>

                        <flux:input
                            wire:model="form.name"
                            :label="__('Section name')"
                            type="text"
                            placeholder="A"
                            :disabled="$isIdentityLocked"
                            required
                            data-test="section-name-input"
                        />

                        <div class="grid gap-4 sm:grid-cols-2">
                            <flux:input
                                wire:model="form.capacity"
                                :label="__('Capacity (optional)')"
                                type="number"
                                min="1"
                                max="200"
                                placeholder="40"
                                data-test="section-capacity-input"
                            />

                            <flux:input
                                wire:model="form.room"
                                :label="__('Room (optional)')"
                                type="text"
                                placeholder="Room 101"
                                data-test="section-room-input"
                            />
                        </div>

                        @if ($this->canAssignClassTeacher)
                            <flux:select
                                wire:model="form.class_teacher_user_id"
                                :label="__('Class teacher (optional)')"
                                data-test="section-class-teacher-select"
                            >
                                <flux:select.option value="">{{ __('Unassigned') }}</flux:select.option>

                                @if (
                                    is_string($editingOriginalClassTeacherId)
                                    && $editingOriginalClassTeacherId !== ''
                                    && ! in_array($editingOriginalClassTeacherId, $this->activeClassTeacherUserIds, true)
                                )
                                    <flux:select.option
                                        :value="$editingOriginalClassTeacherId"
                                        :selected="$this->form->class_teacher_user_id === $editingOriginalClassTeacherId"
                                        disabled
                                        wire:key="teacher-form-opt-disabled-{{ $editingOriginalClassTeacherId }}"
                                    >
                                        {{ $editingOriginalClassTeacherName }} ({{ __('Disabled') }})
                                    </flux:select.option>
                                @endif

                                @foreach ($this->activeClassTeacherCandidates as $candidate)
                                    @php($candidateRole = $this->activeClassTeacherRoleLabels[$candidate->user_id] ?? null)
                                    <flux:select.option
                                        :value="$candidate->user_id"
                                        wire:key="teacher-form-opt-{{ $candidate->user_id }}"
                                    >
                                        {{ $candidate->user?->name ?? '' }}@if ($candidateRole !== null) ({{ $candidateRole }})@endif
                                    </flux:select.option>
                                @endforeach
                            </flux:select>
                        @endif
                    </div>

                    <flux:error name="form.academic_year_id" />
                    <flux:error name="form.section" />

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
                            data-test="save-section-button"
                        >
                            {{ $editingId !== null ? __('Update section') : __('Save section') }}
                        </flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>

        <flux:modal
            name="delete-section-modal"
            wire:model="showDeleteModal"
            class="w-full max-w-md"
        >
            @if ($showDeleteModal)
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">
                            {{ $deletingLabel !== null ? __('Delete :section?', ['section' => $deletingLabel]) : __('Delete section?') }}
                        </flux:heading>
                        <flux:text class="mt-2">
                            {{ __('This will remove the section from the selected academic year. This cannot be undone.') }}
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
                            data-test="confirm-delete-section-button"
                        >
                            {{ __('Delete section') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>
    @endif
</div>
