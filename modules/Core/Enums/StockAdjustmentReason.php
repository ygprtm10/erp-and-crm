<?php

declare(strict_types=1);

namespace Modules\Core\Enums;

/**
 * Classifies business reasons for inventory Stock Opname and Stock Adjustment documents.
 */
enum StockAdjustmentReason: string
{
    case Opname = 'opname';
    case Damaged = 'damaged';
    case Lost = 'lost';
    case Found = 'found';
    case Other = 'other';

    /**
     * Return the localized Indonesian display label for this adjustment reason.
     */
    public function label(): string
    {
        return match ($this) {
            self::Opname => 'Hasil Stock Opname',
            self::Damaged => 'Barang Rusak / Kedaluwarsa',
            self::Lost => 'Barang Hilang',
            self::Found => 'Selisih Lebih / Ditemukan',
            self::Other => 'Penyesuaian Lainnya',
        };
    }

    /**
     * Return the semantic Filament badge color for this adjustment reason.
     */
    public function color(): string
    {
        return match ($this) {
            self::Opname => 'info',
            self::Damaged => 'danger',
            self::Lost => 'warning',
            self::Found => 'success',
            self::Other => 'gray',
        };
    }

    /**
     * Return all options keyed by backed value for Filament Select inputs and filters.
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

