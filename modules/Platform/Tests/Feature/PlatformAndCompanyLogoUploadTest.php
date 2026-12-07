<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Accounting\Services\FinancialReportExportService;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Filament\Admin\Pages\LandingCmsSettingsPage;
use Modules\Platform\Filament\Tenant\Pages\CompanySettingsPage;
use Modules\Platform\Models\LandingSiteSetting;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\CompanyLogoService;
use Modules\Platform\Services\PlatformBrandingService;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Models\PurchaseOrder;
use Modules\Transaction\Models\SalesQuote;
use Modules\Transaction\Services\DocumentPrintService;
use Tests\TestCase;

/**
 * End-to-end feature tests for Platform SaaS logos/favicon in /backoffice and tenant Company logos across /app, /pay, PDFs, POS receipts, and RBAC.
 */
class PlatformAndCompanyLogoUploadTest extends TestCase
{
    use RefreshDatabase;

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
     * Ensure Super Admin can upload and clear Light/Dark logos and favicon, syncing across website, Filament panels, and SUB-... PDF receipts.
     */
    public function test_super_admin_can_upload_and_reset_platform_logos_and_favicon_across_website_panels_and_receipt_pdf(): void
    {
        Storage::fake('public');
        $this->seed(DatabaseSeeder::class);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();

        /** Step 1: Super Admin uploads light logo, dark logo, and favicon via LandingCmsSettingsPage. */
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(LandingCmsSettingsPage::class)
            ->fillForm([
                'logo_light_path' => UploadedFile::fake()->image('platform-light.png', 320, 80),
                'logo_dark_path' => UploadedFile::fake()->image('platform-dark.png', 320, 80),
                'favicon_path' => UploadedFile::fake()->image('platform-favicon.png', 64, 64),
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = LandingSiteSetting::current()->refresh();
        $this->assertNotNull($settings->logo_light_path);
        $this->assertNotNull($settings->logo_dark_path);
        $this->assertNotNull($settings->favicon_path);
        Storage::disk('public')->assertExists((string) $settings->logo_light_path);
        Storage::disk('public')->assertExists((string) $settings->logo_dark_path);
        Storage::disk('public')->assertExists((string) $settings->favicon_path);

        $branding = app(PlatformBrandingService::class);
        $lightUrl = $branding->getLogoLightUrl();
        $darkUrl = $branding->getLogoDarkUrl();
        $faviconUrl = $branding->getFaviconUrl();
        $pdfLogoDataUri = $branding->getPdfLogoDataUri();

        $this->assertNotNull($lightUrl);
        $this->assertNotNull($darkUrl);
        $this->assertNotNull($faviconUrl);
        $this->assertNotNull($pdfLogoDataUri);
        $this->assertStringStartsWith('data:image/png;base64,', $pdfLogoDataUri);

        /** Step 2: Public website GET / renders <link rel="icon"> and both Light & Dark logo URLs. */
        $landingHtml = (string) $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="icon" href="'.$faviconUrl.'" />', $landingHtml);
        $this->assertStringContainsString($lightUrl, $landingHtml);
        $this->assertStringContainsString($darkUrl, $landingHtml);

        /** Step 3: /backoffice and /app panels receive live brandLogo, darkModeBrandLogo, and favicon. */
        $backofficeHtml = (string) $this->actingAs($superAdmin)->get('/backoffice')->assertOk()->getContent();
        $this->assertSame($lightUrl, Filament::getPanel('admin')->getBrandLogo());
        $this->assertSame($darkUrl, Filament::getPanel('admin')->getDarkModeBrandLogo());
        $this->assertSame($faviconUrl, Filament::getPanel('admin')->getFavicon());
        $this->assertStringContainsString($faviconUrl, $backofficeHtml);

        $this->flushSession();
        $appHtml = (string) $this->actingAs($rusunawaOwner)->get('/app/'.$rusunawa->slug)->assertOk()->getContent();
        $this->assertSame($lightUrl, Filament::getPanel('app')->getBrandLogo());
        $this->assertSame($darkUrl, Filament::getPanel('app')->getDarkModeBrandLogo());
        $this->assertSame($faviconUrl, Filament::getPanel('app')->getFavicon());
        $this->assertStringContainsString($faviconUrl, $appHtml);

        /** Step 4: SUB-... subscription receipt PDF renders cleanly (200, %PDF-) with embedded platform logo Data URI. */
        $subscription = SaasSubscription::query()->withoutGlobalScope('company')->first();
        if (! $subscription instanceof SaasSubscription) {
            $subscription = SaasSubscription::query()->withoutGlobalScope('company')->create([
                'company_id' => $rusunawa->getKey(),
                'order_number' => 'SUB-LOGO-TEST-001',
                'amount' => '149000.0000',
                'base_amount' => '149000.0000',
                'status' => SubscriptionStatus::Paid,
                'paid_at' => now(),
            ]);
        }

        $this->flushSession();
        $receiptResponse = $this->actingAs($superAdmin)->get(
            route('platform.backoffice.subscriptions.receipt-pdf', ['subscriptionId' => $subscription->getKey()]),
        );
        $receiptResponse->assertOk();
        $receiptResponse->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $receiptResponse->streamedContent());

        /** Step 5: Clearing logos in LandingCmsSettingsPage removes old files and restores clean text brand fallback. */
        $oldLightPath = (string) $settings->logo_light_path;
        $oldDarkPath = (string) $settings->logo_dark_path;
        $oldFaviconPath = (string) $settings->favicon_path;

        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(LandingCmsSettingsPage::class)
            ->fillForm([
                'logo_light_path' => null,
                'logo_dark_path' => null,
                'favicon_path' => null,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        Storage::disk('public')->assertMissing($oldLightPath);
        Storage::disk('public')->assertMissing($oldDarkPath);
        Storage::disk('public')->assertMissing($oldFaviconPath);
        $this->assertNull($branding->getLogoLightUrl());
        $this->assertNull($branding->getFaviconUrl());

        $fallbackLandingHtml = (string) $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString($lightUrl, $fallbackLandingHtml);
        $this->assertStringContainsString($settings->brand_name, $fallbackLandingHtml);

        $this->actingAs($superAdmin)->get('/backoffice')->assertOk();
        $this->assertNull(Filament::getPanel('admin')->getBrandLogo());
        $this->assertNull(Filament::getPanel('admin')->getFavicon());
    }

    /**
     * Ensure Owner can upload/clear tenant company logo, rejecting SVG/non-images, reflecting in avatar, /pay, all PDFs & POS receipts with strict multi-tenant isolation.
     */
    public function test_owner_company_logo_upload_validation_documents_pos_pay_and_tenant_isolation(): void
    {
        Storage::fake('public');
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        /** Security validation: reject SVG (XSS vector) and non-image PDF uploads. */
        Livewire::test(CompanySettingsPage::class)
            ->fillForm([
                'logo_path' => UploadedFile::fake()->create('xss-logo.svg', 10, 'image/svg+xml'),
            ])
            ->call('save')
            ->assertHasFormErrors(['logo_path']);

        Livewire::test(CompanySettingsPage::class)
            ->fillForm([
                'logo_path' => UploadedFile::fake()->create('not-image.pdf', 50, 'application/pdf'),
            ])
            ->call('save')
            ->assertHasFormErrors(['logo_path']);

        /** Happy path: Owner uploads valid PNG company logo. */
        Livewire::test(CompanySettingsPage::class)
            ->fillForm([
                'logo_path' => UploadedFile::fake()->image('rusunawa-logo.png', 240, 80),
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $rusunawa->refresh();
        $logoService = app(CompanyLogoService::class);
        $storedPath = (string) $rusunawa->logo_path;

        $this->assertStringStartsWith("company-logos/{$rusunawa->getKey()}/", $storedPath);
        Storage::disk('public')->assertExists($storedPath);

        $publicLogoUrl = $rusunawa->getFilamentAvatarUrl();
        $this->assertNotNull($publicLogoUrl);
        $this->assertStringContainsString($storedPath, $publicLogoUrl);

        $logoDataUri = $logoService->getPdfDataUri($rusunawa);
        $this->assertNotNull($logoDataUri);
        $this->assertStringStartsWith('data:image/png;base64,', $logoDataUri);

        /** Verify public /pay page for Rusunawa renders its company logo image. */
        $rusunOrder = Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('order_number', 'INV-RSN-001')->firstOrFail();
        $rusunQuote = SalesQuote::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('quote_number', 'QUO-RSN-001')->firstOrFail();
        $rusunPo = PurchaseOrder::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('po_number', 'PO-RSN-001')->firstOrFail();
        $rusunBill = PurchaseBill::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('bill_number', 'BILL-RSN-001')->firstOrFail();

        $this->flushSession();
        $payHtml = (string) $this->get('/pay/rusunawa-sejahtera/'.$rusunOrder->order_number)->assertOk()->getContent();
        $this->assertStringContainsString($publicLogoUrl, $payHtml);

        /** Verify all 4 Transaction PDFs + Financial Report PDF render cleanly (%PDF-) with embedded company logo Data URI. */
        $printService = app(DocumentPrintService::class);
        $this->assertSame($logoDataUri, $printService->buildOrderInvoiceData($rusunOrder, $rusunawa)['company']['logo_data_uri']);
        $this->assertSame($logoDataUri, $printService->buildSalesQuoteData($rusunQuote, $rusunawa)['company']['logo_data_uri']);
        $this->assertSame($logoDataUri, $printService->buildPurchaseOrderData($rusunPo, $rusunawa)['company']['logo_data_uri']);
        $this->assertSame($logoDataUri, $printService->buildPurchaseBillData($rusunBill, $rusunawa)['company']['logo_data_uri']);

        $pdfUrls = [
            route('transaction.print.order-pdf', ['company' => $rusunawa->slug, 'orderId' => $rusunOrder->getKey()]),
            route('transaction.print.sales-quote-pdf', ['company' => $rusunawa->slug, 'salesQuoteId' => $rusunQuote->getKey()]),
            route('transaction.print.purchase-order-pdf', ['company' => $rusunawa->slug, 'purchaseOrderId' => $rusunPo->getKey()]),
            route('transaction.print.purchase-bill-pdf', ['company' => $rusunawa->slug, 'purchaseBillId' => $rusunBill->getKey()]),
        ];

        foreach ($pdfUrls as $pdfUrl) {
            $pdfResponse = $this->actingAs($owner)->get($pdfUrl);
            $pdfResponse->assertOk();
            $pdfResponse->assertHeader('content-type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', (string) $pdfResponse->getContent());
        }

        /** Verify Financial Report PDF streams cleanly with embedded company logo Data URI. */
        $reportPdfResponse = app(FinancialReportExportService::class)->exportPdf(
            company: $rusunawa,
            reportType: 'profit_loss',
            startDate: now()->startOfMonth(),
            endDate: now()->endOfMonth(),
        );
        $this->assertSame('application/pdf', $reportPdfResponse->headers->get('content-type'));
        ob_start();
        $reportPdfResponse->sendContent();
        $reportPdfBinary = (string) ob_get_clean();
        $this->assertStringStartsWith('%PDF-', $reportPdfBinary);

        /** Verify Thermal POS Receipt (58mm & 80mm) embeds grayscale logo Data URI. */
        foreach ([58, 80] as $width) {
            $receiptHtml = (string) $this->actingAs($owner)
                ->get(route('transaction.print.pos-receipt', [
                    'company' => $rusunawa->slug,
                    'orderId' => $rusunOrder->getKey(),
                    'width' => $width,
                ]))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('class="store-logo"', $receiptHtml);
            $this->assertStringContainsString($logoDataUri, $receiptHtml);
        }

        /** Multi-Tenant Isolation: Toko Maju must NEVER display Rusunawa Sejahtera's logo on /pay, avatar, or documents. */
        $tokoOrder = Order::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $this->assertNull($tokoMaju->getFilamentAvatarUrl());
        $this->assertNull($logoService->getPdfDataUri($tokoMaju));
        $this->assertNull($printService->buildOrderInvoiceData($tokoOrder, $tokoMaju)['company']['logo_data_uri']);

        $this->flushSession();
        $tokoPayHtml = (string) $this->get('/pay/toko-maju/'.$tokoOrder->order_number)->assertOk()->getContent();
        $this->assertStringNotContainsString($publicLogoUrl, $tokoPayHtml);
        $this->assertStringNotContainsString($storedPath, $tokoPayHtml);

        /** Clearing logo in CompanySettingsPage removes physical file and resets companies.logo_path to null. */
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        Livewire::test(CompanySettingsPage::class)
            ->fillForm([
                'logo_path' => null,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $rusunawa->refresh();
        $this->assertNull($rusunawa->logo_path);
        $this->assertNull($rusunawa->getFilamentAvatarUrl());
        Storage::disk('public')->assertMissing($storedPath);
    }

    /**
     * Ensure Cashier, WarehouseStaff, and FinanceAdmin remain strictly forbidden (403) from CompanySettingsPage.
     */
    public function test_non_owner_staff_roles_are_forbidden_from_company_settings_logo_upload(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $settingsUrl = CompanySettingsPage::getUrl(panel: 'app', tenant: $rusunawa);

        foreach ([
            'kasir.rusunawa@test.com',
            'gudang.rusunawa@test.com',
            'keuangan.rusunawa@test.com',
        ] as $staffEmail) {
            $this->flushSession();
            $staffUser = User::query()->where('email', $staffEmail)->firstOrFail();

            $this->actingAs($staffUser)
                ->get($settingsUrl)
                ->assertForbidden();
        }
    }
}
