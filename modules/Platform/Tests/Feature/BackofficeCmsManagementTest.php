<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Platform\Database\Seeders\LandingCmsSeeder;
use Modules\Platform\Database\Seeders\SuperAdminSeeder;
use Modules\Platform\Database\Seeders\TenantDemoSeeder;
use Modules\Platform\Enums\BlogPostStatus;
use Modules\Platform\Filament\Admin\Pages\LandingCmsSettingsPage;
use Modules\Platform\Filament\Admin\Resources\BlogCategoryResource;
use Modules\Platform\Filament\Admin\Resources\BlogPostResource;
use Modules\Platform\Filament\Admin\Resources\BlogPostResource\Pages\CreateBlogPost;
use Modules\Platform\Filament\Admin\Resources\ClientLogoResource;
use Modules\Platform\Filament\Admin\Resources\HelpArticleResource;
use Modules\Platform\Filament\Admin\Resources\HelpArticleResource\Pages\CreateHelpArticle;
use Modules\Platform\Filament\Admin\Resources\HelpCategoryResource;
use Modules\Platform\Filament\Admin\Resources\LandingFaqResource;
use Modules\Platform\Filament\Admin\Resources\LandingMediaSlotResource;
use Modules\Platform\Filament\Admin\Resources\LandingMediaSlotResource\Pages\EditLandingMediaSlot;
use Modules\Platform\Filament\Admin\Resources\LandingMediaSlotResource\Pages\ListLandingMediaSlots;
use Modules\Platform\Filament\Admin\Resources\LandingTestimonialResource;
use Modules\Platform\Models\BlogCategory;
use Modules\Platform\Models\HelpCategory;
use Modules\Platform\Models\LandingMediaSlot;
use Tests\TestCase;

/**
 * Feature tests verifying Backoffice CMS authorization, settings persistence, media slot upload/reset, and live Blog/Help publishing.
 */
class BackofficeCmsManagementTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure Super Admin can access every CMS page and resource in /backoffice with HTTP 200 OK.
     */
    public function test_super_admin_can_access_all_backoffice_cms_pages_and_resources(): void
    {
        $this->seed([SuperAdminSeeder::class, LandingCmsSeeder::class]);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();

        $urls = [
            LandingCmsSettingsPage::getUrl(panel: 'admin'),
            LandingMediaSlotResource::getUrl('index', panel: 'admin'),
            ClientLogoResource::getUrl('index', panel: 'admin'),
            LandingTestimonialResource::getUrl('index', panel: 'admin'),
            LandingFaqResource::getUrl('index', panel: 'admin'),
            BlogCategoryResource::getUrl('index', panel: 'admin'),
            BlogPostResource::getUrl('index', panel: 'admin'),
            HelpCategoryResource::getUrl('index', panel: 'admin'),
            HelpArticleResource::getUrl('index', panel: 'admin'),
        ];

        foreach ($urls as $url) {
            $this->actingAs($superAdmin)
                ->get($url)
                ->assertOk();
        }
    }

    /**
     * Ensure changing social_proof_base_count in LandingCmsSettingsPage immediately updates the public / page.
     */
    public function test_updating_social_proof_count_in_backoffice_reflects_immediately_on_landing_page(): void
    {
        $this->seed([SuperAdminSeeder::class, LandingCmsSeeder::class]);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(LandingCmsSettingsPage::class)
            ->fillForm([
                'social_proof_enabled' => true,
                'social_proof_count_mode' => 'manual',
                'social_proof_base_count' => 2750,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Pengaturan Website & Social Proof berhasil disimpan.');

        $this->get('/')
            ->assertOk()
            ->assertSee('2.750+');
    }

    /**
     * Ensure uploading an image to hero_dashboard renders an img tag on / and Reset ke Placeholder restores the placeholder box.
     */
    public function test_uploading_and_resetting_hero_dashboard_media_slot_updates_public_landing(): void
    {
        Storage::fake('public');
        $this->seed([SuperAdminSeeder::class, LandingCmsSeeder::class]);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $heroSlot = LandingMediaSlot::query()->where('key', 'hero_dashboard')->firstOrFail();

        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        /** Upload a fake image into the hero_dashboard slot via EditLandingMediaSlot form. */
        $fakeImage = UploadedFile::fake()->image('dashboard-preview.png', 1440, 900);

        Livewire::test(EditLandingMediaSlot::class, ['record' => $heroSlot->getKey()])
            ->fillForm([
                'image_path' => $fakeImage,
                'alt_text_id' => 'Preview Dashboard Kledo Live',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $heroSlot->refresh();
        $this->assertNotNull($heroSlot->image_path);
        Storage::disk('public')->assertExists((string) $heroSlot->image_path);

        /** Assert public / now renders the uploaded <img> tag instead of placeholder box. */
        $this->get('/')
            ->assertOk()
            ->assertSee($heroSlot->resolvedImageUrl(), false)
            ->assertDontSee('data-media-slot-placeholder="hero_dashboard"', false);

        $uploadedPath = (string) $heroSlot->image_path;

        /** Invoke Reset ke Placeholder table action and verify physical file deletion & placeholder restoration. */
        Livewire::test(ListLandingMediaSlots::class)
            ->callTableAction('resetToPlaceholder', $heroSlot);

        $heroSlot->refresh();
        $this->assertNull($heroSlot->image_path);
        Storage::disk('public')->assertMissing($uploadedPath);

        $this->get('/')
            ->assertOk()
            ->assertSee('data-media-slot-placeholder="hero_dashboard"', false)
            ->assertSee($heroSlot->upload_instruction_id);
    }

    /**
     * Ensure creating a published BlogPost and HelpArticle in Backoffice immediately publishes them on /blog and /bantuan.
     */
    public function test_creating_blog_post_and_help_article_in_backoffice_publishes_to_public_site(): void
    {
        Storage::fake('public');
        $this->seed([SuperAdminSeeder::class, LandingCmsSeeder::class]);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $blogCategory = BlogCategory::query()->firstOrFail();
        $helpCategory = HelpCategory::query()->firstOrFail();

        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(CreateBlogPost::class)
            ->fillForm([
                'blog_category_id' => $blogCategory->getKey(),
                'author_id' => $superAdmin->getKey(),
                'slug' => 'tips-arus-kas-umkm-2026',
                'status' => BlogPostStatus::Published->value,
                'is_featured' => false,
                'title_id' => 'Tips Menjaga Arus Kas UMKM di 2026',
                'title_en' => 'SME Cash Flow Tips for 2026',
                'excerpt_id' => 'Ringkasan strategi arus kas.',
                'excerpt_en' => 'Cash flow strategy summary.',
                'content_id' => '<p>Jaga piutang usaha dengan pengingat otomatis dan portal /pay.</p>',
                'content_en' => '<p>Protect receivables with automated reminders and /pay links.</p>',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        Livewire::test(CreateHelpArticle::class)
            ->fillForm([
                'help_category_id' => $helpCategory->getKey(),
                'slug' => 'panduan-ekspor-ar-aging',
                'sort_order' => 10,
                'is_popular' => true,
                'is_published' => true,
                'title_id' => 'Panduan Ekspor Laporan AR Aging ke Excel',
                'title_en' => 'Exporting AR Aging Reports to Excel',
                'summary_id' => 'Cara cepat unduh umur piutang dalam format .xlsx.',
                'summary_en' => 'Quick steps to export receivables aging to .xlsx.',
                'content_id' => '<p>Klik tombol Ekspor Excel pada tab AR Aging.</p>',
                'content_en' => '<p>Click Export Excel on the AR Aging tab.</p>',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        /** Verify both newly authored CMS records immediately appear on /blog and /bantuan. */
        $this->get('/blog')
            ->assertOk()
            ->assertSee('Tips Menjaga Arus Kas UMKM di 2026');

        $this->get('/blog/tips-arus-kas-umkm-2026')
            ->assertOk()
            ->assertSee('Jaga piutang usaha dengan pengingat otomatis');

        $this->get('/bantuan/'.$helpCategory->slug.'/panduan-ekspor-ar-aging')
            ->assertOk()
            ->assertSee('Panduan Ekspor Laporan AR Aging ke Excel');
    }

    /**
     * Ensure non-admin tenant user (rusunawa@test.com) is strictly forbidden from all Backoffice CMS endpoints.
     */
    public function test_non_admin_tenant_user_is_forbidden_from_all_backoffice_cms_resources(): void
    {
        $this->seed([SuperAdminSeeder::class, TenantDemoSeeder::class, LandingCmsSeeder::class]);

        $tenantUser = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();

        $urls = [
            LandingCmsSettingsPage::getUrl(panel: 'admin'),
            LandingMediaSlotResource::getUrl('index', panel: 'admin'),
            ClientLogoResource::getUrl('index', panel: 'admin'),
            LandingTestimonialResource::getUrl('index', panel: 'admin'),
            LandingFaqResource::getUrl('index', panel: 'admin'),
            BlogCategoryResource::getUrl('index', panel: 'admin'),
            BlogPostResource::getUrl('index', panel: 'admin'),
            HelpCategoryResource::getUrl('index', panel: 'admin'),
            HelpArticleResource::getUrl('index', panel: 'admin'),
        ];

        foreach ($urls as $url) {
            $this->actingAs($tenantUser)
                ->get($url)
                ->assertForbidden();
        }
    }
}

