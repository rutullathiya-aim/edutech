<div class="flex flex-col gap-5">
    @php
        $headWise = $this->headWiseReport;
    @endphp

    <flux:heading class="text-xl">{{ __('Head-wise collection') }}</flux:heading>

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
</div>
