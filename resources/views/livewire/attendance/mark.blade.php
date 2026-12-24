@php
    $hasExistingSession = $this->existingSession instanceof \App\Models\AttendanceSession;
    $canMark = $this->canMark;
    $statusOptions = $this->statusOptions;
    $showFooter = $hasExistingSession || $canMark;
@endphp

<div
    class="mx-auto flex w-full max-w-4xl flex-1 flex-col gap-5 py-4 {{ $showFooter ? 'pb-24 sm:pb-8' : '' }}"
    x-data="{
        statuses: $wire.entangle('statuses'),
        countFor(status) {
            const values = Object.values(this.statuses || {});
            let total = 0;

            for (let i = 0; i < values.length; i++) {
                if (values[i] === status) {
                    total++;
                }
            }

            return total;
        },
        markAllPresent() {
            const next = { ...(this.statuses || {}) };

            for (const key of Object.keys(next)) {
                next[key] = 'present';
            }

            this.statuses = next;
        },
    }"
>
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="space-y-1">
            <div class="flex items-center gap-2 text-sm text-zinc-500">
                <a
                    href="{{ route('attendance.index', ['school' => $this->school->id, 'date' => $this->date]) }}"
                    wire:navigate
                    class="inline-flex items-center gap-1 font-medium text-zinc-600 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white"
                    data-test="back-to-attendance"
                >
                    ← {{ __('Attendance') }}
                </a>
                <span>/</span>
                <span>{{ $this->section->schoolClass->name }} – {{ $this->section->name }}</span>
            </div>

            <flux:heading size="xl">
                {{ $this->section->schoolClass->name }} – {{ $this->section->name }}
            </flux:heading>

            <div class="flex flex-wrap items-center gap-2 text-sm text-zinc-600 dark:text-zinc-300">
                <span>{{ $this->targetDate->format('d/m/Y · l') }}</span>
                @if ($this->savedBySummary !== null)
                    <flux:badge color="green" size="sm" data-test="saved-by-summary">
                        {{ $this->savedBySummary }}
                    </flux:badge>
                @else
                    <flux:badge color="zinc" size="sm" data-test="mark-not-taken-badge">
                        {{ __('Not taken') }}
                    </flux:badge>
                @endif
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($canMark && $this->register->rows->isNotEmpty())
                <flux:button
                    type="button"
                    variant="outline"
                    class="min-h-11"
                    x-on:click="markAllPresent()"
                    data-test="mark-all-present"
                >
                    {{ __('Mark all present') }}
                </flux:button>
            @endif

            <flux:button
                type="button"
                variant="ghost"
                class="min-h-11"
                wire:click="exportMonthlyRegister"
                data-test="mark-export-month"
            >
                {{ __('Export month') }}
            </flux:button>
        </div>
    </div>

    @if ($errors->has('export') || $errors->has('month'))
        <flux:callout
            variant="danger"
            icon="exclamation-triangle"
            :heading="$errors->first('export') ?: $errors->first('month')"
            data-test="export-error-banner"
        />
    @endif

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
                    wire:click="reloadRegister"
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
        @if ($this->register->rows->isEmpty())
            <flux:card class="p-6">
                <div class="py-10 text-center">
                    <flux:heading>{{ __('No students on this register') }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ __('No students are enrolled in this section for :date.', ['date' => $this->targetDate->format('d/m/Y')]) }}
                    </flux:text>
                </div>
            </flux:card>
        @else
            <div class="flex flex-col gap-3">
                @foreach ($this->register->rows as $row)
                    @php
                        $enrollmentId = $row->enrollmentId;
                        $hasInitialRemark = ($this->remarks[$enrollmentId] ?? '') !== '' || $errors->has("remarks.{$enrollmentId}");
                        $isUnmarkedInExistingSession = $hasExistingSession && $row->status === null;
                        $isUnmarkedReadOnly = ! $canMark && $row->status === null;
                    @endphp
                    <flux:card
                        class="p-3 sm:p-4"
                        wire:key="student-row-{{ $enrollmentId }}"
                        x-data="{ remarkOpen: {{ \Illuminate\Support\Js::from($hasInitialRemark) }} }"
                        data-test="attendance-row-{{ $enrollmentId }}"
                    >
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div class="flex min-w-0 items-center justify-between gap-3">
                                <div class="flex min-w-0 items-center gap-3">
                                    <span class="inline-flex size-9 shrink-0 items-center justify-center rounded-lg bg-zinc-100 text-sm font-semibold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">
                                        {{ $row->rollNumber ?? '—' }}
                                    </span>

                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="truncate font-medium text-zinc-900 dark:text-white">
                                                {{ $row->studentName }}
                                            </span>

                                            @if ($isUnmarkedInExistingSession)
                                                <flux:badge color="sky" size="sm" data-test="new-student-badge-{{ $enrollmentId }}">
                                                    {{ __('New') }}
                                                </flux:badge>
                                            @elseif ($isUnmarkedReadOnly)
                                                <flux:badge color="zinc" size="sm" data-test="not-taken-badge-{{ $enrollmentId }}">
                                                    {{ __('Not taken') }}
                                                </flux:badge>
                                            @endif
                                        </div>

                                        @error("statuses.{$enrollmentId}")
                                            <p class="mt-0.5 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p>
                                        @enderror
                                    </div>
                                </div>

                                <button
                                    type="button"
                                    x-on:click="remarkOpen = ! remarkOpen"
                                    class="inline-flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-lg border border-zinc-200 px-2.5 text-xs font-medium text-zinc-600 hover:bg-zinc-100 sm:hidden dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800"
                                    :aria-expanded="remarkOpen"
                                    data-test="toggle-remark-mobile-{{ $enrollmentId }}"
                                >
                                    {{ __('Note') }}
                                </button>
                            </div>

                            <div class="flex items-center gap-1.5 sm:gap-2">
                                <div class="grid flex-1 grid-cols-5 gap-1.5 sm:flex sm:flex-initial">
                                    @foreach ($statusOptions as $option)
                                        @php
                                            $activeClasses = match ($option) {
                                                \App\Enums\AttendanceStatus::Present => 'border-emerald-600 bg-emerald-600 text-white dark:border-emerald-500 dark:bg-emerald-500',
                                                \App\Enums\AttendanceStatus::Absent => 'border-rose-600 bg-rose-600 text-white dark:border-rose-500 dark:bg-rose-500',
                                                \App\Enums\AttendanceStatus::Late => 'border-amber-500 bg-amber-500 text-white dark:border-amber-500 dark:bg-amber-500',
                                                \App\Enums\AttendanceStatus::HalfDay => 'border-sky-600 bg-sky-600 text-white dark:border-sky-500 dark:bg-sky-500',
                                                \App\Enums\AttendanceStatus::Leave => 'border-violet-600 bg-violet-600 text-white dark:border-violet-500 dark:bg-violet-500',
                                            };
                                        @endphp
                                        <button
                                            type="button"
                                            @if ($canMark)
                                                x-on:click="statuses[@js($enrollmentId)] = @js($option->value)"
                                            @else
                                                disabled
                                            @endif
                                            :aria-pressed="statuses[@js($enrollmentId)] === @js($option->value)"
                                            aria-label="{{ $option->label() }} for {{ $row->studentName }}"
                                            class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg border px-2 text-sm font-semibold transition focus:outline-none focus:ring-2 focus:ring-zinc-400 disabled:cursor-not-allowed disabled:opacity-70"
                                            :class="statuses[@js($enrollmentId)] === @js($option->value)
                                                ? '{{ $activeClasses }}'
                                                : 'border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800'"
                                            data-test="status-btn-{{ $enrollmentId }}-{{ $option->value }}"
                                        >
                                            {{ $option->shortLabel() }}
                                        </button>
                                    @endforeach
                                </div>

                                <button
                                    type="button"
                                    x-on:click="remarkOpen = ! remarkOpen"
                                    class="hidden min-h-11 shrink-0 items-center justify-center rounded-lg border border-zinc-200 px-3 text-xs font-medium text-zinc-600 hover:bg-zinc-100 sm:inline-flex dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800"
                                    :aria-expanded="remarkOpen"
                                    data-test="toggle-remark-{{ $enrollmentId }}"
                                >
                                    {{ __('Note') }}
                                </button>
                            </div>
                        </div>

                        <div x-show="remarkOpen" x-cloak class="mt-3 border-t border-zinc-100 pt-3 dark:border-zinc-800">
                            <flux:field>
                                <flux:input
                                    type="text"
                                    wire:model="remarks.{{ $enrollmentId }}"
                                    maxlength="100"
                                    :placeholder="__('Optional remark (e.g. came at 9:40)')"
                                    :disabled="! $canMark"
                                    data-test="remark-input-{{ $enrollmentId }}"
                                />
                                <flux:error name="remarks.{{ $enrollmentId }}" />
                            </flux:field>
                        </div>
                    </flux:card>
                @endforeach
            </div>

            @if ($showFooter)
                <div
                    class="sticky bottom-0 z-20 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-white/95 px-4 py-3 shadow-sm backdrop-blur dark:border-zinc-700 dark:bg-zinc-900/95"
                    data-test="attendance-sticky-footer"
                >
                    <div class="flex flex-wrap items-center gap-2 text-sm font-medium text-zinc-700 dark:text-zinc-200">
                        <span><span x-text="countFor('present')"></span> P</span>
                        <span>·</span>
                        <span><span x-text="countFor('absent')"></span> A</span>
                        <span>·</span>
                        <span><span x-text="countFor('late')"></span> L</span>
                        <span>·</span>
                        <span><span x-text="countFor('half_day')"></span> H</span>
                        <span>·</span>
                        <span><span x-text="countFor('leave')"></span> LV</span>
                    </div>

                    @if ($canMark)
                        <flux:button
                            type="submit"
                            variant="primary"
                            class="min-h-11 px-6"
                            data-test="save-attendance-button"
                        >
                            {{ __('Save attendance') }}
                        </flux:button>
                    @endif
                </div>
            @endif
        @endif
    </form>
</div>
