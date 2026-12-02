<?php

declare(strict_types=1);

namespace Modules\Membership\Console\Commands;

use App\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Modules\Membership\Services\MembershipBillingService;
use Modules\Platform\Enums\CompanyModuleStatus;

/**
 * Scheduled Artisan command that evaluates per-tenant schedules and issues idempotent membership renewal invoices.
 */
class GenerateMembershipRenewalInvoicesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'membership:generate-renewal-invoices
        {--company= : Jalankan hanya untuk 1 slug company tertentu}
        {--date= : Tanggal simulasi/referensi (format YYYY-MM-DD)}
        {--dry-run : Mode simulasi tanpa menyimpan tagihan atau mengirim WA}
        {--force : Abaikan pengecekan jam eksekusi & last_run_at harian (untuk uji coba manual)}
        {--no-whatsapp : Jangan kirim pesan WhatsApp saat eksekusi}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate idempotent renewal invoices and Fonnte WhatsApp payment links according to each tenant schedule.';

    /**
     * Execute the console command across eligible membership-enabled companies.
     */
    public function handle(MembershipBillingService $billingService): int
    {
        $companySlug = trim((string) ($this->option('company') ?? ''));
        $dateOption = trim((string) ($this->option('date') ?? ''));
        $isDryRun = (bool) $this->option('dry-run');
        $isForce = (bool) $this->option('force');
        $noWhatsapp = (bool) $this->option('no-whatsapp');

        $parsedDate = null;

        if ($dateOption !== '') {
            $candidate = CarbonImmutable::createFromFormat('!Y-m-d', $dateOption);

            if (! $candidate instanceof CarbonImmutable || $candidate->format('Y-m-d') !== $dateOption) {
                $this->error('Invalid --date format. Expected YYYY-MM-DD.');

                return self::FAILURE;
            }

            $parsedDate = $candidate;
        }

        $now = CarbonImmutable::now();

        $companies = Company::query()
            ->with('settings')
            ->where('is_active', true)
            ->when($companySlug !== '', static fn (Builder $query) => $query->where('slug', $companySlug))
            ->whereHas('companyModules', static function (Builder $moduleQuery) use ($now): void {
                $moduleQuery->withoutGlobalScope('company')
                    ->whereIn('status', [
                        CompanyModuleStatus::Active->value,
                        CompanyModuleStatus::Trial->value,
                    ])
                    ->where(static function (Builder $expiryQuery) use ($now): void {
                        $expiryQuery->whereNull('expires_at')
                            ->orWhere('expires_at', '>', $now);
                    })
                    ->whereHas('module', static function (Builder $definitionQuery): void {
                        $definitionQuery->where('slug', 'membership');
                    });
            })
            ->when(! $isForce || $companySlug === '', static function (Builder $query): void {
                $query->whereDoesntHave('settings', static function (Builder $settingsQuery): void {
                    $settingsQuery->withoutGlobalScope('company')
                        ->where('membership_auto_billing_enabled', false);
                });
            })
            ->orderBy('id')
            ->get();

        if ($companies->isEmpty()) {
            $this->info('No eligible companies with active membership module found.');

            return self::SUCCESS;
        }

        $dryRunRows = [];
        $executionRows = [];

        foreach ($companies as $company) {
            $timezone = $company->settings?->resolvedTimezone() ?? 'Asia/Jakarta';
            $referenceNow = $parsedDate instanceof CarbonImmutable
                ? $this->buildScheduleCheckTimestamp($parsedDate, $timezone, $now)
                : $now;
            $referenceDate = $parsedDate instanceof CarbonImmutable
                ? CarbonImmutable::createFromFormat('!Y-m-d', $parsedDate->toDateString(), $timezone)?->endOfDay()
                : null;

            /** Enforce per-tenant local HH:MM schedule and once-per-day lock unless --force is passed. */
            if (! $isForce && ! $billingService->shouldRunScheduledAutoBilling($company, $referenceNow)) {
                continue;
            }

            if ($isDryRun) {
                $simulation = $billingService->simulateDueRenewalsForCompany($company, $referenceDate);

                foreach ($simulation['eligible_items'] as $item) {
                    $dryRunRows[] = [
                        $company->name,
                        $item['member_name'],
                        $item['package_name'],
                        $item['expires_at_formatted'],
                        'AKAN DITAGIH',
                        $item['reason'],
                    ];
                }

                foreach ($simulation['skipped_items'] as $skipped) {
                    $dryRunRows[] = [
                        $company->name,
                        $skipped['member_name'],
                        $skipped['package_name'],
                        $skipped['expires_at_formatted'],
                        'DILEWATI',
                        $skipped['reason'],
                    ];
                }

                continue;
            }

            $summary = $billingService->generateDueRenewalsForCompany(
                company: $company,
                actor: null,
                sendWhatsapp: $noWhatsapp ? false : null,
                referenceDate: $referenceDate,
                markAsScheduledRun: ! $isForce,
            );

            $executionRows[] = [
                $company->name,
                $company->slug,
                $summary['created_count'],
                $summary['skipped_count'],
                $summary['whatsapp_sent_count'],
            ];
        }

        if ($isDryRun) {
            if ($dryRunRows === []) {
                $this->info('No active memberships matched the schedule or simulation filter.');

                return self::SUCCESS;
            }

            $this->table(
                ['Company', 'Member', 'Paket', 'Masa Berlaku', 'Status', 'Alasan'],
                $dryRunRows,
            );

            return self::SUCCESS;
        }

        if ($executionRows === []) {
            $this->info('No companies due for scheduled auto-billing at this time.');

            return self::SUCCESS;
        }

        $this->table(
            ['Company', 'Slug', 'Created', 'Skipped', 'WA Queued/Sent'],
            $executionRows,
        );

        return self::SUCCESS;
    }

    /**
     * Combine a --date override with the current local wall-clock time in the tenant timezone.
     */
    private function buildScheduleCheckTimestamp(
        CarbonImmutable $parsedDate,
        string $timezone,
        CarbonImmutable $now,
    ): CarbonImmutable {
        $nowInTz = $now->setTimezone($timezone);

        return CarbonImmutable::createFromFormat(
            'Y-m-d H:i:s',
            $parsedDate->toDateString().' '.$nowInTz->format('H:i:s'),
            $timezone,
        ) ?: $now;
    }
}
