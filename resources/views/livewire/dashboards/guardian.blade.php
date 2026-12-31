<div class="flex w-full flex-1 flex-col gap-6" data-test="guardian-portal">
    @if ($isDashboardEmbedded)
        <livewire:dashboards.general />
    @else
        <x-dashboard.school-header
            :school="$this->school"
            :academic-year="$this->currentAcademicYear"
            :title="__('Family portal')"
            :text="__('View attendance, fee dues, and receipts for your linked children.')"
        />
    @endif

    @if ($this->children->isEmpty())
        <flux:card class="space-y-2 p-6" data-test="parent-no-children">
            <flux:heading size="lg">{{ __('No linked children') }}</flux:heading>
            <flux:text>
                {{ __('No student profiles are linked to your parent account in this school yet. Please contact the school office if you expect to see your child here.') }}
            </flux:text>
        </flux:card>
    @else
        <flux:card class="space-y-3 p-5" data-test="parent-child-switcher">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <flux:heading size="lg">{{ trans_choice('Your child|Your children', $this->children->count()) }}</flux:heading>
                <flux:text class="text-xs text-zinc-500">
                    {{ trans_choice(':count linked student|:count linked students', $this->children->count(), ['count' => $this->children->count()]) }}
                </flux:text>
            </div>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($this->children as $childOption)
                    @php
                        $isSelected = $this->selectedChild?->id === $childOption->id;
                        $childClassSummary = $this->enrollmentSummaryForChild($childOption);
                    @endphp
                    <button
                        type="button"
                        wire:key="parent-child-option-{{ $childOption->id }}"
                        wire:click="selectChild({{ \Illuminate\Support\Js::from($childOption->id) }})"
                        aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                        data-test="select-child-{{ $childOption->id }}"
                        @class([
                            'flex items-center justify-between gap-3 rounded-xl border p-3.5 text-left transition',
                            'border-[var(--color-accent)] bg-violet-50/70 ring-1 ring-[var(--color-accent)] dark:bg-violet-500/10' => $isSelected,
                            'border-zinc-200 hover:border-zinc-300 dark:border-zinc-700 dark:hover:border-zinc-600' => ! $isSelected,
                        ])
                    >
                        <div class="flex min-w-0 items-center gap-3">
                            <flux:avatar
                                size="sm"
                                :name="$childOption->name"
                                :initials="$childOption->initials()"
                                color="auto"
                                class="shrink-0"
                            />
                            <div class="min-w-0">
                                <div class="truncate font-semibold text-zinc-900 dark:text-white">
                                    {{ $childOption->name }}
                                </div>
                                <div class="truncate text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ $childOption->admission_no }}
                                    @if ($childClassSummary !== null)
                                        · {{ $childClassSummary }}
                                    @endif
                                </div>
                            </div>
                        </div>

                        <flux:badge :color="$childOption->status->badgeColor()" size="sm" class="shrink-0">
                            {{ $childOption->status->label() }}
                        </flux:badge>
                    </button>
                @endforeach
            </div>
        </flux:card>

        @php
            $snapshot = $this->childSnapshot;
        @endphp

        @if ($snapshot !== null)
            @php
                $childStudent = $snapshot['student'];
                $attendance = $snapshot['attendance'];
                $fees = $snapshot['fees'];
            @endphp

            <flux:card class="p-6" data-test="parent-child-overview">
                <div class="flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">
                    <div class="flex items-center gap-4">
                        <flux:avatar
                            size="xl"
                            :name="$childStudent->name"
                            :initials="$childStudent->initials()"
                            color="auto"
                            class="size-16 shrink-0"
                        />

                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <flux:heading size="lg" class="truncate">{{ $childStudent->name }}</flux:heading>
                                <flux:badge :color="$childStudent->status->badgeColor()" size="sm" data-test="parent-child-status">
                                    &#9679; {{ $childStudent->status->label() }}
                                </flux:badge>
                            </div>
                            <flux:text class="font-mono text-sm">
                                {{ __('Admission No:') }} {{ $childStudent->admission_no }}
                            </flux:text>
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-3 lg:gap-8">
                        <div>
                            <flux:text class="text-xs uppercase tracking-wide">{{ __('Class & section') }}</flux:text>
                            <div class="mt-0.5 font-medium text-zinc-900 dark:text-white" data-test="parent-child-class">
                                @if ($snapshot['class_section_label'] !== null)
                                    {{ $snapshot['class_section_label'] }}
                                    @if ($snapshot['roll_number'] !== null)
                                        · {{ __('Roll :roll', ['roll' => $snapshot['roll_number']]) }}
                                    @endif
                                @else
                                    {{ __('Not enrolled') }}
                                @endif
                            </div>
                        </div>

                        <div>
                            <flux:text class="text-xs uppercase tracking-wide">{{ __('Academic year') }}</flux:text>
                            <div class="mt-0.5 font-medium text-zinc-900 dark:text-white" data-test="parent-child-year">
                                {{ $snapshot['academic_year_name'] ?? '—' }}
                            </div>
                        </div>

                        <div>
                            <flux:text class="text-xs uppercase tracking-wide">{{ __('Class teacher') }}</flux:text>
                            <div class="mt-0.5 font-medium text-zinc-900 dark:text-white" data-test="parent-child-teacher">
                                {{ $snapshot['class_teacher_name'] ?? __('Not assigned') }}
                            </div>
                        </div>
                    </div>
                </div>
            </flux:card>

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-test="parent-summary-tiles">
                <flux:card class="space-y-1 p-5">
                    <flux:text class="text-sm">{{ __('Attendance') }}</flux:text>
                    <div class="text-2xl font-semibold text-zinc-900 dark:text-zinc-100" data-test="parent-attendance-percentage">
                        {{ $attendance['percentage'] !== null ? number_format($attendance['percentage'], 1).'%' : '—' }}
                    </div>
                    <flux:text class="text-xs text-zinc-500">
                        {{ trans_choice(':count session marked|:count sessions marked', $attendance['total_marked'], ['count' => $attendance['total_marked']]) }}
                    </flux:text>
                </flux:card>

                <flux:card class="space-y-1 p-5">
                    <flux:text class="text-sm">{{ __('Total billed') }}</flux:text>
                    <div class="text-2xl font-semibold text-zinc-900 dark:text-zinc-100" data-test="parent-fee-billed">
                        {{ \App\Support\Money::format($fees['billed_paise']) }}
                    </div>
                    @if ($fees['concession_paise'] > 0)
                        <flux:text class="text-xs text-emerald-700 dark:text-emerald-400">
                            {{ __('Concession: :amount', ['amount' => \App\Support\Money::format($fees['concession_paise'])]) }}
                        </flux:text>
                    @endif
                </flux:card>

                <flux:card class="space-y-1 p-5">
                    <flux:text class="text-sm">{{ __('Total paid') }}</flux:text>
                    <div class="text-2xl font-semibold text-emerald-700 dark:text-emerald-400" data-test="parent-fee-paid">
                        {{ \App\Support\Money::format($fees['paid_paise']) }}
                    </div>
                </flux:card>

                <flux:card class="space-y-1 p-5">
                    <flux:text class="text-sm">{{ __('Balance due') }}</flux:text>
                    <div class="text-2xl font-semibold text-zinc-900 dark:text-zinc-100" data-test="parent-fee-due">
                        {{ \App\Support\Money::format($fees['due_paise']) }}
                    </div>
                </flux:card>
            </div>

            <flux:card class="space-y-4 p-6" data-test="parent-attendance-card">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <flux:heading size="lg">{{ __('Recent attendance') }}</flux:heading>
                        <flux:subheading>{{ __('Summary and recent daily marks for the active enrollment.') }}</flux:subheading>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        <flux:badge color="green" size="sm">{{ \App\Enums\AttendanceStatus::Present->label() }}: {{ $attendance['present'] }}</flux:badge>
                        <flux:badge color="rose" size="sm">{{ \App\Enums\AttendanceStatus::Absent->label() }}: {{ $attendance['absent'] }}</flux:badge>
                        <flux:badge color="amber" size="sm">{{ \App\Enums\AttendanceStatus::Late->label() }}: {{ $attendance['late'] }}</flux:badge>
                        <flux:badge color="amber" size="sm">{{ \App\Enums\AttendanceStatus::HalfDay->label() }}: {{ $attendance['half_day'] }}</flux:badge>
                        <flux:badge color="sky" size="sm">{{ \App\Enums\AttendanceStatus::Leave->label() }}: {{ $attendance['leave'] }}</flux:badge>
                    </div>
                </div>

                @if ($attendance['recent_records']->isEmpty())
                    <flux:text>{{ __('No attendance records marked yet.') }}</flux:text>
                @else
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Date') }}</flux:table.column>
                            <flux:table.column>{{ __('Status') }}</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($attendance['recent_records'] as $record)
                                <flux:table.row :key="'parent-att-'.$record->id" data-test="parent-attendance-row-{{ $record->id }}">
                                    <flux:table.cell variant="strong">
                                        <span class="inline-flex items-center gap-1.5">
                                            <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                            {{ \App\Support\IndianDate::format($record->date) }}
                                        </span>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge :color="$this->attendanceBadgeColor($record->status)" size="sm">
                                            {{ $record->status->label() }}
                                        </flux:badge>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                @endif
            </flux:card>

            <div class="grid gap-6 xl:grid-cols-2" data-test="parent-fees-card">
                <flux:card class="space-y-4 p-6" data-test="parent-fee-charges">
                    <flux:heading size="lg">{{ __('Fee charges') }}</flux:heading>

                    @if ($fees['charges']->isEmpty())
                        <flux:text>{{ __('No fee charges recorded for this enrollment.') }}</flux:text>
                    @else
                        <flux:table>
                            <flux:table.columns>
                                <flux:table.column>{{ __('Fee head') }}</flux:table.column>
                                <flux:table.column>{{ __('Due date') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Net') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Paid') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Due') }}</flux:table.column>
                            </flux:table.columns>

                            <flux:table.rows>
                                @foreach ($fees['charges'] as $charge)
                                    @php
                                        $owedPaise = $charge->owedPaise();
                                    @endphp
                                    <flux:table.row :key="'parent-charge-'.$charge->id" data-test="parent-fee-charge-row-{{ $charge->id }}">
                                        <flux:table.cell variant="strong">
                                            <div>{{ $charge->feeHead->name }}</div>
                                            <div class="text-xs font-normal text-zinc-500">
                                                {{ $charge->installment?->name ?? __('Additional charge') }}
                                            </div>
                                        </flux:table.cell>
                                        <flux:table.cell>
                                            <flux:text class="inline-flex items-center gap-1.5">
                                                <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                                {{ \App\Support\IndianDate::format($charge->due_date) }}
                                            </flux:text>
                                        </flux:table.cell>
                                        <flux:table.cell align="end">{{ \App\Support\Money::format($charge->netAmountPaise()) }}</flux:table.cell>
                                        <flux:table.cell align="end">{{ \App\Support\Money::format($charge->paid_paise) }}</flux:table.cell>
                                        <flux:table.cell align="end" class="font-semibold">{{ \App\Support\Money::format($owedPaise) }}</flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    @endif
                </flux:card>

                <flux:card class="space-y-4 p-6" data-test="parent-fee-receipts">
                    <flux:heading size="lg">{{ __('Receipts') }}</flux:heading>

                    @if ($fees['receipts']->isEmpty())
                        <flux:text>{{ __('No fee receipts recorded yet.') }}</flux:text>
                    @else
                        <flux:table>
                            <flux:table.columns>
                                <flux:table.column>{{ __('Receipt No') }}</flux:table.column>
                                <flux:table.column>{{ __('Payment date') }}</flux:table.column>
                                <flux:table.column>{{ __('Mode') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                                <flux:table.column>{{ __('Status') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                            </flux:table.columns>

                            <flux:table.rows>
                                @foreach ($fees['receipts'] as $receipt)
                                    <flux:table.row :key="'parent-receipt-'.$receipt->id" data-test="parent-fee-receipt-row-{{ $receipt->id }}">
                                        <flux:table.cell variant="strong">{{ $receipt->receipt_number_formatted }}</flux:table.cell>
                                        <flux:table.cell>
                                            <flux:text class="inline-flex items-center gap-1.5">
                                                <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                                {{ \App\Support\IndianDate::format($receipt->paid_on) }}
                                            </flux:text>
                                        </flux:table.cell>
                                        <flux:table.cell>{{ $receipt->payment_mode->label() }}</flux:table.cell>
                                        <flux:table.cell align="end" class="font-semibold">{{ \App\Support\Money::format($receipt->amount_paise) }}</flux:table.cell>
                                        <flux:table.cell>
                                            @if ($receipt->isCancelled())
                                                <flux:badge color="rose" size="sm">{{ __('Cancelled') }}</flux:badge>
                                            @else
                                                <flux:badge color="green" size="sm">{{ __('Paid') }}</flux:badge>
                                            @endif
                                        </flux:table.cell>
                                        <flux:table.cell align="end">
                                            <flux:button
                                                size="sm"
                                                variant="ghost"
                                                icon="printer"
                                                :href="route('parent.receipts.print', ['school' => $this->school->id, 'receipt' => $receipt->id])"
                                                target="_blank"
                                                rel="noopener"
                                                data-test="parent-print-receipt-{{ $receipt->id }}"
                                            >
                                                {{ __('Print receipt') }}
                                            </flux:button>
                                        </flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    @endif
                </flux:card>
            </div>
        @endif
    @endif
</div>
