<?php

declare(strict_types=1);

namespace Modules\Accounting\Tests\Unit;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Services\KledoDashboardMetricsService;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Tag;
use Tests\TestCase;

/**
 * Unit tests verifying bcmath formatting, filter normalization, preset date windows, and cross-tenant filter rejection in KledoDashboardMetricsService.
 */
class KledoDashboardMetricsServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure Rupiah formatting handles positive, negative, zero, rounding, and invalid strings without floating-point drift.
     */
    public function test_formats_rupiah_strictly_with_bcmath_rounding(): void
    {
        $service = app(KledoDashboardMetricsService::class);

        $this->assertSame('Rp 0', $service->formatRupiah('0.0000'));
        $this->assertSame('Rp 0', $service->formatRupiah('-0.0000'));
        $this->assertSame('Rp 1.250.000', $service->formatRupiah('1250000.0000'));
        $this->assertSame('Rp 1.250.001', $service->formatRupiah('1250000.6000'));
        $this->assertSame('-Rp 450.000', $service->formatRupiah('-450000.0000'));
        $this->assertSame('Rp 0', $service->formatRupiah('invalid-number'));
    }

    /**
     * Ensure custom inverted dates are swapped cleanly and cross-tenant Tag/Branch IDs are ignored during filter resolution.
     */
    public function test_resolves_custom_dates_and_rejects_foreign_tenant_tag_and_branch_ids(): void
    {
        $companyA = Company::factory()->create(['slug' => 'company-alpha-unit']);
        $companyB = Company::factory()->create(['slug' => 'company-beta-unit']);

        $foreignTag = Tag::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyB->getKey(),
            'name' => 'Divisi Beta',
            'slug' => 'divisi-beta',
        ]);

        $foreignBranch = Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyB->getKey(),
            'code' => 'BETA-01',
            'name' => 'Cabang Beta',
            'is_main' => true,
        ]);

        $service = app(KledoDashboardMetricsService::class);

        $resolved = $service->resolveFilters($companyA, [
            'period_preset' => KledoDashboardMetricsService::PRESET_CUSTOM,
            'start_date' => '2026-03-25',
            'end_date' => '2026-03-05',
            'tag_id' => $foreignTag->getKey(),
            'branch_id' => $foreignBranch->getKey(),
        ]);

        /** Reversed custom dates are normalized chronologically. */
        $this->assertSame('2026-03-05', $resolved['start_date']->toDateString());
        $this->assertSame('2026-03-25', $resolved['end_date']->toDateString());

        /** Foreign tenant Tag and Branch IDs are stripped cleanly to prevent cross-tenant probing. */
        $this->assertNull($resolved['tag_id']);
        $this->assertNull($resolved['tag_name']);
        $this->assertNull($resolved['branch_id']);
        $this->assertNull($resolved['branch_name']);
    }

    /**
     * Ensure an empty Starter company with zero transactions returns zeroed bcmath metrics cleanly without errors.
     */
    public function test_returns_zeroed_metrics_for_empty_starter_company(): void
    {
        $company = Company::factory()->create(['slug' => 'empty-starter-unit']);
        $service = app(KledoDashboardMetricsService::class);

        $kpi = $service->getExecutiveKpiSummary($company);
        $arAp = $service->getReceivablePayableCards($company);
        $cashBank = $service->getCashBankAccountsBreakdown($company);
        $watchlist = $service->getWatchlistAccounts($company);
        $alerts = $service->getOperationalAlerts($company);

        $this->assertFalse($kpi['has_accounting']);
        $this->assertSame('0.0000', $kpi['cash_bank']['amount']);
        $this->assertSame('0.0000', $kpi['sales']['amount']);
        $this->assertSame('0.0000', $kpi['expenses']['amount']);
        $this->assertSame('0.0000', $kpi['net_profit']['amount']);
        $this->assertSame('0.0000', $arAp['receivable']['total']);
        $this->assertSame('0.0000', $arAp['payable']['total']);
        $this->assertFalse($cashBank['enabled']);
        $this->assertFalse($watchlist['enabled']);
        $this->assertFalse($alerts['has_inventory']);
    }
}
