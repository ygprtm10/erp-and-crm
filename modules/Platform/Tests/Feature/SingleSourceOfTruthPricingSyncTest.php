<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Platform\Filament\Admin\Resources\SaasBundleResource\Pages\EditSaasBundle;
use Modules\Platform\Filament\Tenant\Pages\ActiveModulesPage;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasPromoCode;
use Modules\Platform\Services\SaasCatalogPricingService;
use Tests\TestCase;

/**
 * Verifies /backoffice is the Single Source of Truth synchronizing pricing, strikethrough promos, and feature highlights across /, /harga (ID/EN), and ActiveModulesPage.
 */
class SingleSourceOfTruthPricingSyncTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament context and mocked time after each test.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Ensure updating Pro pricing, strikethrough promo, and feature_highlights in /backoffice immediately reflects identically on /, /harga (ID & EN), and ActiveModulesPage.
     */
    public function test_backoffice_bundle_updates_reflect_immediately_across_landing_pricing_and_tenant_billing(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Jakarta'));
        $this->seed(DatabaseSeeder::class);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $proBundle = SaasBundle::query()->where('slug', 'pro')->firstOrFail();

        /** Prime catalog cache before editing via Backoffice to verify automatic cache invalidation. */
        $this->get('/')->assertOk();
        $this->get('/harga')->assertOk();

        /** Act: Super Admin updates Pro bundle price, strikethrough monthly promo, and adds a new bilingual feature highlight. */
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $updatedFeatures = array_merge($proBundle->feature_highlights ?? [], [
            [
                'label_id' => 'Konsultasi Onboarding Prioritas VIP',
                'label_en' => 'VIP Priority Onboarding Consultation',
                'included' => true,
            ],
        ]);

        Livewire::test(EditSaasBundle::class, ['record' => $proBundle->getKey()])
            ->fillForm([
                'name' => 'Pro Bisnis',
                'name_en' => 'Pro Business',
                'monthly_price' => '249000.0000',
                'yearly_price' => '2390000.0000',
                'promo_monthly_price' => '179000.0000',
                'promo_badge_id' => 'Promo Peluncuran',
                'promo_badge_en' => 'Launch Offer',
                'promo_starts_at' => '2026-12-01 00:00:00',
                'promo_ends_at' => '2026-12-10 23:59:59',
                'feature_highlights' => $updatedFeatures,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        /** Assert 1: Indonesian landing page (/) immediately renders new name, strikethrough normal price, promo price, badge, and feature. */
        $this->get('/locale/id')->assertRedirect();
        $this->get('/')
            ->assertOk()
            ->assertSee('Pro Bisnis')
            ->assertSee('Promo Peluncuran')
            ->assertSee('Rp 249.000')
            ->assertSee('Rp 179.000')
            ->assertSee('Konsultasi Onboarding Prioritas VIP');

        /** Assert 2: Indonesian pricing page (/harga) reflects identical data and promo banner HEMAT20. */
        $this->get('/harga')
            ->assertOk()
            ->assertSee('Pro Bisnis')
            ->assertSee('Promo Peluncuran')
            ->assertSee('Rp 249.000')
            ->assertSee('Rp 179.000')
            ->assertSee('Konsultasi Onboarding Prioritas VIP')
            ->assertSee('HEMAT20');

        /** Assert 3: English pricing page (/harga in EN locale) reflects localized name, badge, and feature highlight. */
        $this->get('/locale/en')->assertRedirect();
        $this->get('/harga')
            ->assertOk()
            ->assertSee('Pro Business')
            ->assertSee('Launch Offer')
            ->assertSee('Rp 249,000')
            ->assertSee('Rp 179,000')
            ->assertSee('VIP Priority Onboarding Consultation');

        /** Assert 4: Tenant ActiveModulesPage (/app/rusunawa-sejahtera/...) renders the exact same price, promo, and feature WITHOUT inline promo code cards. */
        $this->flushSession();
        $billingUrl = ActiveModulesPage::getUrl(['tenant' => $rusunawa], panel: 'app');

        $this->actingAs($rusunawaOwner)
            ->get($billingUrl)
            ->assertOk()
            ->assertSee('Pro Bisnis')
            ->assertSee('Promo Peluncuran')
            ->assertSee('Rp 249.000')
            ->assertSee('Rp 179.000')
            ->assertSee('Konsultasi Onboarding Prioritas VIP')
            ->assertDontSee('HEMAT20');

        /** Assert 5: Moving clock past promo_ends_at automatically deactivates promo and restores normal price across all surfaces. */
        Carbon::setTestNow(Carbon::parse('2026-12-11 08:00:00', 'Asia/Jakarta'));

        $resolvedAfterExpiry = app(SaasCatalogPricingService::class)->resolveBundlePricing($proBundle->refresh(), 'id');
        $this->assertFalse($resolvedAfterExpiry['has_active_monthly_promo']);
        $this->assertSame('249000.0000', $resolvedAfterExpiry['monthly_effective_price']);
        $this->assertNull($resolvedAfterExpiry['promo_badge']);

        $this->get('/locale/id')->assertRedirect();
        $this->get('/harga')
            ->assertOk()
            ->assertSee('Rp 249.000')
            ->assertDontSee('Promo Peluncuran')
            ->assertDontSee('Rp 179.000');

        $this->actingAs($rusunawaOwner)
            ->get($billingUrl)
            ->assertOk()
            ->assertSee('Rp 249.000')
            ->assertDontSee('Promo Peluncuran')
            ->assertDontSee('Rp 179.000');
    }

    /**
     * Ensure active public promos render exclusively in the Top Announcement Bar before <header> across /, /harga, and /fitur (ID & EN), never inline inside /harga <main> or ActiveModulesPage, and vanish when disabled or expired.
     */
    public function test_public_promo_renders_in_top_announcement_bar_before_header_and_hides_when_disabled_or_expired(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Jakarta'));
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $hemat20 = SaasPromoCode::query()->where('code', 'HEMAT20')->firstOrFail();

        /** 1. Verify Top Announcement Bar appears strictly before <header> across all public website pages, with zero inline promo card inside <main>. */
        $this->get('/locale/id')->assertRedirect();

        foreach (['/', '/fitur', '/solusi', '/solusi/multi-unit', '/harga', '/blog', '/bantuan', '/tentang'] as $path) {
            $response = $this->get($path)->assertOk();
            $html = (string) $response->getContent();

            $barPos = strpos($html, 'data-promo-announcement-bar="true"');
            $headerPos = strpos($html, '<header');
            $mainPos = strpos($html, '<main>');

            $this->assertNotFalse($barPos, "Announcement bar missing on {$path}.");
            $this->assertNotFalse($headerPos, "<header> missing on {$path}.");
            $this->assertLessThan($headerPos, $barPos, "Announcement bar must appear before <header> on {$path}.");
            $this->assertStringContainsString('HEMAT20', substr($html, $barPos, $headerPos - $barPos));

            if ($mainPos !== false) {
                $this->assertStringNotContainsString('HEMAT20', substr($html, $mainPos), "Inline promo code card must not appear inside <main> on {$path}.");
            }

            if ($path === '/harga') {
                $this->assertStringNotContainsString('Lihat Harga', substr($html, $barPos, $headerPos - $barPos));
            } else {
                $this->assertStringContainsString('Lihat Harga', substr($html, $barPos, $headerPos - $barPos));
            }
        }

        /** 1b. Verify enabling a second promo code renders prev/next navigation arrows in the slim single-row bar. */
        $diskon50k = SaasPromoCode::query()->where('code', 'DISKON50K')->firstOrFail();
        $diskon50k->update(['show_banner_on_pricing' => true]);

        $multiHtml = (string) $this->get('/')->assertOk()->getContent();
        $multiBarPos = strpos($multiHtml, 'data-promo-announcement-bar="true"');
        $multiHeaderPos = strpos($multiHtml, '<header');
        $this->assertNotFalse($multiBarPos);
        $this->assertNotFalse($multiHeaderPos);
        $multiBarSnippet = substr($multiHtml, $multiBarPos, $multiHeaderPos - $multiBarPos);
        $this->assertStringContainsString('HEMAT20', $multiBarSnippet);
        $this->assertStringContainsString('DISKON50K', $multiBarSnippet);
        $this->assertStringContainsString('Promo sebelumnya', $multiBarSnippet);
        $this->assertStringContainsString('Promo berikutnya', $multiBarSnippet);

        $diskon50k->update(['show_banner_on_pricing' => false]);

        /** 2. Verify English locale renders localized headline and Copy label in Top Announcement Bar. */
        $this->get('/locale/en')->assertRedirect();
        $enResponse = $this->get('/')->assertOk();
        $enHtml = (string) $enResponse->getContent();
        $enBarPos = strpos($enHtml, 'data-promo-announcement-bar="true"');
        $enHeaderPos = strpos($enHtml, '<header');
        $this->assertNotFalse($enBarPos);
        $this->assertNotFalse($enHeaderPos);
        $enBarSnippet = substr($enHtml, $enBarPos, $enHeaderPos - $enBarPos);
        $this->assertStringContainsString('HEMAT20', $enBarSnippet);
        $this->assertStringContainsString('20% off', $enBarSnippet);
        $this->assertStringContainsString('View Pricing', $enBarSnippet);

        /** 3. Verify ActiveModulesPage Plans tab does NOT render any promo code banner card. */
        $billingUrl = ActiveModulesPage::getUrl(['tenant' => $rusunawa], panel: 'app');
        $this->actingAs($rusunawaOwner)
            ->get($billingUrl)
            ->assertOk()
            ->assertDontSee('HEMAT20')
            ->assertDontSee('data-promo-announcement-bar', false);

        /** 4. Disabling show_banner_on_pricing hides the Top Announcement Bar completely (0 bytes rendered). */
        $hemat20->update(['show_banner_on_pricing' => false]);

        $this->get('/')
            ->assertOk()
            ->assertDontSee('data-promo-announcement-bar', false)
            ->assertDontSee('HEMAT20');

        /** 5. Re-enabling show_banner_on_pricing and advancing time past ends_at also hides the bar completely. */
        $hemat20->update([
            'show_banner_on_pricing' => true,
            'ends_at' => Carbon::parse('2026-12-08 00:00:00', 'Asia/Jakarta'),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-09 00:00:00', 'Asia/Jakarta'));

        $this->get('/harga')
            ->assertOk()
            ->assertDontSee('data-promo-announcement-bar', false)
            ->assertDontSee('HEMAT20');
    }
}
