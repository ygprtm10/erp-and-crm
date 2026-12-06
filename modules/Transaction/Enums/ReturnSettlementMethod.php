<?php

declare(strict_types=1);

namespace Modules\Transaction\Enums;

/**
 * Defines settlement methods for Sales Returns and Purchase Returns.
 */
enum ReturnSettlementMethod: string
{
    case CreditBalance = 'credit_balance';
    case CashRefund = 'cash_refund';

    /**
     * Return the localized Indonesian display label for this return settlement method.
     */
    public function label(): string
    {
        return match ($this) {
            self::CreditBalance => 'Potong Piutang / Utang',
            self::CashRefund => 'Pengembalian Kas / Bank',
        };
    }

    /**
     * Return the semantic Filament badge color for this settlement method.
     */
    public function color(): string
    {
        return match ($this) {
            self::CreditBalance => 'info',
            self::CashRefund => 'warning',
        };
    }

    /**
     * Return all settlement method options for Filament Select components.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}

