<div class="flex flex-col gap-6">
    @php($sectionStats = $this->stats)

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" data-test="sections-stats">
        <x-dashboard.stat-card
            :label="__('Total sections')"
            :value="number_format($sectionStats['total_count'])"
            icon="squares-2x2"
            tone="violet"
            data-test="stat-total-sections"
        />

        <x-dashboard.stat-card
            :label="__('Assigned teachers')"
            :value="number_format($sectionStats['assigned_count'])"
            icon="user-check"
            tone="emerald"
            data-test="stat-assigned-teachers"
        />

        <x-dashboard.stat-card
            :label="__('Total capacity')"
            :value="number_format($sectionStats['total_capacity'])"
            icon="users"
            tone="sky"
            data-test="stat-total-capacity"
        />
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

    @if ($errors->has('class_teacher_user_id') || $errors->has('academic_year_id'))
        <flux:callout
            variant="danger"
            icon="exclamation-triangle"
            :heading="$errors->first('class_teacher_user_id') ?: $errors->first('academic_year_id')"
            data-test="section-teacher-error"
        />
    @endif

    <flux:card class="space-y-5 p-5">
        <div class="flex flex-col md:flex-row md:items-center gap-4 mb-6">
            <div class="w-full md:w-64">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search section, class, or room...')"
                    icon="magnifying-glass"
                    clearable
                    data-test="sections-search"
                />
            </div>

            @if ($this->academicYears->isNotEmpty())
                <div class="w-full md:w-60">
                    <flux:select
                        wire:model.live="academic_year_id"
                        :aria-label="__('Academic year')"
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

            <div class="w-full md:w-56">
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
                            @if ($this->canAssignClassTeacher && ! $this->isSelectedYearClosed)
                                <div class="flex flex-wrap items-center gap-2">
                                    <flux:select
                                        size="sm"
                                        wire:key="ct-{{ $section->id }}-{{ $section->class_teacher_user_id ?? 'none' }}-{{ $teacherSelectVersion }}"
                                        wire:change="assignClassTeacher(@js($section->id), $event.target.value)"
                                        data-test="assign-class-teacher-{{ $section->id }}"
                                    >
                                        <flux:select.option
                                            value=""
                                            :selected="$section->class_teacher_user_id === null"
                                        >
                                            {{ __('Unassigned') }}
                                        </flux:select.option>

                                        @if ($teacherDisabled && $section->classTeacher !== null)
                                            <flux:select.option
                                                :value="$section->class_teacher_user_id"
                                                selected
                                                disabled
                                            >
                                                {{ $section->classTeacher->name }} ({{ __('Disabled') }})
                                            </flux:select.option>
                                        @endif

                                        @foreach ($this->activeClassTeacherCandidates as $candidate)
                                            @php($candidateRole = $this->activeClassTeacherRoleLabels[$candidate->user_id] ?? null)
                                            <flux:select.option
                                                :value="$candidate->user_id"
                                                :selected="$section->class_teacher_user_id === $candidate->user_id"
                                                wire:key="teacher-opt-{{ $section->id }}-{{ $candidate->user_id }}"
                                            >
                                                {{ $candidate->user?->name ?? '' }}@if ($candidateRole !== null) ({{ $candidateRole }})@endif
                                            </flux:select.option>
                                        @endforeach
                                    </flux:select>

                                    @if ($teacherDisabled)
                                        <flux:badge color="amber" size="sm" data-test="teacher-disabled-badge-{{ $section->id }}">
                                            {{ __('Disabled') }}
                                        </flux:badge>
                                    @endif
                                </div>
                            @else
                                <div class="flex flex-wrap items-center gap-2">
                                    @if ($section->classTeacher !== null)
                                        <span>{{ $section->classTeacher->name }}</span>
                                    @else
                                        <flux:text variant="subtle" inline>—</flux:text>
                                    @endif

                                    @if ($teacherDisabled)
                                        <flux:badge color="amber" size="sm" data-test="teacher-disabled-badge-{{ $section->id }}">
                                            {{ __('Disabled') }}
                                        </flux:badge>
                                    @endif
                                </div>
                            @endif
                        </flux:table.cell>

                        @if ($this->canActOnRows && ! $this->isSelectedYearClosed)
                            <flux:table.cell align="end">
                                <div class="flex items-center justify-end gap-2">
                                    @can('update', $section)
                                        <flux:button
                                            size="sm"
                                            variant="primary"
                                            wire:click="openEditModal(@js($section->id))"
                                            :aria-label="__('Edit section :class - :name', ['class' => $section->schoolClass->name, 'name' => $section->name])"
                                            data-test="edit-section-{{ $section->id }}"
                                            icon="pencil-square"
                                        >
                                            {{ __('Edit') }}
                                        </flux:button>
                                    @endcan

                                    @can('delete', $section)
                                        <flux:button
                                            size="sm"
                                            variant="danger"
                                            wire:click="confirmDelete(@js($section->id))"
                                            :aria-label="__('Delete section :class - :name', ['class' => $section->schoolClass->name, 'name' => $section->name])"
                                            data-test="delete-section-{{ $section->id }}"
                                            icon="trash"
                                        >
                                            {{ __('Delete') }}
                                        </flux:button>
                                    @endcan
                                </div>
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-sections'" data-test="empty-sections-row">
                        <flux:table.cell :colspan="($this->canActOnRows && ! $this->isSelectedYearClosed) ? 6 : 5" align="center">
                            @if ($this->academicYears->isEmpty())
                                <flux:heading>{{ __('No academic years configured') }}</flux:heading>
                                <flux:text class="mt-1">
                                    {{ __('Create an academic year before configuring class sections.') }}
                                </flux:text>
                            @elseif ($this->hasActiveFilters)
                                <flux:heading>{{ __('No matching sections') }}</flux:heading>
                                <flux:text class="mt-1">{{ __('Try adjusting your search or filter.') }}</flux:text>
                            @else
                                <flux:heading>{{ __('No sections in :year yet', ['year' => $this->selectedAcademicYear?->name ?? __('this year')]) }}</flux:heading>
                                @if ($this->canCreate && $this->selectedAcademicYear && ! $this->isSelectedYearClosed)
                                    <flux:text class="mt-2" data-test="add-first-section-hint">{{ __('Add your first section') }}</flux:text>
                                @endif
                            @endif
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
            class="max-w-lg"
        >
            @if ($showFormModal)
                <form wire:submit="save" class="space-y-6">
                    <div>
                        <flux:heading size="lg">
                            {{ $editingId !== null ? __('Edit section') : __('Add section') }}
                        </flux:heading>
                        <flux:subheading>
                            {{ __('Configure the section under :year.', ['year' => $this->selectedAcademicYear?->name ?? '']) }}
                        </flux:subheading>
                    </div>

                    <div class="space-y-4">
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
                            :readonly="$isIdentityLocked"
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

                        <flux:error name="form.academic_year_id" />
                        <flux:error name="form.section" />
                    </div>

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button variant="primary" type="submit" data-test="save-section-button">
                            {{ $editingId !== null ? __('Update section') : __('Save section') }}
                        </flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>

        <flux:modal
            name="delete-section-modal"
            wire:model="showDeleteModal"
            class="max-w-md"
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

                        <flux:button variant="danger" type="button" wire:click="delete" data-test="confirm-delete-section-button">
                            {{ __('Delete section') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>
    @endif
</div>
