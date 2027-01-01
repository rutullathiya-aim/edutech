@php
    $schoolId = $this->school->id;
    $section = $this->section;
    $sectionLabel = $section->schoolClass->name.' – '.$section->name;
    $targetDate = $this->targetDate;
    $todayStr = $this->todayStr;
    $existingSession = $this->existingSession;
    $hasExistingSession = $existingSession instanceof \App\Models\AttendanceSession;
    $canMark = $this->canMark;
    $canClear = $this->canClear;
    $rows = $this->register->rows;
    $statusOptions = $this->statusOptions;
    $showFooter = $rows->isNotEmpty() && ($hasExistingSession || $canMark);
    $previousDate = $targetDate->subDay()->toDateString();
    $nextDate = $targetDate->addDay()->toDateString();
    $presenceWeights = collect($statusOptions)->mapWithKeys(fn ($status) => [$status->value => $status->presenceWeight()])->all();
    $markUrl = static fn (string $date): string => route('attendance.mark', ['school' => $schoolId, 'section' => $section->id, 'date' => $date]);
    $searchIndex = $rows->mapWithKeys(fn ($row) => [$row->enrollmentId => mb_strtolower(trim($row->studentName.' '.($row->rollNumber ?? '')))])->all();
@endphp

<div
    class="flex flex-col gap-5 {{ $showFooter ? 'pb-4' : '' }}"
    x-data="{
        statuses: $wire.entangle('statuses'),
        remarks: $wire.entangle('remarks'),
        baseline: { statuses: {{ \Illuminate\Support\Js::from($this->statuses) }}, remarks: {{ \Illuminate\Support\Js::from($this->remarks) }} },
        weights: {{ \Illuminate\Support\Js::from($presenceWeights) }},
        searchIndex: {{ \Illuminate\Support\Js::from($searchIndex) }},
        search: '',
        statusFilter: '',
        get visibleCount() {
            return Object.keys(this.searchIndex).filter((id) => this.matches(id, this.searchIndex[id])).length
        },
        get changedCount() {
            let count = 0

            for (let id of Object.keys(this.baseline.statuses)) {
                let statusChanged = (this.statuses?.[id] ?? '') !== (this.baseline.statuses[id] ?? '')
                let remarkChanged = (this.remarks?.[id] ?? '') !== (this.baseline.remarks[id] ?? '')

                if (statusChanged || remarkChanged) {
                    count++
                }
            }

            return count
        },
        countFor(status) {
            return Object.values(this.statuses || {}).filter((value) => value === status).length
        },
        get percentage() {
            let marked = 0
            let weighted = 0

            for (let value of Object.values(this.statuses || {})) {
                if (value in this.weights) {
                    marked++
                    weighted += this.weights[value]
                }
            }

            return marked === 0 ? null : (Math.round((weighted / marked) * 1000) / 10).toFixed(1)
        },
        matches(id, searchText) {
            let query = this.search.trim().toLowerCase()

            if (this.statusFilter !== '' && (this.statuses?.[id] ?? '') !== this.statusFilter) {
                return false
            }

            return query === '' || searchText.includes(query)
        },
        selected: [],
        get visibleIds() {
            return Object.keys(this.searchIndex).filter((id) => this.matches(id, this.searchIndex[id]))
        },
        get allVisibleSelected() {
            let visible = this.visibleIds

            return visible.length > 0 && visible.every((id) => this.selected.includes(id))
        },
        get someVisibleSelected() {
            return this.visibleIds.some((id) => this.selected.includes(id))
        },
        isSelected(id) {
            return this.selected.includes(id)
        },
        toggleSelected(id) {
            this.selected = this.isSelected(id) ? this.selected.filter((selectedId) => selectedId !== id) : [...this.selected, id]
        },
        toggleAllVisible() {
            let visible = this.visibleIds

            this.selected = this.allVisibleSelected
                ? this.selected.filter((id) => ! visible.includes(id))
                : [...new Set([...this.selected, ...visible])]
        },
        clearSelection() {
            this.selected = []
        },
        markSelected(status) {
            let updated = { ...(this.statuses || {}) }

            for (let id of this.selected) {
                updated[id] = status
            }

            this.statuses = updated
            this.selected = []
        },
        undoChanges() {
            this.statuses = { ...this.baseline.statuses }
            this.remarks = { ...this.baseline.remarks }
        },
        keepVisibleSelection() {
            let visible = this.visibleIds

            this.selected = this.selected.filter((id) => visible.includes(id))
        },
        resetBaseline(detail) {
            this.baseline = { statuses: { ...(detail.statuses || {}) }, remarks: { ...(detail.remarks || {}) } }
        },
        leaveConfirmed: false,
        pendingLeaveUrl: null,
        leaveWithoutSaving() {
            if (this.pendingLeaveUrl === null) {
                return
            }

            this.leaveConfirmed = true
            this.$flux.modal('leave-attendance-page').close()
            Livewire.navigate(this.pendingLeaveUrl)
        },
        confirmReload() {
            if (this.changedCount > 0) {
                this.$flux.modal('reload-attendance-register').show()

                return
            }

            this.$wire.reloadRegister()
        },
        init() {
            this.$watch('search', () => this.keepVisibleSelection())
            this.$watch('statusFilter', () => this.keepVisibleSelection())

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
                this.$flux.modal('leave-attendance-page').show()
            }

            window.addEventListener('beforeunload', this.warnBeforeUnload)
            document.addEventListener('livewire:navigate', this.confirmBeforeNavigate)
        },
        destroy() {
            window.removeEventListener('beforeunload', this.warnBeforeUnload)
            document.removeEventListener('livewire:navigate', this.confirmBeforeNavigate)
        },
    }"
    x-on:{{ \App\Livewire\Attendance\DailyAttendance\Mark::REGISTER_LOADED_EVENT }}.window="resetBaseline($event.detail)"
