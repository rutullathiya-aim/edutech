@php
    $isParentView = (bool) ($isParentView ?? false);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <title>{{ __('Receipt :number', ['number' => $receipt->receipt_number_formatted]) }} - {{ $school->name }}</title>
    @include('fees.partials.print-styles')
</head>
<body>
    <div class="toolbar">
        @if ($isParentView)
            <button
                type="button"
                class="btn btn-primary"
                onclick="window.print()"
                data-test="parent-print-receipt-button"
            >
                {{ __('Print A5 Receipt') }}
            </button>
        @else
            @if (! $isDuplicate && ! $isCancelled)
                <a
                    class="btn"
                    href="{{ route('fees.receipts.print', ['school' => $school->id, 'receipt' => $receipt->id, 'duplicate' => 1]) }}"
                    data-test="receipt-reprint-link"
                >
                    {{ __('Print Duplicate Copy') }}
                </a>
            @endif
            <button
                type="button"
                class="btn btn-primary"
                id="record-and-print-btn"
                data-print-url="{{ route('fees.receipts.record-print', ['school' => $school->id, 'receipt' => $receipt->id]) }}"
                data-test="record-and-print-button"
            >
                {{ __('Print A5 Receipt') }}
            </button>
        @endif
    </div>

    <div class="sheet" data-test="fee-receipt-sheet">
        @if ($isCancelled)
            <div class="watermark watermark-cancelled" data-test="receipt-cancelled-watermark">CANCELLED</div>
        @elseif (! $isParentView && $isDuplicate)
            <div class="watermark watermark-duplicate" data-test="receipt-duplicate-watermark">DUPLICATE</div>
        @endif

        <div class="content">
            <div class="header">
                <h1 class="school-name">{{ $school->name }}</h1>
                @if ($school->address_line_1 || $school->city || $school->phone)
                    <div class="school-meta">
                        {{ collect([$school->address_line_1, $school->address_line_2, $school->city, $school->pincode])->filter()->implode(', ') }}
                        @if ($school->phone) · {{ __('Ph:') }} {{ $school->phone }} @endif
                    </div>
                @endif
                <div class="doc-title" data-test="receipt-copy-label">
                    {{ __('Fee Receipt') }}
                    @if (! $isCancelled)
                        @if ($isParentView)
                            ({{ __('PARENT COPY') }})
                        @elseif ($isDuplicate)
                            ({{ __('DUPLICATE') }})
                        @else
                            ({{ __('ORIGINAL') }})
                        @endif
                    @endif
                </div>
            </div>

            @if ($isCancelled)
                <div class="cancelled-box" data-test="receipt-cancelled-banner">
                    <strong>{{ __('Cancelled') }}:</strong>
                    {{ $receipt->cancel_reason ?? __('Receipt cancelled') }}
                    @if ($receipt->cancelled_at)
                        ({{ \App\Support\IndianDate::format($receipt->cancelled_at) }})
                    @endif
                </div>
            @endif

            <div class="meta-grid">
                <div class="meta-row">
                    <span class="meta-label">{{ __('Receipt No') }}:</span>
                    <span class="meta-value" data-test="receipt-number">{{ $receipt->receipt_number_formatted }}</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">{{ __('Date') }}:</span>
                    <span class="meta-value">{{ \App\Support\IndianDate::format($receipt->paid_on) }}</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">{{ __('Student') }}:</span>
                    <span class="meta-value">{{ $receipt->enrollment->student->name }}</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">{{ __('Adm. No') }}:</span>
                    <span class="meta-value">{{ $receipt->enrollment->student->admission_no }}</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">{{ __('Class') }}:</span>
                    <span class="meta-value">{{ $receipt->enrollment->section->schoolClass->name }} - {{ $receipt->enrollment->section->name }}</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">{{ __('Fee Year') }}:</span>
                    <span class="meta-value">{{ $receipt->enrollment->academicYear->name }}</span>
                </div>
            </div>

            <table>
                <thead>
                    <tr>
                        <th>{{ __('Fee Head') }}</th>
                        <th>{{ __('Instalment') }}</th>
                        <th class="text-right">{{ __('Paid') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($receipt->allocations as $allocation)
                        <tr>
                            <td>{{ $allocation->feeCharge->feeHead->name }}</td>
                            <td>{{ $allocation->feeCharge->installment?->name ?? \App\Support\IndianDate::format($allocation->feeCharge->due_date) }}</td>
                            <td class="text-right">{{ \App\Support\Money::format($allocation->amount_paise) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="total-row">
                        <td colspan="2">{{ __('Total Received') }}</td>
                        <td class="text-right" data-test="receipt-total">{{ \App\Support\Money::format($receipt->amount_paise) }}</td>
                    </tr>
                </tfoot>
            </table>

            <div class="words-box" data-test="receipt-amount-words">
                <strong>{{ __('Amount in words') }}:</strong> {{ $amountInWords }}
            </div>

            <div class="payment-details">
                <div><strong>{{ __('Payment Mode') }}:</strong> {{ $receipt->payment_mode->label() }}</div>
                @if ($receipt->reference)
                    <div><strong>{{ $receipt->payment_mode->referenceLabel() }}:</strong> {{ $receipt->reference }}</div>
                @endif
                @if ($receipt->bank_name || $receipt->cheque_date)
                    <div>
                        @if ($receipt->bank_name)
                            <strong>{{ __('Bank') }}:</strong> {{ $receipt->bank_name }}
                        @endif
                        @if ($receipt->cheque_date)
                            @if ($receipt->bank_name) · @endif
                            <strong>{{ __('Instrument Date') }}:</strong> {{ \App\Support\IndianDate::format($receipt->cheque_date) }}
                        @endif
                    </div>
                @endif
                @if (! $isParentView && $receipt->remarks)
                    <div><strong>{{ __('Remarks') }}:</strong> {{ $receipt->remarks }}</div>
                @endif
            </div>

            <div class="footer">
                @if (! $isParentView)
                    <div>
                        {{ __('Collected by') }}: {{ $receipt->collectedBy->name }}
                    </div>
                @else
                    <div></div>
                @endif
                <div class="sig-line">
                    {{ __('Authorised Signatory') }}
                </div>
            </div>
        </div>
    </div>

    @if (! $isParentView)
        <script>
            document.getElementById('record-and-print-btn')?.addEventListener('click', async function () {
                const btn = this;
                const url = btn.getAttribute('data-print-url');
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

                if (url) {
                    try {
                        const response = await fetch(url, {
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': csrfToken,
                                'Accept': 'application/json',
                            },
                        });

                        if (response.ok) {
                            const data = await response.json();
                            if (data.was_already_printed && !document.querySelector('[data-test="receipt-cancelled-watermark"]')) {
                                let watermark = document.querySelector('[data-test="receipt-duplicate-watermark"]');
                                if (!watermark) {
                                    watermark = document.createElement('div');
                                    watermark.className = 'watermark watermark-duplicate';
                                    watermark.setAttribute('data-test', 'receipt-duplicate-watermark');
                                    watermark.textContent = 'DUPLICATE';
                                    document.querySelector('[data-test="fee-receipt-sheet"]')?.prepend(watermark);
                                }
                                const titleEl = document.querySelector('[data-test="receipt-copy-label"]');
                                if (titleEl) {
                                    titleEl.textContent = 'Fee Receipt (DUPLICATE)';
                                }
                            }
                        }
                    } catch (e) {
                        // Proceed to browser print dialog even if tracking request fails transiently.
                    }
                }

                window.print();
            });
        </script>
    @endif
</body>
</html>
