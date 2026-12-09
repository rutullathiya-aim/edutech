<?php

namespace App\Enums;

enum PaymentMode: string
{
    case Cash = 'cash';
    case Upi = 'upi';
    case Cheque = 'cheque';
    case BankTransfer = 'bank_transfer';
    case Card = 'card';
    case DemandDraft = 'demand_draft';

    /**
     * Get the human-readable payment mode label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Cash => __('Cash'),
            self::Upi => __('UPI'),
            self::Cheque => __('Cheque'),
            self::BankTransfer => __('NEFT / RTGS / IMPS'),
            self::Card => __('Card'),
            self::DemandDraft => __('Demand Draft'),
        };
    }

    /**
     * Determine whether this mode requires a transaction, UTR, or instrument reference number.
     */
    public function requiresReference(): bool
    {
        return $this !== self::Cash;
    }

    /**
     * Determine whether this mode requires both bank name and instrument date (cheque or DD).
     */
    public function requiresInstrumentDetails(): bool
    {
        return in_array($this, [self::Cheque, self::DemandDraft], true);
    }

    /**
     * Get the contextual placeholder label for the reference field under this mode.
     */
    public function referenceLabel(): string
    {
        return match ($this) {
            self::Upi => 'UPI Transaction / UTR ID',
            self::Cheque => 'Cheque number',
            self::DemandDraft => 'DD number',
            self::BankTransfer => 'UTR / Reference number',
            self::Card => 'Approval / RRN number',
            self::Cash => 'Reference (optional)',
        };
    }
}
