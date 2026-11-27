<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Support;

use Modules\Kpi\Enums\KpiBonusType;
use Modules\Kpi\Enums\KpiEvaluationStatus;
use Modules\Kpi\Enums\KpiMetricType;
use Modules\Kpi\Enums\KpiPeriodStatus;
use Modules\Kpi\Enums\KpiPeriodType;

/**
 * Centralizes UI labels, semantic badge colors, and bcmath formatting for KPI Filament components.
 */
final class KpiLabels
{
    /**
     * Return Indonesian display labels for KPI metric types.
     *
     * @return array<string, string>
     */
    public static function metricTypeOptions(): array
    {
        return collect(KpiMetricType::cases())
            ->mapWithKeys(static fn (KpiMetricType $type): array => [$type->value => self::metricTypeLabel($type)])
            ->all();
    }

    /**
     * Format a KPI metric type with its automatic or manual source tag.
     */
    public static function metricTypeLabel(KpiMetricType $type): string
    {
        return match ($type) {
            KpiMetricType::SalesRevenue => 'Omzet Penjualan (Otomatis)',
            KpiMetricType::AttendanceRate => 'Tingkat Kehadiran (Otomatis)',
            KpiMetricType::PunctualityRate => 'Ketepatan Waktu (Otomatis)',
            KpiMetricType::ManualNumeric => 'Angka Manual',
            KpiMetricType::ManualPercentage => 'Persentase Manual',
        };
    }

    /**
     * Map a KPI metric type to a semantic Filament badge color.
     */
    public static function metricTypeColor(KpiMetricType $type): string
    {
        return match ($type) {
            KpiMetricType::SalesRevenue => 'success',
            KpiMetricType::AttendanceRate, KpiMetricType::PunctualityRate => 'info',
            KpiMetricType::ManualNumeric, KpiMetricType::ManualPercentage => 'warning',
        };
    }

    /**
     * Return Indonesian display labels for KPI bonus types.
     *
     * @return array<string, string>
     */
    public static function bonusTypeOptions(): array
    {
        return collect(KpiBonusType::cases())
            ->mapWithKeys(static fn (KpiBonusType $type): array => [$type->value => self::bonusTypeLabel($type)])
            ->all();
    }

    /**
     * Format a KPI bonus calculation type for display.
     */
    public static function bonusTypeLabel(KpiBonusType $type): string
    {
        return match ($type) {
            KpiBonusType::PercentageOfBaseSalary => 'Persentase Gaji Pokok (%)',
            KpiBonusType::FixedAmount => 'Nominal Tetap (IDR)',
        };
    }

    /**
     * Return Indonesian display labels for KPI period cadence types.
     *
     * @return array<string, string>
     */
    public static function periodTypeOptions(): array
    {
        return collect(KpiPeriodType::cases())
            ->mapWithKeys(static fn (KpiPeriodType $type): array => [$type->value => self::periodTypeLabel($type)])
            ->all();
    }

    /**
     * Format a KPI period cadence type for display.
     */
    public static function periodTypeLabel(KpiPeriodType $type): string
    {
        return match ($type) {
            KpiPeriodType::Monthly => 'Bulanan',
            KpiPeriodType::TwelveWeek => '12 Minggu',
            KpiPeriodType::Quarterly => 'Kuartalan',
            KpiPeriodType::Annual => 'Tahunan',
        };
    }

    /**
     * Return Indonesian display labels for KPI period lifecycle statuses.
     *
     * @return array<string, string>
     */
    public static function periodStatusOptions(): array
    {
        return collect(KpiPeriodStatus::cases())
            ->mapWithKeys(static fn (KpiPeriodStatus $status): array => [$status->value => self::periodStatusLabel($status)])
            ->all();
    }

    /**
     * Format a KPI period status for display.
     */
    public static function periodStatusLabel(KpiPeriodStatus $status): string
    {
        return match ($status) {
            KpiPeriodStatus::Draft => 'Draft',
            KpiPeriodStatus::Active => 'Aktif',
            KpiPeriodStatus::Closed => 'Ditutup',
        };
    }

    /**
     * Map a KPI period status to a semantic Filament badge color.
     */
    public static function periodStatusColor(KpiPeriodStatus $status): string
    {
        return match ($status) {
            KpiPeriodStatus::Draft => 'warning',
            KpiPeriodStatus::Active => 'success',
            KpiPeriodStatus::Closed => 'gray',
        };
    }

    /**
     * Return Indonesian display labels for KPI evaluation workflow statuses.
     *
     * @return array<string, string>
     */
    public static function evaluationStatusOptions(): array
    {
        return collect(KpiEvaluationStatus::cases())
            ->mapWithKeys(static fn (KpiEvaluationStatus $status): array => [$status->value => self::evaluationStatusLabel($status)])
            ->all();
    }

    /**
     * Format a KPI evaluation status for display.
     */
    public static function evaluationStatusLabel(KpiEvaluationStatus $status): string
    {
        return match ($status) {
            KpiEvaluationStatus::Draft => 'Draft',
            KpiEvaluationStatus::Submitted => 'Diajukan',
            KpiEvaluationStatus::Approved => 'Disetujui',
            KpiEvaluationStatus::Locked => 'Dikunci',
        };
    }

    /**
     * Map a KPI evaluation status to a semantic Filament badge color.
     */
    public static function evaluationStatusColor(KpiEvaluationStatus $status): string
    {
        return match ($status) {
            KpiEvaluationStatus::Draft => 'warning',
            KpiEvaluationStatus::Submitted => 'info',
            KpiEvaluationStatus::Approved => 'success',
            KpiEvaluationStatus::Locked => 'gray',
        };
    }

    /**
     * Map a KPI grade letter to a semantic Filament badge color.
     */
    public static function gradeColor(?string $grade): string
    {
        return match (strtoupper((string) $grade)) {
            'A' => 'success',
            'B' => 'info',
            'C' => 'warning',
            'D', 'E' => 'danger',
            default => 'gray',
        };
    }

    /**
     * Format a bcmath decimal string as Indonesian Rupiah without floating-point precision loss.
     */
    public static function formatRupiah(string $amount): string
    {
        $rounded = bcadd($amount, '0', 0);
        $isNegative = str_starts_with($rounded, '-');
        $digits = $isNegative ? substr($rounded, 1) : $rounded;
        $formattedDigits = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $digits);

        return ($isNegative ? '-Rp ' : 'Rp ').$formattedDigits;
    }

    /**
     * Return Indonesian month select options (1..12).
     *
     * @return array<int, string>
     */
    public static function monthOptions(): array
    {
        return [
            1 => '01 - Januari',
            2 => '02 - Februari',
            3 => '03 - Maret',
            4 => '04 - April',
            5 => '05 - Mei',
            6 => '06 - Juni',
            7 => '07 - Juli',
            8 => '08 - Agustus',
            9 => '09 - September',
            10 => '10 - Oktober',
            11 => '11 - November',
            12 => '12 - Desember',
        ];
    }
}

