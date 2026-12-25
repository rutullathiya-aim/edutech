@php
    $orderedEnrollments = $this->student->enrollments
        ->sortByDesc(static fn ($row): string => ($row->academicYear->is_current ? '1' : '0').$row->academicYear->starts_on->format('Y-m-d'));
    $ledger = $this->feeLedger;
    $feeEnrollment = $ledger['enrollment'];
    $isYearClosed = $ledger['is_year_closed'];
    $canChangeLedger = $this->canManageFees && ! $isYearClosed;
@endphp

<div class="space-y-6" data-test="fees-tab-content">
    @if ($errors->has('academic_year_id'))
        <flux:callout
            variant="danger"
            icon="exclamation-triangle"
            :heading="$errors->first('academic_year_id')"
            data-test="fees-error-banner"
        />
    @endif

    @if ($feeEnrollment === null)
        <flux:card>
            <flux:text>{{ __('No academic year enrollment found for this student.') }}</flux:text>
        </flux:card>
    @else
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div class="flex flex-wrap items-end gap-4">
                @if ($orderedEnrollments->count() > 1)
                    <div class="min-w-56">
                        <flux:select
                            wire:model.live="selectedFeeEnrollmentId"
                            :label="__('Academic year')"
                            data-test="fee-enrollment-select"
                        >
                            @foreach ($orderedEnrollments as $enrollmentOption)
                                <flux:select.option :value="$enrollmentOption->id" wire:key="fee-enr-{{ $enrollmentOption->id }}">
                                    {{ $enrollmentOption->academicYear->name }} · {{ $enrollmentOption->section->schoolClass->name }} - {{ $enrollmentOption->section->name }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                @else
                    <div>
                        <flux:text class="text-xs uppercase tracking-wide">{{ __('Academic year') }}</flux:text>
                        <flux:heading class="font-semibold">
                            {{ $feeEnrollment->academicYear->name }} · {{ $feeEnrollment->section->schoolClass->name }} - {{ $feeEnrollment->section->name }}
                        </flux:heading>
                    </div>
                @endif
            </div>

            <div class="flex flex-wrap items-center gap-2">
                @if ($isYearClosed)
                    <flux:badge color="amber" size="sm" icon="lock-closed" data-test="fee-closed-year-badge">
                        {{ __('Closed academic year (read-only)') }}
                    </flux:badge>
                @elseif ($this->canManageFees)
                    <flux:button
                        size="sm"
                        variant="outline"
                        icon="arrow-path"
                        wire:click="syncStudentCharges"
                        wire:loading.attr="disabled"
                        wire:target="syncStudentCharges"
                        data-test="sync-student-charges-button"
                    >
                        {{ __("Sync this student's charges") }}
                    </flux:button>
                @endif
            </div>
        </div>

        @if ($skippedPaidChargesNotice !== [])
            <flux:callout
                variant="warning"
                icon="exclamation-triangle"
                :heading="__('Some paid charges were skipped')"
                data-test="sync-skipped-paid-notice"
            >
                <x-slot name="text">
                    {{ __('Charges with payments recorded were left untouched (:count):', ['count' => count($skippedPaidChargesNotice)]) }}
                    {{ collect($skippedPaidChargesNotice)->map(static fn (array $item): string => $item['fee_head_name'].($item['installment_name'] !== null ? ' ('.$item['installment_name'].')' : ''))->implode(', ') }}.
                </x-slot>
            </flux:callout>
        @endif

        <div class="grid gap-4 sm:grid-cols-4" data-test="fee-ledger-totals">
            <flux:card class="p-4">
                <flux:text class="text-xs uppercase tracking-wide">{{ __('Total fees') }}</flux:text>
                <div class="mt-1 text-lg font-semibold text-zinc-900 dark:text-white" data-test="fee-total-amount">
                    {{ \App\Support\Money::format($ledger['totals']['amount_paise']) }}
                </div>
            </flux:card>

            <flux:card class="p-4">
                <flux:text class="text-xs uppercase tracking-wide">{{ __('Concessions') }}</flux:text>
                <div class="mt-1 text-lg font-semibold text-emerald-700 dark:text-emerald-400" data-test="fee-total-concession">
                    {{ \App\Support\Money::format($ledger['totals']['concession_paise']) }}
                </div>
            </flux:card>

            <flux:card class="p-4">
                <flux:text class="text-xs uppercase tracking-wide">{{ __('Paid') }}</flux:text>
                <div class="mt-1 text-lg font-semibold text-zinc-900 dark:text-white" data-test="fee-total-paid">
                    {{ \App\Support\Money::format($ledger['totals']['paid_paise']) }}
                </div>
            </flux:card>

            <flux:card class="p-4">
                <flux:text class="text-xs uppercase tracking-wide">{{ __('Balance owed') }}</flux:text>
                <div class="mt-1 text-lg font-semibold text-zinc-900 dark:text-white" data-test="fee-total-owed">
                    {{ \App\Support\Money::format($ledger['totals']['owed_paise']) }}
                </div>
            </flux:card>
        </div>

        <flux:card class="space-y-4" data-test="fee-ledger-groups">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <flux:heading size="lg">{{ __('Fee charges by instalment') }}</flux:heading>

                @if ($canChangeLedger)
                    <flux:button
                        size="sm"
                        variant="ghost"
                        icon="plus"
                        wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Students\Fees\ManualChargeModal::OPEN_EVENT) }}, { enrollmentId: {{ \Illuminate\Support\Js::from($feeEnrollment->id) }} })"
                        data-test="add-manual-charge-button"
                    >
                        {{ __('Add manual charge') }}
                    </flux:button>
                @endif
            </div>

            @if ($ledger['groups'] === [])
                <flux:text>{{ __('No fee charges have been generated for this enrollment yet.') }}</flux:text>
            @else
                <div class="space-y-6">
                    @foreach ($ledger['groups'] as $group)
                        <div class="space-y-2 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700" wire:key="ledger-group-{{ $group['key'] }}" data-test="ledger-group-{{ $group['key'] }}">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="font-semibold text-zinc-900 dark:text-white">
                                    {{ $group['installment_name'] }}
                                    @if ($group['due_date_label'] !== null)
                                        <span class="ms-2 text-xs font-normal text-zinc-500">{{ __('Due :date', ['date' => $group['due_date_label']]) }}</span>
                                    @endif
                                </div>

                                <div class="text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                    {{ __('Owed') }}: <span class="font-semibold text-zinc-900 dark:text-white">{{ \App\Support\Money::format($group['subtotal']['owed_paise']) }}</span>
                                </div>
                            </div>

                            <flux:table>
                                <flux:table.columns>
                                    <flux:table.column>{{ __('Fee head') }}</flux:table.column>
                                    <flux:table.column>{{ __('Due date') }}</flux:table.column>
                                    <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                                    <flux:table.column align="end">{{ __('Concession') }}</flux:table.column>
                                    <flux:table.column align="end">{{ __('Paid') }}</flux:table.column>
                                    <flux:table.column align="end">{{ __('Owed') }}</flux:table.column>
                                    @if ($canChangeLedger)
                                        <flux:table.column align="end">{{ __('Action') }}</flux:table.column>
                                    @endif
                                </flux:table.columns>

                                <flux:table.rows>
                                    @foreach ($group['charges'] as $charge)
                                        <flux:table.row :key="'charge-'.$charge->id" data-test="fee-charge-row-{{ $charge->id }}">
                                            <flux:table.cell variant="strong">
                                                <div>
                                                    <span>{{ $charge->feeHead->name }}</span>
                                                    @if ($charge->kind !== \App\Enums\FeeChargeKind::Structure)
                                                        <flux:badge size="sm" color="sky" icon="tag">{{ $charge->kind->label() }}</flux:badge>
                                                    @endif
                                                    @if ($charge->isCancelled())
                                                        <flux:badge size="sm" color="zinc" icon="x-circle">{{ __('Cancelled') }}</flux:badge>
                                                    @endif
                                                </div>
                                                @if ($charge->description !== null && $charge->description !== '')
                                                    <div class="text-xs font-normal text-zinc-500">{{ $charge->description }}</div>
                                                @endif
                                                @if ($charge->isCancelled() && $charge->cancel_reason !== null)
                                                    <div class="text-xs font-normal text-rose-600 dark:text-rose-400">{{ __('Cancelled: :reason', ['reason' => $charge->cancel_reason]) }}</div>
                                                @endif
                                            </flux:table.cell>
                                            <flux:table.cell>{{ \App\Support\IndianDate::format($charge->due_date) }}</flux:table.cell>
                                            <flux:table.cell align="end">{{ \App\Support\Money::format($charge->amount_paise) }}</flux:table.cell>
                                            <flux:table.cell align="end">{{ \App\Support\Money::format($charge->concession_paise) }}</flux:table.cell>
                                            <flux:table.cell align="end">{{ \App\Support\Money::format($charge->paid_paise) }}</flux:table.cell>
                                            <flux:table.cell align="end" class="font-semibold">{{ \App\Support\Money::format($charge->owedPaise()) }}</flux:table.cell>
                                            @if ($canChangeLedger)
                                                <flux:table.cell align="end">
                                                    @if (! $charge->isCancelled() && $charge->paid_paise === 0)
                                                        <flux:button
                                                            size="sm"
                                                            variant="ghost"
                                                            wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Students\Fees\CancelChargeModal::OPEN_EVENT) }}, { chargeId: {{ \Illuminate\Support\Js::from($charge->id) }} })"
                                                            data-test="cancel-charge-{{ $charge->id }}"
                                                        >
                                                            {{ __('Cancel') }}
                                                        </flux:button>
                                                    @endif
                                                </flux:table.cell>
                                            @endif
                                        </flux:table.row>
                                    @endforeach
                                </flux:table.rows>
                            </flux:table>
                        </div>
                    @endforeach
                </div>
            @endif
        </flux:card>

        <div class="grid gap-6 md:grid-cols-2">
            <flux:card class="space-y-4" data-test="student-concessions-card">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <flux:heading size="lg">{{ __('Concessions') }}</flux:heading>

                    @if ($canChangeLedger)
                        <flux:button
                            size="sm"
                            variant="primary"
                            icon="plus"
                            wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Students\Fees\AssignConcessionModal::OPEN_EVENT) }}, { enrollmentId: {{ \Illuminate\Support\Js::from($feeEnrollment->id) }} })"
                            data-test="assign-concession-button"
                        >
                            {{ __('Assign') }}
                        </flux:button>
                    @endif
                </div>

                @if ($ledger['concessions']->isEmpty())
                    <flux:text>{{ __('No concessions assigned for this academic year.') }}</flux:text>
                @else
                    <div class="space-y-3">
                        @foreach ($ledger['concessions'] as $assignment)
                            <div class="flex items-start justify-between gap-3 rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-700" wire:key="ec-{{ $assignment->id }}" data-test="enrollment-concession-{{ $assignment->id }}">
                                <div class="space-y-1">
                                    <div class="font-medium text-zinc-900 dark:text-white">
                                        {{ $assignment->concessionType->name }}
                                        <flux:badge size="sm" color="green" icon="receipt-percent">{{ $assignment->concessionType->formattedValue() }}</flux:badge>
                                    </div>
                                    <div class="text-xs text-zinc-500">
                                        {{ $assignment->reason }} · {{ __('Approved by :name', ['name' => $assignment->approvedBy->name]) }}
                                    </div>
                                </div>

                                @if ($canChangeLedger)
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        wire:click="confirmRemove('concession', {{ \Illuminate\Support\Js::from($assignment->id) }})"
                                        data-test="remove-concession-{{ $assignment->id }}"
                                    >
                                        {{ __('Remove') }}
                                    </flux:button>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </flux:card>

            <flux:card class="space-y-4" data-test="student-optional-heads-card">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <flux:heading size="lg">{{ __('Optional fee heads') }}</flux:heading>

                    @if ($canChangeLedger)
                        <flux:button
                            size="sm"
                            variant="primary"
                            icon="plus"
                            wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Students\Fees\OptionalHeadModal::OPEN_EVENT) }}, { enrollmentId: {{ \Illuminate\Support\Js::from($feeEnrollment->id) }} })"
                            data-test="assign-optional-head-button"
                        >
                            {{ __('Add optional head') }}
                        </flux:button>
                    @endif
                </div>

                @if ($ledger['optional_heads']->isEmpty())
                    <flux:text>{{ __('No optional fee heads assigned for this academic year.') }}</flux:text>
                @else
                    <div class="space-y-3">
                        @foreach ($ledger['optional_heads'] as $optionalAssignment)
                            <div class="flex items-start justify-between gap-3 rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-700" wire:key="eoh-{{ $optionalAssignment->id }}" data-test="enrollment-optional-head-{{ $optionalAssignment->id }}">
                                <div class="space-y-1">
                                    <div class="font-medium text-zinc-900 dark:text-white">
                                        {{ $optionalAssignment->feeHead->name }}
                                        <span class="font-mono text-xs text-zinc-500">({{ $optionalAssignment->feeHead->code }})</span>
                                    </div>
                                    <div class="text-xs text-zinc-500">
                                        {{ $optionalAssignment->amount_paise !== null
                                            ? __('Override: :amount per instalment', ['amount' => \App\Support\Money::format($optionalAssignment->amount_paise)])
                                            : __('Uses class fee structure amount') }}
                                    </div>
                                </div>

                                @if ($canChangeLedger)
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        wire:click="confirmRemove('optional_head', {{ \Illuminate\Support\Js::from($optionalAssignment->id) }})"
                                        data-test="remove-optional-head-{{ $optionalAssignment->id }}"
                                    >
                                        {{ __('Remove') }}
                                    </flux:button>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </flux:card>
        </div>

        <flux:card class="space-y-4" data-test="student-receipts-section">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <flux:heading size="lg">{{ __('Receipts') }}</flux:heading>

                @if ($this->canCollectFees && $ledger['totals']['owed_paise'] > 0)
                    <flux:button
                        size="sm"
                        variant="primary"
                        icon="currency-rupee"
                        :href="route('fees.collect', ['school' => $this->school->id, 'enrollment' => $feeEnrollment->id])"
                        wire:navigate
                        data-test="ledger-collect-fee-button"
                    >
                        {{ __('Collect fee') }}
                    </flux:button>
                @endif
            </div>

            @if ($ledger['receipts']->isEmpty())
                <flux:text>{{ __('No fee receipts recorded yet.') }}</flux:text>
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
                        @foreach ($ledger['receipts'] as $receipt)
                            <flux:table.row :key="'ledger-rec-'.$receipt->id" data-test="ledger-receipt-row-{{ $receipt->id }}">
                                <flux:table.cell variant="strong">
                                    <div>
                                        {{ $receipt->receipt_number_formatted }}
                                        @if ($receipt->isCancelled())
                                            <flux:badge size="sm" color="rose" icon="x-circle">{{ __('Cancelled') }}</flux:badge>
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
                                            data-test="ledger-print-receipt-{{ $receipt->id }}"
                                        >
                                            {{ __('Print A5') }}
                                        </flux:button>

                                        @if ($this->canCancelReceipts && ! $receipt->isCancelled() && ! $receipt->academicYear->isClosed())
                                            @can('cancel', $receipt)
                                                <flux:button
                                                    size="sm"
                                                    variant="ghost"
                                                    wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Fees\CancelReceiptModal::OPEN_EVENT) }}, { receiptId: {{ \Illuminate\Support\Js::from($receipt->id) }} })"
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

    @if ($this->canManageFees)
        <livewire:students.fees.assign-concession-modal :student-id="$studentId" :key="'assign-concession-modal'" />
        <livewire:students.fees.optional-head-modal :student-id="$studentId" :key="'optional-head-modal'" />
        <livewire:students.fees.manual-charge-modal :student-id="$studentId" :key="'manual-charge-modal'" />
        <livewire:students.fees.cancel-charge-modal :student-id="$studentId" :key="'cancel-charge-modal'" />

        <flux:modal name="remove-fee-assignment-modal" wire:model="showRemoveModal" class="w-full max-w-md" data-test="remove-fee-assignment-modal">
            @if ($showRemoveModal)
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Remove :name?', ['name' => $removingLabel ?? '']) }}</flux:heading>
                        <flux:text class="mt-2">
                            {{ $removingKind === 'concession'
                                ? __('The concession stops applying to this student. Reapply concessions afterwards to update unpaid charges.')
                                : __('The student is opted out of this optional fee head. Sync charges afterwards to update unpaid charges.') }}
                        </flux:text>
                    </div>

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="remove">{{ __('Keep') }}</flux:button>
                        </flux:modal.close>

                        <flux:button variant="danger" type="button" wire:click="remove" :loading="true" data-test="confirm-remove-fee-assignment-button">
                            {{ __('Remove') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>
    @endif

    @if ($this->canCancelReceipts)
        <livewire:fees.cancel-receipt-modal :student-id="$studentId" :key="'cancel-receipt-modal'" />
    @endif
</div>
