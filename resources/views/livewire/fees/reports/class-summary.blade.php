<div class="flex flex-col gap-5">
    @php
        $summary = $this->classSummaryReport;
    @endphp

    <flux:heading class="text-xl">{{ __('Class-wise summary') }}</flux:heading>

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
</div>
