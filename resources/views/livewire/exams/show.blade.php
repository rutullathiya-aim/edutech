<div class="flex w-full flex-1 flex-col gap-5">
    @php($exam = $this->exam)
    @php($isYearClosed = $exam->academicYear->isClosed())

    <flux:breadcrumbs class="flex-wrap">
        <flux:breadcrumbs.item
            :href="route('exams.index', ['school' => $exam->school_id])"
            wire:navigate
            data-test="back-to-exams"
        >
            {{ __('Exams') }}
        </flux:breadcrumbs.item>
        <flux:breadcrumbs.item aria-current="page">{{ $exam->name }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <flux:card>
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0 space-y-2">
                <flux:heading size="xl" level="1" data-test="exam-heading">{{ $exam->name }}</flux:heading>
                <div class="flex flex-wrap items-center gap-2">
                    <flux:badge size="sm" color="zinc">{{ $exam->academicYear->name }}</flux:badge>
                    @if ($exam->term !== null)
                        <flux:badge size="sm" color="blue">{{ $exam->term->label() }}</flux:badge>
                    @endif
                    @if ($exam->isLocked())
                        <flux:badge size="sm" color="zinc" icon="lock-closed" data-test="exam-locked-badge">{{ __('Locked') }}</flux:badge>
                    @else
                        <flux:badge size="sm" color="green" data-test="exam-open-badge">{{ __('Open') }}</flux:badge>
                    @endif
                    <flux:text class="text-sm">
                        {{ trans_choice(':count class|:count classes', $this->examClasses->count(), ['count' => $this->examClasses->count()]) }}
                        · {{ trans_choice(':count paper|:count papers', $exam->examClasses->sum(fn ($examClass) => $examClass->papers->count()), ['count' => $exam->examClasses->sum(fn ($examClass) => $examClass->papers->count())]) }}
                    </flux:text>
                </div>
            </div>

            @if ($this->canChangeLock)
                <div class="flex flex-wrap gap-2">
                    @if ($exam->isLocked())
                        <flux:button icon="lock-open" wire:click="confirmUnlockExam" data-test="unlock-exam-button">
                            {{ __('Unlock') }}
                        </flux:button>
                    @else
                        <flux:button
                            icon="plus"
                            wire:click="openAddClasses"
                            :disabled="$this->addableClassOptions->isEmpty()"
                            data-test="add-exam-classes-button"
                        >
                            {{ __('Add classes') }}
                        </flux:button>

                        <flux:button icon="lock-closed" wire:click="confirmLockExam" data-test="lock-exam-button">
                            {{ __('Lock marks') }}
                        </flux:button>

                        <flux:dropdown position="bottom" align="end">
                            <flux:button icon="ellipsis-vertical" :aria-label="__('Exam actions')" data-test="exam-actions" />
                            <flux:menu>
                                <flux:menu.item
                                    icon="pencil-square"
                                    wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Exams\ExamFormModal::OPEN_EDIT_EVENT) }}, { examId: {{ \Illuminate\Support\Js::from($exam->id) }} })"
                                    data-test="edit-exam"
                                >
                                    {{ __('Edit name and term') }}
                                </flux:menu.item>
                                <flux:menu.separator />
                                <flux:menu.item variant="danger" icon="trash" wire:click="confirmDeleteExam" data-test="delete-exam">
                                    {{ __('Delete exam') }}
                                </flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    @endif
                </div>
            @endif
        </div>
    </flux:card>

    @if ($isYearClosed)
        <flux:callout
            variant="warning"
            icon="lock-closed"
            :heading="__('Closed academic year')"
            :text="__('This exam is in a closed academic year, so its setup is read-only.')"
            data-test="exam-closed-year-notice"
        />
    @elseif ($exam->isLocked())
        <flux:callout
            variant="secondary"
            icon="lock-closed"
            :heading="__('This exam is locked')"
            :text="__('Locked by :name on :time. Its marks are final, and its classes and papers cannot change until it is unlocked.', [
                'name' => $exam->lockedBy?->name ?? __('Former staff member'),
                'time' => \App\Support\IndianDate::formatDateTime($exam->locked_at),
            ])"
            data-test="exam-locked-notice"
        />
    @endif

    @foreach ($this->examClasses as $examClass)
        @php($classPapers = $examClass->papers)
        @php($classSections = $this->sectionsByClass[$examClass->class_id] ?? [])
        <flux:card wire:key="exam-class-{{ $examClass->id }}" class="space-y-4" data-test="exam-class-card-{{ $examClass->id }}">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="min-w-0">
                    <flux:heading size="lg">{{ $examClass->schoolClass->name }}</flux:heading>
                    <flux:text class="text-sm">
                        {{ trans_choice(':count paper|:count papers', $classPapers->count(), ['count' => $classPapers->count()]) }}
                    </flux:text>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    @if ($classPapers->isNotEmpty() && count($classSections) === 1)
                        <flux:button
                            size="sm"
                            icon="document-chart-bar"
                            :href="route('exams.results', ['school' => $exam->school_id, 'exam' => $exam->id, 'section' => $classSections[0]->id])"
                            wire:navigate
                            data-test="results-link-{{ $classSections[0]->id }}"
                        >
                            {{ __('Results') }}
                        </flux:button>
                    @elseif ($classPapers->isNotEmpty() && count($classSections) > 1)
                        <flux:dropdown position="bottom" align="end">
                            <flux:button size="sm" icon="document-chart-bar" icon-trailing="chevron-down" data-test="results-menu-{{ $examClass->id }}">
                                {{ __('Results') }}
                            </flux:button>
                            <flux:menu>
                                @foreach ($classSections as $classSection)
                                    <flux:menu.item
                                        :href="route('exams.results', ['school' => $exam->school_id, 'exam' => $exam->id, 'section' => $classSection->id])"
                                        wire:navigate
                                        wire:key="results-link-{{ $classSection->id }}"
                                        data-test="results-link-{{ $classSection->id }}"
                                    >
                                        {{ $examClass->schoolClass->name }} – {{ $classSection->name }}
                                    </flux:menu.item>
                                @endforeach
                            </flux:menu>
                        </flux:dropdown>
                    @endif

                    @if ($this->isEditable)
                        <div class="w-48">
                            <flux:select
                                size="sm"
                                :aria-label="__('Grade scale for :class', ['class' => $examClass->schoolClass->name])"
                                x-on:change="$wire.updateClassScale({{ \Illuminate\Support\Js::from($examClass->id) }}, $event.target.value)"
                                data-test="exam-class-scale-{{ $examClass->id }}"
                            >
                                @foreach ($this->gradeScales as $gradeScale)
                                    <flux:select.option
                                        :value="$gradeScale->id"
                                        :selected="$gradeScale->id === $examClass->grade_scale_id"
                                        wire:key="exam-class-{{ $examClass->id }}-scale-{{ $gradeScale->id }}"
                                    >
                                        {{ __('Grades: :scale', ['scale' => $gradeScale->name]) }}
                                    </flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>

                        <flux:button
                            size="sm"
                            variant="primary"
                            icon="plus"
                            wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Exams\ExamPaperFormModal::OPEN_CREATE_EVENT) }}, { examClassId: {{ \Illuminate\Support\Js::from($examClass->id) }} })"
                            data-test="add-paper-{{ $examClass->id }}"
                        >
                            {{ __('Add paper') }}
                        </flux:button>

                        <flux:dropdown position="bottom" align="end">
                            <flux:button size="sm" variant="ghost" icon="ellipsis-vertical" :aria-label="__('Actions for :class', ['class' => $examClass->schoolClass->name])" data-test="exam-class-actions-{{ $examClass->id }}" />
                            <flux:menu>
                                <flux:menu.item
                                    variant="danger"
                                    icon="trash"
                                    wire:click="confirmRemoveClass({{ \Illuminate\Support\Js::from($examClass->id) }})"
                                    data-test="remove-exam-class-{{ $examClass->id }}"
                                >
                                    {{ __('Remove from exam') }}
                                </flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    @else
                        <flux:badge size="sm" color="zinc">{{ __('Grades: :scale', ['scale' => $examClass->gradeScale->name]) }}</flux:badge>
                    @endif
                </div>
            </div>

            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Subject') }}</flux:table.column>
                    <flux:table.column>{{ __('Date') }}</flux:table.column>
                    <flux:table.column>{{ __('Maximum marks') }}</flux:table.column>
                    <flux:table.column>{{ __('Pass marks') }}</flux:table.column>
                    <flux:table.column>{{ __('Marks entered') }}</flux:table.column>
                    @if ($this->isEditable)
                        <flux:table.column align="end"><span class="sr-only">{{ __('Actions') }}</span></flux:table.column>
                    @endif
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($classPapers as $paper)
                        <flux:table.row :key="$paper->id" data-test="exam-paper-row-{{ $paper->id }}">
                            <flux:table.cell variant="strong">{{ $paper->subject->name }}</flux:table.cell>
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
                            <flux:table.cell class="tabular-nums">
                                <span class="font-medium text-zinc-800 dark:text-white">{{ $paper->maxMarks() }}</span>
                                @if ($paper->components->count() > 1)
                                    <span class="text-zinc-500 dark:text-zinc-400">
                                        ({{ $paper->components->map(fn ($component) => $component->name.' '.$component->max_marks)->implode(' + ') }})
                                    </span>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell class="tabular-nums">
                                {{ $paper->pass_marks ?? '—' }}
                                @php($partsWithPassMarks = $paper->components->filter(fn ($component) => $component->pass_marks !== null))
                                @if ($partsWithPassMarks->isNotEmpty())
                                    <span class="text-zinc-500 dark:text-zinc-400" data-test="exam-paper-part-pass-marks-{{ $paper->id }}">
                                        ({{ $partsWithPassMarks->map(fn ($component) => $component->name.' '.$component->pass_marks)->implode(', ') }})
                                    </span>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="flex flex-wrap gap-1.5">
                                    @forelse ($classSections as $classSection)
                                        @php($progress = $this->marksProgress[$classSection->id][$paper->id] ?? ['entered' => 0, 'total' => 0])
                                        @php($isDone = $progress['total'] > 0 && $progress['entered'] >= $progress['total'])
                                        <a
                                            href="{{ route('exams.marks', ['school' => $exam->school_id, 'exam' => $exam->id, 'section' => $classSection->id, 'paper' => $paper->id]) }}"
                                            wire:navigate
                                            wire:key="marks-progress-{{ $classSection->id }}-{{ $paper->id }}"
                                            aria-label="{{ __('Marks for section :section: :entered of :total students done', ['section' => $classSection->name, 'entered' => $progress['entered'], 'total' => $progress['total']]) }}"
                                            title="{{ __(':entered of :total students done', ['entered' => $progress['entered'], 'total' => $progress['total']]) }}"
                                            @class([
                                                'inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-xs tabular-nums transition hover:border-violet-300 hover:text-violet-700 dark:hover:border-violet-400/40 dark:hover:text-violet-300',
                                                'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-400/30 dark:bg-emerald-400/10 dark:text-emerald-300' => $isDone,
                                                'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-400/30 dark:bg-amber-400/10 dark:text-amber-300' => ! $isDone && $progress['entered'] > 0,
                                                'border-zinc-200 bg-white text-zinc-600 dark:border-white/10 dark:bg-white/5 dark:text-zinc-300' => ! $isDone && $progress['entered'] === 0,
                                            ])
                                            data-test="marks-progress-{{ $classSection->id }}-{{ $paper->id }}"
                                        >
                                            <span class="font-semibold">{{ $classSection->name }}</span>
                                            <span>{{ $progress['entered'] }}/{{ $progress['total'] }}</span>
                                        </a>
                                    @empty
                                        <span class="text-zinc-500 dark:text-zinc-400">{{ __('No sections') }}</span>
                                    @endforelse
                                </div>
                            </flux:table.cell>
                            @if ($this->isEditable)
                                <flux:table.cell align="end">
                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button
                                            size="sm"
                                            variant="ghost"
                                            icon="ellipsis-vertical"
                                            :aria-label="__('Actions for :subject paper', ['subject' => $paper->subject->name])"
                                            data-test="exam-paper-actions-{{ $paper->id }}"
                                        />
                                        <flux:menu>
                                            <flux:menu.item
                                                icon="pencil-square"
                                                wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Exams\ExamPaperFormModal::OPEN_EDIT_EVENT) }}, { paperId: {{ \Illuminate\Support\Js::from($paper->id) }} })"
                                                data-test="edit-exam-paper-{{ $paper->id }}"
                                            >
                                                {{ __('Edit') }}
                                            </flux:menu.item>
                                            <flux:menu.separator />
                                            <flux:menu.item
                                                variant="danger"
                                                icon="trash"
                                                wire:click="confirmDeletePaper({{ \Illuminate\Support\Js::from($paper->id) }})"
                                                data-test="delete-exam-paper-{{ $paper->id }}"
                                            >
                                                {{ __('Delete') }}
                                            </flux:menu.item>
                                        </flux:menu>
                                    </flux:dropdown>
                                </flux:table.cell>
                            @endif
                        </flux:table.row>
                    @empty
                        <flux:table.row :key="'empty-papers-'.$examClass->id" data-test="empty-papers-row-{{ $examClass->id }}">
                            <flux:table.cell :colspan="$this->isEditable ? 6 : 5" align="center">
                                {{ $this->isEditable ? __('No papers yet. Use Add paper to choose this class\'s subjects.') : __('No papers') }}
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </flux:card>
    @endforeach

    @if ($this->isEditable)
        <livewire:exams.exam-form-modal :key="'exam-form-modal'" />
        <livewire:exams.exam-paper-form-modal :exam-id="$exam->id" :key="'exam-paper-form-modal'" />

        <flux:modal name="add-exam-classes-modal" wire:model="showAddClassesModal" class="w-full max-w-lg">
            @if ($showAddClassesModal)
                <form wire:submit="addClasses" novalidate class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Add classes') }}</flux:heading>
                        <flux:subheading>{{ __('New classes use the default grade scale. Add their papers afterwards.') }}</flux:subheading>
                    </div>

                    <flux:checkbox.group wire:model="addClassIds" data-test="add-exam-classes-group">
                        <div class="grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-3">
                            @foreach ($this->addableClassOptions as $classOption)
                                <flux:checkbox
                                    :value="$classOption->id"
                                    :label="$classOption->name"
                                    wire:key="add-exam-class-{{ $classOption->id }}"
                                    data-test="add-exam-class-{{ $classOption->id }}"
                                />
                            @endforeach
                        </div>
                    </flux:checkbox.group>
                    <flux:error name="class_ids" />

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="addClasses">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button variant="primary" type="submit" :loading="true" data-test="confirm-add-exam-classes">{{ __('Add classes') }}</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>

        <flux:modal name="remove-exam-class-modal" wire:model="showRemoveClassModal" class="w-full max-w-md">
            @if ($showRemoveClassModal)
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Remove :class from this exam?', ['class' => $removingClassName]) }}</flux:heading>
                        <flux:text class="mt-2">{{ __('This also deletes the class\'s papers in this exam. A class with marks cannot be removed.') }}</flux:text>
                    </div>
                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="removeClass">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button variant="danger" type="button" wire:click="removeClass" wire:loading.attr="disabled" wire:target="removeClass" data-test="confirm-remove-exam-class">
                            {{ __('Remove class') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>

        <flux:modal name="delete-exam-paper-modal" wire:model="showDeletePaperModal" class="w-full max-w-md">
            @if ($showDeletePaperModal)
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Delete the :paper paper?', ['paper' => $deletingPaperLabel]) }}</flux:heading>
                        <flux:text class="mt-2">{{ __('A paper with marks cannot be deleted. This cannot be undone.') }}</flux:text>
                    </div>
                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="deletePaper">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button variant="danger" type="button" wire:click="deletePaper" wire:loading.attr="disabled" wire:target="deletePaper" data-test="confirm-delete-exam-paper">
                            {{ __('Delete paper') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>

        <flux:modal name="delete-exam-modal" wire:model="showDeleteExamModal" class="w-full max-w-md">
            @if ($showDeleteExamModal)
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Delete :exam?', ['exam' => $exam->name]) }}</flux:heading>
                        <flux:text class="mt-2">{{ __('This deletes the exam with all its classes and papers. An exam with marks cannot be deleted. This cannot be undone.') }}</flux:text>
                    </div>
                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="deleteExam">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button variant="danger" type="button" wire:click="deleteExam" wire:loading.attr="disabled" wire:target="deleteExam" data-test="confirm-delete-exam">
                            {{ __('Delete exam') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>
    @endif

    @if ($this->canChangeLock)
        <flux:modal name="lock-exam-modal" wire:model="showLockExamModal" class="w-full max-w-md">
            @if ($showLockExamModal)
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Lock :exam?', ['exam' => $exam->name]) }}</flux:heading>
                        <flux:text class="mt-2">{{ __('Its marks become final: nobody can enter or change them, and its classes and papers cannot change, until it is unlocked.') }}</flux:text>
                    </div>

                    @if ($this->hasMissingMarks)
                        <flux:callout
                            variant="warning"
                            icon="exclamation-triangle"
                            :heading="__('Some marks are still missing')"
                            :text="__('Students with missing marks will show as Incomplete in the results.')"
                            data-test="lock-exam-missing-marks"
                        />
                    @endif

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="lockExam">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button variant="primary" type="button" icon="lock-closed" wire:click="lockExam" wire:loading.attr="disabled" wire:target="lockExam" data-test="confirm-lock-exam">
                            {{ __('Lock marks') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>

        <flux:modal name="unlock-exam-modal" wire:model="showUnlockExamModal" class="w-full max-w-md">
            @if ($showUnlockExamModal)
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Unlock :exam?', ['exam' => $exam->name]) }}</flux:heading>
                        <flux:text class="mt-2">{{ __('Teachers can enter and change its marks again, and its classes and papers can change. Lock it again once the changes are done.') }}</flux:text>
                    </div>

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="unlockExam">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button variant="primary" type="button" icon="lock-open" wire:click="unlockExam" wire:loading.attr="disabled" wire:target="unlockExam" data-test="confirm-unlock-exam">
                            {{ __('Unlock') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>
    @endif
</div>
