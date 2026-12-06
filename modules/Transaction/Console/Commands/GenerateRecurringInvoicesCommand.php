<?php

declare(strict_types=1);

namespace Modules\Transaction\Console\Commands;

use App\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\Transaction\Services\RecurringInvoiceService;
use Throwable;

/**
 * Generates or simulates due generic recurring invoices across active tenant companies with idempotent period keys.
 */
class GenerateRecurringInvoicesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'invoices:generate-recurring
        {--company= : Jalankan hanya untuk 1 slug company tertentu}
        {--date= : Tanggal simulasi/referensi (format YYYY-MM-DD)}
        {--dry-run : Simulasi tanpa menyimpan tagihan atau mengirim WA}
        {--no-whatsapp : Jangan kirim pesan WhatsApp saat eksekusi}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Terbitkan atau simulasikan tagihan penjualan dari jadwal transaksi berulang yang jatuh tempo.';

    /**
     * Execute the recurring invoice generation or dry-run simulation command.
     */
    public function handle(RecurringInvoiceService $recurringInvoiceService): int
    {
        $companySlug = trim((string) ($this->option('company') ?? ''));
        $rawDate = trim((string) ($this->option('date') ?? ''));
        $isDryRun = (bool) $this->option('dry-run');
        $disableWhatsapp = (bool) $this->option('no-whatsapp');

        $referenceDate = null;
        if ($rawDate !== '') {
            try {
                $referenceDate = CarbonImmutable::createFromFormat('Y-m-d', $rawDate);
                if (! $referenceDate instanceof CarbonImmutable || $referenceDate->format('Y-m-d') !== $rawDate) {
                    $this->error('Format opsi --date harus YYYY-MM-DD (contoh: 2026-12-01).');

                    return self::FAILURE;
                }
            } catch (Throwable) {
                $this->error('Format opsi --date tidak valid. Gunakan format YYYY-MM-DD.');

                return self::FAILURE;
            }
        }

        $companiesQuery = Company::query()->where('is_active', true)->orderBy('id');

        if ($companySlug !== '') {
            $companiesQuery->where('slug', $companySlug);
        }

        $companies = $companiesQuery->get();

        if ($companies->isEmpty()) {
            $this->warn($companySlug !== '' ? "Company dengan slug [{$companySlug}] tidak ditemukan." : 'Tidak ada company aktif.');

            return $companySlug !== '' ? self::FAILURE : self::SUCCESS;
        }

        $totalCreated = 0;
        $totalEligible = 0;
        $totalSkipped = 0;
        $totalWhatsappSent = 0;

        foreach ($companies as $company) {
            if ($isDryRun) {
                $simulation = $recurringInvoiceService->simulateDueSchedulesForCompany($company, $referenceDate);
                $totalEligible += $simulation['eligible_count'];
                $totalSkipped += $simulation['skipped_count'];

                $this->line(sprintf(
                    '[DRY RUN] %s (%s) — Tanggal %s: %d akan terbit (%s), %d dilewati.',
                    $company->name,
                    $company->slug,
                    $simulation['reference_date'],
                    $simulation['eligible_count'],
                    $simulation['formatted_total_estimated_amount'],
                    $simulation['skipped_count'],
                ));

                continue;
            }

            $result = $recurringInvoiceService->generateDueInvoicesForCompany(
                company: $company,
                referenceDate: $referenceDate,
                overrideSendWhatsapp: $disableWhatsapp ? false : null,
            );

            $totalCreated += $result['created_count'];
            $totalSkipped += $result['skipped_count'];
            $totalWhatsappSent += $result['whatsapp_sent_count'];

            $this->line(sprintf(
                '[EXEC] %s (%s): %d tagihan diterbitkan, %d dilewati, %d WhatsApp terkirim.',
                $company->name,
                $company->slug,
                $result['created_count'],
                $result['skipped_count'],
                $result['whatsapp_sent_count'],
            ));
        }

        if ($isDryRun) {
            $this->info("Simulasi selesai: {$totalEligible} jadwal memenuhi syarat, {$totalSkipped} dilewati (0 perubahan DB, 0 WA dikirim).");
        } else {
            $this->info("Eksekusi selesai: {$totalCreated} tagihan diterbitkan, {$totalSkipped} dilewati, {$totalWhatsappSent} WA terkirim.");
        }

        return self::SUCCESS;
    }
}

