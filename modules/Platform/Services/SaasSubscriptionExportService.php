<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\Eloquent\Builder;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Models\LandingSiteSetting;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Generates OpenSpout .xlsx SaaS revenue reports and Dompdf SUB-... payment receipts strictly using bcmath and zero-PHP Blade templates.
 */
class SaasSubscriptionExportService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject SaasCatalogPricingService for consistent Rupiah currency formatting.
     */
    public function __construct(
        private readonly SaasCatalogPricingService $catalogPricingService,
    ) {}

    /**
     * Stream an OpenSpout .xlsx SaaS revenue report matching the active filtered subscription query.
     *
     * @param  Builder<SaasSubscription>  $query
     */
    public function exportRevenueExcel(Builder $query): StreamedResponse
    {
        $records = (clone $query)
            ->withoutGlobalScope('company')
            ->with(['company', 'bundle', 'promoCode'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $moduleNamesById = SaasModule::query()->pluck('name', 'id');

        $filename = 'laporan-pendapatan-saas-'.now()->format('Y-m-d-His').'.xlsx';
        $tempBase = tempnam(sys_get_temp_dir(), 'saas_rev_');
        $tempPath = $tempBase !== false
            ? $tempBase.'.xlsx'
            : sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('saas_rev_', true).'.xlsx';

        if ($tempBase !== false && file_exists($tempBase)) {
            @unlink($tempBase);
        }

        $writer = new Writer;
        $writer->openToFile($tempPath);

        $writer->addRow(Row::fromValues(['Laporan Pendapatan Langganan SaaS']));
        $writer->addRow(Row::fromValues(['Tanggal Ekspor', now()->format('d M Y H:i')]));
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues([
            'No. Tagihan',
            'Perusahaan',
            'Paket / Modul',
            'Siklus',
            'Harga Dasar (Rp)',
            'Diskon Promo Paket (Rp)',
            'Kode Promo',
            'Diskon Kode Promo (Rp)',
            'Total Bayar (Rp)',
            'Metode Pembayaran',
            'Status',
            'Tanggal Dibuat',
            'Tanggal Lunas',
        ]));

        $totalGrossBase = '0.0000';
        $totalBundleDiscount = '0.0000';
        $totalPromoCodeDiscount = '0.0000';
        $totalNetAmount = '0.0000';
        $totalPaidRevenue = '0.0000';

        foreach ($records as $subscription) {
            $amount = bcadd((string) $subscription->amount, '0', self::MONEY_SCALE);
            $baseAmount = $subscription->base_amount !== null
                ? bcadd((string) $subscription->base_amount, '0', self::MONEY_SCALE)
                : $amount;
            $bundleDiscount = bcadd((string) ($subscription->bundle_promo_discount ?? '0'), '0', self::MONEY_SCALE);
            $promoDiscount = bcadd((string) ($subscription->promo_code_discount ?? '0'), '0', self::MONEY_SCALE);

            $totalGrossBase = bcadd($totalGrossBase, $baseAmount, self::MONEY_SCALE);
            $totalBundleDiscount = bcadd($totalBundleDiscount, $bundleDiscount, self::MONEY_SCALE);
            $totalPromoCodeDiscount = bcadd($totalPromoCodeDiscount, $promoDiscount, self::MONEY_SCALE);
            $totalNetAmount = bcadd($totalNetAmount, $amount, self::MONEY_SCALE);

            if ($subscription->status === SubscriptionStatus::Paid) {
                $totalPaidRevenue = bcadd($totalPaidRevenue, $amount, self::MONEY_SCALE);
            }

            $writer->addRow(Row::fromValues([
                $subscription->order_number,
                $subscription->company?->name ?? '-',
                $this->resolveItemLabel($subscription, $moduleNamesById),
                $this->resolveCycleLabel($subscription),
                $this->formatNumericDecimal($baseAmount),
                $this->formatNumericDecimal($bundleDiscount),
                $subscription->promo_code_snapshot ?? $subscription->promoCode?->code ?? '-',
                $this->formatNumericDecimal($promoDiscount),
                $this->formatNumericDecimal($amount),
                $this->resolvePaymentChannelLabel($subscription),
                $this->resolveStatusLabel($subscription->status),
                $subscription->created_at?->format('Y-m-d H:i') ?? '-',
                $subscription->paid_at?->format('Y-m-d H:i') ?? '-',
            ]));
        }

        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues([
            'TOTAL SEMUA BARIS',
            '',
            '',
            '',
            $this->formatNumericDecimal($totalGrossBase),
            $this->formatNumericDecimal($totalBundleDiscount),
            '',
            $this->formatNumericDecimal($totalPromoCodeDiscount),
            $this->formatNumericDecimal($totalNetAmount),
            '',
            '',
            '',
            '',
        ]));
        $writer->addRow(Row::fromValues([
            'TOTAL PENDAPATAN LUNAS (PAID)',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            $this->formatNumericDecimal($totalPaidRevenue),
            '',
            '',
            '',
            '',
        ]));

        $writer->close();

        return response()->streamDownload(
            static function () use ($tempPath): void {
                if (file_exists($tempPath)) {
                    readfile($tempPath);
                    @unlink($tempPath);
                }
            },
            $filename,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /**
     * Render and stream a formal Dompdf receipt PDF for a SUB-... subscription invoice using a zero-PHP Blade view.
     */
    public function downloadReceiptPdf(SaasSubscription $subscription): StreamedResponse
    {
        $subscription->loadMissing(['company', 'bundle', 'promoCode']);
        $moduleNamesById = SaasModule::query()->pluck('name', 'id');
        $settings = LandingSiteSetting::current();

        $amount = bcadd((string) $subscription->amount, '0', self::MONEY_SCALE);
        $baseAmount = $subscription->base_amount !== null
            ? bcadd((string) $subscription->base_amount, '0', self::MONEY_SCALE)
            : $amount;
        $bundleDiscount = bcadd((string) ($subscription->bundle_promo_discount ?? '0'), '0', self::MONEY_SCALE);
        $promoDiscount = bcadd((string) ($subscription->promo_code_discount ?? '0'), '0', self::MONEY_SCALE);

        $html = view('platform::exports.subscription-receipt-pdf', [
            'brand_name' => $settings->brand_name,
            'platform_logo_data_uri' => app(PlatformBrandingService::class)->getPdfLogoDataUri(),
            'support_email' => $settings->support_email ?? '-',
            'office_address' => $settings->office_address ?? '-',
            'order_number' => $subscription->order_number,
            'status_label' => $this->resolveStatusLabel($subscription->status),
            'is_paid' => $subscription->status === SubscriptionStatus::Paid,
            'company_name' => $subscription->company?->name ?? '-',
            'company_slug' => $subscription->company?->slug ?? '-',
            'item_label' => $this->resolveItemLabel($subscription, $moduleNamesById),
            'cycle_label' => $this->resolveCycleLabel($subscription),
            'payment_method_label' => $this->resolvePaymentChannelLabel($subscription),
            'created_at_label' => $subscription->created_at?->locale('id')->translatedFormat('d M Y, H:i') ?? '-',
            'paid_at_label' => $subscription->paid_at?->locale('id')->translatedFormat('d M Y, H:i') ?? '-',
            'promo_code_label' => $subscription->promo_code_snapshot ?? $subscription->promoCode?->code,
            'base_amount_formatted' => $this->catalogPricingService->formatRupiah($baseAmount),
            'has_bundle_discount' => bccomp($bundleDiscount, '0.0000', self::MONEY_SCALE) > 0,
            'bundle_discount_formatted' => $this->catalogPricingService->formatRupiah($bundleDiscount),
            'has_promo_discount' => bccomp($promoDiscount, '0.0000', self::MONEY_SCALE) > 0,
            'promo_discount_formatted' => $this->catalogPricingService->formatRupiah($promoDiscount),
            'total_amount_formatted' => $this->catalogPricingService->formatRupiah($amount),
            'generated_at_label' => now()->locale('id')->translatedFormat('d M Y, H:i'),
        ])->render();

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $pdfBinary = $dompdf->output();
        $safeOrderNumber = preg_replace('/[^A-Za-z0-9\-_]/', '', $subscription->order_number) ?: 'SUB-RECEIPT';

        return response()->streamDownload(
            static function () use ($pdfBinary): void {
                echo $pdfBinary;
            },
            "kwitansi-{$safeOrderNumber}.pdf",
            ['Content-Type' => 'application/pdf'],
        );
    }

    /**
     * Resolve human-readable Indonesian bundle or module label for a subscription row.
     *
     * @param  \Illuminate\Support\Collection<int, string>  $moduleNamesById
     */
    public function resolveItemLabel(SaasSubscription $subscription, \Illuminate\Support\Collection $moduleNamesById): string
    {
        if ($subscription->bundle instanceof SaasBundle) {
            return "Paket {$subscription->bundle->name}";
        }

        $names = array_values(array_filter(array_map(
            static fn (mixed $id): string => (string) ($moduleNamesById->get((int) $id) ?? "Modul #{$id}"),
            is_array($subscription->module_ids) ? $subscription->module_ids : [],
        )));

        return $names !== [] ? implode(', ', $names) : 'Langganan SaaS';
    }

    /**
     * Resolve human-readable billing cycle label.
     */
    public function resolveCycleLabel(SaasSubscription $subscription): string
    {
        $months = max(1, (int) $subscription->duration_months);

        return match (true) {
            $subscription->billing_cycle === 'yearly' || $months === 12 => 'Tahunan (12 Bulan)',
            $subscription->billing_cycle === 'monthly' || $months === 1 => 'Bulanan (1 Bulan)',
            default => "{$months} Bulan",
        };
    }

    /**
     * Resolve human-readable Indonesian payment channel label.
     */
    public function resolvePaymentChannelLabel(SaasSubscription $subscription): string
    {
        $channelSlug = strtolower(trim((string) ($subscription->payment_channel ?? '')));

        if ($channelSlug === 'echannel') {
            $channelSlug = MidtransCoreChannel::MandiriVa->value;
        } elseif ($channelSlug === 'other_qris') {
            $channelSlug = MidtransCoreChannel::Qris->value;
        }

        $channelEnum = MidtransCoreChannel::tryFrom($channelSlug);
        if ($channelEnum instanceof MidtransCoreChannel) {
            return $channelEnum->label();
        }

        $paymentMode = $subscription->payment_mode instanceof MidtransPaymentMode
            ? $subscription->payment_mode
            : MidtransPaymentMode::Snap;

        return $paymentMode === MidtransPaymentMode::Snap
            ? 'Midtrans Snap'
            : strtoupper($channelSlug !== '' ? $channelSlug : 'Midtrans');
    }

    /**
     * Map SubscriptionStatus enum to Indonesian label.
     */
    public function resolveStatusLabel(SubscriptionStatus $status): string
    {
        return match ($status) {
            SubscriptionStatus::Paid => 'Lunas',
            SubscriptionStatus::Pending => 'Menunggu Bayar',
            SubscriptionStatus::Expired => 'Kedaluwarsa',
            SubscriptionStatus::Cancelled => 'Dibatalkan',
            SubscriptionStatus::Failed => 'Gagal',
        };
    }

    /**
     * Format decimal string as clean integer Rupiah string for spreadsheet cells without float casting.
     */
    private function formatNumericDecimal(string $amount): string
    {
        return bcadd($amount, '0.5', 0);
    }
}
