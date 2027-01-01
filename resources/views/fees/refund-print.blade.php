<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>{{ __('Refund voucher :number', ['number' => $refund->refund_number_formatted]) }} - {{ $school->name }}</title>
    @include('fees.partials.print-styles')
</head>
<body>
    <div class="toolbar">
        <button type="button" class="btn btn-primary" onclick="window.print()" data-test="print-refund-button">
            {{ __('Print voucher') }}
        </button>
    </div>

    <div class="sheet" data-test="fee-refund-sheet">
        @if ($isCancelled)
            <div class="watermark watermark-cancelled" data-test="refund-cancelled-watermark">CANCELLED</div>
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
                <div class="doc-title">{{ __('Fee Refund Voucher') }}</div>
            </div>

            @if ($isCancelled)
                <div class="cancelled-box" data-test="refund-cancelled-banner">
                    <strong>{{ __('Cancelled') }}:</strong> {{ $refund->cancel_reason ?? __('Refund cancelled') }}
                </div>
            @endif

            <div class="meta-grid">
                <div class="meta-row">
                    <span class="meta-label">{{ __('Voucher No') }}:</span>
                    <span class="meta-value" data-test="refund-number">{{ $refund->refund_number_formatted }}</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">{{ __('Date') }}:</span>
                    <span class="meta-value">{{ \App\Support\IndianDate::format($refund->refunded_on) }}</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">{{ __('Student') }}:</span>
                    <span class="meta-value">{{ $refund->enrollment->student->name }}</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">{{ __('Adm. No') }}:</span>
                    <span class="meta-value">{{ $refund->enrollment->student->admission_no }}</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">{{ __('Class') }}:</span>
                    <span class="meta-value">{{ $refund->enrollment->section->schoolClass->name }} - {{ $refund->enrollment->section->name }}</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">{{ __('Fee Year') }}:</span>
                    <span class="meta-value">{{ $refund->enrollment->academicYear->name }}</span>
                </div>
            </div>

            <table>
                <thead>
                    <tr>
                        <th>{{ __('Fee Head') }}</th>
                        <th>{{ __('Instalment') }}</th>
                        <th class="text-right">{{ __('Refunded') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($refund->lines as $line)
                        <tr>
                            <td>{{ $line->feeCharge->feeHead->name }}</td>
                            <td>{{ $line->feeCharge->installment?->name ?? $line->feeCharge->kind->label() }}</td>
                            <td class="text-right">{{ \App\Support\Money::format($line->amount_paise) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="total-row">
                        <td colspan="2">{{ __('Total Refunded') }}</td>
                        <td class="text-right" data-test="refund-total">{{ \App\Support\Money::format($refund->amount_paise) }}</td>
                    </tr>
                </tfoot>
            </table>

            <div class="words-box" data-test="refund-amount-words">
                <strong>{{ __('Amount in words') }}:</strong> {{ $amountInWords }}
            </div>

            <div class="payment-details">
                <div><strong>{{ __('Paid back by') }}:</strong> {{ $refund->payment_mode->label() }}</div>
                @if ($refund->reference)
                    <div><strong>{{ $refund->payment_mode->referenceLabel() }}:</strong> {{ $refund->reference }}</div>
                @endif
                <div><strong>{{ __('Reason') }}:</strong> {{ $refund->reason }}</div>
            </div>

            <div class="footer">
                <div class="sig-line">{{ __('Received by (parent / guardian)') }}</div>
                <div>{{ __('Recorded by') }}: {{ $refund->refundedBy->name }}</div>
                <div class="sig-line">{{ __('Authorised Signatory') }}</div>
            </div>
        </div>
    </div>
</body>
</html>
