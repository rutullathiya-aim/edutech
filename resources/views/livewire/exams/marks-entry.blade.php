<div class="flex flex-col gap-5">
    <flux:heading class="text-xl">{{ __('My marks entry') }}</flux:heading>

    @if ($this->isSelectedYearClosed)
        <flux:callout
            variant="warning"
            icon="lock-closed"
            :heading="__('Closed academic year')"
            :text="__('Marks in a closed academic year are read-only.')"
            data-test="marks-entry-closed-year-notice"
        />
    @endif

    @if ($this->academicYears->isNotEmpty())
        <flux:card>
            <div class="flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
                <div class="w-full md:w-48">
                    <flux:select
                        wire:model.live="academic_year_id"
                        :aria-label="__('Academic year')"
                        data-test="marks-entry-year-selector"
                    >
                        @foreach ($this->academicYears as $year)
                            <flux:select.option :value="$year->id" wire:key="marks-entry-year-{{ $year->id }}">
                                {{ $year->name }}@if ($year->is_current) ({{ __('Current') }})@elseif ($year->isClosed()) ({{ __('Closed') }})@endif
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <flux:text class="text-sm md:max-w-2xl">{{ __('Papers of the sections you are class teacher of. Open one to enter its marks.') }}</flux:text>
            </div>
        </flux:card>
    @endif

    @forelse ($this->entryGroups as $group)
        @php
            $exam = $group['exam'];
            $isExamOpen = ! $exam->isLocked() && ! $this->isSelectedYearClosed;
        @endphp
        <flux:card wire:key="marks-entry-exam-{{ $exam->id }}" class="space-y-4" data-test="marks-entry-exam-{{ $exam->id }}">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex flex-wrap items-center gap-2">
                    <flux:heading size="lg">{{ $exam->name }}</flux:heading>
                    @if ($exam->term !== null)
                        <flux:badge size="sm" color="blue">{{ $exam->term->label() }}</flux:badge>
                    @endif
                    @if ($exam->isLocked())
                        <flux:badge size="sm" color="zinc" icon="lock-closed">{{ __('Locked') }}</flux:badge>
                    @endif
                </div>

                @if ($group['resultSections'] !== [])
                    <div class="flex flex-wrap gap-2">
                        @foreach ($group['resultSections'] as $resultSection)
                            <flux:button
                                size="sm"
                                icon="document-chart-bar"
                                :href="route('exams.results', ['school' => $exam->school_id, 'exam' => $exam->id, 'section' => $resultSection->id])"
                                wire:navigate
                                wire:key="marks-entry-results-{{ $exam->id }}-{{ $resultSection->id }}"
                                data-test="marks-entry-results-{{ $exam->id }}-{{ $resultSection->id }}"
                            >
                                {{ __('Results · :section', ['section' => $resultSection->schoolClass->name.' – '.$resultSection->name]) }}
                            </flux:button>
                        @endforeach
                    </div>
                @endif
            </div>

            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Class') }}</flux:table.column>
                    <flux:table.column>{{ __('Subject') }}</flux:table.column>
                    <flux:table.column>{{ __('Date') }}</flux:table.column>
                    <flux:table.column>{{ __('Students done') }}</flux:table.column>
                    <flux:table.column align="end"><span class="sr-only">{{ __('Open') }}</span></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($group['rows'] as $row)
                        @php
                            $section = $row['section'];
                            $paper = $row['paper'];
                            $isDone = $row['total'] > 0 && $row['entered'] >= $row['total'];
                            $percent = $row['total'] > 0 ? min(100, (int) round($row['entered'] / $row['total'] * 100)) : 0;
                        @endphp
                        <flux:table.row
                            :key="$exam->id.'-'.$section->id.'-'.$paper->id"
                            data-test="marks-entry-row-{{ $section->id }}-{{ $paper->id }}"
                        >
                            <flux:table.cell variant="strong">{{ $section->schoolClass->name }} – {{ $section->name }}</flux:table.cell>
                            <flux:table.cell>{{ $paper->subject->name }}</flux:table.cell>
                            <flux:table.cell class="whitespace-nowrap">
                                @if ($paper->exam_date !== null)
                                    <flux:text class="inline-flex items-center gap-1.5">
                                        <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                        {{ \App\Support\IndianDate::format($paper->exam_date) }}
                                    </flux:text>
                                @else
                                    <span class="text-zinc-500 dark:text-zinc-400">{{ __('Not set') }}</span>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="flex items-center gap-3">
                                    <div class="h-1.5 w-24 overflow-hidden rounded-full bg-zinc-200 dark:bg-white/10" aria-hidden="true">
                                        <div class="h-full rounded-full {{ $isDone ? 'bg-emerald-500' : 'bg-amber-500' }}" style="width: {{ $percent }}%"></div>
                                    </div>
                                    <span class="text-sm tabular-nums text-zinc-700 dark:text-zinc-300" data-test="marks-entry-progress-{{ $section->id }}-{{ $paper->id }}">
                                        {{ __(':entered of :total', ['entered' => $row['entered'], 'total' => $row['total']]) }}
                                    </span>
                                </div>
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:button
                                    size="sm"
                                    :variant="$isExamOpen && ! $isDone ? 'primary' : 'ghost'"
                                    icon-trailing="chevron-right"
                                    :href="route('exams.marks', ['school' => $exam->school_id, 'exam' => $exam->id, 'section' => $section->id, 'paper' => $paper->id])"
                                    wire:navigate
                                    data-test="open-marks-{{ $section->id }}-{{ $paper->id }}"
                                >
                                    {{ $isExamOpen ? __('Enter marks') : __('View') }}
                                </flux:button>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </flux:card>
    @empty
        <flux:card>
            <div class="py-10 text-center" data-test="marks-entry-empty">
                <flux:heading>{{ __('No marks to enter') }}</flux:heading>
                <flux:text class="mt-1">
                    @if ($this->selectedAcademicYear === null)
                        {{ __('No academic year has been set up yet.') }}
                    @else
                        {{ __('Papers appear here for the sections you are class teacher of.') }}
                    @endif
                </flux:text>
                @if ($this->canViewSetup && $this->selectedAcademicYear !== null)
                    <flux:text class="mt-1">{{ __('To enter marks for any class, open the exam from the Exams tab.') }}</flux:text>
                @endif
            </div>
        </flux:card>
    @endforelse
</div>
