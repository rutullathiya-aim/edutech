<div class="flex flex-col gap-5">
    <flux:heading class="text-xl">{{ __('Exams') }}</flux:heading>

    @if ($this->isSelectedYearClosed)
        <flux:callout
            variant="warning"
            icon="lock-closed"
            :heading="__('Closed academic year')"
            :text="__('Exams in a closed academic year are read-only.')"
            data-test="closed-year-notice"
        />
    @endif

    <flux:card>
        @if ($this->academicYears->isNotEmpty())
            <div class="mb-5 flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
                <div class="w-full md:w-48">
                    <flux:select
                        wire:model.live="academic_year_id"
                        :aria-label="__('Academic year')"
                        data-test="exam-year-selector"
                    >
                        @foreach ($this->academicYears as $year)
                            <flux:select.option :value="$year->id" wire:key="exam-year-{{ $year->id }}">
                                {{ $year->name }}@if ($year->is_current) ({{ __('Current') }})@elseif ($year->isClosed()) ({{ __('Closed') }})@endif
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                @if ($this->canCreate && $this->selectedAcademicYear && ! $this->isSelectedYearClosed)
                    <div class="w-full md:w-auto md:ml-auto">
                        <flux:button
                            variant="primary"
                            icon="plus"
                            wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Exams\ExamFormModal::OPEN_CREATE_EVENT) }}, { academicYearId: {{ \Illuminate\Support\Js::from($this->selectedAcademicYear->id) }} })"
                            class="w-full md:w-auto"
                            data-test="add-exam-button"
                        >
                            {{ __('Add exam') }}
                        </flux:button>
                    </div>
                @endif
            </div>
        @endif

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Exam') }}</flux:table.column>
                <flux:table.column>{{ __('Term') }}</flux:table.column>
                <flux:table.column>{{ __('Classes') }}</flux:table.column>
                <flux:table.column>{{ __('Dates') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column align="end"><span class="sr-only">{{ __('Open') }}</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->exams as $exam)
                    @php($examUrl = route('exams.show', ['school' => $exam->school_id, 'exam' => $exam->id]))
                    @php($classNames = $exam->examClassesInClassOrder()->map(fn ($examClass) => $examClass->schoolClass->name))
                    <flux:table.row :key="$exam->id" data-test="exam-row-{{ $exam->id }}">
                        <flux:table.cell variant="strong">
                            <a href="{{ $examUrl }}" wire:navigate class="hover:underline">{{ $exam->name }}</a>
                        </flux:table.cell>
                        <flux:table.cell>{{ $exam->term?->label() ?? '—' }}</flux:table.cell>
                        <flux:table.cell class="max-w-xs">
                            <span class="block truncate" title="{{ $classNames->implode(', ') }}">
                                {{ $classNames->take(4)->implode(', ') }}@if ($classNames->count() > 4) {{ __('+:count more', ['count' => $classNames->count() - 4]) }}@endif
                            </span>
                        </flux:table.cell>
                        <flux:table.cell class="whitespace-nowrap">
                            @if ($exam->papers_min_exam_date !== null)
                                <flux:text class="inline-flex items-center gap-1.5">
                                    <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                    {{ \App\Support\IndianDate::format($exam->papers_min_exam_date) }}@if ($exam->papers_max_exam_date !== $exam->papers_min_exam_date) – {{ \App\Support\IndianDate::format($exam->papers_max_exam_date) }}@endif
                                </flux:text>
                            @elseif ($exam->papers_count === 0)
                                <span class="text-zinc-500 dark:text-zinc-400">{{ __('No papers yet') }}</span>
                            @else
                                <span class="text-zinc-500 dark:text-zinc-400">{{ __('Dates not set') }}</span>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($exam->isLocked())
                                <flux:badge color="zinc" size="sm" icon="lock-closed">{{ __('Locked') }}</flux:badge>
                            @else
                                <flux:badge color="green" size="sm">{{ __('Open') }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:button size="sm" variant="ghost" icon-trailing="chevron-right" :href="$examUrl" wire:navigate data-test="open-exam-{{ $exam->id }}">
                                {{ __('Open') }}
                            </flux:button>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row :key="'empty-exams'" data-test="empty-exams-row">
                        <flux:table.cell colspan="6" align="center">
                            {{ $this->selectedAcademicYear ? __('No exams in this academic year yet') : __('Add an academic year first') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @if ($this->canCreate)
        <livewire:exams.exam-form-modal :key="'exam-form-modal'" />
    @endif
</div>
