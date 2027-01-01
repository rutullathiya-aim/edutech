<div class="flex flex-col gap-5">
    @php
        $schoolId = $this->school->id;
        $dayBook = $this->dayBookReport;
    @endphp

    <flux:heading class="text-xl">{{ __('Day book') }}</flux:heading>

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
                <x-table.pagination :paginator="$dayBook['active_paginator']" per-page-model="dayBookPerPage" class="mt-4" />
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
                <x-table.pagination :paginator="$dayBook['cancelled_paginator']" per-page-model="dayBookPerPage" class="mt-4" />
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
</div>
