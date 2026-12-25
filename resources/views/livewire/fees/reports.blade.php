<div class="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 py-4">
    @php
        $schoolId = $this->school->id;
        $canCollectFees = $this->canCollectFees;
    @endphp

    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl">{{ __('Fee reports') }}</flux:heading>
            <flux:subheading>{{ __('Day book collections, overdue fee defaulters, class-wise collection summaries, and Excel exports.') }}</flux:subheading>
        </div>

        @if ($canCollectFees)
            <flux:button
                variant="primary"
                icon="currency-rupee"
                :href="route('fees.collect', ['school' => $schoolId])"
                wire:navigate
            >
                {{ __('Collect fees') }}
            </flux:button>
        @endif
    </div>

    <div class="flex flex-wrap gap-2 border-b border-zinc-200 pb-3 dark:border-zinc-700" data-test="fee-reports-tabs">
        @foreach (\App\Enums\FeeReportTab::cases() as $reportTab)
            <flux:button
                size="sm"
                :variant="$activeTab === $reportTab->value ? 'primary' : 'ghost'"
                wire:click="setTab({{ \Illuminate\Support\Js::from($reportTab->value) }})"
                wire:key="report-tab-{{ $reportTab->value }}"
                data-test="tab-{{ $reportTab->value }}"
            >
                {{ $reportTab->label() }}
            </flux:button>
        @endforeach
    </div>

    @if ($activeTab === 'day-book')
        @php
            $dayBook = $this->dayBookReport;
        @endphp

        <flux:card class="space-y-4 p-6" data-test="day-book-filters">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div class="flex flex-wrap items-end gap-4">
                    <div>
                        <x-date-picker wire:model.live="dayBookStart" :label="__('From date')" :invalid="isset($dayBook['errors']['dayBookStart'])" data-test="day-book-start-input" />
                        <flux:error :message="$dayBook['errors']['dayBookStart'] ?? null" data-test="day-book-start-error" />
                    </div>

                    <div>
                        <x-date-picker wire:model.live="dayBookEnd" :label="__('To date')" :invalid="isset($dayBook['errors']['dayBookEnd'])" data-test="day-book-end-input" />
                        <flux:error :message="$dayBook['errors']['dayBookEnd'] ?? null" data-test="day-book-end-error" />
                    </div>

                    <div class="flex gap-2">
                        <flux:button size="sm" variant="outline" wire:click="selectToday" data-test="day-book-today-btn">
                            {{ __('Today') }}
                        </flux:button>
                        <flux:button size="sm" variant="outline" wire:click="selectThisMonth" data-test="day-book-month-btn">
                            {{ __('This month') }}
                        </flux:button>
                    </div>
                </div>

                <flux:button
                    variant="outline"
                    icon="arrow-down-tray"
                    wire:click="exportDayBook"
                    wire:loading.attr="disabled"
                    wire:target="exportDayBook"
                    data-test="export-day-book-button"
                >
                    {{ __('Export Excel (.xlsx)') }}
                </flux:button>
            </div>
        </flux:card>

        <div class="grid gap-4 sm:grid-cols-3" data-test="day-book-kpis">
            <flux:card class="p-4">
                <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Total collected (Active)') }}</flux:text>
                <div class="mt-1 text-2xl font-semibold text-zinc-900 dark:text-white" data-test="day-book-total-collected">
                    {{ \App\Support\Money::format($dayBook['total_collected_paise']) }}
                </div>
                <flux:text class="mt-0.5 text-xs text-zinc-500">
                    {{ trans_choice(':count active receipt|:count active receipts', $dayBook['active_count'], ['count' => $dayBook['active_count']]) }}
                </flux:text>
            </flux:card>

            <flux:card class="p-4">
                <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Cancelled (Excluded)') }}</flux:text>
                <div class="mt-1 text-2xl font-semibold text-rose-700 dark:text-rose-400" data-test="day-book-total-cancelled">
                    {{ \App\Support\Money::format($dayBook['cancelled_total_paise']) }}
                </div>
                <flux:text class="mt-0.5 text-xs text-zinc-500">
                    {{ trans_choice(':count cancelled receipt|:count cancelled receipts', $dayBook['cancelled_count'], ['count' => $dayBook['cancelled_count']]) }}
                </flux:text>
            </flux:card>

            <flux:card class="p-4">
                <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Period') }}</flux:text>
                <div class="mt-1 text-lg font-semibold text-zinc-900 dark:text-white">
                    {{ $dayBook['start_date'] !== '' ? \App\Support\IndianDate::format($dayBook['start_date']) : '—' }}
                    –
                    {{ $dayBook['end_date'] !== '' ? \App\Support\IndianDate::format($dayBook['end_date']) : '—' }}
                </div>
                <flux:text class="mt-0.5 text-xs text-zinc-500">{{ __('Totals include active receipts only') }}</flux:text>
            </flux:card>
        </div>

        <div class="grid gap-6 md:grid-cols-2">
            <flux:card class="space-y-3 p-6" data-test="day-book-by-mode">
                <flux:heading size="md">{{ __('Collection by payment mode') }}</flux:heading>

                @if ($dayBook['by_mode'] === [])
                    <flux:text>{{ __('No active collections in this period.') }}</flux:text>
                @else
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Mode') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Receipts') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($dayBook['by_mode'] as $modeRow)
                                <flux:table.row :key="'mode-'.$modeRow['mode']">
                                    <flux:table.cell variant="strong">{{ $modeRow['label'] }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ $modeRow['count'] }}</flux:table.cell>
                                    <flux:table.cell align="end" class="font-semibold">{{ \App\Support\Money::format($modeRow['total_paise']) }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                @endif
            </flux:card>

            <flux:card class="space-y-3 p-6" data-test="day-book-by-collector">
                <flux:heading size="md">{{ __('Collection by staff') }}</flux:heading>

                @if ($dayBook['by_collector'] === [])
                    <flux:text>{{ __('No active collections in this period.') }}</flux:text>
                @else
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Collector') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Receipts') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($dayBook['by_collector'] as $collectorRow)
                                <flux:table.row :key="'collector-'.$collectorRow['collector_id']">
                                    <flux:table.cell variant="strong">{{ $collectorRow['collector_name'] }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ $collectorRow['count'] }}</flux:table.cell>
                                    <flux:table.cell align="end" class="font-semibold">{{ \App\Support\Money::format($collectorRow['total_paise']) }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                @endif
            </flux:card>
        </div>

        <flux:card class="space-y-3 p-6" data-test="day-book-active-receipts">
            <flux:heading size="lg">{{ __('Active receipts') }}</flux:heading>

            @if ($dayBook['active_receipts'] === [])
                <flux:text>{{ __('No active receipts found for the selected dates.') }}</flux:text>
            @else
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Receipt No') }}</flux:table.column>
                        <flux:table.column>{{ __('Date') }}</flux:table.column>
                        <flux:table.column>{{ __('Student') }}</flux:table.column>
                        <flux:table.column>{{ __('Class') }}</flux:table.column>
                        <flux:table.column>{{ __('Mode') }}</flux:table.column>
                        <flux:table.column>{{ __('Collected by') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Print') }}</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($dayBook['active_receipts'] as $receipt)
                            <flux:table.row :key="'db-active-'.$receipt['id']">
                                <flux:table.cell variant="strong">{{ $receipt['receipt_number_formatted'] }}</flux:table.cell>
                                <flux:table.cell>{{ \App\Support\IndianDate::format($receipt['paid_on']) }}</flux:table.cell>
                                <flux:table.cell>
                                    <div>{{ $receipt['student_name'] }}</div>
                                    <div class="text-xs font-mono text-zinc-500">{{ $receipt['admission_no'] }}</div>
                                </flux:table.cell>
                                <flux:table.cell>{{ $receipt['class_name'] }} - {{ $receipt['section_name'] }}</flux:table.cell>
                                <flux:table.cell>
                                    <div>{{ $receipt['payment_mode_label'] }}</div>
                                    @if ($receipt['reference'] !== null)
                                        <div class="text-xs font-mono text-zinc-500">{{ $receipt['reference'] }}</div>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell>{{ $receipt['collector_name'] }}</flux:table.cell>
                                <flux:table.cell align="end" class="font-semibold">{{ \App\Support\Money::format($receipt['amount_paise']) }}</flux:table.cell>
                                <flux:table.cell align="end">
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        icon="printer"
                                        :href="route('fees.receipts.print', ['school' => $schoolId, 'receipt' => $receipt['id']])"
                                        target="_blank"
                                    >
                                        {{ __('A5') }}
                                    </flux:button>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>

                @if ($dayBook['active_paginator'] !== null)
                    {{ $dayBook['active_paginator']->links() }}
                @endif
            @endif
        </flux:card>

        @if ($dayBook['cancelled_receipts'] !== [])
            <flux:card class="space-y-3 border-rose-200 p-6 dark:border-rose-900/50" data-test="day-book-cancelled-receipts">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <flux:heading size="lg">{{ __('Cancelled receipts (excluded from totals)') }}</flux:heading>
                    <flux:badge color="rose" size="sm" icon="x-circle">{{ \App\Support\Money::format($dayBook['cancelled_total_paise']) }}</flux:badge>
                </div>

                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Receipt No') }}</flux:table.column>
                        <flux:table.column>{{ __('Date') }}</flux:table.column>
                        <flux:table.column>{{ __('Student') }}</flux:table.column>
                        <flux:table.column>{{ __('Mode') }}</flux:table.column>
                        <flux:table.column>{{ __('Reason') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($dayBook['cancelled_receipts'] as $cancelled)
                            <flux:table.row :key="'db-cancelled-'.$cancelled['id']">
                                <flux:table.cell variant="strong">
                                    {{ $cancelled['receipt_number_formatted'] }}
                                    <flux:badge size="sm" color="rose" icon="x-circle">{{ __('Cancelled') }}</flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>{{ \App\Support\IndianDate::format($cancelled['paid_on']) }}</flux:table.cell>
                                <flux:table.cell>{{ $cancelled['student_name'] }} ({{ $cancelled['admission_no'] }})</flux:table.cell>
                                <flux:table.cell>{{ $cancelled['payment_mode_label'] }}</flux:table.cell>
                                <flux:table.cell>{{ $cancelled['cancel_reason'] ?? '—' }}</flux:table.cell>
                                <flux:table.cell align="end" class="line-through text-zinc-500">{{ \App\Support\Money::format($cancelled['amount_paise']) }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>

                @if ($dayBook['cancelled_paginator'] !== null)
                    {{ $dayBook['cancelled_paginator']->links() }}
                @endif
            </flux:card>
        @endif
    @elseif ($activeTab === 'defaulters')
        @php
            $defaulters = $this->defaultersReport;
        @endphp

        <flux:card class="space-y-4 p-6" data-test="defaulters-filters">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div class="grid flex-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <flux:select wire:model.live="defaultersYearId" :label="__('Academic year')" data-test="defaulters-year-select">
                        @foreach ($this->academicYears as $yearOption)
                            <flux:select.option :value="$yearOption->id" wire:key="defaulters-year-{{ $yearOption->id }}">{{ $yearOption->name }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <div>
                        <x-date-picker wire:model.live="defaultersAsOfDate" :label="__('As of date')" :invalid="isset($defaulters['errors']['defaultersAsOfDate'])" data-test="defaulters-as-of-input" />
                        <flux:error :message="$defaulters['errors']['defaultersAsOfDate'] ?? null" data-test="defaulters-as-of-error" />
                    </div>

                    <flux:select wire:model.live="defaultersClassId" :label="__('Class')" data-test="defaulters-class-select">
                        <flux:select.option value="">{{ __('All classes') }}</flux:select.option>
                        @foreach ($this->classes as $classOption)
                            <flux:select.option :value="$classOption->id" wire:key="defaulters-class-{{ $classOption->id }}">{{ $classOption->name }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <div>
                        <flux:select wire:model.live="defaultersSectionId" :label="__('Section')" data-test="defaulters-section-select">
                            <flux:select.option value="">{{ __('All sections') }}</flux:select.option>
                            @foreach ($this->defaultersSections as $sectionOption)
                                <flux:select.option :value="$sectionOption->id" wire:key="defaulters-section-{{ $sectionOption->id }}">{{ $sectionOption->schoolClass->name }} - {{ $sectionOption->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error :message="$defaulters['errors']['defaultersSectionId'] ?? null" />
                    </div>

                    <div>
                        <flux:select wire:model.live="defaultersInstallmentId" :label="__('Instalment')" data-test="defaulters-installment-select">
                            <flux:select.option value="">{{ __('All due instalments') }}</flux:select.option>
                            @foreach ($this->defaultersInstallments as $instOption)
                                <flux:select.option :value="$instOption->id" wire:key="defaulters-installment-{{ $instOption->id }}">{{ $instOption->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error :message="$defaulters['errors']['defaultersInstallmentId'] ?? null" />
                    </div>
                </div>

                <flux:button
                    variant="outline"
                    icon="arrow-down-tray"
                    wire:click="exportDefaulters"
                    wire:loading.attr="disabled"
                    wire:target="exportDefaulters"
                    data-test="export-defaulters-button"
                >
                    {{ __('Export Excel (.xlsx)') }}
                </flux:button>
            </div>
        </flux:card>

        <div class="grid gap-4 sm:grid-cols-2" data-test="defaulters-kpis">
            <flux:card class="p-4">
                <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Students with balance due') }}</flux:text>
                <div class="mt-1 text-2xl font-semibold text-zinc-900 dark:text-white" data-test="defaulters-count">
                    {{ $defaulters['defaulters_count'] }}
                </div>
                <flux:text class="mt-0.5 text-xs text-zinc-500">
                    {{ __('Due by :date, still unpaid', ['date' => $defaulters['as_of_date'] !== '' ? \App\Support\IndianDate::format($defaulters['as_of_date']) : '—']) }}
                </flux:text>
            </flux:card>

            <flux:card class="p-4">
                <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Total overdue outstanding') }}</flux:text>
                <div class="mt-1 text-2xl font-semibold text-rose-700 dark:text-rose-400" data-test="defaulters-total-outstanding">
                    {{ \App\Support\Money::format($defaulters['total_outstanding_paise']) }}
                </div>
                <flux:text class="mt-0.5 text-xs text-zinc-500">
                    {{ __('Due by :date, still unpaid', ['date' => $defaulters['as_of_date'] !== '' ? \App\Support\IndianDate::format($defaulters['as_of_date']) : '—']) }}
                </flux:text>
            </flux:card>
        </div>

        <flux:card class="space-y-3 p-6" data-test="defaulters-table">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <flux:heading size="lg">{{ __('Defaulters list') }}</flux:heading>
                <flux:text class="text-xs text-zinc-500">
                    {{ __('Due by :date, still unpaid', ['date' => $defaulters['as_of_date'] !== '' ? \App\Support\IndianDate::format($defaulters['as_of_date']) : '—']) }}
                </flux:text>
            </div>

            @if ($defaulters['rows'] === [])
                <flux:text>{{ __('No unpaid dues found as of the selected date and filters.') }}</flux:text>
            @else
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Student') }}</flux:table.column>
                        <flux:table.column>{{ __('Class') }}</flux:table.column>
                        <flux:table.column>{{ __('Guardian') }}</flux:table.column>
                        @if ($defaulters['can_view_guardian_phone'])
                            <flux:table.column>{{ __('Phone') }}</flux:table.column>
                        @endif
                        <flux:table.column>{{ __('Due items') }}</flux:table.column>
                        <flux:table.column>{{ __('Earliest due') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Outstanding') }}</flux:table.column>
                        @if ($canCollectFees)
                            <flux:table.column align="end">{{ __('Action') }}</flux:table.column>
                        @endif
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($defaulters['rows'] as $row)
                            <flux:table.row :key="'defaulter-'.$row['enrollment_id']" data-test="defaulter-row-{{ $row['enrollment_id'] }}">
                                <flux:table.cell variant="strong">
                                    <div>
                                        <a href="{{ route('students.show', ['school' => $schoolId, 'student' => $row['student_id'], 'tab' => 'fees']) }}" class="hover:underline" wire:navigate>
                                            {{ $row['student_name'] }}
                                        </a>
                                    </div>
                                    <div class="text-xs font-mono text-zinc-500">{{ $row['admission_no'] }}</div>
                                </flux:table.cell>
                                <flux:table.cell>{{ $row['class_name'] }} - {{ $row['section_name'] }}</flux:table.cell>
                                <flux:table.cell>{{ $row['guardian_name'] ?? '—' }}</flux:table.cell>
                                @if ($defaulters['can_view_guardian_phone'])
                                    <flux:table.cell class="font-mono text-xs">{{ $row['guardian_mobile'] ?? '—' }}</flux:table.cell>
                                @endif
                                <flux:table.cell>{{ $row['due_items_label'] }}</flux:table.cell>
                                <flux:table.cell>
                                    <div>{{ \App\Support\IndianDate::format($row['earliest_due_date']) }}</div>
                                    @if ($row['days_overdue'] > 0)
                                        <div class="text-xs text-rose-600 dark:text-rose-400">{{ __(':days days overdue', ['days' => $row['days_overdue']]) }}</div>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end" class="font-semibold">{{ \App\Support\Money::format($row['outstanding_paise']) }}</flux:table.cell>
                                @if ($canCollectFees)
                                    <flux:table.cell align="end">
                                        <flux:button
                                            size="sm"
                                            variant="ghost"
                                            :href="route('fees.collect', ['school' => $schoolId, 'enrollment' => $row['enrollment_id']])"
                                            wire:navigate
                                        >
                                            {{ __('Collect') }}
                                        </flux:button>
                                    </flux:table.cell>
                                @endif
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>

                @if ($defaulters['paginator'] !== null)
                    {{ $defaulters['paginator']->links() }}
                @endif
            @endif
        </flux:card>
    @else
        @php
            $summary = $this->classSummaryReport;
        @endphp

        <flux:card class="space-y-4 p-6" data-test="class-summary-filters">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div class="min-w-48">
                    <flux:select wire:model.live="summaryYearId" :label="__('Academic year')" data-test="class-summary-year-select">
                        @foreach ($this->academicYears as $yearOption)
                            <flux:select.option :value="$yearOption->id" wire:key="summary-year-{{ $yearOption->id }}">{{ $yearOption->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <flux:button
                    variant="outline"
                    icon="arrow-down-tray"
                    wire:click="exportClassSummary"
                    wire:loading.attr="disabled"
                    wire:target="exportClassSummary"
                    data-test="export-class-summary-button"
                >
                    {{ __('Export Excel (.xlsx)') }}
                </flux:button>
            </div>
        </flux:card>

        <flux:card class="space-y-4 p-6" data-test="class-summary-table">
            <flux:heading size="lg">{{ __('Class-wise collection summary') }}</flux:heading>

            @if ($summary['rows'] === [])
                <flux:text>{{ __('No classes found for the selected school year.') }}</flux:text>
            @else
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Class') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Students') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Demanded') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Concession') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Collected') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Outstanding') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('% Collected') }}</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($summary['rows'] as $row)
                            <flux:table.row :key="'cs-'.$row['class_id']" data-test="class-summary-row-{{ $row['class_id'] }}">
                                <flux:table.cell variant="strong">{{ $row['class_name'] }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $row['students_count'] }}</flux:table.cell>
                                <flux:table.cell align="end">{{ \App\Support\Money::format($row['demanded_paise']) }}</flux:table.cell>
                                <flux:table.cell align="end">{{ \App\Support\Money::format($row['concession_paise']) }}</flux:table.cell>
                                <flux:table.cell align="end">{{ \App\Support\Money::format($row['collected_paise']) }}</flux:table.cell>
                                <flux:table.cell align="end" class="font-semibold">{{ \App\Support\Money::format($row['outstanding_paise']) }}</flux:table.cell>
                                <flux:table.cell align="end">
                                    {{ $row['collection_percentage'] !== null ? number_format($row['collection_percentage'], 1).'%' : '—' }}
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach

                        <flux:table.row :key="'cs-total'" class="border-t-2 border-zinc-300 font-semibold dark:border-zinc-600" data-test="class-summary-total-row">
                            <flux:table.cell variant="strong">{{ __('Total') }}</flux:table.cell>
                            <flux:table.cell align="end">{{ $summary['totals']['students_count'] }}</flux:table.cell>
                            <flux:table.cell align="end">{{ \App\Support\Money::format($summary['totals']['demanded_paise']) }}</flux:table.cell>
                            <flux:table.cell align="end">{{ \App\Support\Money::format($summary['totals']['concession_paise']) }}</flux:table.cell>
                            <flux:table.cell align="end">{{ \App\Support\Money::format($summary['totals']['collected_paise']) }}</flux:table.cell>
                            <flux:table.cell align="end">{{ \App\Support\Money::format($summary['totals']['outstanding_paise']) }}</flux:table.cell>
                            <flux:table.cell align="end">
                                {{ $summary['totals']['collection_percentage'] !== null ? number_format($summary['totals']['collection_percentage'], 1).'%' : '—' }}
                            </flux:table.cell>
                        </flux:table.row>
                    </flux:table.rows>
                </flux:table>
            @endif
        </flux:card>
    @endif
</div>
