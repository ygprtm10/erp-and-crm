<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Platform\Database\Seeders\LandingCmsSeeder;
use Modules\Platform\Database\Seeders\SaasBundleSeeder;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Database\Seeders\SuperAdminSeeder;
use Modules\Platform\Enums\SocialProofCountMode;
use Modules\Platform\Models\BlogPost;
use Modules\Platform\Models\HelpArticle;
use Modules\Platform\Models\LandingMediaSlot;
use Modules\Platform\Models\LandingSiteSetting;
use Tests\TestCase;

/**
 * Feature tests verifying all public Kledo-style routes, zero /backoffice exposure, social proof modes, bilingual switching, and media placeholders.
 */
class PublicLandingAndCmsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure all public marketing, blog, and help center routes return 200 OK and expose zero /backoffice links.
     */
    public function test_all_public_routes_return_ok_and_contain_zero_backoffice_links(): void
    {
        $this->seed([
            SuperAdminSeeder::class,
            SaasModuleSeeder::class,
            SaasBundleSeeder::class,
            LandingCmsSeeder::class,
        ]);

        $post = BlogPost::query()->firstOrFail();
        $article = HelpArticle::query()->with('category')->firstOrFail();

        $publicUrls = [
            '/',
            '/fitur',
            '/solusi',
            '/solusi/multi-unit',
            '/solusi/retail',
            '/solusi/jasa',
            '/solusi/kasir-pos',
            '/harga',
            '/tentang',
            '/blog',
            '/blog/'.$post->slug,
            '/bantuan',
            '/bantuan/'.$article->category->slug,
            '/bantuan/'.$article->category->slug.'/'.$article->slug,
        ];

        foreach ($publicUrls as $url) {
            $this->get($url)
                ->assertOk()
                ->assertDontSee('/backoffice', false);
        }

        /** Verify unknown solution slug gracefully returns 404. */
        $this->get('/solusi/tidak-ada')->assertNotFound();
    }

    /**
     * Ensure Kledo-style social proof counter works in manual mode, auto_plus_base mode, and hides when disabled.
     */
    public function test_social_proof_counter_supports_manual_auto_plus_base_and_disabled_modes(): void
    {
        $this->seed([
            SuperAdminSeeder::class,
            SaasModuleSeeder::class,
            SaasBundleSeeder::class,
            LandingCmsSeeder::class,
        ]);

        $settings = LandingSiteSetting::current();

        /** 1. Manual mode (1500 -> 1.500+). */
        $settings->update([
            'social_proof_enabled' => true,
            'social_proof_count_mode' => SocialProofCountMode::Manual->value,
            'social_proof_base_count' => 1500,
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Digunakan')
            ->assertSee('1.500+')
            ->assertSee('Perusahaan &amp; UMKM di Indonesia', false);

        /** 2. Auto plus base mode (1500 + current companies count, increments immediately when a new company is created). */
        $existingCompanies = Company::query()->count();
        $settings->update([
            'social_proof_count_mode' => SocialProofCountMode::AutoPlusBase->value,
            'social_proof_base_count' => 1500,
        ]);

        $expectedBefore = number_format(1500 + $existingCompanies, 0, ',', '.').'+';
        $this->get('/')
            ->assertOk()
            ->assertSee($expectedBefore);

        Company::factory()->create(['slug' => 'umkm-baru-test']);

        $expectedAfter = number_format(1500 + $existingCompanies + 1, 0, ',', '.').'+';
        $this->get('/')
            ->assertOk()
            ->assertSee($expectedAfter);

        /** 3. Disabled mode hides the social proof banner completely. */
        $settings->update([
            'social_proof_enabled' => false,
        ]);

        $this->get('/')
            ->assertOk()
            ->assertDontSee('Perusahaan &amp; UMKM di Indonesia', false);
    }

    /**
     * Ensure GET /locale/en switches hero copy, social proof, testimonials, FAQs, blog titles, and help guides to English.
     */
    public function test_locale_switcher_renders_full_english_experience_across_public_pages(): void
    {
        $this->seed([
            SuperAdminSeeder::class,
            SaasModuleSeeder::class,
            SaasBundleSeeder::class,
            LandingCmsSeeder::class,
        ]);

        $settings = LandingSiteSetting::current();
        $post = BlogPost::query()->firstOrFail();
        $article = HelpArticle::query()->with('category')->firstOrFail();

        /** Switch visitor locale to English via /locale/en. */
        $this->get('/locale/en')->assertRedirect();

        /** Verify English hero, social proof, testimonial, and FAQ render on /. */
        $this->get('/')
            ->assertOk()
            ->assertSee($settings->hero_title_en)
            ->assertSee('Trusted by')
            ->assertSee('1,500+')
            ->assertSee('Businesses &amp; SMEs Across Indonesia', false)
            ->assertSee('Start 14-Day Free Trial')
            ->assertDontSee('/backoffice', false);

        /** Verify English blog title and Help Center guide title render. */
        $this->get('/blog')
            ->assertOk()
            ->assertSee($post->title_en);

        $this->get('/bantuan/'.$article->category->slug.'/'.$article->slug)
            ->assertOk()
            ->assertSee($article->title_en);
    }

    /**
     * Ensure empty media slots render clean placeholder cards showing upload_instruction_id guidance.
     */
    public function test_empty_media_slot_renders_upload_instruction_placeholder(): void
    {
        $this->seed([
            SuperAdminSeeder::class,
            SaasModuleSeeder::class,
            SaasBundleSeeder::class,
            LandingCmsSeeder::class,
        ]);

        $heroSlot = LandingMediaSlot::query()->where('key', 'hero_dashboard')->firstOrFail();
        $this->assertNull($heroSlot->image_path);

        $this->get('/')
            ->assertOk()
            ->assertSee('data-media-slot-placeholder="hero_dashboard"', false)
            ->assertSee($heroSlot->upload_instruction_id)
            ->assertSee($heroSlot->recommended_size);
    }

    /**
     * Ensure repeated requests succeed under Laravel 12's database cache driver with serializable_classes=false.
     */
    public function test_public_pages_succeed_under_database_cache_with_serializable_classes_disabled(): void
    {
        $this->seed([
            SuperAdminSeeder::class,
            SaasModuleSeeder::class,
            SaasBundleSeeder::class,
            LandingCmsSeeder::class,
        ]);

        config([
            'cache.default' => 'database',
            'cache.serializable_classes' => false,
        ]);
        \Illuminate\Support\Facades\Cache::setDefaultDriver('database');
        \Illuminate\Support\Facades\Cache::flush();

        /** First pass populates database cache with plain-array payloads. */
        $this->get('/')->assertOk();
        $this->get('/harga')->assertOk();
        $this->get('/blog')->assertOk();

        /** Second pass reads unserialized values back from database cache without __PHP_Incomplete_Class errors. */
        $this->get('/')->assertOk()->assertSee('1.500+');
        $this->get('/harga')->assertOk()->assertSee('Starter');
        $this->get('/blog')->assertOk();
    }
}

