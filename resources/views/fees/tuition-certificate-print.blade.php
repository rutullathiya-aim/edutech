<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>{{ __('Tuition fee certificate :year', ['year' => $certificate['financial_year_label']]) }} - {{ $certificate['student_name'] }} - {{ $school->name }}</title>
    @include('fees.partials.print-styles', ['pageSize' => 'A4'])
    <style>
        .certify-text {
            margin: 14px 0;
            font-size: 13px;
            line-height: 1.7;
        }

        .section-title {
            margin: 14px 0 6px;
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }

        .note {
            margin-top: 12px;
            font-size: 11px;
            color: #52525b;
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" class="btn btn-primary" onclick="window.print()" data-test="print-tuition-certificate-button">
            {{ __('Print certificate') }}
        </button>
    </div>

    <div class="sheet" data-test="tuition-certificate-sheet">
        <div class="content">
            <div class="header">
                <h1 class="school-name">{{ $school->name }}</h1>
                @if ($school->address_line_1 || $school->city || $school->phone)
                    <div class="school-meta">
                        {{ collect([$school->address_line_1, $school->address_line_2, $school->city, $school->pincode])->filter()->implode(', ') }}
                        @if ($school->phone) · {{ __('Ph:') }} {{ $school->phone }} @endif
                    </div>
                @endif
                @if ($school->affiliation_number || $school->udise_code)
                    <div class="school-meta">
                        @if ($school->affiliation_number){{ __('Affiliation No: :number', ['number' => $school->affiliation_number]) }}@endif
                        @if ($school->affiliation_number && $school->udise_code) · @endif
                        @if ($school->udise_code){{ __('UDISE: :code', ['code' => $school->udise_code]) }}@endif
                    </div>
                @endif
                <div class="doc-title">{{ __('Tuition Fee Certificate') }}</div>
            </div>

            <div class="meta-grid">
                <div class="meta-row">
                    <span class="meta-label">{{ __('Financial Year') }}:</span>
                    <span class="meta-value" data-test="tuition-certificate-year">{{ $certificate['financial_year_label'] }}</span>
                </div>
                <div class="meta-row">
                    <span class="meta-label">{{ __('Date of issue') }}:</span>
                    <span class="meta-value">{{ \App\Support\IndianDate::format($issuedOn) }}</span>
                </div>
            </div>

            <p class="certify-text" data-test="tuition-certificate-text">
                {{ __('This is to certify that :student (Admission No. :admission)', ['student' => $certificate['student_name'], 'admission' => $certificate['admission_no']]) }}@if ($certificate['guardian_name'] !== null){{ __(', whose :relationship is :guardian,', ['relationship' => strtolower($certificate['guardian_relationship'] ?? __('Guardian')), 'guardian' => $certificate['guardian_name']]) }}@endif
                @if ($certificate['classes'] !== [])
                    {{ __('studied in :classes and', ['classes' => implode(', ', $certificate['classes'])]) }}
                @endif
                {{ __('paid :amount (:words) towards tuition fees from :start to :end.', [
                    'amount' => \App\Support\Money::format(max(0, $certificate['net_paise'])),
                    'words' => $amountInWords,
                    'start' => \App\Support\IndianDate::format($certificate['period_start']),
                    'end' => \App\Support\IndianDate::format($certificate['period_end']),
                ]) }}
            </p>

            <div class="section-title">{{ __('Tuition paid on these receipts') }}</div>

            @if ($certificate['receipts'] === [])
                <p data-test="tuition-certificate-no-receipts">{{ __('No tuition fee was received in this financial year.') }}</p>
            @else
                <table>
                    <thead>
                        <tr>
                            <th>{{ __('Receipt No') }}</th>
                            <th>{{ __('Date') }}</th>
                            <th class="text-right">{{ __('Tuition fee') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($certificate['receipts'] as $receipt)
                            <tr>
                                <td>{{ $receipt['receipt_number_formatted'] }}</td>
                                <td>{{ \App\Support\IndianDate::format($receipt['paid_on']) }}</td>
                                <td class="text-right">{{ \App\Support\Money::format($receipt['tuition_paise']) }}</td>
                            </tr>
                        @endforeach
                        @foreach ($certificate['refunds'] as $refund)
                            <tr>
                                <td>{{ __('Less refund :number', ['number' => $refund['refund_number_formatted']]) }}</td>
                                <td>{{ \App\Support\IndianDate::format($refund['refunded_on']) }}</td>
                                <td class="text-right">− {{ \App\Support\Money::format($refund['tuition_paise']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="total-row">
                            <td colspan="2">{{ __('Total tuition fee paid') }}</td>
                            <td class="text-right" data-test="tuition-certificate-total">{{ \App\Support\Money::format(max(0, $certificate['net_paise'])) }}</td>
                        </tr>
                    </tfoot>
                </table>
            @endif

            <p class="note">
                {{ __('This certificate covers tuition fees only. Admission, development, transport, examination and other charges are not included. Amounts are as received on the dates shown.') }}
            </p>

            <div class="footer">
                <div class="sig-line">{{ __('School seal') }}</div>
                <div></div>
                <div class="sig-line">{{ __('Principal / Authorised Signatory') }}</div>
            </div>
        </div>
    </div>
</body>
</html>
