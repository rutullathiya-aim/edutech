@php
    $schoolId = $this->school->id;
    $section = $this->section;
    $sectionLabel = $section->schoolClass->name.' – '.$section->name;
    $targetDate = $this->targetDate;
    $todayStr = $this->todayStr;
    $existingSession = $this->existingSession;
    $hasExistingSession = $existingSession instanceof \App\Models\AttendanceSession;
    $canMark = $this->canMark;
    $canManage = $this->canManage;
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
        toggleStatusFilter(status) {
            this.statusFilter = this.statusFilter === status ? '' : status
        },
        undoChanges() {
            this.statuses = { ...this.baseline.statuses }
            this.remarks = { ...this.baseline.remarks }
        },
        resetBaseline(detail) {
            this.baseline = { statuses: { ...(detail.statuses || {}) }, remarks: { ...(detail.remarks || {}) } }

            if (detail.nextUrl) {
                Livewire.navigate(detail.nextUrl)
            }
        },
        confirmReload() {
            if (this.changedCount > 0) {
                this.$flux.modal('reload-attendance-register').show()

                return
            }

            this.$wire.reloadRegister()
        },
        init() {
            this.warnBeforeUnload = (event) => {
                if (this.changedCount > 0) {
                    event.preventDefault()
                    event.returnValue = ''
                }
            }

            this.confirmBeforeNavigate = (event) => {
                if (this.changedCount > 0 && ! window.confirm({{ \Illuminate\Support\Js::from(__('You have unsaved attendance changes. Leave this page without saving them?')) }})) {
                    event.preventDefault()
                }
            }

            window.addEventListener('beforeunload', this.warnBeforeUnload)
            document.addEventListener('livewire:navigate', this.confirmBeforeNavigate)
        },
        destroy() {
            window.removeEventListener('beforeunload', this.warnBeforeUnload)
            document.removeEventListener('livewire:navigate', this.confirmBeforeNavigate)
        },
    }"
    x-on:{{ \App\Livewire\Attendance\Mark::REGISTER_LOADED_EVENT }}.window="resetBaseline($event.detail)"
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
                            <flux:menu.item icon="arrow-down-tray" wire:click="exportMonthlyRegister" data-test="mark-export-month">
                                {{ __('Export :month register', ['month' => $targetDate->format('F')]) }}
                            </flux:menu.item>
                        @endif
                        <flux:menu.item icon="table-cells" :href="route('attendance.index', ['school' => $schoolId, 'tab' => \App\Enums\AttendanceTab::Register->value, 'section' => $section->id, 'month' => $targetDate->format('Y-m')])" wire:navigate data-test="mark-monthly-register">
                            {{ __('Monthly register') }}
                        </flux:menu.item>
                        <flux:menu.item icon="clock" wire:click="openHistory" data-test="mark-history">
                            {{ __('History') }}
                        </flux:menu.item>
                        @if ($canClear)
                            <flux:menu.separator />
                            <flux:menu.item variant="danger" icon="trash" x-on:click="$flux.modal({{ \Illuminate\Support\Js::from(\App\Livewire\Attendance\Mark::CLEAR_MODAL) }}).show()" data-test="mark-clear-register">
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

    <form wire:submit="save" class="flex flex-col gap-4">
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
            <flux:card class="!p-0 overflow-hidden">
                <div class="flex flex-col gap-3 border-b border-zinc-200 p-4 dark:border-white/10 md:flex-row md:items-center md:justify-between">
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

                    <div class="flex flex-wrap items-center gap-2" role="group" aria-label="{{ __('Show students by status') }}">
                        <button
                            type="button"
                            x-on:click="statusFilter = ''"
                            :aria-pressed="statusFilter === ''"
                            :class="statusFilter === '' ? 'border-violet-200 bg-violet-50 text-violet-700 dark:border-violet-400/30 dark:bg-violet-500/15 dark:text-violet-300' : 'border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50 dark:border-white/10 dark:bg-white/5 dark:text-zinc-300'"
                            class="inline-flex h-8 items-center gap-1.5 rounded-full border px-3 text-xs font-semibold transition"
                            data-test="mark-filter-all"
                        >
                            {{ __('All') }} <span class="tabular-nums">{{ $rows->count() }}</span>
                        </button>
                        @foreach ($statusOptions as $option)
                            @php
                                $dotClass = match ($option) {
                                    \App\Enums\AttendanceStatus::Present => 'bg-emerald-500',
                                    \App\Enums\AttendanceStatus::Absent => 'bg-rose-500',
                                    \App\Enums\AttendanceStatus::Late => 'bg-amber-500',
                                    \App\Enums\AttendanceStatus::HalfDay => 'bg-sky-500',
                                    \App\Enums\AttendanceStatus::Leave => 'bg-violet-500',
                                };
                            @endphp
                            <button
                                type="button"
                                wire:key="mark-filter-{{ $option->value }}"
                                x-on:click="toggleStatusFilter(@js($option->value))"
                                :aria-pressed="statusFilter === @js($option->value)"
                                :class="statusFilter === @js($option->value) ? 'border-violet-200 bg-violet-50 text-violet-700 dark:border-violet-400/30 dark:bg-violet-500/15 dark:text-violet-300' : 'border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50 dark:border-white/10 dark:bg-white/5 dark:text-zinc-300'"
                                class="inline-flex h-8 items-center gap-1.5 rounded-full border px-3 text-xs font-semibold transition"
                                data-test="mark-filter-{{ $option->value }}"
                            >
                                <span class="size-2 rounded-full {{ $dotClass }}" aria-hidden="true"></span>
                                {{ $option->label() }}
                                <span class="tabular-nums" x-text="countFor(@js($option->value))">{{ collect($this->statuses)->filter(fn ($value) => $value === $option->value)->count() }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>

                <div class="divide-y divide-zinc-200 dark:divide-white/10">
                    @foreach ($rows as $row)
                        @php
                            $enrollmentId = $row->enrollmentId;
                            $hasInitialRemark = (($this->remarks[$enrollmentId] ?? '') !== '') || $errors->has("remarks.{$enrollmentId}");
                            $isUnmarkedInExistingSession = $hasExistingSession && $row->status === null;
                            $isUnmarkedReadOnly = ! $canMark && $row->status === null;
                            $searchText = $searchIndex[$enrollmentId] ?? '';
                        @endphp
                        <div
                            wire:key="student-row-{{ $enrollmentId }}"
                            x-data="{ remarkOpen: {{ \Illuminate\Support\Js::from($hasInitialRemark) }} }"
                            x-show="matches(@js($enrollmentId), @js($searchText))"
                            class="px-4 py-3"
                            data-test="attendance-row-{{ $enrollmentId }}"
                        >
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                <div class="flex min-w-0 items-center gap-3">
                                    <flux:avatar size="sm" :name="$row->studentName" :initials="\App\Models\Student::initialsFor($row->studentName)" color="auto" />

                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="truncate font-medium text-zinc-900 dark:text-white">{{ $row->studentName }}</span>

                                            @if ($isUnmarkedInExistingSession)
                                                <flux:badge color="sky" size="sm" data-test="new-student-badge-{{ $enrollmentId }}">{{ __('New') }}</flux:badge>
                                            @elseif ($isUnmarkedReadOnly)
                                                <flux:badge color="zinc" size="sm" data-test="not-taken-badge-{{ $enrollmentId }}">{{ __('Not taken') }}</flux:badge>
                                            @endif
                                        </div>

                                        <flux:text class="text-xs">
                                            {{ $row->rollNumber !== null ? __('Roll no. :number', ['number' => $row->rollNumber]) : __('No roll number') }}
                                        </flux:text>

                                        @error("statuses.{$enrollmentId}")
                                            <p class="mt-0.5 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p>
                                        @enderror
                                    </div>
                                </div>

                                <div class="flex items-center gap-2">
                                    <div class="grid flex-1 grid-cols-5 gap-1 rounded-xl bg-zinc-100 p-1 sm:flex sm:flex-initial dark:bg-white/5">
                                        @foreach ($statusOptions as $option)
                                            @php
                                                $activeClasses = match ($option) {
                                                    \App\Enums\AttendanceStatus::Present => 'bg-emerald-600 text-white shadow-sm dark:bg-emerald-500',
                                                    \App\Enums\AttendanceStatus::Absent => 'bg-rose-600 text-white shadow-sm dark:bg-rose-500',
                                                    \App\Enums\AttendanceStatus::Late => 'bg-amber-500 text-white shadow-sm dark:bg-amber-500',
                                                    \App\Enums\AttendanceStatus::HalfDay => 'bg-sky-600 text-white shadow-sm dark:bg-sky-500',
                                                    \App\Enums\AttendanceStatus::Leave => 'bg-violet-600 text-white shadow-sm dark:bg-violet-500',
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
                                                class="inline-flex h-10 min-w-11 items-center justify-center rounded-lg px-2 text-sm font-semibold transition focus:outline-none focus-visible:ring-2 focus-visible:ring-violet-500 disabled:cursor-not-allowed"
                                                :class="statuses[@js($enrollmentId)] === @js($option->value)
                                                    ? '{{ $activeClasses }}'
                                                    : 'text-zinc-600 hover:bg-white hover:text-zinc-900 disabled:hover:bg-transparent dark:text-zinc-300 dark:hover:bg-white/10'"
                                                data-test="status-btn-{{ $enrollmentId }}-{{ $option->value }}"
                                            >
                                                {{ $option->shortLabel() }}
                                            </button>
                                        @endforeach
                                    </div>

                                    <button
                                        type="button"
                                        x-on:click="remarkOpen = ! remarkOpen"
                                        :aria-expanded="remarkOpen"
                                        aria-label="{{ __('Note for :name', ['name' => $row->studentName]) }}"
                                        title="{{ __('Note') }}"
                                        class="relative inline-flex size-10 shrink-0 items-center justify-center rounded-lg border border-zinc-200 text-zinc-600 transition hover:bg-zinc-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-violet-500 dark:border-white/10 dark:text-zinc-300 dark:hover:bg-white/10"
                                        data-test="toggle-remark-{{ $enrollmentId }}"
                                    >
                                        <flux:icon.chat-bubble-left-ellipsis class="size-5" />
                                        <span
                                            x-show="(remarks?.[@js($enrollmentId)] ?? '') !== ''"
                                            x-cloak
                                            class="absolute right-1.5 top-1.5 size-2 rounded-full bg-violet-500"
                                            aria-hidden="true"
                                        ></span>
                                    </button>
                                </div>
                            </div>

                            <div x-show="remarkOpen" x-cloak class="mt-3 sm:ps-11">
                                <flux:field>
                                    <flux:input
                                        type="text"
                                        x-model="remarks[@js($enrollmentId)]"
                                        maxlength="100"
                                        :placeholder="__('Optional remark (e.g. came at 9:40)')"
                                        :aria-label="__('Remark for :name', ['name' => $row->studentName])"
                                        :disabled="! $canMark"
                                        data-test="remark-input-{{ $enrollmentId }}"
                                    />
                                    <flux:error name="remarks.{{ $enrollmentId }}" />
                                </flux:field>
                            </div>
                        </div>
                    @endforeach

                    <div x-show="visibleCount === 0" x-cloak class="px-4 py-6 text-center" data-test="mark-filter-empty">
                        <flux:text>{{ __('No student matches this search or status.') }}</flux:text>
                    </div>
                </div>
            </flux:card>

            @if ($showFooter)
                <div
                    class="sticky bottom-0 z-20 flex flex-col gap-3 rounded-xl border border-zinc-200 bg-white/95 px-4 py-3 shadow-sm backdrop-blur sm:flex-row sm:items-center sm:justify-between dark:border-white/10 dark:bg-zinc-900/95"
                    data-test="attendance-sticky-footer"
                >
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-zinc-700 dark:text-zinc-200">
                        @foreach ($statusOptions as $option)
                            @php
                                $dotClass = match ($option) {
                                    \App\Enums\AttendanceStatus::Present => 'bg-emerald-500',
                                    \App\Enums\AttendanceStatus::Absent => 'bg-rose-500',
                                    \App\Enums\AttendanceStatus::Late => 'bg-amber-500',
                                    \App\Enums\AttendanceStatus::HalfDay => 'bg-sky-500',
                                    \App\Enums\AttendanceStatus::Leave => 'bg-violet-500',
                                };
                            @endphp
                            <span class="inline-flex items-center gap-1.5" title="{{ $option->label() }}" wire:key="footer-count-{{ $option->value }}">
                                <span class="size-2 rounded-full {{ $dotClass }}" aria-hidden="true"></span>
                                <span class="font-semibold tabular-nums" x-text="countFor(@js($option->value))" data-test="footer-count-{{ $option->value }}"></span>
                                <span class="text-zinc-500 dark:text-zinc-400">{{ $option->shortLabel() }}</span>
                            </span>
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

                            @if ($canManage)
                                <flux:button type="button" wire:click="save(true)" wire:loading.attr="disabled" wire:target="save" data-test="save-and-next-button">
                                    {{ __('Save & next section') }}
                                </flux:button>
                            @endif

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

    @if ($canClear)
        <flux:modal :name="\App\Livewire\Attendance\Mark::CLEAR_MODAL" class="w-full max-w-md" data-test="clear-register-modal">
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
