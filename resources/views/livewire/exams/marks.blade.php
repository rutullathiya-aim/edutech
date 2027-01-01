@php
    $exam = $this->exam;
    $section = $this->section;
    $paper = $this->paper;
    $components = $paper->components;
    $rows = $this->sheet->rows;
    $canEnter = $this->canEnter;
    $hasParts = $components->count() > 1;
    $sectionLabel = $section->schoolClass->name.' – '.$section->name;
    $showFooter = $canEnter && $rows->isNotEmpty();
    $maxMarksByComponent = $components->mapWithKeys(fn ($component) => [$component->id => $component->max_marks])->all();
    $componentIds = $components->pluck('id')->values()->all();
    $searchIndex = $rows->mapWithKeys(fn ($row) => [$row->enrollmentId => mb_strtolower(trim($row->studentName.' '.($row->rollNumber ?? '')))])->all();
@endphp

<div
    class="flex flex-col gap-5 {{ $showFooter ? 'pb-4' : '' }}"
    x-data="{
        entries: $wire.entangle('entries'),
        baseline: {{ \Illuminate\Support\Js::from($this->loadedCells) }},
        maxMarks: {{ \Illuminate\Support\Js::from($maxMarksByComponent) }},
        componentIds: {{ \Illuminate\Support\Js::from($componentIds) }},
        searchIndex: {{ \Illuminate\Support\Js::from($searchIndex) }},
        search: '',
        normalize(value) {
            if (value === null || value === undefined) {
                return ''
            }

            let text = String(value).trim().toUpperCase()

            if (text === '' || text === 'AB' || text === 'EX') {
                return text
            }

            if (! /^(?:\d{1,4}(?:\.\d{0,2})?|\.\d{1,2})$/.test(text)) {
                return null
            }

            return String(Math.round(parseFloat(text) * 100) / 100)
        },
        cell(enrollmentId, componentId) {
            return this.entries?.[enrollmentId]?.[componentId] ?? ''
        },
        isInvalid(enrollmentId, componentId) {
            let value = this.normalize(this.cell(enrollmentId, componentId))

            if (value === null) {
                return true
            }

            return value !== '' && value !== 'AB' && value !== 'EX' && parseFloat(value) > this.maxMarks[componentId]
        },
        isChanged(enrollmentId, componentId) {
            return this.normalize(this.cell(enrollmentId, componentId)) !== (this.baseline?.[enrollmentId]?.[componentId] ?? '')
        },
        countCells(test) {
            let count = 0

            for (let enrollmentId of Object.keys(this.searchIndex)) {
                for (let componentId of this.componentIds) {
                    if (test(enrollmentId, componentId)) {
                        count++
                    }
                }
            }

            return count
        },
        get changedCount() {
            return this.countCells((enrollmentId, componentId) => this.isChanged(enrollmentId, componentId))
        },
        get invalidCount() {
            return this.countCells((enrollmentId, componentId) => this.isInvalid(enrollmentId, componentId))
        },
        get enteredCount() {
            return Object.keys(this.searchIndex).filter((enrollmentId) => this.componentIds.every((componentId) => {
                let value = this.normalize(this.cell(enrollmentId, componentId))

                return value !== null && value !== ''
            })).length
        },
        get visibleCount() {
            return Object.keys(this.searchIndex).filter((enrollmentId) => this.matches(enrollmentId)).length
        },
        rowTotal(enrollmentId) {
            let total = 0
            let hasCountedPart = false

            for (let componentId of this.componentIds) {
                let value = this.normalize(this.cell(enrollmentId, componentId))

                if (value === null) {
                    return '—'
                }

                if (value === '' || value === 'EX') {
                    continue
                }

                hasCountedPart = true
                total += value === 'AB' ? 0 : parseFloat(value)
            }

            return hasCountedPart ? String(Math.round(total * 100) / 100) : '—'
        },
        matches(enrollmentId) {
            let query = this.search.trim().toLowerCase()

            return query === '' || (this.searchIndex[enrollmentId] ?? '').includes(query)
        },
        fillRow(enrollmentId, value) {
            for (let componentId of this.componentIds) {
                this.entries[enrollmentId][componentId] = value
            }
        },
        moveFocus(event, step) {
            let table = event.target.closest('table')
            let row = Number(event.target.dataset.row)
            let column = event.target.dataset.col
            let target = null

            do {
                row += step
                target = table?.querySelector(`[data-row='${row}'][data-col='${column}']`)
            } while (target && target.offsetParent === null)

            if (target) {
                target.focus()
                target.select()
            }
        },
        undoChanges() {
            this.entries = JSON.parse(JSON.stringify(this.baseline))
        },
        resetBaseline(detail) {
            this.baseline = JSON.parse(JSON.stringify(detail.loadedCells || {}))
        },
        leaveConfirmed: false,
        pendingLeaveUrl: null,
        leaveWithoutSaving() {
            if (this.pendingLeaveUrl === null) {
                return
            }

            this.leaveConfirmed = true
            this.$flux.modal('leave-marks-page').close()
            Livewire.navigate(this.pendingLeaveUrl)
        },
        confirmReload() {
            if (this.changedCount > 0) {
                this.$flux.modal('reload-exam-marks').show()

                return
            }

            this.$wire.reloadSheet()
        },
        init() {
            this.warnBeforeUnload = (event) => {
                if (this.changedCount > 0) {
                    event.preventDefault()
                    event.returnValue = ''
                }
            }

            this.confirmBeforeNavigate = (event) => {
                if (this.leaveConfirmed || this.changedCount === 0) {
                    return
                }

                event.preventDefault()
                this.pendingLeaveUrl = event.detail?.url?.href ?? null
                this.$flux.modal('leave-marks-page').show()
            }

            window.addEventListener('beforeunload', this.warnBeforeUnload)
            document.addEventListener('livewire:navigate', this.confirmBeforeNavigate)
        },
        destroy() {
            window.removeEventListener('beforeunload', this.warnBeforeUnload)
            document.removeEventListener('livewire:navigate', this.confirmBeforeNavigate)
        },
    }"
    x-on:{{ \App\Livewire\Exams\Marks::SHEET_LOADED_EVENT }}.window="resetBaseline($event.detail)"
    @if ($showFooter)
        x-on:keydown.ctrl.s.window.prevent="$wire.save()"
        x-on:keydown.meta.s.window.prevent="$wire.save()"
    @endif
