<div
    class="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 py-4"
    x-data="{
        focusSearch() {
            const el = $refs.studentSearchInput?.querySelector('input') ?? $refs.studentSearchInput;
            if (el && typeof el.focus === 'function') {
                el.focus();
                el.select?.();
            }
        }
    }"
    x-on:keydown.window="
        if ($event.key === '/' && !['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName)) {
            $event.preventDefault();
            focusSearch();
        }
    "
>
    <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
        <div class="space-y-1">
            <flux:heading size="xl">{{ __('Collect fees') }}</flux:heading>
            <flux:subheading>
                {{ __('Press / to search a student by name or admission number, verify allocation, and record receipt.') }}
            </flux:subheading>
        </div>

        <flux:text class="text-xs text-zinc-500">
            {{ $this->canBackdateAnyOpenYear
                ? __('Receipts can be dated anywhere within an open academic year up to today.')
                : __('Receipts can be backdated up to 7 days up to today.') }}
        </flux:text>
    </div>

    @if ($lastReceiptId !== null)
        <flux:callout
            variant="success"
            icon="check-circle"
            :heading="__('Receipt :number recorded for :amount', [
                'number' => $lastReceiptNumber,
                'amount' => \App\Support\Money::format($lastReceiptAmountPaise ?? 0),
            ])"
            data-test="receipt-issued-banner"
        >
            <x-slot name="actions">
                <flux:button
                    variant="primary"
                    size="sm"
                    icon="printer"
                    :href="route('fees.receipts.print', ['school' => $this->school->id, 'receipt' => $lastReceiptId])"
                    target="_blank"
                    data-test="print-last-receipt-link"
                >
                    {{ __('Print A5 receipt') }}
                </flux:button>
            </x-slot>
        </flux:callout>
    @endif

    <div class="grid gap-6 lg:grid-cols-12">
        <flux:card class="space-y-4 p-5 lg:col-span-4">
            <flux:field>
                <flux:label>{{ __('Find student') }}</flux:label>
                <div x-ref="studentSearchInput">
                    <flux:input
                        type="search"
                        wire:model.live.debounce.200ms="search"
                        wire:keydown.enter.prevent="selectFirstSearchResult"
                        autofocus
                        :placeholder="__('Name or admission no...')"
                        data-test="collect-student-search"
                    />
                </div>
                <flux:error name="search" />
            </flux:field>

            <div class="divide-y divide-zinc-200 dark:divide-zinc-700" data-test="collect-search-results">
                @forelse ($this->searchEnrollments as $candidate)
                    @php
                        $balance = (int) ($candidate->getAttribute('balance_paise') ?? 0);
                        $isSelected = $selectedEnrollmentId === $candidate->id;
                    @endphp
                    <button
                        type="button"
                        wire:click="selectEnrollment(@js($candidate->id))"
                        wire:key="search-enr-{{ $candidate->id }}"
                        data-test="select-enrollment-{{ $candidate->id }}"
                        class="flex w-full items-start justify-between gap-2 px-2 py-2.5 text-left transition rounded-md {{ $isSelected ? 'bg-zinc-100 dark:bg-zinc-800' : 'hover:bg-zinc-50 dark:hover:bg-zinc-800/50' }}"
                    >
                        <div class="min-w-0">
                            <div class="truncate text-sm font-medium text-zinc-900 dark:text-white">
                                {{ $candidate->student->name }}
                            </div>
                            <div class="text-xs text-zinc-500">
                                <span class="font-mono">{{ $candidate->student->admission_no }}</span>
                                · {{ $candidate->section->schoolClass->name }} - {{ $candidate->section->name }}
                            </div>
                            <div class="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs text-zinc-500">
                                <span>{{ $candidate->academicYear->name }}</span>
                                @if (! $candidate->academicYear->is_current && $balance > 0)
                                    <flux:badge size="sm" color="amber">{{ __('Arrears') }}</flux:badge>
                                @endif
                            </div>
                        </div>

                        <div class="shrink-0 text-right">
                            <div class="text-sm font-semibold {{ $balance > 0 ? 'text-zinc-900 dark:text-white' : 'text-zinc-400' }}">
                                {{ \App\Support\Money::format($balance) }}
                            </div>
                            <div class="text-[11px] text-zinc-500">{{ $balance > 0 ? __('Due') : __('Clear') }}</div>
                        </div>
                    </button>
                @empty
                    <div class="py-6 text-center text-sm text-zinc-500">
                        {{ __('No matching student enrollments found.') }}
                    </div>
                @endforelse
            </div>
        </flux:card>

        <div class="space-y-6 lg:col-span-8">
            @php
                $enrollment = $this->selectedEnrollment;
                $preview = $this->allocationPreview;
                $modeEnum = \App\Enums\PaymentMode::tryFrom($paymentMode) ?? \App\Enums\PaymentMode::Cash;
            @endphp

            @if (! $enrollment instanceof \App\Models\Enrollment)
                <flux:card class="p-10 text-center">
                    <flux:heading>{{ __('Select a student to collect fees') }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ __('Choose an enrollment from the left list or press Enter on the top search match.') }}
                    </flux:text>
                </flux:card>
            @else
                <flux:card class="space-y-5 p-6" data-test="collect-payment-card">
                    <div class="flex flex-wrap items-start justify-between gap-4 border-b border-zinc-200 pb-4 dark:border-zinc-700">
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <flux:heading size="lg">{{ $enrollment->student->name }}</flux:heading>
                                <flux:badge size="sm" color="zinc" class="font-mono">{{ $enrollment->student->admission_no }}</flux:badge>
                                @if (! $enrollment->academicYear->is_current)
                                    <flux:badge size="sm" color="amber">{{ $enrollment->academicYear->name }} ({{ __('Prior year') }})</flux:badge>
                                @endif
                            </div>
                            <flux:text class="mt-0.5 text-sm text-zinc-500">
                                {{ $enrollment->academicYear->name }} · {{ $enrollment->section->schoolClass->name }} - {{ $enrollment->section->name }}
                            </flux:text>
                        </div>

                        <div class="text-right">
                            <flux:text class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Total balance owed') }}</flux:text>
                            <div class="text-2xl font-semibold text-zinc-900 dark:text-white" data-test="selected-total-owed">
                                {{ \App\Support\Money::format($preview['total_owed_paise']) }}
                            </div>
                        </div>
                    </div>

                    @if ($preview['total_owed_paise'] === 0)
                        <flux:callout
                            variant="info"
                            icon="check-badge"
                            :heading="__('No pending fees due')"
                            :text="__('All generated fee charges for this enrollment are fully settled.')"
                            data-test="no-owing-charges-notice"
                        />
                    @else
                        @if ($errors->has('idempotency_key') || $errors->has('allocations'))
                            <flux:callout
                                variant="danger"
                                icon="exclamation-triangle"
                                :heading="$errors->first('idempotency_key') ?: $errors->first('allocations')"
                                data-test="collect-error-banner"
                            />
                        @endif

                        <form wire:submit="collectPayment" class="space-y-6">
                            <div class="grid gap-4 sm:grid-cols-3">
                                <flux:field>
                                    <flux:label :required="true">{{ __('Amount received (₹)') }}</flux:label>
                                    <flux:input
                                        type="text"
                                        inputmode="decimal"
                                        wire:model.live.debounce.200ms="amountInput"
                                        :readonly="$allocationMode === 'manual'"
                                        data-test="collect-amount-input"
                                    />
                                    <flux:error name="amountInput" />
                                </flux:field>

                                <flux:field>
                                    <flux:label :required="true">{{ __('Payment date') }}</flux:label>
                                    <flux:input
                                        type="date"
                                        wire:model="paidOn"
                                        data-test="collect-paid-on-input"
                                    />
                                    <flux:error name="paidOn" />
                                </flux:field>

                                <flux:field>
                                    <flux:label :required="true">{{ __('Payment mode') }}</flux:label>
                                    <flux:select wire:model.live="paymentMode" data-test="collect-mode-select">
                                        @foreach (\App\Enums\PaymentMode::cases() as $modeOption)
                                            <flux:select.option :value="$modeOption->value">{{ $modeOption->label() }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    <flux:error name="paymentMode" />
                                </flux:field>
                            </div>

                            @if ($modeEnum->requiresReference() || $modeEnum->requiresInstrumentDetails())
                                <div class="grid gap-4 sm:grid-cols-3">
                                    @if ($modeEnum->requiresReference())
                                        <flux:field>
                                            <flux:label>{{ $modeEnum->referenceLabel() }}</flux:label>
                                            <flux:input
                                                type="text"
                                                wire:model="reference"
                                                maxlength="100"
                                                data-test="collect-reference-input"
                                            />
                                            <flux:error name="reference" />
                                        </flux:field>
                                    @endif

                                    @if ($modeEnum->requiresInstrumentDetails() || $modeEnum === \App\Enums\PaymentMode::BankTransfer)
                                        <flux:field>
                                            <flux:label>
                                                {{ $modeEnum->requiresInstrumentDetails() ? __('Bank name') : __('Bank name (optional)') }}
                                            </flux:label>
                                            <flux:input
                                                type="text"
                                                wire:model="bankName"
                                                maxlength="100"
                                                data-test="collect-bank-input"
                                            />
                                            <flux:error name="bankName" />
                                        </flux:field>
                                    @endif

                                    @if ($modeEnum->requiresInstrumentDetails())
                                        <flux:field>
                                            <flux:label>{{ __('Cheque / DD date') }}</flux:label>
                                            <flux:input
                                                type="date"
                                                wire:model="chequeDate"
                                                data-test="collect-cheque-date-input"
                                            />
                                            <flux:error name="chequeDate" />
                                        </flux:field>
                                    @endif
                                </div>
                            @endif

                            <div class="grid gap-4 sm:grid-cols-2">
                                <flux:field>
                                    <flux:label>{{ __('Allocation method') }}</flux:label>
                                    <flux:select wire:model.live="allocationMode" data-test="collect-allocation-mode-select">
                                        <flux:select.option value="auto">{{ __('Oldest due first (Automatic)') }}</flux:select.option>
                                        <flux:select.option value="manual">{{ __('Manual per charge') }}</flux:select.option>
                                    </flux:select>
                                </flux:field>

                                <flux:field>
                                    <flux:label>{{ __('Remarks (optional)') }}</flux:label>
                                    <flux:input
                                        type="text"
                                        wire:model="remarks"
                                        maxlength="255"
                                        :placeholder="__('Paid by parent at counter')"
                                        data-test="collect-remarks-input"
                                    />
                                    <flux:error name="remarks" />
                                </flux:field>
                            </div>

                            <div class="space-y-2">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <flux:heading size="sm">{{ __('Pending fee charges (oldest due first)') }}</flux:heading>
                                    <flux:button
                                        type="button"
                                        size="xs"
                                        variant="ghost"
                                        wire:click="fillFullBalance"
                                        data-test="fill-full-balance-button"
                                    >
                                        {{ __('Fill full balance') }}
                                    </flux:button>
                                </div>

                                <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                                    <table class="w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-700" data-test="collect-charges-table">
                                        <thead>
                                            <tr class="bg-zinc-50 text-left text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:bg-zinc-900/40">
                                                <th class="px-3 py-2">{{ __('Fee head') }}</th>
                                                <th class="px-3 py-2">{{ __('Instalment') }}</th>
                                                <th class="px-3 py-2">{{ __('Due date') }}</th>
                                                <th class="px-3 py-2 text-right">{{ __('Balance owed') }}</th>
                                                <th class="px-3 py-2 text-right">{{ __('This payment') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                            @foreach ($this->owingCharges as $charge)
                                                @php
                                                    $allocPaise = $preview['per_charge'][$charge->id] ?? 0;
                                                @endphp
                                                <tr wire:key="owing-{{ $charge->id }}" data-test="owing-charge-{{ $charge->id }}">
                                                    <td class="px-3 py-2 font-medium text-zinc-900 dark:text-white">{{ $charge->feeHead->name }}</td>
                                                    <td class="px-3 py-2 text-zinc-600 dark:text-zinc-400">{{ $charge->installment?->name ?? '—' }}</td>
                                                    <td class="px-3 py-2 text-zinc-600 dark:text-zinc-400">{{ \App\Support\IndianDate::format($charge->due_date) }}</td>
                                                    <td class="px-3 py-2 text-right font-medium">{{ \App\Support\Money::format($charge->owedPaise()) }}</td>
                                                    <td class="px-3 py-2 text-right">
                                                        @if ($allocationMode === 'manual')
                                                            <flux:input
                                                                type="text"
                                                                inputmode="decimal"
                                                                wire:model.live.debounce.200ms="manualInputs.{{ $charge->id }}"
                                                                placeholder="0"
                                                                aria-label="{{ $charge->feeHead->name }} allocation"
                                                                data-test="manual-alloc-{{ $charge->id }}"
                                                            />
                                                            @error("manualInputs.{$charge->id}")
                                                                <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                                                            @enderror
                                                        @else
                                                            <span class="font-semibold {{ $allocPaise > 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-zinc-400' }}">
                                                                {{ \App\Support\Money::format($allocPaise) }}
                                                            </span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                                <div class="text-sm text-zinc-600 dark:text-zinc-400" data-test="collect-allocation-summary">
                                    {{ __('Allocating :allocated of :owed total due', [
                                        'allocated' => \App\Support\Money::format($preview['allocated_paise']),
                                        'owed' => \App\Support\Money::format($preview['total_owed_paise']),
                                    ]) }}
                                </div>

                                <flux:button
                                    type="submit"
                                    variant="primary"
                                    data-test="collect-submit-button"
                                >
                                    {{ __('Record payment & issue receipt') }}
                                </flux:button>
                            </div>
                        </form>
                    @endif
                </flux:card>

                <flux:card class="space-y-3 p-6" data-test="collect-recent-receipts">
                    <flux:heading size="md">{{ __('Recent receipts for this enrollment') }}</flux:heading>

                    @if ($this->recentReceipts->isEmpty())
                        <flux:text>{{ __('No receipts recorded for this enrollment yet.') }}</flux:text>
                    @else
                        <flux:table>
                            <flux:table.columns>
                                <flux:table.column>{{ __('Receipt No') }}</flux:table.column>
                                <flux:table.column>{{ __('Date') }}</flux:table.column>
                                <flux:table.column>{{ __('Mode') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                                <flux:table.column>{{ __('Collected by') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                            </flux:table.columns>

                            <flux:table.rows>
                                @foreach ($this->recentReceipts as $receipt)
                                    <flux:table.row :key="'rec-'.$receipt->id" data-test="collect-receipt-row-{{ $receipt->id }}">
                                        <flux:table.cell variant="strong">
                                            <div>
                                                {{ $receipt->receipt_number_formatted }}
                                                @if ($receipt->isCancelled())
                                                    <flux:badge size="sm" color="rose">{{ __('Cancelled') }}</flux:badge>
                                                @endif
                                            </div>
                                            @if ($receipt->isCancelled() && $receipt->cancel_reason !== null)
                                                <div class="text-xs font-normal text-rose-600 dark:text-rose-400">{{ $receipt->cancel_reason }}</div>
                                            @endif
                                        </flux:table.cell>
                                        <flux:table.cell>{{ \App\Support\IndianDate::format($receipt->paid_on) }}</flux:table.cell>
                                        <flux:table.cell>{{ $receipt->payment_mode->label() }}</flux:table.cell>
                                        <flux:table.cell align="end" class="font-semibold">{{ \App\Support\Money::format($receipt->amount_paise) }}</flux:table.cell>
                                        <flux:table.cell>{{ $receipt->collectedBy->name }}</flux:table.cell>
                                        <flux:table.cell align="end">
                                            <div class="inline-flex items-center gap-1">
                                                <flux:button
                                                    size="sm"
                                                    variant="ghost"
                                                    icon="printer"
                                                    :href="route('fees.receipts.print', ['school' => $this->school->id, 'receipt' => $receipt->id])"
                                                    target="_blank"
                                                    data-test="print-receipt-{{ $receipt->id }}"
                                                >
                                                    {{ __('A5') }}
                                                </flux:button>

                                                @if ($this->canCancelReceipts && ! $receipt->isCancelled() && ! $receipt->academicYear->isClosed())
                                                    @can('cancel', $receipt)
                                                        <flux:button
                                                            size="sm"
                                                            variant="ghost"
                                                            wire:click="openCancelReceiptModal(@js($receipt->id))"
                                                            data-test="cancel-receipt-{{ $receipt->id }}"
                                                        >
                                                            {{ __('Cancel') }}
                                                        </flux:button>
                                                    @endcan
                                                @endif
                                            </div>
                                        </flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    @endif
                </flux:card>
            @endif
        </div>
    </div>

    @if ($this->canCancelReceipts)
        @include('livewire.fees.partials.cancel-receipt-modal')
    @endif
</div>
