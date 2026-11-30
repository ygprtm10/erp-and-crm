<?php

declare(strict_types=1);

namespace Modules\Web\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Core\Models\Branch;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentGatewayMode;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Events\OrderPaid;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource\Pages\ListPaymentVerifications;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Models\PosTable;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Web\Livewire\PublicOrderPaymentPage;
use Modules\Web\Livewire\PublicQrOrderPage;
use Modules\Web\Livewire\PublicStorefrontPage;
use Modules\Web\Models\WebSite;
use Tests\TestCase;

/**
 * Feature tests verifying the guest Filament 5 /pay/{companySlug}/{orderNumber} portal, state locks, and cancellation.
 */
class PublicOrderPaymentPageTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_SERVER_KEY = 'SB-Mid-server-platform-never-for-public-pay';

    /**
     * Configure Midtrans sandbox endpoint URLs before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.server_key' => self::PLATFORM_SERVER_KEY,
            'services.midtrans.snap_sandbox_url' => 'https://app.sandbox.midtrans.com/snap/v1',
            'services.midtrans.core_sandbox_url' => 'https://api.sandbox.midtrans.com/v2',
        ]);
    }

    /**
     * Reset Filament panel and tenant context after each test.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);
        Filament::setCurrentPanel(Filament::getDefaultPanel());

        parent::tearDown();
    }

    /**
     * Ensure unauthenticated guest access to /pay/kost-harmoni/{orderNumber} renders Filament 5 layout without sidebar/topbar and returns 404 on invalid slugs.
     */
    public function test_guest_access_renders_filament_pay_panel_without_sidebar_or_topbar_and_returns_404_when_invalid(): void
    {
        $this->seed(DatabaseSeeder::class);

        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $kostHarmoni->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $kostHarmoni->getKey())->firstOrFail();

        $order = app(OrderCreationService::class)->createOrder(
            company: $kostHarmoni,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1']],
            initialStatus: OrderStatus::Pending,
        );

        /** Visit as unauthenticated guest — must return 200 without login redirect, sidebar, or topbar. */
        $response = $this->get('/pay/kost-harmoni/'.$order->order_number)
            ->assertOk()
            ->assertSee('Pembayaran Pesanan Resmi')
            ->assertSee($kostHarmoni->name)
            ->assertSee($order->order_number)
            ->assertSee('Ringkasan Tagihan')
            ->assertDontSee('fi-sidebar')
            ->assertDontSee('fi-topbar');

        $this->assertFalse(str_contains($response->getContent() ?: '', '/login'));

        /** Unknown company slug or missing order number must return 404. */
        $this->get('/pay/slug-tidak-ada/ORDER-123')->assertNotFound();
        $this->get('/pay/kost-harmoni/ORDER-TIDAK-ADA')->assertNotFound();
    }

    /**
     * Ensure manual_only tenants lock State C during verification, show rejection reason, and settle into State A on approval.
     */
    public function test_manual_only_tenant_full_customer_proof_reject_reupload_and_approve_flow(): void
    {
        /** Arrange Toko Maju (manual_only), fake public disk, bank transfer + static QRIS methods, and an unpaid order. */
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('sku', 'KOPI-ARB-250')->firstOrFail();
        $stockBefore = InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->value('quantity');

        $bankAccount1102 = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('code', '1102')
            ->firstOrFail();

        $bankMethod = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'type' => ManualPaymentMethodType::BankTransfer,
            'label' => 'Mandiri Publik Toko Maju',
            'bank_name' => 'Bank Mandiri',
            'account_number' => '1370001122334',
            'account_holder' => 'Toko Maju Owner',
            'accounting_account_id' => $bankAccount1102->getKey(),
            'is_active' => true,
            'is_primary' => true,
        ]);

        Storage::disk('public')->put('tenant-qris/toko-maju-static.png', 'fake-qris-png');

        $qrisMethod = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'type' => ManualPaymentMethodType::QrisStatic,
            'label' => 'QRIS Toko Maju',
            'account_holder' => 'Toko Maju Merchant',
            'qris_nmid' => 'ID1020269988776',
            'qris_image_path' => 'tenant-qris/toko-maju-static.png',
            'instructions' => 'Scan QRIS lalu unggah tangkapan layar.',
            'accounting_account_id' => $bankAccount1102->getKey(),
            'is_active' => true,
            'is_primary' => false,
        ]);

        $order = app(OrderCreationService::class)->createOrder(
            company: $tokoMaju,
            branch: $branch,
            channel: OrderChannel::Web,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '2']],
            initialStatus: OrderStatus::Pending,
        );

        $payUrl = PublicOrderPaymentPage::getUrl([
            'companySlug' => $tokoMaju->slug,
            'orderNumber' => $order->order_number,
        ], panel: 'pay');

        /** Act 1: Customer visits GET /pay/{slug}/{orderNumber} — sees bank & QRIS, no Midtrans online option. */
        $this->get($payUrl)
            ->assertOk()
            ->assertSee($order->order_number)
            ->assertSee('1370001122334')
            ->assertSee('ID1020269988776')
            ->assertDontSee('Bayar Otomatis (Midtrans)');

        /** Act 2: Customer uploads first proof image via Livewire public portal -> enters State C lock. */
        Livewire::test(PublicOrderPaymentPage::class, [
            'companySlug' => $tokoMaju->slug,
            'orderNumber' => $order->order_number,
        ])
            ->set('manualPaymentMethodId', $bankMethod->getKey())
            ->set('manualAmount', '150000')
            ->set('senderName', 'Pelanggan Pertama')
            ->set('senderNote', 'Transfer percobaan 1')
            ->set('proofImage', UploadedFile::fake()->image('bukti-1.jpg', 600, 800))
            ->call('submitManualProof')
            ->assertHasNoErrors()
            ->assertSet('paymentViewState', 'waiting_verification')
            ->assertSee('Bukti Pembayaran Diterima — Menunggu Verifikasi Penjual')
            ->assertDontSee('Kirim Bukti Pembayaran');

        $firstPayment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $order->getKey())
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(PaymentTransactionStatus::WaitingVerification, $firstPayment->status);
        $this->assertNotNull($firstPayment->proof_image_path);
        Storage::disk('public')->assertExists((string) $firstPayment->proof_image_path);

        /** Act 3: Tenant owner rejects first proof with a reason. */
        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(ListPaymentVerifications::class)
            ->callAction(TestAction::make('rejectPayment')->table($firstPayment), data: [
                'rejection_reason' => 'Foto buram, mohon foto ulang resi transfer.',
            ])
            ->assertHasNoActionErrors();

        $this->flushSession();

        /** Act 4: Customer sees rejection reason on public /pay page and re-uploads via static QRIS. */
        $this->get($payUrl)
            ->assertOk()
            ->assertSee('Foto buram, mohon foto ulang resi transfer.');

        Livewire::test(PublicOrderPaymentPage::class, [
            'companySlug' => $tokoMaju->slug,
            'orderNumber' => $order->order_number,
        ])
            ->set('manualPaymentMethodId', $qrisMethod->getKey())
            ->set('manualAmount', '150000')
            ->set('senderName', 'Pelanggan Revisi')
            ->set('proofImage', UploadedFile::fake()->image('bukti-2.png', 600, 800))
            ->call('submitManualProof')
            ->assertHasNoErrors()
            ->assertSee('Bukti Pembayaran Diterima — Menunggu Verifikasi Penjual');

        $secondPayment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $order->getKey())
            ->latest('id')
            ->firstOrFail();

        /** Act 5: Tenant owner approves second proof and asserts settlement, stock, journal, and State A Lunas view. */
        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(ListPaymentVerifications::class)
            ->callAction(TestAction::make('approvePayment')->table($secondPayment))
            ->assertHasNoActionErrors();

        $order->refresh();
        $secondPayment->refresh();

        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame(PaymentTransactionStatus::Paid, $secondPayment->status);

        $stockAfter = InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->value('quantity');
        $this->assertSame(0, bccomp(bcsub((string) $stockBefore, '2.00', 2), (string) $stockAfter, 2));

        $revenueJournal = Journal::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('reference_type', Order::class)
            ->where('reference_id', $order->getKey())
            ->first();
        $this->assertNotNull($revenueJournal);

        $this->flushSession();

        $this->get($payUrl)
            ->assertOk()
            ->assertSee('Pembayaran Lunas')
            ->assertDontSee('Kirim Bukti Pembayaran')
            ->assertDontSee('Lanjutkan Pembayaran');
    }

    /**
     * Ensure own_midtrans tenant renders BYOG + manual tabs, locks into State B after Snap launch, and never leaks server_key.
     */
    public function test_own_midtrans_tenant_state_lock_hides_method_selector_and_persists_across_reload(): void
    {
        $this->seed(DatabaseSeeder::class);

        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();
        $gymSettings = CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();

        $order = app(OrderCreationService::class)->createOrder(
            company: $gymSehat,
            branch: $branch,
            channel: OrderChannel::Membership,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1']],
            initialStatus: OrderStatus::Pending,
        );

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'gym-byog-snap-token',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/gym-byog-snap-token',
            ], 201),
        ]);

        $payUrl = PublicOrderPaymentPage::getUrl([
            'companySlug' => $gymSehat->slug,
            'orderNumber' => $order->order_number,
        ], panel: 'pay');

        /** Act 1: Assert initial State D renders both BYOG Midtrans & Manual tabs without exposing server_key. */
        $initialResponse = $this->get($payUrl)
            ->assertOk()
            ->assertSee('Bayar Otomatis (Midtrans)')
            ->assertSee('Transfer Bank &amp; QRIS Manual', escape: false)
            ->assertSee('Pilih Metode Pembayaran')
            ->assertSee('Lanjutkan Pembayaran');

        if (filled($gymSettings->midtrans_server_key)) {
            $initialResponse->assertDontSee((string) $gymSettings->midtrans_server_key);
        }

        /** Act 2: Customer selects BCA VA and clicks Lanjutkan Pembayaran -> locks into State B. */
        $component = Livewire::test(PublicOrderPaymentPage::class, [
            'companySlug' => $gymSehat->slug,
            'orderNumber' => $order->order_number,
        ])
            ->call('selectSnapChannel', 'bca_va')
            ->call('payViaSelectedSnapChannel')
            ->assertDispatched('open-midtrans-snap', snapToken: 'gym-byog-snap-token')
            ->assertSet('paymentViewState', 'pending_midtrans')
            ->assertSet('onlineInstruction.snap_token', 'gym-byog-snap-token')
            ->assertSet('onlineInstruction.snap_client_key', (string) $gymSettings->midtrans_client_key)
            ->assertSee('Status Pembayaran Midtrans Snap')
            ->assertSee('Buka Ulang Modal Snap')
            ->assertSee('Buka Link Pembayaran')
            ->assertSee('Cek Status')
            ->assertSee('Batalkan Pembayaran')
            ->assertSee('https://app.sandbox.midtrans.com/snap/v2/vtweb/gym-byog-snap-token')
            ->assertDontSee('Pilih Metode Pembayaran')
            ->assertDontSee('Lanjutkan Pembayaran')
            ->assertDontSee('Bayar Otomatis (Midtrans)')
            ->assertDontSee('Transfer Bank &amp; QRIS Manual', escape: false);

        if (filled($gymSettings->midtrans_server_key)) {
            $component->assertDontSee((string) $gymSettings->midtrans_server_key);
        }

        $expectedAuthHeader = 'Basic '.base64_encode(((string) $gymSettings->midtrans_server_key).':');

        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $request['enabled_payments'] === ['bca_va']
            && $request->hasHeader('Authorization', $expectedAuthHeader));

        /** Act 3: Reloading GET /pay/... keeps State B locked so customer cannot spawn -P2. */
        $this->get($payUrl)
            ->assertOk()
            ->assertSee('Status Pembayaran Midtrans Snap')
            ->assertSee('Batalkan Pembayaran')
            ->assertDontSee('Pilih Metode Pembayaran')
            ->assertDontSee('Lanjutkan Pembayaran');
    }

    /**
     * Ensure customer Batalkan Pembayaran cancels only trx_payments with tenant BYOG key, preserves unpaid order, and allows switching methods.
     */
    public function test_customer_cancel_pending_payment_uses_tenant_key_preserves_order_and_reopens_method_selection(): void
    {
        $this->seed(DatabaseSeeder::class);

        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();
        $gymSettings = CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();

        $order = app(OrderCreationService::class)->createOrder(
            company: $gymSehat,
            branch: $branch,
            channel: OrderChannel::Web,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1']],
            initialStatus: OrderStatus::Pending,
        );

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::sequence()
                ->push([
                    'token' => 'snap-bca-cancel-01',
                    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-bca-cancel-01',
                ], 201)
                ->push([
                    'token' => 'snap-qris-new-02',
                    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-qris-new-02',
                ], 201),
            "https://api.sandbox.midtrans.com/v2/{$order->order_number}/cancel" => Http::response([
                'status_code' => '200',
                'status_message' => 'Success, transaction is canceled',
            ], 200),
        ]);

        /** Step 1: Start payment with BCA VA -> locked in State B. */
        $component = Livewire::test(PublicOrderPaymentPage::class, [
            'companySlug' => $gymSehat->slug,
            'orderNumber' => $order->order_number,
        ])
            ->call('selectSnapChannel', 'bca_va')
            ->call('payViaSelectedSnapChannel')
            ->assertSet('paymentViewState', 'pending_midtrans');

        $firstPayment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $order->getKey())
            ->latest('id')
            ->firstOrFail();

        /** Step 2: Click Batalkan Pembayaran -> Midtrans cancelled via tenant BYOG key, order remains unpaid, State D reopens. */
        $component
            ->call('cancelActivePendingPayment')
            ->assertNotified('Pembayaran dibatalkan. Silakan pilih metode pembayaran lain.')
            ->assertSet('paymentViewState', 'select_method')
            ->assertSee('Pilih Metode Pembayaran')
            ->assertSee('Lanjutkan Pembayaran')
            ->assertDontSee('Status Pembayaran Midtrans Snap');

        $expectedTenantAuth = 'Basic '.base64_encode(((string) $gymSettings->midtrans_server_key).':');
        $unexpectedPlatformAuth = 'Basic '.base64_encode(self::PLATFORM_SERVER_KEY.':');

        Http::assertSent(static fn (Request $request): bool => $request->url() === "https://api.sandbox.midtrans.com/v2/{$order->order_number}/cancel"
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', $expectedTenantAuth));
        Http::assertNotSent(static fn (Request $request): bool => $request->hasHeader('Authorization', $unexpectedPlatformAuth));

        $firstPayment->refresh();
        $order->refresh();

        $this->assertSame(PaymentTransactionStatus::Failed, $firstPayment->status);
        $this->assertSame(OrderStatus::Pending, $order->order_status);
        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);

        /** Step 3: Customer switches to QRIS and generates a clean -P2 payment. */
        $component
            ->call('selectSnapChannel', 'qris')
            ->call('payViaSelectedSnapChannel')
            ->assertSet('paymentViewState', 'pending_midtrans')
            ->assertSet('onlineInstruction.payment_channel', 'qris')
            ->assertSet('onlineInstruction.snap_token', 'snap-qris-new-02');

        $secondPayment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $order->getKey())
            ->latest('id')
            ->firstOrFail();

        $this->assertSame("{$order->order_number}-P2", $secondPayment->gateway_reference);
        $this->assertSame(PaymentTransactionStatus::Pending, $secondPayment->status);
    }

    /**
     * Ensure PublicStorefrontPage and PublicQrOrderPage confirmation banners link to GET /pay/{companySlug}/{orderNumber}.
     */
    public function test_public_storefront_and_qr_order_expose_direct_payment_link(): void
    {
        /** Arrange published storefront for Nusantara Group and active QR table for Kopi Nusantara. */
        $this->seed(DatabaseSeeder::class);

        $nusantara = Company::query()->where('slug', 'nusantara-group')->firstOrFail();
        $webSite = WebSite::query()->withoutGlobalScope('company')->where('company_id', $nusantara->getKey())->firstOrFail();
        $webSite->update(['is_published' => true]);

        $nusantaraVariant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $nusantara->getKey())
            ->where('sku', 'ENT-GOODS-TMB')
            ->firstOrFail();

        $storefront = Livewire::test(PublicStorefrontPage::class, ['company' => $nusantara])
            ->call('addToCart', $nusantaraVariant->getKey())
            ->set('customerName', 'Sari Storefront')
            ->set('customerPhone', '081234567890')
            ->call('submitOrder');

        $webOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $nusantara->getKey())
            ->where('channel', OrderChannel::Web->value)
            ->latest('id')
            ->firstOrFail();

        $storefront->assertSee(PublicOrderPaymentPage::getUrl([
            'companySlug' => $nusantara->slug,
            'orderNumber' => $webOrder->order_number,
        ], panel: 'pay'));

        /** Check PublicQrOrderPage exposes pay_url for submitted table order. */
        $kopiNusantara = Company::query()->where('slug', 'kopi-nusantara')->firstOrFail();
        $table = PosTable::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kopiNusantara->getKey())
            ->firstOrFail();
        $menuVariant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kopiNusantara->getKey())
            ->where('is_active', true)
            ->firstOrFail();

        $qrPage = Livewire::test(PublicQrOrderPage::class, ['qrToken' => $table->qr_token])
            ->call('incrementItem', $menuVariant->getKey())
            ->set('customerName', 'Tamu Meja')
            ->call('submitTableOrder');

        $qrOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kopiNusantara->getKey())
            ->where('channel', OrderChannel::QrOrder->value)
            ->latest('id')
            ->firstOrFail();

        $qrPage->assertSee(PublicOrderPaymentPage::getUrl([
            'companySlug' => $kopiNusantara->slug,
            'orderNumber' => $qrOrder->order_number,
        ], panel: 'pay'));
    }

    /**
     * Ensure PublicOrderPaymentPage Direct-to-Channel Snap sends enabled_payments and dispatches modal trigger cleanly.
     */
    public function test_public_order_payment_page_direct_to_channel_snap_sends_enabled_payments_and_dispatches_event(): void
    {
        $this->seed(DatabaseSeeder::class);

        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();
        $gymSettings = CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();

        $order = app(OrderCreationService::class)->createOrder(
            company: $gymSehat,
            branch: $branch,
            channel: OrderChannel::Membership,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1']],
            initialStatus: OrderStatus::Pending,
        );

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'public-direct-mandiri-token',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/public-direct-mandiri-token',
            ], 201),
        ]);

        /** Act: Select Mandiri VA channel and click Lanjutkan Pembayaran on public payment page. */
        Livewire::test(PublicOrderPaymentPage::class, [
            'companySlug' => $gymSehat->slug,
            'orderNumber' => $order->order_number,
        ])
            ->assertSee('Lanjutkan Pembayaran')
            ->call('selectSnapChannel', 'mandiri_va')
            ->call('payViaSelectedSnapChannel')
            ->assertDispatched('open-midtrans-snap', snapToken: 'public-direct-mandiri-token')
            ->assertSet('onlineInstruction.payment_channel', 'mandiri_va')
            ->assertDontSee((string) $gymSettings->midtrans_server_key);

        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $request['enabled_payments'] === ['echannel']
            && ($request['echannel']['bill_info1'] ?? null) === 'Payment:'
            && ($request['echannel']['bill_info2'] ?? null) === $order->order_number);

        $payment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $order->getKey())
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('mandiri_va', $payment->payment_channel);
    }

    /**
     * Ensure Cek Status (refreshOrderState) actively syncs Midtrans settlement into State A (Pembayaran Lunas) and dispatches OrderPaid.
     */
    public function test_public_order_payment_page_refresh_order_state_syncs_midtrans_settlement_and_dispatches_order_paid(): void
    {
        $this->seed(DatabaseSeeder::class);
        Event::fake([OrderPaid::class]);

        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();

        $order = app(OrderCreationService::class)->createOrder(
            company: $gymSehat,
            branch: $branch,
            channel: OrderChannel::Web,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1']],
            initialStatus: OrderStatus::Pending,
        );

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'public-sync-token-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/public-sync-token-01',
            ], 201),
            "https://api.sandbox.midtrans.com/v2/{$order->order_number}/status" => Http::response([
                'status_code' => '200',
                'transaction_id' => 'MID-WEB-SYNC-01',
                'order_id' => $order->order_number,
                'gross_amount' => number_format((float) $order->grand_total, 2, '.', ''),
                'payment_type' => 'qris',
                'transaction_status' => 'settlement',
            ], 200),
        ]);

        Livewire::test(PublicOrderPaymentPage::class, [
            'companySlug' => $gymSehat->slug,
            'orderNumber' => $order->order_number,
        ])
            ->call('selectSnapChannel', 'qris')
            ->call('payViaSelectedSnapChannel')
            ->call('refreshOrderState')
            ->assertSet('orderSummary.is_paid', true)
            ->assertSet('paymentViewState', 'paid')
            ->assertSee('Pembayaran Lunas')
            ->assertDontSee('Pilih Metode Pembayaran')
            ->assertDontSee('Batalkan Pembayaran');

        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }
}
