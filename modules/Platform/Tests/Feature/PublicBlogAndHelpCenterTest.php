<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Platform\Database\Seeders\LandingCmsSeeder;
use Modules\Platform\Database\Seeders\SuperAdminSeeder;
use Modules\Platform\Enums\BlogPostStatus;
use Modules\Platform\Models\BlogCategory;
use Modules\Platform\Models\BlogPost;
use Modules\Platform\Models\HelpArticle;
use Tests\TestCase;

/**
 * Feature tests verifying Blog publication visibility rules, search/category filtering, and Help Center feedback anti-spam.
 */
class PublicBlogAndHelpCenterTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure draft and future-scheduled blog posts never appear on /blog and return 404 when accessed by slug.
     */
    public function test_draft_and_future_scheduled_blog_posts_are_hidden_and_return_404(): void
    {
        $this->seed([
            SuperAdminSeeder::class,
            LandingCmsSeeder::class,
        ]);

        $category = BlogCategory::query()->firstOrFail();

        $draftPost = BlogPost::query()->create([
            'blog_category_id' => $category->getKey(),
            'slug' => 'artikel-draft-rahasia',
            'title_id' => 'Artikel Draft Rahasia',
            'title_en' => 'Secret Draft Article',
            'excerpt_id' => 'Ringkasan draft.',
            'excerpt_en' => 'Draft summary.',
            'content_id' => '<p>Konten draft.</p>',
            'content_en' => '<p>Draft content.</p>',
            'status' => BlogPostStatus::Draft->value,
        ]);

        $futureScheduledPost = BlogPost::query()->create([
            'blog_category_id' => $category->getKey(),
            'slug' => 'artikel-terjadwal-masa-depan',
            'title_id' => 'Artikel Terjadwal Masa Depan',
            'title_en' => 'Future Scheduled Article',
            'excerpt_id' => 'Ringkasan terjadwal.',
            'excerpt_en' => 'Scheduled summary.',
            'content_id' => '<p>Konten masa depan.</p>',
            'content_en' => '<p>Future content.</p>',
            'status' => BlogPostStatus::Scheduled->value,
            'published_at' => now()->addDays(5),
        ]);

        $dueScheduledPost = BlogPost::query()->create([
            'blog_category_id' => $category->getKey(),
            'slug' => 'artikel-terjadwal-sudah-terbit',
            'title_id' => 'Artikel Terjadwal Sudah Waktunya Terbit',
            'title_en' => 'Scheduled Post Now Live',
            'excerpt_id' => 'Sudah melewati waktu terbit.',
            'excerpt_en' => 'Past publication timestamp.',
            'content_id' => '<p>Konten sudah live.</p>',
            'content_en' => '<p>Live content.</p>',
            'status' => BlogPostStatus::Scheduled->value,
            'published_at' => now()->subMinute(),
        ]);

        /** Verify listing excludes draft & future scheduled while showing due scheduled post. */
        $this->get('/blog')
            ->assertOk()
            ->assertDontSee($draftPost->title_id)
            ->assertDontSee($futureScheduledPost->title_id)
            ->assertSee($dueScheduledPost->title_id);

        /** Verify direct slug access returns 404 for draft & future scheduled, and 200 for due scheduled. */
        $this->get('/blog/'.$draftPost->slug)->assertNotFound();
        $this->get('/blog/'.$futureScheduledPost->slug)->assertNotFound();
        $this->get('/blog/'.$dueScheduledPost->slug)
            ->assertOk()
            ->assertSee($dueScheduledPost->title_id);
    }

    /**
     * Ensure category filter (?kategori=...) and search (?q=...) work accurately on /blog and /bantuan.
     */
    public function test_blog_and_help_center_search_and_category_filtering_are_accurate(): void
    {
        $this->seed([
            SuperAdminSeeder::class,
            LandingCmsSeeder::class,
        ]);

        /** Filter /blog by category slug. */
        $this->get('/blog?kategori=tips-bisnis')
            ->assertOk()
            ->assertSee('Zero Fund Holding')
            ->assertDontSee('Panduan Stock Opname Bulanan');

        /** Search /blog by keyword. */
        $this->get('/blog?q=Stock%20Opname')
            ->assertOk()
            ->assertSee('Panduan Stock Opname Bulanan')
            ->assertDontSee('Cara Memisahkan Laba Rugi Bisnis Multi-Unit');

        /** Search /bantuan by keyword specific to BYOG / QRIS payment guide. */
        $this->get('/bantuan?q=QRIS%20Statis')
            ->assertOk()
            ->assertSee('Cara Mengaktifkan Midtrans BYOG')
            ->assertDontSee('Panduan Kasir POS (/pos)');
    }

    /**
     * Ensure Help Center helpfulness feedback increments yes/no counters once and blocks duplicate session votes.
     */
    public function test_help_center_feedback_increments_counters_and_prevents_duplicate_votes_per_session(): void
    {
        $this->seed([
            SuperAdminSeeder::class,
            LandingCmsSeeder::class,
        ]);

        $article = HelpArticle::query()->with('category')->firstOrFail();
        $feedbackUrl = "/bantuan/{$article->category->slug}/{$article->slug}/feedback";

        $this->assertSame(0, $article->helpful_yes_count);
        $this->assertSame(0, $article->helpful_no_count);

        /** First vote "yes" increments helpful_yes_count to 1. */
        $this->post($feedbackUrl, ['helpful' => 'yes'])
            ->assertRedirect("/bantuan/{$article->category->slug}/{$article->slug}");

        $this->assertSame(1, $article->fresh()->helpful_yes_count);
        $this->assertSame(0, $article->fresh()->helpful_no_count);

        /** Repeated vote within the same session is ignored cleanly. */
        $this->post($feedbackUrl, ['helpful' => 'yes'])
            ->assertRedirect("/bantuan/{$article->category->slug}/{$article->slug}");

        $this->assertSame(1, $article->fresh()->helpful_yes_count);

        /** A fresh session voting "no" increments helpful_no_count to 1. */
        $this->flushSession();

        $this->postJson($feedbackUrl, ['helpful' => 'no'])
            ->assertOk()
            ->assertJson([
                'recorded' => true,
                'choice' => 'no',
                'helpful_yes_count' => 1,
                'helpful_no_count' => 1,
            ]);

        $this->assertSame(1, $article->fresh()->helpful_no_count);
    }
}

