<div class="flex flex-col gap-5">
    @php
        $schoolId = $this->school->id;
        $todayStr = $this->todayStr;
        $selectedDate = $this->selectedDate;
        $selectedDay = $this->selectedDay;
        $academicYear = $this->dayContext['academic_year'];
        $rows = $this->filteredAbsentees;
        $statusCounts = $this->statusCounts;
        $canViewStudents = $this->canViewStudents;
        $columnCount = $canViewStudents ? 6 : 5;
    @endphp

    <flux:card>
        <div class="flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
            <div class="flex w-full items-center gap-2 md:w-auto">
                <flux:button
                    icon="chevron-left"
                    wire:click="shiftDate(-1)"
                    :aria-label="__('Previous day')"
                    data-test="absentees-previous-day"
                />
                <div class="flex-1 md:w-44 md:flex-none">
                    <x-date-picker
                        wire:model.live="date"
                        :max="$todayStr"
                        :clearable="false"
                        :aria-label="__('Absentee date')"
                        data-test="absentees-date-picker"
                    />
                </div>
                <flux:button
                    icon="chevron-right"
                    wire:click="shiftDate(1)"
                    :disabled="$selectedDate >= $todayStr"
                    :aria-label="__('Next day')"
                    data-test="absentees-next-day"
                />
            </div>

            @if ($this->showsClassSectionFilters)
                <div class="w-full md:w-48">
                    <flux:select wire:model.live="classFilter" :aria-label="__('Filter by class')" data-test="absentees-class-filter">
                        <flux:select.option value="">{{ __('All classes') }}</flux:select.option>
                        @foreach ($this->classOptions as $classOption)
                            <flux:select.option :value="$classOption->id" wire:key="absentees-class-{{ $classOption->id }}">
                                {{ $classOption->name }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <div class="w-full md:w-48">
                    <flux:select
                        wire:model.live="sectionFilter"
                        wire:key="absentees-section-filter-{{ $this->classFilter }}"
                        :disabled="$this->classSectionOptions->isEmpty()"
                        :aria-label="__('Filter by section')"
                        data-test="absentees-section-filter"
                    >
                        <flux:select.option value="">{{ __('All sections') }}</flux:select.option>
                        @foreach ($this->classSectionOptions as $sectionOption)
                            <flux:select.option :value="$sectionOption->id" wire:key="absentees-section-{{ $sectionOption->id }}">
                                {{ $sectionOption->name }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            @endif

            <div class="w-full md:w-48">
                <flux:select wire:model.live="statusFilter" :aria-label="__('Filter by status')" data-test="absentees-status-filter">
                    <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                    @foreach (\App\Enums\AttendanceStatus::notPresentCases() as $statusOption)
                        <flux:select.option :value="$statusOption->value" wire:key="absentees-status-{{ $statusOption->value }}">
                            {{ $statusOption->label() }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->hasActiveFilters)
                <div class="w-full md:w-auto">
                    <flux:button wire:click="resetFilters" icon="arrow-path" class="w-full md:w-auto text-zinc-700 dark:text-zinc-300 font-normal" data-test="reset-absentee-filters">{{ __('Reset') }}</flux:button>
                </div>
            @endif
        </div>

        @if ($academicYear !== null)
            <div class="mt-5 flex flex-wrap items-center gap-2" data-test="absentees-summary">
                @foreach (\App\Enums\AttendanceStatus::notPresentCases() as $statusOption)
                    <flux:badge :color="$statusOption->badgeColor()" size="sm" class="flex gap-1" wire:key="absentees-count-{{ $statusOption->value }}" data-test="absentees-count-{{ $statusOption->value }}">
                        <span aria-hidden="true">&#9679;</span> {{ $statusOption->label() }} {{ number_format($statusCounts[$statusOption->value] ?? 0) }}
                    </flux:badge>
                @endforeach
            </div>
        @endif

        <flux:table class="mt-5" data-test="absentees-table">
            <flux:table.columns>
                <flux:table.column>{{ __('Student') }}</flux:table.column>
                <flux:table.column>{{ __('Section') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column>{{ __('Remark') }}</flux:table.column>
                <flux:table.column>{{ __('Absent streak') }}</flux:table.column>
                @if ($canViewStudents)
                    <flux:table.column>{{ __('Primary guardian') }}</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($rows as $row)
                    <flux:table.row :key="'absentee-'.$row['enrollment_id']" data-test="absentee-row-{{ $row['enrollment_id'] }}">
                        <flux:table.cell>
                            <div class="flex items-center gap-2">
                                <flux:avatar size="sm" :src="\App\Models\Student::photoUrlFor($row['photo_path'])" :name="$row['student_name']" :initials="$row['initials']" color="auto" />
                                <div class="flex min-w-0 flex-col">
                                    @if ($canViewStudents)
                                        <flux:link :href="route('students.show', ['school' => $schoolId, 'student' => $row['student_id']])" wire:navigate variant="subtle" data-test="absentee-student-link-{{ $row['enrollment_id'] }}">
                                            {{ $row['student_name'] }}
                                        </flux:link>
                                    @else
                                        <span class="font-medium">{{ $row['student_name'] }}</span>
                                    @endif
                                    @if ($row['roll_number'] !== null)
                                        <flux:text class="text-xs">{{ __('Roll no. :number', ['number' => $row['roll_number']]) }}</flux:text>
                                    @endif
                                </div>
                            </div>
                        </flux:table.cell>
                        <flux:table.cell>{{ $row['section_label'] }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge :color="$row['status']->badgeColor()" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ $row['status']->label() }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell>
                            @if (filled($row['remark']))
                                <span class="block max-w-xs truncate" title="{{ $row['remark'] }}">{{ $row['remark'] }}</span>
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($row['absent_streak'] >= 2)
                                <flux:badge color="rose" size="sm" data-test="absent-streak-{{ $row['enrollment_id'] }}">
                                    {{ trans_choice(':count day in a row|:count days in a row', $row['absent_streak'], ['count' => $row['absent_streak']]) }}
                                </flux:badge>
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                        @if ($canViewStudents)
                            <flux:table.cell>
                                @if ($row['guardian_name'] !== null)
                                    <div class="flex flex-col gap-0.5">
                                        <span>{{ $row['guardian_name'] }}</span>
                                        @if ($row['guardian_mobile'] !== null)
                                            <flux:link :href="'tel:'.$row['guardian_mobile']" variant="subtle" class="inline-flex items-center gap-1.5 text-sm" data-test="absentee-guardian-mobile-{{ $row['enrollment_id'] }}">
                                                <flux:icon.phone variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                                {{ $row['guardian_mobile'] }}
                                            </flux:link>
                                        @endif
                                    </div>
                                @else
                                    <flux:text>—</flux:text>
                                @endif
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-absentees'" data-test="empty-absentees-row">
                        <flux:table.cell :colspan="$columnCount" align="center">
                            @if ($academicYear === null)
                                {{ __('No academic year covers :date.', ['date' => $selectedDay->format('d/m/Y')]) }}
                            @elseif ($this->absentees !== [])
                                {{ __('No student matches these filters.') }}
                            @else
                                {{ __('No absent, late, half-day, or leave students on :date.', ['date' => $selectedDay->format('d/m/Y')]) }}
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>
</div>