>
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
        <flux:breadcrumbs.item aria-current="page">{{ $paper->subject->name }} · {{ $sectionLabel }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <flux:card>
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0 space-y-2">
                <flux:heading size="xl" level="1" data-test="marks-heading">{{ $paper->subject->name }} · {{ $sectionLabel }}</flux:heading>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <flux:badge size="sm" color="zinc">{{ $exam->name }}</flux:badge>
                    <flux:text class="text-sm">
                        @if ($paper->exam_date !== null)
                            {{ \App\Support\IndianDate::format($paper->exam_date) }} ·
                        @endif
                        {{ __('Out of :max', ['max' => $paper->maxMarks()]) }}@if ($hasParts) ({{ $components->map(fn ($component) => $component->name.' '.$component->max_marks)->implode(' + ') }})@endif
                        @if ($paper->pass_marks !== null)
                            · {{ __('Pass marks :marks', ['marks' => $paper->pass_marks]) }}
                        @endif
                        · {{ trans_choice('{1} :count student|[0,*] :count students', $rows->count(), ['count' => $rows->count()]) }}
                    </flux:text>
                </div>
                @if ($this->lastSaved !== null)
                    <flux:text class="text-xs" data-test="marks-last-saved">
                        {{ __('Last saved by :name, :time', $this->lastSaved) }}
                    </flux:text>
                @endif
            </div>

            @if ($exam->isLocked())
                <flux:badge color="zinc" icon="lock-closed" data-test="marks-locked-badge">{{ __('Locked') }}</flux:badge>
            @endif
        </div>
    </flux:card>

    @if ($errors->has('version'))
        <flux:callout
            variant="danger"
            icon="exclamation-triangle"
            :heading="$errors->first('version')"
            data-test="marks-conflict-banner"
        >
            <x-slot name="actions">
                <flux:button type="button" size="sm" variant="filled" x-on:click="confirmReload()" data-test="reload-marks-button">
                    {{ __('Reload saved marks') }}
                </flux:button>
            </x-slot>
        </flux:callout>
    @elseif ($errors->has('marks'))
        <flux:callout variant="danger" icon="exclamation-triangle" :heading="$errors->first('marks')" data-test="marks-error-banner" />
    @endif

    @if ($this->readOnlyNotice !== null)
        <flux:callout variant="warning" icon="lock-closed" :heading="$this->readOnlyNotice" data-test="marks-readonly-notice" />
    @endif

    @if ($rows->isEmpty())
        <flux:card>
            <div class="py-10 text-center" data-test="marks-empty-sheet">
                <flux:heading>{{ __('No students in this section') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Students enrolled in :section will appear here.', ['section' => $sectionLabel]) }}</flux:text>
            </div>
        </flux:card>
    @else
        <form wire:submit="save" novalidate class="flex flex-col gap-4">
            <flux:card>
                <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                    <div class="w-full md:w-64">
                        <flux:input
                            x-model="search"
                            x-on:keydown.enter.prevent
                            :placeholder="__('Search name or roll no...')"
                            :aria-label="__('Search students')"
                            icon="magnifying-glass"
                            clearable
                            data-test="marks-search"
                        />
                    </div>

                    @if ($canEnter)
                        <flux:text class="text-sm" data-test="marks-entry-hint">
                            {{ __('Type the marks, AB for absent, or EX for exempt. Leave a box empty until you have the marks. Enter moves down.') }}
                        </flux:text>
                    @endif
                </div>

                <flux:table class="mt-5" data-test="marks-table">
                    <flux:table.columns>
                        <flux:table.column class="w-16" align="center">{{ __('Roll no.') }}</flux:table.column>
                        <flux:table.column>{{ __('Student') }}</flux:table.column>
                        @foreach ($components as $component)
                            <flux:table.column align="end" class="whitespace-nowrap" wire:key="marks-head-{{ $component->id }}">
                                {{ $component->name }}&nbsp;<span class="font-normal text-zinc-400 dark:text-zinc-500">/ {{ $component->max_marks }}</span>
                            </flux:table.column>
                        @endforeach
                        @if ($hasParts)
                            <flux:table.column align="end" class="whitespace-nowrap">
                                {{ __('Total') }}&nbsp;<span class="font-normal text-zinc-400 dark:text-zinc-500">/ {{ $paper->maxMarks() }}</span>
                            </flux:table.column>
                        @endif
                        @if ($canEnter)
                            <flux:table.column class="w-12"><span class="sr-only">{{ __('Quick fill') }}</span></flux:table.column>
                        @endif
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($rows as $rowIndex => $row)
                            @php
                                $enrollmentId = $row->enrollmentId;
                            @endphp
                            <flux:table.row
                                :key="'marks-row-'.$enrollmentId"
                                x-show="matches(@js($enrollmentId))"
                                data-test="marks-row-{{ $enrollmentId }}"
                            >
                                <flux:table.cell class="align-top text-center tabular-nums">
                                    <span class="inline-flex min-h-9 items-center">{{ $row->rollNumber ?? '—' }}</span>
                                </flux:table.cell>
                                <flux:table.cell class="align-top">
                                    <div class="flex min-h-9 min-w-40 flex-wrap items-center gap-2">
                                        <flux:avatar size="sm" :src="\App\Models\Student::photoUrlFor($row->photoPath)" :name="$row->studentName" :initials="\App\Models\Student::initialsFor($row->studentName)" color="auto" />
                                        <span class="font-medium text-zinc-900 dark:text-white">{{ $row->studentName }}</span>
                                        @if ($row->hasLeft)
                                            <flux:badge size="sm" color="zinc" data-test="marks-left-badge-{{ $enrollmentId }}">{{ __('Left') }}</flux:badge>
                                        @endif
                                    </div>
                                </flux:table.cell>
                                @foreach ($components as $colIndex => $component)
                                    @php
                                        $componentId = $component->id;
                                        $errorKey = "entries.{$enrollmentId}.{$componentId}";
                                        $savedCell = $row->cells[$componentId] ?? '';
                                        $hasServerError = $errors->has($errorKey);
                                    @endphp
                                    <flux:table.cell align="end" class="align-top" wire:key="marks-cell-{{ $enrollmentId }}-{{ $componentId }}">
                                        @if ($canEnter)
                                            <div x-data="{ editedSinceError: false }" class="flex flex-col items-end gap-1">
                                                <input
                                                    type="text"
                                                    inputmode="decimal"
                                                    autocomplete="off"
                                                    spellcheck="false"
                                                    maxlength="{{ \App\Support\ExamMarkCell::MAX_INPUT_LENGTH }}"
                                                    value="{{ is_array($entries[$enrollmentId] ?? null) ? ($entries[$enrollmentId][$componentId] ?? '') : '' }}"
                                                    x-model="entries[@js($enrollmentId)][@js($componentId)]"
                                                    x-on:input="editedSinceError = true"
                                                    x-on:focus="$event.target.select()"
                                                    x-on:keydown.enter.prevent="moveFocus($event, 1)"
                                                    x-on:keydown.arrow-down.prevent="moveFocus($event, 1)"
                                                    x-on:keydown.arrow-up.prevent="moveFocus($event, -1)"
                                                    data-row="{{ $rowIndex }}"
                                                    data-col="{{ $colIndex }}"
                                                    aria-label="{{ __(':part for :name, out of :max', ['part' => $component->name, 'name' => $row->studentName, 'max' => $component->max_marks]) }}"
                                                    @if ($hasServerError)
                                                        aria-describedby="marks-error-{{ $enrollmentId }}-{{ $componentId }}"
                                                        :aria-invalid="editedSinceError ? isInvalid(@js($enrollmentId), @js($componentId)) : true"
                                                    @else
                                                        :aria-invalid="isInvalid(@js($enrollmentId), @js($componentId))"
                                                    @endif
                                                    :class="{
                                                        'border-rose-500 ring-2 ring-rose-500/20 dark:border-rose-400': {{ $hasServerError ? '! editedSinceError || ' : '' }}isInvalid(@js($enrollmentId), @js($componentId)),
                                                        'bg-amber-50 dark:bg-amber-400/10': isChanged(@js($enrollmentId), @js($componentId)),
                                                    }"
                                                    class="h-9 w-20 rounded-lg border border-zinc-200 bg-white px-2 text-end tabular-nums text-zinc-900 shadow-xs transition focus:border-violet-500 focus:outline-none focus:ring-2 focus:ring-violet-500/30 dark:border-white/10 dark:bg-white/10 dark:text-white"
                                                    data-test="marks-input-{{ $enrollmentId }}-{{ $componentId }}"
                                                />
                                                @if ($hasServerError)
                                                    <p
                                                        id="marks-error-{{ $enrollmentId }}-{{ $componentId }}"
                                                        x-show="! editedSinceError"
                                                        class="max-w-48 text-start text-xs text-rose-600 dark:text-rose-400"
                                                        data-test="marks-error-{{ $enrollmentId }}-{{ $componentId }}"
                                                    >
                                                        {{ $errors->first($errorKey) }}
                                                    </p>
                                                @endif
                                            </div>
                                        @else
                                            <span
                                                @class([
                                                    'inline-flex min-h-9 items-center tabular-nums',
                                                    'text-zinc-400 dark:text-zinc-500' => $savedCell === '',
                                                    'font-semibold text-rose-600 dark:text-rose-400' => $savedCell === \App\Support\ExamMarkCell::ABSENT,
                                                    'font-semibold text-zinc-500 dark:text-zinc-400' => $savedCell === \App\Support\ExamMarkCell::EXEMPT,
                                                    'text-zinc-900 dark:text-white' => ! in_array($savedCell, ['', \App\Support\ExamMarkCell::ABSENT, \App\Support\ExamMarkCell::EXEMPT], true),
                                                ])
                                                data-test="marks-value-{{ $enrollmentId }}-{{ $componentId }}"
                                            >
                                                {{ $savedCell === '' ? '—' : $savedCell }}
                                            </span>
                                        @endif
                                    </flux:table.cell>
                                @endforeach

                                @if ($hasParts)
                                    <flux:table.cell align="end" class="align-top">
                                        <span
                                            class="inline-flex min-h-9 items-center font-semibold tabular-nums text-zinc-900 dark:text-white"
                                            @if ($canEnter) x-text="rowTotal(@js($enrollmentId))" @endif
                                            data-test="marks-total-{{ $enrollmentId }}"
                                        >{{ $row->enteredTotal() ?? '—' }}</span>
                                    </flux:table.cell>
                                @endif

                                @if ($canEnter)
                                    <flux:table.cell align="end" class="align-top">
                                        <flux:dropdown position="bottom" align="end">
                                            <flux:button
                                                size="sm"
                                                variant="ghost"
                                                icon="ellipsis-vertical"
                                                :aria-label="__('Quick fill for :name', ['name' => $row->studentName])"
                                                data-test="marks-row-actions-{{ $enrollmentId }}"
                                            />
                                            <flux:menu>
                                                <flux:menu.item x-on:click="fillRow(@js($enrollmentId), 'AB')" data-test="marks-fill-absent-{{ $enrollmentId }}">
                                                    {{ $hasParts ? __('Absent in every part') : __('Absent') }}
                                                </flux:menu.item>
                                                <flux:menu.item x-on:click="fillRow(@js($enrollmentId), 'EX')" data-test="marks-fill-exempt-{{ $enrollmentId }}">
                                                    {{ $hasParts ? __('Exempt from every part') : __('Exempt') }}
                                                </flux:menu.item>
                                                <flux:menu.separator />
                                                <flux:menu.item x-on:click="fillRow(@js($enrollmentId), '')" data-test="marks-fill-clear-{{ $enrollmentId }}">
                                                    {{ __('Clear') }}
                                                </flux:menu.item>
                                            </flux:menu>
                                        </flux:dropdown>
                                    </flux:table.cell>
                                @endif
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>

                <div x-show="visibleCount === 0" x-cloak class="py-6 text-center" data-test="marks-search-empty">
                    <flux:text>{{ __('No student matches this search.') }}</flux:text>
                </div>
            </flux:card>

            @if ($showFooter)
                <div
                    class="sticky bottom-0 z-20 flex flex-col gap-3 rounded-xl border border-zinc-200 bg-white/95 px-4 py-3 shadow-sm backdrop-blur sm:flex-row sm:items-center sm:justify-between dark:border-white/10 dark:bg-zinc-900/95"
                    data-test="marks-sticky-footer"
                >
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-zinc-700 dark:text-zinc-200">
                        <span data-test="marks-entered-count">
                            <span class="font-semibold tabular-nums" x-text="enteredCount">{{ $this->sheet->completeCount() }}</span>
                            {{ __('of :count students done', ['count' => $rows->count()]) }}
                        </span>

                        <span class="text-rose-600 dark:text-rose-400" x-show="invalidCount > 0" x-cloak data-test="marks-invalid-count">
                            · <span x-text="invalidCount === 1 ? {{ \Illuminate\Support\Js::from(__('1 box needs fixing')) }} : {{ \Illuminate\Support\Js::from(__(':count boxes need fixing')) }}.replace(':count', invalidCount)"></span>
                        </span>

                        <span class="text-amber-700 dark:text-amber-400" x-show="changedCount > 0" x-cloak data-test="marks-unsaved-count">
                            · <span x-text="changedCount === 1 ? {{ \Illuminate\Support\Js::from(__('1 unsaved change')) }} : {{ \Illuminate\Support\Js::from(__(':count unsaved changes')) }}.replace(':count', changedCount)"></span>
                        </span>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <flux:button type="button" variant="ghost" icon="arrow-uturn-left" x-show="changedCount > 0" x-cloak x-on:click="undoChanges()" data-test="undo-marks-changes">
                            {{ __('Undo changes') }}
                        </flux:button>

                        <flux:button type="submit" variant="primary" class="px-6" data-test="save-marks-button">
                            {{ __('Save marks') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </form>
    @endif

    <flux:modal name="reload-exam-marks" class="w-full max-w-md" data-test="reload-marks-modal">
        <div class="space-y-6">
            <div class="space-y-2">
                <flux:heading size="lg">{{ __('Discard your changes?') }}</flux:heading>
                <flux:text>
                    <span x-text="changedCount === 1 ? {{ \Illuminate\Support\Js::from(__('You have 1 unsaved change.')) }} : {{ \Illuminate\Support\Js::from(__('You have :count unsaved changes.')) }}.replace(':count', changedCount)"></span>
                    {{ __('Reloading shows the saved marks and discards them.') }}
                </flux:text>
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button
                    variant="danger"
                    wire:click="reloadSheet"
                    x-on:click="$flux.modal('reload-exam-marks').close()"
                    data-test="confirm-reload-marks"
                >
                    {{ __('Discard and reload') }}
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="leave-marks-page" class="w-full max-w-md" data-test="leave-page-modal">
        <div class="space-y-6">
            <div class="space-y-2">
                <flux:heading size="lg">{{ __('Leave without saving?') }}</flux:heading>
                <flux:text>
                    <span x-text="changedCount === 1 ? {{ \Illuminate\Support\Js::from(__('You have 1 unsaved change.')) }} : {{ \Illuminate\Support\Js::from(__('You have :count unsaved changes.')) }}.replace(':count', changedCount)"></span>
                    {{ __('Leaving this page discards them.') }}
                </flux:text>
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost" data-test="stay-on-page">{{ __('Stay on page') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" x-on:click="leaveWithoutSaving()" data-test="confirm-leave-page">
                    {{ __('Leave without saving') }}
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
