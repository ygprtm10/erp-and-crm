<?php

declare(strict_types=1);

namespace Modules\Web\Tests\Feature;

use App\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\Payment;
use Modules\Web\Livewire\PublicQrOrderPage;
use Modules\Web\Livewire\PublicStorefrontPage;
use Tests\TestCase;

/**
 * Feature tests verifying tenant-owned BYOG Midtrans online payment generation on PublicStorefrontPage and PublicQrOrderPage.
 */
class WebOnlinePaymentCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_SERVER_KEY = 'SB-Mid-server-demo-nusantara-group';

    /**
     * Configure Midtrans sandbox endpoint URLs before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.snap_sandbox_url' => 'https://app.sandbox.midtrans.com/snap/v1',
            'services.midtrans.core_sandbox_url' => 'https://api.sandbox.midtrans.com/v2',
        ]);
    }

    /**
     * Ensure PublicStorefrontPage allows BYOG Midtrans Snap payments for own_midtrans tenant and settles via tenant webhook.
     */
    public function test_public_storefront_order_can_generate_online_midtrans_payment_and_settle(): void
    {
        /** Arrange seeded Nusantara Group (own_midtrans) and fake Midtrans Snap endpoint. */
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-web-001',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-web-001',
            ], 201),
        ]);

        $nusantara = Company::query()->where('slug', 'nusantara-group')->firstOrFail();
        $variant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $nusantara->getKey())
            ->where('sku', 'ENT-GOODS-TMB')
            ->firstOrFail();

        /** Act 1: Submit public storefront order and verify online payment button appears. */
        $component = Livewire::test(PublicStorefrontPage::class, ['company' => $nusantara])
            ->call('addToCart', $variant->getKey())
            ->set('customerName', 'Rina Online')
            ->set('customerPhone', '081355556666')
            ->call('submitOrder')
            ->assertSee('Bayar Online Sekarang (Midtrans)');

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $nusantara->getKey())
            ->where('channel', OrderChannel::Web->value)
            ->latest('id')
            ->firstOrFail();

        /** Act 2: Generate Midtrans Snap link from submitted storefront confirmation. */
        $component
            ->call('payOnlineWithSnap')
            ->assertSee('https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-web-001');

        $pendingSnap = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $order->getKey())
            ->firstOrFail();

        $this->assertSame(PaymentTransactionStatus::Pending, $pendingSnap->status);

        $grossAmount = number_format((float) $order->grand_total, 2, '.', '');

        /** Act 3: Simulate tenant Midtrans settlement webhook and refresh storefront payment status. */
        $this->postJson('/api/webhooks/midtrans/tenant/nusantara-group', [
            'order_id' => $order->order_number,
            'status_code' => '200',
            'gross_amount' => $grossAmount,
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'transaction_id' => 'SNAP-WEB-SETTLED-01',
            'signature_key' => hash('sha512', $order->order_number.'200'.$grossAmount.self::TENANT_SERVER_KEY),
        ])->assertOk();

        $component
            ->call('refreshPaymentStatus')
            ->assertSet('submittedOrder.payment_status', PaymentStatus::Paid->value)
            ->assertSee('Pembayaran sudah diterima dan terkonfirmasi lunas.');
    }

    /**
     * Ensure PublicQrOrderPage exposes BYOG Midtrans online payment generation for own_midtrans table guests and hides it for manual_only.
     */
    public function test_public_qr_order_exposes_midtrans_for_byog_tenant_and_hides_for_manual_only(): void
    {
        /** Arrange seeded Nusantara Group (own_midtrans) & Kopi Nusantara (manual_only). */
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-qr-001',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-qr-001',
            ], 201),
        ]);

        $nusantara = Company::query()->where('slug', 'nusantara-group')->firstOrFail();
        $menuVariant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $nusantara->getKey())
            ->where('sku', 'ENT-MENU-LATTE')
            ->firstOrFail();

        Livewire::test(PublicQrOrderPage::class, ['qrToken' => 'qr_demo_nusantara_meja_01'])
            ->call('incrementItem', $menuVariant->getKey())
            ->set('customerName', 'Tamu Meja 1')
            ->call('submitTableOrder')
            ->assertSee('Bayar Online Sekarang (Midtrans)')
            ->call('payOnlineWithSnap')
            ->assertSee('https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-qr-001');

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $nusantara->getKey())
            ->where('channel', OrderChannel::QrOrder->value)
            ->latest('id')
            ->firstOrFail();

        $payment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $order->getKey())
            ->firstOrFail();

        $this->assertSame(PaymentTransactionStatus::Pending, $payment->status);
        $this->assertSame('snap-qr-001', $payment->snap_token);

        /** Manual-only tenant (Kopi Nusantara) must NOT show online Midtrans payment option. */
        $kopiNusantara = Company::query()->where('slug', 'kopi-nusantara')->firstOrFail();
        $kopiVariant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kopiNusantara->getKey())
            ->where('sku', 'MENU-KOPI-SUSU')
            ->firstOrFail();

        Livewire::test(PublicQrOrderPage::class, ['qrToken' => 'qr_demo_kopi_meja_01'])
            ->call('incrementItem', $kopiVariant->getKey())
            ->set('customerName', 'Tamu Kopi')
            ->call('submitTableOrder')
            ->assertSet('submittedOrder.can_pay_online', false)
            ->assertDontSee('Bayar Online Sekarang (Midtrans)');
    }

    /**
     * Ensure PublicStorefrontPage enforces BYOG Direct-to-Channel Snap and respects tenant enabled_core_channels.
     */
    public function test_public_storefront_supports_byog_snap_qris_and_va_for_own_midtrans_tenant(): void
    {
        $this->seed(DatabaseSeeder::class);

        $nusantara = Company::query()->where('slug', 'nusantara-group')->firstOrFail();
        CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $nusantara->getKey())
            ->update([
                'midtrans_enabled_core_channels' => [
                    MidtransCoreChannel::Qris->value,
                    MidtransCoreChannel::BcaVa->value,
                ],
            ]);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-tkm-dual-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-tkm-dual-01',
            ], 201),
        ]);

        $variant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $nusantara->getKey())
            ->where('sku', 'ENT-GOODS-TMB')
            ->firstOrFail();

        $component = Livewire::test(PublicStorefrontPage::class, ['company' => $nusantara])
            ->call('addToCart', $variant->getKey())
            ->set('customerName', 'Budi Nusantara')
            ->set('customerPhone', '081299998888')
            ->call('submitOrder')
            ->assertSee('Bayar Online Sekarang (Midtrans)')
            ->assertDontSee('QRIS &amp; Virtual Account', false)
            ->call('payOnlineWithSnap')
            ->assertSee('Bayar via Snap Pop-up')
            ->assertSee('https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-tkm-dual-01')
            ->assertDontSee(self::TENANT_SERVER_KEY);

        $onlineOptions = $component->get('onlinePaymentOptions');
        $this->assertTrue($onlineOptions['allows_snap']);
        $this->assertFalse($onlineOptions['allows_core_api']);
        $this->assertSame(['qris', 'bca_va'], array_column($onlineOptions['core_channels'], 'value'));
    }
}
