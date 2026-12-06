<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Unit;

use App\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Support\OrderUiContext;
use Tests\TestCase;

/**
 * Unit tests verifying uniform Kledo-aligned OrderUiContext channel filtering, statuses, Rupiah formatting, and labels.
 */
class OrderUiContextTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure canUsePos and getAllowedChannels reflect whether each tenant has the POS module active.
     */
    public function test_pos_capability_and_allowed_channels_match_tenant_profiles(): void
    {
        /** Arrange seeded Kledo demo tenants across Elite (with POS) and Pro (without POS) profiles. */
        $this->seed(DatabaseSeeder::class);

        $rusunawa = $this->findCompanyBySlug('rusunawa-sejahtera');
        $tokoMaju = $this->findCompanyBySlug('toko-maju');
        $cvMandiri = $this->findCompanyBySlug('cv-mandiri-jasa');

        /** Assert Elite tenants enable POS alongside Invoice while Pro tenant only exposes Invoice. */
        $this->assertTrue(OrderUiContext::canUsePos($rusunawa));
        $this->assertTrue(OrderUiContext::canUsePos($tokoMaju));
        $this->assertFalse(OrderUiContext::canUsePos($cvMandiri));

        $this->assertSame(
            ['invoice' => 'Tagihan Penjualan', 'pos' => 'Kasir POS'],
            OrderUiContext::getAllowedChannels($rusunawa),
        );
        $this->assertSame(
            ['invoice' => 'Tagihan Penjualan', 'pos' => 'Kasir POS'],
            OrderUiContext::getAllowedChannels($tokoMaju),
        );
        $this->assertSame(
            ['invoice' => 'Tagihan Penjualan'],
            OrderUiContext::getAllowedChannels($cvMandiri),
        );
    }

    /**
     * Ensure uniform Kledo navigation labels, order statuses, payment statuses, and Rupiah formatter work accurately.
     */
    public function test_uniform_kledo_labels_statuses_and_rupiah_formatting(): void
    {
        $this->seed(DatabaseSeeder::class);

        foreach (['rusunawa-sejahtera', 'toko-maju', 'cv-mandiri-jasa'] as $slug) {
            $company = $this->findCompanyBySlug($slug);
            $this->assertSame('Penjualan', OrderUiContext::getTransactionNavigationGroup($company));
            $this->assertSame('Tagihan Penjualan', OrderUiContext::getNavigationLabel($company));
        }

        $this->assertSame(
            [
                OrderStatus::Pending->value => 'Menunggu',
                OrderStatus::Processing->value => 'Diproses',
                OrderStatus::Completed->value => 'Selesai',
                OrderStatus::Cancelled->value => 'Dibatalkan',
            ],
            OrderUiContext::getAllowedOrderStatuses(),
        );

        $this->assertSame('Belum Lunas', OrderUiContext::formatPaymentStatusLabel(PaymentStatus::Unpaid));
        $this->assertSame('Lunas', OrderUiContext::formatPaymentStatusLabel(PaymentStatus::Paid));
        $this->assertSame('Rp 750.000', OrderUiContext::formatRupiah('750000.0000'));
        $this->assertSame('-Rp 25.000', OrderUiContext::formatRupiah('-25000.0000'));
    }

    /**
     * Find a seeded company record by slug.
     */
    private function findCompanyBySlug(string $slug): Company
    {
        return Company::query()->where('slug', $slug)->firstOrFail();
    }
}
