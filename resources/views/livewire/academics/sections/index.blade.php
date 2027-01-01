<div class="flex flex-col gap-5">
    @php
        $sections = $this->filteredSections;
        $canManageRows = $this->canActOnRows && ! $this->isSelectedYearClosed;
        $canViewStaff = $this->canViewStaff;
        $rowActions = $this->rowActions;
        $classTeacherMemberships = $this->classTeacherMemberships;
        $columnCount = $canManageRows ? 6 : 5;
    @endphp

    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <flux:heading class="text-xl">{{ __('Sections') }}</flux:heading>

        @if ($this->academicYears->isNotEmpty())
            <div class="min-w-48">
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

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
            <div class="w-full md:w-64">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Search section, class, or room...')"
                    :aria-label="__('Search sections')"
                    icon="magnifying-glass"
                    clearable
                    data-test="sections-search"
                />
            </div>

            <div class="w-full md:w-48">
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
                    <flux:button variant="primary" wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\Sections\SectionFormModal::OPEN_CREATE_EVENT) }}, { academicYearId: {{ \Illuminate\Support\Js::from($this->selectedAcademicYear->id) }} })" icon="plus" class="w-full md:w-auto" data-test="add-section-button">{{ __('Add section') }}</flux:button>
                </div>
            @endif
        </div>

        <flux:table class="mt-5">
            <flux:table.columns>
                <flux:table.column>{{ __('Class') }}</flux:table.column>
                <flux:table.column>{{ __('Section') }}</flux:table.column>
                <flux:table.column>{{ __('Room') }}</flux:table.column>
                <flux:table.column>{{ __('Students') }}</flux:table.column>
                <flux:table.column>{{ __('Class teacher') }}</flux:table.column>
                @if ($canManageRows)
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($sections as $section)
                    @php
                        $teacherMembership = $section->class_teacher_user_id !== null
                            ? ($classTeacherMemberships[$section->class_teacher_user_id] ?? null)
                            : null;
                        $teacherDisabled = $section->class_teacher_user_id !== null && ! ($teacherMembership['is_active'] ?? false);
                        $teacherProfileUrl = $canViewStaff && ($teacherMembership['staff_membership_id'] ?? null) !== null
                            ? route('staff.show', ['school' => $section->school_id, 'membership' => $teacherMembership['staff_membership_id']])
                            : null;
                    @endphp
                    <flux:table.row :key="$section->id" data-test="section-row-{{ $section->id }}">
                        <flux:table.cell variant="strong">
                            <div class="flex items-center gap-2">
                                <span>{{ $section->schoolClass->name }}</span>
                                @if ($section->schoolClass->isInactive())
                                    <flux:badge color="zinc" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ __('Inactive') }}</flux:badge>
                                @endif
                            </div>
                        </flux:table.cell>
                        <flux:table.cell variant="strong">
                            {{ $section->name }}
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($section->room !== null)
                                {{ $section->room }}
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell data-test="section-students-{{ $section->id }}">{{ number_format($section->students_count ?? 0) }}</flux:table.cell>
                        <flux:table.cell>
                            <div class="flex flex-wrap items-center gap-2">
                                @if ($section->classTeacher !== null && $teacherProfileUrl !== null)
                                    <flux:link
                                        :href="$teacherProfileUrl"
                                        wire:navigate
                                        variant="subtle"
                                        class="inline-flex items-center gap-2"
                                        data-test="view-section-teacher-{{ $section->id }}"
                                    >
                                        <flux:avatar size="sm" :src="$section->classTeacher->avatarUrl()" :name="$section->classTeacher->name" :initials="$section->classTeacher->initials()" color="auto" />
                                        <span>{{ $section->classTeacher->name }}</span>
                                    </flux:link>
                                @elseif ($section->classTeacher !== null)
                                    <div class="flex items-center gap-2">
                                        <flux:avatar size="sm" :src="$section->classTeacher->avatarUrl()" :name="$section->classTeacher->name" :initials="$section->classTeacher->initials()" color="auto" />
                                        <span>{{ $section->classTeacher->name }}</span>
                                    </div>
                                @else
                                    <flux:text>{{ __('Not assigned') }}</flux:text>
                                @endif

                                @if ($teacherDisabled)
                                    <flux:badge color="amber" size="sm" class="flex gap-1" data-test="teacher-disabled-badge-{{ $section->id }}">
                                        <span aria-hidden="true">&#9679;</span> {{ __('Disabled') }}
                                    </flux:badge>
                                @endif
                            </div>
                        </flux:table.cell>

                        @if ($canManageRows)
                            @php($rowActionFlags = $rowActions[$section->id] ?? ['update' => false, 'delete' => false])
                            @php($canUpdateSection = $rowActionFlags['update'])
                            @php($canDeleteSection = $rowActionFlags['delete'])
                            <flux:table.cell align="end">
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
                                                    wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Academics\Sections\SectionFormModal::OPEN_EDIT_EVENT) }}, { sectionId: {{ \Illuminate\Support\Js::from($section->id) }} })"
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
                        <flux:table.cell :colspan="$columnCount" align="center">
                            {{ __('No section found') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if ($this->canManage)
        <livewire:academics.sections.section-form-modal :key="'section-form-modal'" />
    @endif

    @if ($this->canManage && $this->selectedAcademicYear && ! $this->isSelectedYearClosed)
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
                            <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="delete">{{ __('Cancel') }}</flux:button>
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
