<div class="flex flex-col gap-5">
    @php
        $schoolId = $this->school->id;
        $canCollectFees = $this->canCollectFees;
    @endphp

    <x-dashboard.school-header
        :school="$this->school"
        :academic-year="$this->currentAcademicYear"
        :title="__('Fee reports')"
        :text="__('Day book collections, overdue fee defaulters, class-wise and head-wise collection summaries, and Excel exports.')"
    />

    <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
        <div class="page-tabs min-w-0" x-data="edutechDragScroll" data-test="fee-reports-tabs">
            <flux:navbar scrollable aria-label="{{ __('Fee reports') }}">
                @foreach (\App\Enums\FeeReportTab::cases() as $reportTab)
                    <flux:navbar.item
                        wire:key="report-tab-{{ $reportTab->value }}"
                        :icon="$reportTab->icon()"
                        :current="$activeTab === $reportTab->value"
                        :aria-current="$activeTab === $reportTab->value ? 'page' : null"
                        wire:click="setTab({{ \Illuminate\Support\Js::from($reportTab->value) }})"
                        wire:loading.attr="disabled"
                        wire:target="setTab"
                        data-test="tab-{{ $reportTab->value }}"
                    >
                        {{ $reportTab->label() }}
                    </flux:navbar.item>
                @endforeach
            </flux:navbar>
        </div>

        @if ($canCollectFees)
            <flux:button
                variant="primary"
                icon="currency-rupee"
                class="w-full md:w-auto md:shrink-0"
                :href="route('fees.collect', ['school' => $schoolId])"
                wire:navigate
            >
                {{ __('Collect fees') }}
            </flux:button>
        @endif
    </div>

    <div class="flex flex-col gap-5" wire:loading.class="opacity-60 transition-opacity" wire:target="setTab">

        @if ($activeTab === 'day-book')
            @php
                $dayBook = $this->dayBookReport;
            @endphp

            <flux:card class="space-y-4" data-test="day-book-filters">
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

            <div class="grid gap-5 sm:grid-cols-3" data-test="day-book-kpis">
                <x-dashboard.stat-card
                    :label="__('Total collected (Active)')"
                    :value="\App\Support\Money::format($dayBook['total_collected_paise'])"
                    icon="banknotes"
                    tone="emerald"
                    data-test="day-book-total-collected"
                >
                    {{ trans_choice(':count active receipt|:count active receipts', $dayBook['active_count'], ['count' => $dayBook['active_count']]) }}
                </x-dashboard.stat-card>

                <x-dashboard.stat-card
                    :label="__('Cancelled (Excluded)')"
                    :value="\App\Support\Money::format($dayBook['cancelled_total_paise'])"
                    icon="x-circle"
                    tone="amber"
                    data-test="day-book-total-cancelled"
                >
                    {{ trans_choice(':count cancelled receipt|:count cancelled receipts', $dayBook['cancelled_count'], ['count' => $dayBook['cancelled_count']]) }}
                </x-dashboard.stat-card>

                <x-dashboard.stat-card
                    :label="__('Period')"
                    :value="($dayBook['start_date'] !== '' ? \App\Support\IndianDate::format($dayBook['start_date']) : '—').' – '.($dayBook['end_date'] !== '' ? \App\Support\IndianDate::format($dayBook['end_date']) : '—')"
                    icon="calendar-days"
                    tone="sky"
                >
                    {{ __('Totals include active receipts only') }}
                </x-dashboard.stat-card>
            </div>

            <div class="grid gap-5 md:grid-cols-2">
                <flux:card class="space-y-3" data-test="day-book-by-mode">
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
                                    <flux:table.row :key="'mode-'.$modeRow['mode']" data-test="day-book-mode-row-{{ $modeRow['mode'] }}">
                                        <flux:table.cell variant="strong">{{ $modeRow['label'] }}</flux:table.cell>
                                        <flux:table.cell align="end">{{ $modeRow['count'] }}</flux:table.cell>
                                        <flux:table.cell align="end" class="font-semibold">{{ \App\Support\Money::format($modeRow['total_paise']) }}</flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    @endif
                </flux:card>

                <flux:card class="space-y-3" data-test="day-book-by-collector">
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
                                    <flux:table.row :key="'collector-'.$collectorRow['collector_id']" data-test="day-book-collector-row-{{ $collectorRow['collector_id'] }}">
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

            <flux:card class="space-y-3" data-test="day-book-active-receipts">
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
                                <flux:table.row :key="'db-active-'.$receipt['id']" data-test="day-book-active-receipt-row-{{ $receipt['id'] }}">
                                    <flux:table.cell variant="strong">{{ $receipt['receipt_number_formatted'] }}</flux:table.cell>
                                    <flux:table.cell>
                                        <flux:text class="inline-flex items-center gap-1.5">
                                            <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                            {{ \App\Support\IndianDate::format($receipt['paid_on']) }}
                                        </flux:text>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        <div class="flex items-center gap-2">
                                            <flux:avatar size="sm" :src="\App\Models\Student::photoUrlFor($receipt['photo_path'])" :name="$receipt['student_name']" :initials="\App\Models\Student::initialsFor($receipt['student_name'])" color="auto" />
                                            <div>
                                                <div>{{ $receipt['student_name'] }}</div>
                                                <div class="text-xs font-mono text-zinc-500">{{ $receipt['admission_no'] }}</div>
                                            </div>
                                        </div>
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
                <flux:card class="space-y-3 border-rose-200 dark:border-rose-900/50" data-test="day-book-cancelled-receipts">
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
                                <flux:table.row :key="'db-cancelled-'.$cancelled['id']" data-test="day-book-cancelled-receipt-row-{{ $cancelled['id'] }}">
                                    <flux:table.cell variant="strong">
                                        {{ $cancelled['receipt_number_formatted'] }}
                                        <flux:badge size="sm" color="rose" icon="x-circle">{{ __('Cancelled') }}</flux:badge>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        <flux:text class="inline-flex items-center gap-1.5">
                                            <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                            {{ \App\Support\IndianDate::format($cancelled['paid_on']) }}
                                        </flux:text>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        <div class="flex items-center gap-2">
                                            <flux:avatar size="sm" :src="\App\Models\Student::photoUrlFor($cancelled['photo_path'])" :name="$cancelled['student_name']" :initials="\App\Models\Student::initialsFor($cancelled['student_name'])" color="auto" />
                                            <span>{{ $cancelled['student_name'] }} ({{ $cancelled['admission_no'] }})</span>
                                        </div>
                                    </flux:table.cell>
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

            @if ($dayBook['refunds'] !== [])
                <flux:card class="space-y-3" data-test="day-book-refunds">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <flux:heading size="lg">{{ __('Refunds paid (money out)') }}</flux:heading>
                            <flux:text class="text-sm" data-test="day-book-net-collected">
                                {{ __('Collected :collected − refunded :refunded = net :net', [
                                    'collected' => \App\Support\Money::format($dayBook['total_collected_paise']),
                                    'refunded' => \App\Support\Money::format($dayBook['total_refunded_paise']),
                                    'net' => \App\Support\Money::format($dayBook['net_collected_paise']),
                                ]) }}
                            </flux:text>
                        </div>
                        <flux:badge color="amber" size="sm" icon="arrow-uturn-left">{{ \App\Support\Money::format($dayBook['total_refunded_paise']) }}</flux:badge>
                    </div>

                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Voucher No') }}</flux:table.column>
                            <flux:table.column>{{ __('Date') }}</flux:table.column>
                            <flux:table.column>{{ __('Student') }}</flux:table.column>
                            <flux:table.column>{{ __('Mode') }}</flux:table.column>
                            <flux:table.column>{{ __('Reason') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($dayBook['refunds'] as $refundRow)
                                <flux:table.row :key="'db-refund-'.$refundRow['id']" data-test="day-book-refund-row-{{ $refundRow['id'] }}">
                                    <flux:table.cell variant="strong">{{ $refundRow['refund_number_formatted'] }}</flux:table.cell>
                                    <flux:table.cell>
                                        <flux:text class="inline-flex items-center gap-1.5">
                                            <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                            {{ \App\Support\IndianDate::format($refundRow['refunded_on']) }}
                                        </flux:text>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        <div class="flex items-center gap-2">
                                            <flux:avatar size="sm" :src="\App\Models\Student::photoUrlFor($refundRow['photo_path'])" :name="$refundRow['student_name']" :initials="\App\Models\Student::initialsFor($refundRow['student_name'])" color="auto" />
                                            <span>{{ $refundRow['student_name'] }} ({{ $refundRow['admission_no'] }}) · {{ $refundRow['class_name'] }} - {{ $refundRow['section_name'] }}</span>
                                        </div>
                                    </flux:table.cell>
                                    <flux:table.cell>{{ $refundRow['payment_mode_label'] }}</flux:table.cell>
                                    <flux:table.cell>{{ $refundRow['reason'] }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ \App\Support\Money::format($refundRow['amount_paise']) }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </flux:card>
            @endif
        @elseif ($activeTab === 'defaulters')
            @php
                $defaulters = $this->defaultersReport;
            @endphp

            <flux:card class="space-y-4" data-test="defaulters-filters">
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

            <div class="grid gap-5 sm:grid-cols-2" data-test="defaulters-kpis">
                <x-dashboard.stat-card
                    :label="__('Students with balance due')"
                    :value="number_format($defaulters['defaulters_count'])"
                    icon="users"
                    tone="violet"
                    data-test="defaulters-count"
                >
                    {{ __('Due by :date, still unpaid', ['date' => $defaulters['as_of_date'] !== '' ? \App\Support\IndianDate::format($defaulters['as_of_date']) : '—']) }}
                </x-dashboard.stat-card>

                <x-dashboard.stat-card
                    :label="__('Total overdue outstanding')"
                    :value="\App\Support\Money::format($defaulters['total_outstanding_paise'])"
                    icon="exclamation-triangle"
                    tone="amber"
                    data-test="defaulters-total-outstanding"
                >
                    <span>{{ __('Due by :date, still unpaid', ['date' => $defaulters['as_of_date'] !== '' ? \App\Support\IndianDate::format($defaulters['as_of_date']) : '—']) }}</span>
                    @if (($defaulters['total_previous_years_paise'] ?? 0) > 0)
                        <span class="text-amber-700 dark:text-amber-400" data-test="defaulters-previous-years-total">
                            {{ __('Includes :amount from previous academic years', ['amount' => \App\Support\Money::format($defaulters['total_previous_years_paise'])]) }}
                        </span>
                    @endif
                </x-dashboard.stat-card>
            </div>

            <flux:card class="space-y-3" data-test="defaulters-table">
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
                                        <div class="flex items-center gap-2">
                                            <flux:avatar size="sm" :src="\App\Models\Student::photoUrlFor($row['photo_path'])" :name="$row['student_name']" :initials="\App\Models\Student::initialsFor($row['student_name'])" color="auto" />
                                            <div>
                                                <div>
                                                    <a href="{{ route('students.show', ['school' => $schoolId, 'student' => $row['student_id'], 'tab' => 'fees']) }}" class="hover:underline" wire:navigate>
                                                        {{ $row['student_name'] }}
                                                    </a>
                                                </div>
                                                <div class="text-xs font-mono text-zinc-500">{{ $row['admission_no'] }}</div>
                                            </div>
                                        </div>
                                    </flux:table.cell>
                                    <flux:table.cell>{{ $row['class_name'] }} - {{ $row['section_name'] }}</flux:table.cell>
                                    <flux:table.cell>{{ $row['guardian_name'] ?? '—' }}</flux:table.cell>
                                    @if ($defaulters['can_view_guardian_phone'])
                                        <flux:table.cell class="font-mono text-xs">
                                            @if ($row['guardian_mobile'] !== null)
                                                <span class="inline-flex items-center gap-1.5 whitespace-nowrap">
                                                    <flux:icon.phone variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                                    {{ $row['guardian_mobile'] }}
                                                </span>
                                            @else
                                                <flux:text>—</flux:text>
                                            @endif
                                        </flux:table.cell>
                                    @endif
                                    <flux:table.cell>{{ $row['due_items_label'] }}</flux:table.cell>
                                    <flux:table.cell>
                                        <flux:text class="inline-flex items-center gap-1.5">
                                            <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                            {{ \App\Support\IndianDate::format($row['earliest_due_date']) }}
                                        </flux:text>
                                        @if ($row['days_overdue'] > 0)
                                            <div class="text-xs text-rose-600 dark:text-rose-400">{{ __(':days days overdue', ['days' => $row['days_overdue']]) }}</div>
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell align="end" class="font-semibold">
                                        <div>{{ \App\Support\Money::format($row['outstanding_paise']) }}</div>
                                        @if ($row['previous_years_paise'] > 0)
                                            <div class="text-xs font-normal text-amber-700 dark:text-amber-400" data-test="defaulter-previous-years-{{ $row['enrollment_id'] }}">
                                                {{ __(':amount from previous years', ['amount' => \App\Support\Money::format($row['previous_years_paise'])]) }}
                                            </div>
                                        @endif
                                    </flux:table.cell>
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
        @elseif ($activeTab === 'class-summary')
            @php
                $summary = $this->classSummaryReport;
            @endphp

            <flux:card class="space-y-4" data-test="class-summary-filters">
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

            <flux:card class="space-y-4" data-test="class-summary-table">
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
                            <flux:table.column align="end">{{ __('Previous years\' dues') }}</flux:table.column>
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
                                    <flux:table.cell align="end" data-test="class-summary-previous-years-{{ $row['class_id'] }}">{{ $row['previous_years_paise'] > 0 ? \App\Support\Money::format($row['previous_years_paise']) : '—' }}</flux:table.cell>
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
                                <flux:table.cell align="end">{{ \App\Support\Money::format($summary['totals']['previous_years_paise']) }}</flux:table.cell>
                            </flux:table.row>
                        </flux:table.rows>
                    </flux:table>
                @endif
            </flux:card>
        @else
            @php
                $headWise = $this->headWiseReport;
            @endphp

            <flux:card class="space-y-4" data-test="head-wise-filters">
                <div class="flex flex-wrap items-end justify-between gap-4">
                    <div class="flex flex-wrap items-end gap-4">
                        <div>
                            <x-date-picker wire:model.live="headWiseStart" :label="__('From date')" :invalid="isset($headWise['errors']['headWiseStart'])" data-test="head-wise-start-input" />
                            <flux:error :message="$headWise['errors']['headWiseStart'] ?? null" data-test="head-wise-start-error" />
                        </div>

                        <div>
                            <x-date-picker wire:model.live="headWiseEnd" :label="__('To date')" :invalid="isset($headWise['errors']['headWiseEnd'])" data-test="head-wise-end-input" />
                            <flux:error :message="$headWise['errors']['headWiseEnd'] ?? null" data-test="head-wise-end-error" />
                        </div>

                        <div class="flex gap-2">
                            <flux:button size="sm" variant="outline" wire:click="selectHeadWiseThisMonth" data-test="head-wise-month-btn">
                                {{ __('This month') }}
                            </flux:button>
                            <flux:button size="sm" variant="outline" wire:click="selectHeadWiseYearToDate" data-test="head-wise-year-btn">
                                {{ __('Academic year to date') }}
                            </flux:button>
                        </div>
                    </div>

                    <flux:button
                        variant="outline"
                        icon="arrow-down-tray"
                        wire:click="exportHeadWise"
                        wire:loading.attr="disabled"
                        wire:target="exportHeadWise"
                        data-test="export-head-wise-button"
                    >
                        {{ __('Export Excel (.xlsx)') }}
                    </flux:button>
                </div>
            </flux:card>

            <flux:card class="space-y-4" data-test="head-wise-table">
                <div>
                    <flux:heading size="lg">{{ __('Collection by fee head') }}</flux:heading>
                    <flux:text class="text-sm">{{ __('Money received on receipts dated in the range, split by the fee head it paid, less refunds paid back in the range. Cancelled receipts and refunds are left out.') }}</flux:text>
                </div>

                @if ($headWise['rows'] === [])
                    <flux:text>{{ __('No fee heads to show for this range.') }}</flux:text>
                @else
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Fee head') }}</flux:table.column>
                            <flux:table.column>{{ __('Category') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Receipts') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Collected') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Refunded') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Net') }}</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($headWise['rows'] as $row)
                                <flux:table.row :key="'hw-'.$row['fee_head_id']" data-test="head-wise-row-{{ $row['fee_head_id'] }}">
                                    <flux:table.cell variant="strong">
                                        {{ $row['fee_head_name'] }}
                                        <span class="text-xs font-normal text-zinc-500">{{ $row['fee_head_code'] }}</span>
                                    </flux:table.cell>
                                    <flux:table.cell>{{ $row['category_label'] }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ $row['receipts_count'] }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ \App\Support\Money::format($row['collected_paise']) }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ \App\Support\Money::format($row['refunded_paise']) }}</flux:table.cell>
                                    <flux:table.cell align="end" class="font-semibold">{{ \App\Support\Money::format($row['net_paise']) }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach

                            <flux:table.row :key="'hw-total'" class="border-t-2 border-zinc-300 font-semibold dark:border-zinc-600" data-test="head-wise-total-row">
                                <flux:table.cell variant="strong">{{ __('Total') }}</flux:table.cell>
                                <flux:table.cell></flux:table.cell>
                                <flux:table.cell></flux:table.cell>
                                <flux:table.cell align="end">{{ \App\Support\Money::format($headWise['totals']['collected_paise']) }}</flux:table.cell>
                                <flux:table.cell align="end">{{ \App\Support\Money::format($headWise['totals']['refunded_paise']) }}</flux:table.cell>
                                <flux:table.cell align="end">{{ \App\Support\Money::format($headWise['totals']['net_paise']) }}</flux:table.cell>
                            </flux:table.row>
                        </flux:table.rows>
                    </flux:table>
                @endif
            </flux:card>
        @endif
    </div>
</div>
