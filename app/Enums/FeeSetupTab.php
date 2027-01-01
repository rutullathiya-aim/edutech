<?php

namespace App\Enums;

enum FeeSetupTab: string
{
    case Structure = 'structure';
    case Heads = 'heads';
    case Installments = 'installments';
    case Concessions = 'concessions';
    case Receipts = 'receipts';

    /**
     * Get the default tab shown when no valid tab is specified.
     */
    public static function default(): self
    {
        return self::Structure;
    }

    /**
     * Resolve a tab key from client input, falling back to the default tab for anything invalid.
     */
    public static function resolve(mixed $tab): self
    {
        if (! is_string($tab)) {
            return self::default();
        }

        return self::tryFrom(strtolower(trim($tab))) ?? self::default();
    }

    /**
     * Get the user-facing navigation label for this fee setup tab.
     */
    public function label(): string
    {
        return match ($this) {
            self::Structure => __('Fee structure'),
            self::Heads => __('Fee heads'),
            self::Installments => __('Instalments'),
            self::Concessions => __('Concessions'),
            self::Receipts => __('Receipts'),
        };
    }

    /**
     * Get the Heroicon name for this fee setup tab.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Structure => 'table-cells',
            self::Heads => 'tag',
            self::Installments => 'calendar-days',
            self::Concessions => 'receipt-percent',
            self::Receipts => 'document-text',
        };
    }
}
