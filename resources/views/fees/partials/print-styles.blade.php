@php($isA4Sheet = ($pageSize ?? 'A5') === 'A4')
    <style>
        @page {
            size: {{ $isA4Sheet ? 'A4' : 'A5' }} portrait;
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
            max-width: {{ $isA4Sheet ? '210mm' : '148mm' }};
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
            width: {{ $isA4Sheet ? '210mm' : '148mm' }};
            min-height: {{ $isA4Sheet ? '277mm' : '190mm' }};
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
