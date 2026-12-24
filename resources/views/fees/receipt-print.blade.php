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
    <style>
        @page {
            size: A5 portrait;
            margin: 10mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            font-size: 12px;
            line-height: 1.4;
            color: #18181b;
            background: #f4f4f5;
            margin: 0;
            padding: 16px;
        }

        .toolbar {
            max-width: 148mm;
            margin: 0 auto 12px;
            display: flex;
            justify-content: flex-end;
            gap: 8px;
        }

        .btn {
            border: 1px solid #d4d4d8;
            background: #ffffff;
            color: #18181b;
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
        }

        .btn-primary {
            background: #18181b;
            color: #ffffff;
            border-color: #18181b;
        }

        .sheet {
            position: relative;
            width: 148mm;
            min-height: 190mm;
            margin: 0 auto;
            background: #ffffff;
            border: 1px solid #d4d4d8;
            padding: 10mm;
            overflow: hidden;
        }

        .watermark {
            position: absolute;
            top: 48%;
            left: 50%;
            transform: translate(-50%, -50%) rotate(-32deg);
            font-size: 46px;
            font-weight: 800;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            pointer-events: none;
            user-select: none;
            border: 4px solid currentColor;
            padding: 6px 18px;
            border-radius: 8px;
            z-index: 10;
        }

        .watermark-duplicate {
            color: rgba(113, 113, 122, 0.24);
        }

        .watermark-cancelled {
            color: rgba(225, 29, 72, 0.28);
        }

        .content {
            position: relative;
            z-index: 20;
        }

        .header {
            text-align: center;
            border-bottom: 1.5px solid #27272a;
            padding-bottom: 8px;
            margin-bottom: 10px;
        }

        .school-name {
            font-size: 16px;
            font-weight: 700;
            margin: 0;
        }

        .school-meta {
            font-size: 10px;
            color: #52525b;
            margin-top: 2px;
        }

        .doc-title {
            margin-top: 6px;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        .meta-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 4px 12px;
            margin-bottom: 10px;
            font-size: 11px;
        }

        .meta-row {
            display: flex;
            justify-content: space-between;
            gap: 8px;
        }

        .meta-label {
            color: #52525b;
        }

        .meta-value {
            font-weight: 600;
            text-align: right;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 8px;
            margin-bottom: 10px;
        }

        th, td {
            border-bottom: 1px solid #e4e4e7;
            padding: 5px 4px;
            text-align: left;
            font-size: 11px;
        }

        th {
            border-top: 1px solid #27272a;
            border-bottom: 1px solid #27272a;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #3f3f46;
        }

        .text-right {
            text-align: right;
        }

        .total-row td {
            border-top: 1.5px solid #27272a;
            border-bottom: 1.5px solid #27272a;
            font-weight: 700;
            font-size: 12px;
        }

        .words-box {
            background: #fafafa;
            border: 1px solid #e4e4e7;
            border-radius: 4px;
            padding: 6px 8px;
            margin-bottom: 10px;
            font-size: 11px;
        }

        .payment-details {
            font-size: 11px;
            color: #3f3f46;
            margin-bottom: 14px;
        }

        .cancelled-box {
            border: 1px solid #fecdd3;
            background: #fff1f2;
            color: #9f1239;
            padding: 6px 8px;
            border-radius: 4px;
            margin-bottom: 10px;
            font-size: 11px;
        }

        .footer {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            margin-top: 18px;
            padding-top: 10px;
            border-top: 1px dashed #d4d4d8;
            font-size: 10px;
            color: #52525b;
        }

        .sig-line {
            border-top: 1px solid #52525b;
            padding-top: 3px;
            min-width: 110px;
            text-align: center;
        }

        @media print {
            body {
                background: #ffffff;
                padding: 0;
            }

            .toolbar {
                display: none;
            }

            .sheet {
                border: none;
                width: 100%;
                min-height: auto;
                padding: 0;
            }
        }
    </style>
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