>
    <flux:breadcrumbs class="flex-wrap">
        <flux:breadcrumbs.item
            :href="route('attendance.index', ['school' => $schoolId, 'date' => $targetDate->toDateString()])"
            wire:navigate
            data-test="back-to-attendance"
        >
            {{ __('Attendance') }}
        </flux:breadcrumbs.item>
        <flux:breadcrumbs.item aria-current="page">{{ $sectionLabel }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <flux:card>
        <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
            <div class="min-w-0 space-y-2">
                <flux:heading size="xl" level="1">{{ $sectionLabel }}</flux:heading>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <flux:text>
                        {{ $section->classTeacher !== null ? __('Class teacher: :name', ['name' => $section->classTeacher->name]) : __('No class teacher assigned') }}
                        · {{ trans_choice('{1} :count student|[0,*] :count students', $rows->count(), ['count' => $rows->count()]) }}
                    </flux:text>
                    @if ($hasExistingSession)
                        <flux:badge color="emerald" size="sm" data-test="saved-by-summary">
                            <span aria-hidden="true">&#9679;</span>&nbsp;<x-attendance.marked-by :session="$existingSession" :today="$todayStr" />
                        </flux:badge>
                    @else
                        <flux:badge color="zinc" size="sm" data-test="mark-not-taken-badge">
                            <span aria-hidden="true">&#9679;</span> {{ __('Not marked yet') }}
                        </flux:badge>
                    @endif
                </div>
            </div>

            <div class="flex items-center gap-2">
                <flux:button icon="chevron-left" :href="$markUrl($previousDate)" wire:navigate :aria-label="__('Previous day')" data-test="mark-previous-day" />
                <div class="min-w-40 text-center" data-test="mark-date">
                    <div class="font-semibold text-zinc-800 dark:text-white">{{ $targetDate->format('D, j M Y') }}</div>
                    <flux:text class="text-xs">{{ $targetDate->toDateString() === $todayStr ? __('Today') : $targetDate->format('l') }}</flux:text>
                </div>
                @if ($nextDate <= $todayStr)
                    <flux:button icon="chevron-right" :href="$markUrl($nextDate)" wire:navigate :aria-label="__('Next day')" data-test="mark-next-day" />
                @else
                    <flux:button icon="chevron-right" disabled :aria-label="__('Next day')" data-test="mark-next-day" />
                @endif

                <flux:dropdown position="bottom" align="end">
                    <flux:button icon="ellipsis-vertical" variant="ghost" :aria-label="__('Register actions')" data-test="mark-actions" />

                    <flux:menu>
                        @if ($this->canExport)
                            <flux:menu.item icon="arrow-down-tray" wire:click="exportMonthlyAttendance" data-test="mark-export-month">
                                {{ __('Export :month attendance', ['month' => $targetDate->format('F')]) }}
                            </flux:menu.item>
                        @endif
                        <flux:menu.item icon="table-cells" :href="route('attendance.index', ['school' => $schoolId, 'tab' => \App\Enums\AttendanceTab::MonthlyAttendance->value, 'section' => $section->id, 'month' => $targetDate->format('Y-m')])" wire:navigate data-test="mark-monthly-register">
                            {{ __('Monthly attendance') }}
                        </flux:menu.item>
                        <flux:menu.item icon="clock" wire:click="openHistory" data-test="mark-history">
                            {{ __('History') }}
                        </flux:menu.item>
                        @if ($canClear)
                            <flux:menu.separator />
                            <flux:menu.item variant="danger" icon="trash" x-on:click="$flux.modal({{ \Illuminate\Support\Js::from(\App\Livewire\Attendance\DailyAttendance\Mark::CLEAR_MODAL) }}).show()" data-test="mark-clear-register">
                                {{ __('Clear register') }}
                            </flux:menu.item>
                        @endif
                    </flux:menu>
                </flux:dropdown>
            </div>
        </div>
    </flux:card>

    @if ($errors->has('version'))
        <flux:callout
            variant="danger"
            icon="exclamation-triangle"
            :heading="$errors->first('version')"
            data-test="version-conflict-banner"
        >
            <x-slot name="actions">
                <flux:button
                    type="button"
                    size="sm"
                    variant="filled"
                    x-on:click="confirmReload()"
                    data-test="reload-register-button"
                >
                    {{ __('Reload register') }}
                </flux:button>
            </x-slot>
        </flux:callout>
    @endif

    @if ($this->nonWorkingReason !== null)
        <flux:callout
            variant="warning"
            icon="calendar"
            :heading="$this->nonWorkingReason"
            :text="__('No attendance session can be started on this date.')"
            data-test="mark-non-working-banner"
        />
    @elseif ($this->readOnlyNotice !== null)
        <flux:callout
            variant="warning"
            icon="lock-closed"
            :heading="$this->readOnlyNotice"
            data-test="mark-readonly-notice"
        />
    @endif

    @if ($errors->has('statuses') || $errors->has('remarks'))
        <flux:callout
            variant="danger"
            icon="exclamation-triangle"
            :heading="$errors->first('statuses') ?: $errors->first('remarks')"
            data-test="register-validation-error"
        />
    @endif

    <form wire:submit="save" novalidate class="flex flex-col gap-4">
        @if ($rows->isEmpty())
            <flux:card>
                <div class="py-10 text-center" data-test="mark-empty-register">
                    <flux:heading>{{ __('No students on this register') }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ __('No students are enrolled in this section for :date.', ['date' => $targetDate->format('d/m/Y')]) }}
                    </flux:text>
                </div>
            </flux:card>
        @else
            <flux:card>
                <div class="flex flex-col gap-3 md:flex-row md:flex-wrap md:items-center">
                    <div class="w-full md:w-64">
                        <flux:input
                            x-model="search"
                            :placeholder="__('Search name or roll no...')"
                            :aria-label="__('Search students')"
                            icon="magnifying-glass"
                            clearable
                            data-test="mark-search"
                        />
                    </div>

                    <div class="w-full md:w-52">
                        <flux:select x-model="statusFilter" :aria-label="__('Filter by status')" data-test="mark-status-filter">
                            <flux:select.option value="" x-text="{{ \Illuminate\Support\Js::from(__('All students')) }} + ' (' + {{ $rows->count() }} + ')'">
                                {{ __('All students') }} ({{ $rows->count() }})
                            </flux:select.option>
                            @foreach ($statusOptions as $option)
                                <flux:select.option
                                    :value="$option->value"
                                    x-text="{{ \Illuminate\Support\Js::from($option->label()) }} + ' (' + countFor(@js($option->value)) + ')'"
                                    data-test="mark-status-filter-{{ $option->value }}"
                                >
                                    {{ $option->label() }} ({{ collect($this->statuses)->filter(fn ($value) => $value === $option->value)->count() }})
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                </div>

                @if ($canMark)
                    <div
                        x-show="selected.length > 0"
                        x-cloak
                        class="mt-4 flex flex-col gap-2 rounded-lg border border-violet-200 bg-violet-50 px-3 py-2 sm:flex-row sm:items-center sm:justify-between dark:border-violet-400/30 dark:bg-violet-500/10"
                        data-test="bulk-mark-bar"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-sm font-semibold text-violet-800 dark:text-violet-200" data-test="bulk-selected-count">
                                <span x-text="selected.length === 1 ? {{ \Illuminate\Support\Js::from(__('1 selected')) }} : {{ \Illuminate\Support\Js::from(__(':count selected')) }}.replace(':count', selected.length)"></span>
                            </span>
                            <span class="text-sm text-violet-700 dark:text-violet-300">{{ __('Mark selected as:') }}</span>
                            @foreach ($statusOptions as $option)
                                @php
                                    $bulkClasses = match ($option) {
                                        \App\Enums\AttendanceStatus::Present => 'bg-emerald-600 hover:bg-emerald-700 dark:bg-emerald-500',
                                        \App\Enums\AttendanceStatus::Absent => 'bg-rose-600 hover:bg-rose-700 dark:bg-rose-500',
                                        \App\Enums\AttendanceStatus::Late => 'bg-amber-500 hover:bg-amber-600',
                                        \App\Enums\AttendanceStatus::HalfDay => 'bg-sky-600 hover:bg-sky-700 dark:bg-sky-500',
                                        \App\Enums\AttendanceStatus::Leave => 'bg-violet-600 hover:bg-violet-700 dark:bg-violet-500',
                                    };
                                @endphp
                                <button
                                    type="button"
                                    wire:key="bulk-mark-{{ $option->value }}"
                                    x-on:click="markSelected(@js($option->value))"
                                    title="{{ $option->label() }}"
                                    aria-label="{{ __('Mark selected students :status', ['status' => $option->label()]) }}"
                                    class="inline-flex h-8 min-w-9 items-center justify-center whitespace-nowrap rounded-full px-3 text-xs font-semibold text-white shadow-xs transition focus:outline-none focus-visible:ring-2 focus-visible:ring-violet-500 focus-visible:ring-offset-1 {{ $bulkClasses }}"
                                    data-test="bulk-mark-{{ $option->value }}"
                                >
                                    <span class="lg:hidden">{{ $option->shortLabel() }}</span>
                                    <span class="hidden lg:inline">{{ $option->label() }}</span>
                                </button>
                            @endforeach
                        </div>

                        <flux:button type="button" size="sm" variant="ghost" x-on:click="clearSelection()" data-test="bulk-clear-selection">
                            {{ __('Clear selection') }}
                        </flux:button>
                    </div>
                @endif

                <flux:table class="mt-5" data-test="mark-students-table">
                    <flux:table.columns>
                        @if ($canMark)
                            <flux:table.column class="w-10">
                                <input
                                    type="checkbox"
                                    class="size-4 cursor-pointer rounded border-zinc-300 accent-violet-600 dark:border-white/20"
                                    :checked="allVisibleSelected"
                                    x-effect="$el.indeterminate = someVisibleSelected && ! allVisibleSelected"
                                    x-on:change="toggleAllVisible()"
                                    aria-label="{{ __('Select all students shown') }}"
                                    data-test="select-all-students"
                                />
                            </flux:table.column>
                        @endif
                        <flux:table.column class="w-16" align="center">{{ __('Roll no.') }}</flux:table.column>
                        <flux:table.column>{{ __('Student') }}</flux:table.column>
                        <flux:table.column class="px-2!">{{ __('Attendance') }}</flux:table.column>
                        <flux:table.column>{{ __('Note') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($rows as $row)
                            @php
                                $enrollmentId = $row->enrollmentId;
                                $isUnmarkedInExistingSession = $hasExistingSession && $row->status === null;
                                $isUnmarkedReadOnly = ! $canMark && $row->status === null;
                                $searchText = $searchIndex[$enrollmentId] ?? '';
                            @endphp
                            <flux:table.row
                                :key="'student-row-'.$enrollmentId"
                                x-show="matches(@js($enrollmentId), @js($searchText))"
                                x-bind:class="isSelected(@js($enrollmentId)) ? 'bg-violet-50/70 dark:bg-violet-500/10' : ''"
                                data-test="attendance-row-{{ $enrollmentId }}"
                            >
                                @if ($canMark)
                                    <flux:table.cell>
                                        <input
                                            type="checkbox"
                                            class="size-4 cursor-pointer rounded border-zinc-300 accent-violet-600 dark:border-white/20"
                                            :checked="isSelected(@js($enrollmentId))"
                                            x-on:change="toggleSelected(@js($enrollmentId))"
                                            aria-label="{{ __('Select :name', ['name' => $row->studentName]) }}"
                                            data-test="select-student-{{ $enrollmentId }}"
                                        />
                                    </flux:table.cell>
                                @endif

                                <flux:table.cell class="text-center tabular-nums">{{ $row->rollNumber ?? '—' }}</flux:table.cell>

                                <flux:table.cell>
                                    <div class="flex min-w-40 items-center gap-2.5">
                                        <flux:avatar size="sm" :src="\App\Models\Student::photoUrlFor($row->photoPath)" :name="$row->studentName" :initials="\App\Models\Student::initialsFor($row->studentName)" color="auto" />

                                        <div class="min-w-0">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="font-medium text-zinc-900 dark:text-white">{{ $row->studentName }}</span>

                                                @if ($isUnmarkedInExistingSession)
                                                    <flux:badge color="sky" size="sm" data-test="new-student-badge-{{ $enrollmentId }}">{{ __('New') }}</flux:badge>
                                                @elseif ($isUnmarkedReadOnly)
                                                    <flux:badge color="zinc" size="sm" data-test="not-taken-badge-{{ $enrollmentId }}">{{ __('Not taken') }}</flux:badge>
                                                @endif
                                            </div>

                                            @error("statuses.{$enrollmentId}")
                                                <p class="mt-0.5 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p>
                                            @enderror
                                        </div>
                                    </div>
                                </flux:table.cell>

                                <flux:table.cell class="px-2!">
                                    <div class="inline-flex items-center gap-1 2xl:gap-1.5">
                                        @foreach ($statusOptions as $option)
                                            @php
                                                [$activeClasses, $inactiveClasses, $dotActiveClasses, $dotInactiveClasses] = match ($option) {
                                                    \App\Enums\AttendanceStatus::Present => [
                                                        'border-emerald-300 bg-emerald-50 text-emerald-900 shadow-2xs dark:border-emerald-500/50 dark:bg-emerald-500/15 dark:text-emerald-100',
                                                        'border-zinc-200 bg-white text-zinc-700 hover:border-emerald-300/80 hover:bg-emerald-50/40 dark:border-white/15 dark:bg-white/5 dark:text-zinc-300 dark:hover:border-emerald-500/40 dark:hover:bg-emerald-500/10',
                                                        'border-emerald-600 bg-emerald-600 text-white dark:border-emerald-500 dark:bg-emerald-500',
                                                        'border-zinc-400/70 bg-white group-hover:border-emerald-500 group-disabled:group-hover:border-zinc-400/70 dark:border-zinc-500 dark:bg-transparent dark:group-hover:border-emerald-400/80 dark:group-disabled:group-hover:border-zinc-500',
                                                    ],
                                                    \App\Enums\AttendanceStatus::Absent => [
                                                        'border-rose-300 bg-rose-50 text-rose-900 shadow-2xs dark:border-rose-500/50 dark:bg-rose-500/15 dark:text-rose-100',
                                                        'border-zinc-200 bg-white text-zinc-700 hover:border-rose-300/80 hover:bg-rose-50/40 dark:border-white/15 dark:bg-white/5 dark:text-zinc-300 dark:hover:border-rose-500/40 dark:hover:bg-rose-500/10',
                                                        'border-rose-600 bg-rose-600 text-white dark:border-rose-500 dark:bg-rose-500',
                                                        'border-zinc-400/70 bg-white group-hover:border-rose-500 group-disabled:group-hover:border-zinc-400/70 dark:border-zinc-500 dark:bg-transparent dark:group-hover:border-rose-400/80 dark:group-disabled:group-hover:border-zinc-500',
                                                    ],
                                                    \App\Enums\AttendanceStatus::Late => [
                                                        'border-amber-300 bg-amber-50 text-amber-950 shadow-2xs dark:border-amber-500/50 dark:bg-amber-500/15 dark:text-amber-100',
                                                        'border-zinc-200 bg-white text-zinc-700 hover:border-amber-300/80 hover:bg-amber-50/40 dark:border-white/15 dark:bg-white/5 dark:text-zinc-300 dark:hover:border-amber-500/40 dark:hover:bg-amber-500/10',
                                                        'border-amber-500 bg-amber-500 text-white',
                                                        'border-zinc-400/70 bg-white group-hover:border-amber-500 group-disabled:group-hover:border-zinc-400/70 dark:border-zinc-500 dark:bg-transparent dark:group-hover:border-amber-400/80 dark:group-disabled:group-hover:border-zinc-500',
                                                    ],
                                                    \App\Enums\AttendanceStatus::HalfDay => [
                                                        'border-sky-300 bg-sky-50 text-sky-900 shadow-2xs dark:border-sky-500/50 dark:bg-sky-500/15 dark:text-sky-100',
                                                        'border-zinc-200 bg-white text-zinc-700 hover:border-sky-300/80 hover:bg-sky-50/40 dark:border-white/15 dark:bg-white/5 dark:text-zinc-300 dark:hover:border-sky-500/40 dark:hover:bg-sky-500/10',
                                                        'border-sky-600 bg-sky-600 text-white dark:border-sky-500 dark:bg-sky-500',
                                                        'border-zinc-400/70 bg-white group-hover:border-sky-500 group-disabled:group-hover:border-zinc-400/70 dark:border-zinc-500 dark:bg-transparent dark:group-hover:border-sky-400/80 dark:group-disabled:group-hover:border-zinc-500',
                                                    ],
                                                    \App\Enums\AttendanceStatus::Leave => [
                                                        'border-violet-300 bg-violet-50 text-violet-900 shadow-2xs dark:border-violet-500/50 dark:bg-violet-500/15 dark:text-violet-100',
                                                        'border-zinc-200 bg-white text-zinc-700 hover:border-violet-300/80 hover:bg-violet-50/40 dark:border-white/15 dark:bg-white/5 dark:text-zinc-300 dark:hover:border-violet-500/40 dark:hover:bg-violet-500/10',
                                                        'border-violet-600 bg-violet-600 text-white dark:border-violet-500 dark:bg-violet-500',
                                                        'border-zinc-400/70 bg-white group-hover:border-violet-500 group-disabled:group-hover:border-zinc-400/70 dark:border-zinc-500 dark:bg-transparent dark:group-hover:border-violet-400/80 dark:group-disabled:group-hover:border-zinc-500',
                                                    ],
                                                };
                                            @endphp
                                            <button
                                                type="button"
                                                wire:key="status-{{ $enrollmentId }}-{{ $option->value }}"
                                                @if ($canMark)
                                                    x-on:click="statuses[@js($enrollmentId)] = @js($option->value)"
                                                @else
                                                    disabled
                                                @endif
                                                :aria-pressed="statuses[@js($enrollmentId)] === @js($option->value)"
                                                aria-label="{{ __(':status for :name', ['status' => $option->label(), 'name' => $row->studentName]) }}"
                                                title="{{ $option->label() }}"
                                                class="group inline-flex h-9 min-w-9 items-center justify-center whitespace-nowrap rounded-full border px-2 text-xs font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-violet-500 focus-visible:ring-offset-1 disabled:cursor-not-allowed disabled:hover:border-zinc-200 disabled:hover:bg-white lg:h-8 lg:min-w-0 lg:ps-1.5 lg:pe-2 2xl:ps-2 2xl:pe-3 dark:disabled:hover:border-white/15 dark:disabled:hover:bg-white/5"
                                                :class="statuses[@js($enrollmentId)] === @js($option->value)
                                                    ? '{{ $activeClasses }}'
                                                    : '{{ $inactiveClasses }}'"
                                                data-test="status-btn-{{ $enrollmentId }}-{{ $option->value }}"
                                            >
                                                <span class="lg:hidden">{{ $option->shortLabel() }}</span>
                                                <span class="hidden items-center gap-1 lg:inline-flex 2xl:gap-1.5">
                                                    <span
                                                        aria-hidden="true"
                                                        class="inline-flex size-3.5 shrink-0 items-center justify-center rounded-full border-[1.5px] transition 2xl:size-4"
                                                        :class="statuses[@js($enrollmentId)] === @js($option->value)
                                                            ? '{{ $dotActiveClasses }}'
                                                            : '{{ $dotInactiveClasses }}'"
                                                    >
                                                        <svg
                                                            viewBox="0 0 12 12"
                                                            fill="none"
                                                            class="size-2 transition duration-150 2xl:size-2.5"
                                                            :class="statuses[@js($enrollmentId)] === @js($option->value) ? 'scale-100 opacity-100' : 'scale-50 opacity-0'"
                                                        >
                                                            <path d="M2.5 6.25L4.75 8.5L9.5 3.75" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" />
                                                        </svg>
                                                    </span>
                                                    <span>{{ $option->label() }}</span>
                                                </span>
                                            </button>
                                        @endforeach
                                    </div>
                                </flux:table.cell>

                                <flux:table.cell>
                                    <div class="w-40 2xl:w-52">
                                        <flux:input
                                            type="text"
                                            size="sm"
                                            x-model="remarks[@js($enrollmentId)]"
                                            maxlength="100"
                                            :placeholder="__('Optional note')"
                                            :aria-label="__('Remark for :name', ['name' => $row->studentName])"
                                            :disabled="! $canMark"
                                            data-test="remark-input-{{ $enrollmentId }}"
                                        />
                                        <flux:error name="remarks.{{ $enrollmentId }}" />
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>

                <div x-show="visibleCount === 0" x-cloak class="py-6 text-center" data-test="mark-filter-empty">
                    <flux:text>{{ __('No student matches this search or status.') }}</flux:text>
                </div>
            </flux:card>

            @if ($showFooter)
                <div
                    class="sticky bottom-0 z-20 flex flex-col gap-3 rounded-xl border border-zinc-200 bg-white/95 px-4 py-3 shadow-sm backdrop-blur sm:flex-row sm:items-center sm:justify-between dark:border-white/10 dark:bg-zinc-900/95"
                    data-test="attendance-sticky-footer"
                >
                    <div class="flex flex-wrap items-center gap-2 text-sm text-zinc-700 dark:text-zinc-200">
                        @foreach ($statusOptions as $option)
                            <flux:badge size="sm" :color="$option->badgeColor()" wire:key="footer-count-{{ $option->value }}" data-test="footer-badge-{{ $option->value }}">
                                {{ $option->label() }}
                                <span class="ms-1 font-semibold tabular-nums" x-text="countFor(@js($option->value))" data-test="footer-count-{{ $option->value }}"></span>
                            </flux:badge>
                        @endforeach

                        <span class="font-semibold text-zinc-900 dark:text-white" x-show="percentage !== null" data-test="footer-percentage">
                            · <span x-text="percentage"></span>%
                        </span>

                        <span class="text-amber-700 dark:text-amber-400" x-show="changedCount > 0" x-cloak data-test="unsaved-changes-count">
                            · <span x-text="changedCount === 1 ? {{ \Illuminate\Support\Js::from(__('1 unsaved change')) }} : {{ \Illuminate\Support\Js::from(__(':count unsaved changes')) }}.replace(':count', changedCount)"></span>
                        </span>
                    </div>

                    @if ($canMark)
                        <div class="flex flex-wrap items-center gap-2">
                            <flux:button type="button" variant="ghost" icon="arrow-uturn-left" x-show="changedCount > 0" x-cloak x-on:click="undoChanges()" data-test="undo-attendance-changes">
                                {{ __('Undo changes') }}
                            </flux:button>

                            <flux:button type="submit" variant="primary" class="px-6" data-test="save-attendance-button">
                                {{ __('Save attendance') }}
                            </flux:button>
                        </div>
                    @endif
                </div>
            @endif
        @endif
    </form>

    <flux:modal name="reload-attendance-register" class="w-full max-w-md" data-test="reload-register-modal">
        <div class="space-y-6">
            <div class="space-y-2">
                <flux:heading size="lg">{{ __('Discard your changes?') }}</flux:heading>
                <flux:text>
                    <span x-text="changedCount === 1 ? {{ \Illuminate\Support\Js::from(__('You have 1 unsaved change.')) }} : {{ \Illuminate\Support\Js::from(__('You have :count unsaved changes.')) }}.replace(':count', changedCount)"></span>
                    {{ __('Reloading shows the latest saved register and discards them.') }}
                </flux:text>
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button
                    variant="danger"
                    wire:click="reloadRegister"
                    x-on:click="$flux.modal('reload-attendance-register').close()"
                    data-test="confirm-reload-register"
                >
                    {{ __('Discard and reload') }}
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="leave-attendance-page" class="w-full max-w-md" data-test="leave-page-modal">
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

    @if ($canClear)
        <flux:modal :name="\App\Livewire\Attendance\DailyAttendance\Mark::CLEAR_MODAL" class="w-full max-w-md" data-test="clear-register-modal">
            <div class="space-y-6">
                <div class="space-y-2">
                    <flux:heading size="lg">{{ __('Clear this register?') }}</flux:heading>
                    <flux:text>
                        {{ __('This deletes the attendance of :count students in :section for :date. The register can then be taken again. This cannot be undone.', [
                            'count' => $rows->filter(fn ($row) => $row->status !== null)->count(),
                            'section' => $sectionLabel,
                            'date' => $targetDate->format('d/m/Y'),
                        ]) }}
                    </flux:text>
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" wire:click="clearRegister" data-test="confirm-clear-register">
                        {{ __('Clear register') }}
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif

    <flux:modal name="attendance-register-history" wire:model="showHistory" class="w-full max-w-2xl" data-test="register-history-modal">
        <div class="space-y-5">
            <div class="space-y-1">
                <flux:heading size="lg">{{ __('Register history') }}</flux:heading>
                <flux:text>{{ $sectionLabel }} · {{ $targetDate->format('d/m/Y') }}</flux:text>
            </div>

            @if ($showHistory)
                @forelse ($this->historyEntries as $entry)
                    <div class="rounded-lg border border-zinc-200 p-4 dark:border-white/10" wire:key="history-{{ $entry['id'] }}" data-test="history-entry-{{ $entry['event'] }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2">
                                <flux:badge :color="$entry['color']" size="sm"><span aria-hidden="true">&#9679;</span> {{ $entry['label'] }}</flux:badge>
                                <span class="font-medium text-zinc-800 dark:text-white">{{ $entry['causer'] }}</span>
                            </div>
                            <flux:text class="text-xs">{{ $entry['time'] }}</flux:text>
                        </div>

                        <flux:text class="mt-2 text-xs">
                            {{ __(':present P · :absent A · :late L · :half_day H · :leave LV', $entry['counts']) }}
                        </flux:text>

                        @if ($entry['changes'] !== [])
                            <ul class="mt-3 space-y-1 text-sm text-zinc-700 dark:text-zinc-300">
                                @foreach ($entry['changes'] as $change)
                                    <li wire:key="history-{{ $entry['id'] }}-change-{{ $loop->index }}">
                                        <span class="font-medium">{{ $change['student'] }}</span>:
                                        @if ($change['to'] !== null)
                                            {{ $change['from'] ?? __('Not marked') }} → {{ $change['to'] }}
                                        @endif
                                        @if ($change['remark_changed'])
                                            @if ($change['to'] !== null) · @endif
                                            {{ __('note') }} “{{ $change['remark_from'] ?? '' }}” → “{{ $change['remark_to'] ?? '' }}”
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @empty
                    <flux:text data-test="history-empty">{{ __('No changes recorded for this register yet.') }}</flux:text>
                @endforelse
            @endif
        </div>
    </flux:modal>
</div>
