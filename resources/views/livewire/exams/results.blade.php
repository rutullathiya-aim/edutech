@php
    $exam = $this->exam;
    $section = $this->section;
    $results = $this->results;
    $papers = $results->papers;
    $students = $results->students;
    $sectionLabel = $section->schoolClass->name.' – '.$section->name;
    $isYearClosed = $exam->academicYear->isClosed();
    $isFinal = $exam->isLocked() || $isYearClosed;
    $hasResults = $papers->isNotEmpty() && $students->isNotEmpty();
@endphp

<div class="flex flex-col gap-5">
    <flux:breadcrumbs class="flex-wrap">
        <flux:breadcrumbs.item :href="$this->examsUrl" wire:navigate data-test="back-to-exams">
            {{ __('Exams') }}
        </flux:breadcrumbs.item>
        @if ($this->canViewSetup)
            <flux:breadcrumbs.item
                :href="route('exams.show', ['school' => $exam->school_id, 'exam' => $exam->id])"
                wire:navigate
                data-test="back-to-exam"
            >
                {{ $exam->name }}
            </flux:breadcrumbs.item>
        @else
            <flux:breadcrumbs.item>{{ $exam->name }}</flux:breadcrumbs.item>
        @endif
        <flux:breadcrumbs.item aria-current="page">{{ __('Results · :section', ['section' => $sectionLabel]) }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <flux:card>
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0 space-y-2">
                <flux:heading size="xl" level="1" data-test="results-heading">{{ __('Results · :section', ['section' => $sectionLabel]) }}</flux:heading>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <flux:badge size="sm" color="zinc">{{ $exam->name }}</flux:badge>
                    @if ($isFinal)
                        <flux:badge size="sm" color="zinc" icon="lock-closed" data-test="results-final-badge">{{ __('Final') }}</flux:badge>
                    @else
                        <flux:badge size="sm" color="amber" data-test="results-provisional-badge">{{ __('Provisional') }}</flux:badge>
                    @endif
                    <flux:text class="text-sm">
                        {{ $exam->academicYear->name }}
                        · {{ trans_choice('{1} :count student|[0,*] :count students', $students->count(), ['count' => $students->count()]) }}
                        · {{ trans_choice('{1} :count subject|[0,*] :count subjects', $papers->count(), ['count' => $papers->count()]) }}
                        · {{ __('Grades: :scale', ['scale' => $results->examClass->gradeScale->name]) }}
                    </flux:text>
                </div>
                @if ($exam->isLocked())
                    <flux:text class="text-xs" data-test="results-locked-by">
                        {{ __('Locked by :name on :time', ['name' => $exam->lockedBy?->name ?? __('Former staff member'), 'time' => \App\Support\IndianDate::formatDateTime($exam->locked_at)]) }}
                    </flux:text>
                @endif
            </div>

            @if ($hasResults)
                <flux:button icon="arrow-down-tray" wire:click="export" class="shrink-0" data-test="download-results-button">
                    {{ __('Download Excel') }}
                </flux:button>
            @endif
        </div>

        @if ($hasResults)
            <div class="mt-4 flex flex-wrap items-center gap-2 border-t border-zinc-200 pt-4 dark:border-white/10" data-test="results-summary">
                @foreach (\App\Enums\ExamResultStatus::cases() as $statusOption)
                    <flux:badge :color="$statusOption->badgeColor()" size="sm" wire:key="results-summary-{{ $statusOption->value }}" data-test="results-summary-{{ $statusOption->value }}">
                        <span aria-hidden="true">&#9679;</span> {{ $statusOption->label() }} {{ $results->countWithStatus($statusOption) }}
                    </flux:badge>
                @endforeach
            </div>
        @endif
    </flux:card>

    @if (! $isFinal)
        <flux:callout
            variant="secondary"
            icon="information-circle"
            :heading="__('These results are provisional')"
            :text="__('Marks can still change until the exam is locked.')"
            data-test="results-provisional-notice"
        />
    @endif

    @if ($papers->isEmpty())
        <flux:card>
            <div class="py-10 text-center" data-test="results-no-papers">
                <flux:heading>{{ __('No subjects yet') }}</flux:heading>
                <flux:text class="mt-1">{{ __(':class has no papers in this exam yet.', ['class' => $section->schoolClass->name]) }}</flux:text>
            </div>
        </flux:card>
    @elseif ($students->isEmpty())
        <flux:card>
            <div class="py-10 text-center" data-test="results-no-students">
                <flux:heading>{{ __('No students in this section') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Students enrolled in :section will appear here.', ['section' => $sectionLabel]) }}</flux:text>
            </div>
        </flux:card>
    @else
        <flux:card class="!p-0 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm" data-test="results-table">
                    <thead class="bg-zinc-50 text-xs font-medium text-zinc-500 dark:bg-white/5 dark:text-zinc-400">
                        <tr>
                            <th scope="col" class="w-16 px-4 py-2.5 text-start">{{ __('Roll no.') }}</th>
                            <th scope="col" class="px-4 py-2.5 text-start">{{ __('Student') }}</th>
                            @foreach ($papers as $paper)
                                <th scope="col" class="px-3 py-2.5 text-end whitespace-nowrap" wire:key="results-head-{{ $paper->id }}">
                                    <a
                                        href="{{ route('exams.marks', ['school' => $exam->school_id, 'exam' => $exam->id, 'section' => $section->id, 'paper' => $paper->id]) }}"
                                        wire:navigate
                                        class="text-zinc-700 underline decoration-zinc-300 underline-offset-4 transition hover:text-violet-700 hover:decoration-violet-400 dark:text-zinc-200 dark:decoration-white/20 dark:hover:text-violet-300"
                                        title="{{ __('Open :subject marks', ['subject' => $paper->subject->name]) }}"
                                        data-test="results-paper-link-{{ $paper->id }}"
                                    >{{ $paper->subject->name }}</a>
                                    <span class="font-normal text-zinc-400 dark:text-zinc-500">/ {{ $paper->maxMarks() }}</span>
                                </th>
                            @endforeach
                            <th scope="col" class="border-s border-zinc-200 px-3 py-2.5 text-end dark:border-white/10">{{ __('Total') }}</th>
                            <th scope="col" class="px-3 py-2.5 text-end">%</th>
                            <th scope="col" class="px-3 py-2.5 text-center">{{ __('Grade') }}</th>
                            <th scope="col" class="px-4 py-2.5 text-start">{{ __('Result') }}</th>
                        </tr>
                    </thead>

                    <tbody class="divide-y divide-zinc-200 dark:divide-white/10">
                        @foreach ($students as $student)
                            <tr wire:key="results-row-{{ $student->enrollmentId }}" data-test="results-row-{{ $student->enrollmentId }}">
                                <td class="px-4 py-2.5 tabular-nums text-zinc-500 dark:text-zinc-400">{{ $student->rollNumber ?? '—' }}</td>
                                <td class="px-4 py-2.5">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <flux:avatar size="sm" :src="\App\Models\Student::photoUrlFor($student->photoPath)" :name="$student->studentName" :initials="\App\Models\Student::initialsFor($student->studentName)" color="auto" />
                                        <span class="font-medium text-zinc-900 dark:text-white">{{ $student->studentName }}</span>
                                        @if ($student->hasLeft)
                                            <flux:badge size="sm" color="zinc">{{ __('Left') }}</flux:badge>
                                        @endif
                                    </div>
                                </td>

                                @foreach ($papers as $paper)
                                    @php
                                        $paperResult = $student->papers[$paper->id];
                                        $partsTitle = $paper->components->count() > 1
                                            ? $paper->components->map(fn ($component) => $component->name.' '.(($paperResult->cells[$component->id] ?? '') !== '' ? $paperResult->cells[$component->id] : '—'))->implode(' + ')
                                            : null;
                                    @endphp
                                    <td
                                        class="px-3 py-2.5 text-end whitespace-nowrap"
                                        @if ($partsTitle !== null) title="{{ $partsTitle }}" @endif
                                        wire:key="results-cell-{{ $student->enrollmentId }}-{{ $paper->id }}"
                                        data-test="results-paper-{{ $student->enrollmentId }}-{{ $paper->id }}"
                                    >
                                        @if (! $paperResult->isComplete)
                                            <span class="text-zinc-400 dark:text-zinc-500">—<span class="sr-only">{{ __('Marks not entered yet') }}</span></span>
                                        @elseif ($paperResult->isExempt)
                                            <span class="font-semibold text-zinc-500 dark:text-zinc-400">{{ \App\Support\ExamMarkCell::EXEMPT }}<span class="sr-only">{{ __('Exempt') }}</span></span>
                                        @else
                                            <span class="inline-flex flex-col items-end leading-tight">
                                                <span @class([
                                                    'inline-flex items-center gap-1 font-medium tabular-nums',
                                                    'text-rose-600 dark:text-rose-400' => $paperResult->isBelowPassMarks,
                                                    'text-zinc-900 dark:text-white' => ! $paperResult->isBelowPassMarks,
                                                ])>
                                                    @if ($paperResult->isBelowPassMarks)
                                                        <flux:icon.arrow-down variant="micro" class="size-3.5" />
                                                    @endif
                                                    {{ $paperResult->display() }}
                                                    @if ($paperResult->isBelowPassMarks)
                                                        <span class="sr-only">{{ __('(below pass marks)') }}</span>
                                                    @endif
                                                </span>
                                                <span class="text-xs text-zinc-500 dark:text-zinc-400">{{ $paperResult->grade }}</span>
                                            </span>
                                        @endif
                                    </td>
                                @endforeach

                                <td class="border-s border-zinc-200 px-3 py-2.5 text-end whitespace-nowrap tabular-nums dark:border-white/10" data-test="results-total-{{ $student->enrollmentId }}">
                                    @if ($student->totalObtained !== null)
                                        <span class="font-semibold text-zinc-900 dark:text-white">{{ $student->totalObtained }}</span>
                                        <span class="text-zinc-400 dark:text-zinc-500">/ {{ $student->totalMaxMarks }}</span>
                                    @else
                                        <span class="text-zinc-400 dark:text-zinc-500">—</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2.5 text-end whitespace-nowrap tabular-nums text-zinc-700 dark:text-zinc-300" data-test="results-percent-{{ $student->enrollmentId }}">
                                    {{ $student->percent !== null ? $student->percent.'%' : '—' }}
                                </td>
                                <td class="px-3 py-2.5 text-center font-semibold text-zinc-900 dark:text-white" data-test="results-grade-{{ $student->enrollmentId }}">
                                    {{ $student->grade ?? '—' }}
                                </td>
                                <td class="px-4 py-2.5" data-test="results-status-{{ $student->enrollmentId }}">
                                    @if ($student->status !== null)
                                        <flux:badge size="sm" :color="$student->status->badgeColor()">{{ $student->status->label() }}</flux:badge>
                                    @else
                                        <span class="text-zinc-400 dark:text-zinc-500">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </flux:card>

        <flux:text class="text-xs" data-test="results-legend">
            {{ __('AB means absent and counts as 0. EX means exempt and is left out of the total. A dash means the marks are not entered yet, so the result is Incomplete.') }}
            {{ __('Marks in red with a down arrow are below the subject\'s pass marks, which makes the result Fail.') }}
        </flux:text>
    @endif
</div>
