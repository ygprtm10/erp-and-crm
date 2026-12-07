<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations to create the singleton landing_site_settings table.
     */
    public function up(): void
    {
        if (Schema::hasTable('landing_site_settings')) {
            return;
        }

        Schema::create('landing_site_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('brand_name', 80)->default('NusaERP');
            $table->string('brand_tagline_id', 160)->default('Software Akuntansi, Penagihan, Stok & Kasir POS');
            $table->string('brand_tagline_en', 160)->default('Accounting, Invoicing, Inventory & POS Software');

            /** Social proof counter configuration (Kledo-style banner). */
            $table->boolean('social_proof_enabled')->default(true);
            $table->string('social_proof_count_mode', 20)->default('manual');
            $table->unsignedInteger('social_proof_base_count')->default(1500);
            $table->string('social_proof_prefix_id', 80)->default('Digunakan');
            $table->string('social_proof_suffix_id', 140)->default('Perusahaan & UMKM di Indonesia');
            $table->string('social_proof_prefix_en', 80)->default('Trusted by');
            $table->string('social_proof_suffix_en', 140)->default('Businesses & SMEs Across Indonesia');

            /** Dynamic bilingual hero copy and three key highlight metrics. */
            $table->string('hero_badge_id', 120)->default('Gratis 14 Hari • Tanpa Kartu Kredit');
            $table->string('hero_badge_en', 120)->default('14-Day Free Trial • No Credit Card');
            $table->string('hero_title_id', 200)->default('Software Akuntansi & Operasional Bisnis Terlengkap untuk UMKM Indonesia');
            $table->string('hero_title_en', 200)->default('All-in-One Accounting & Business Operations Platform for Modern SMEs');
            $table->text('hero_subtitle_id');
            $table->text('hero_subtitle_en');

            $table->string('metric_1_value', 40)->default('14 Hari');
            $table->string('metric_1_label_id', 120)->default('Free Trial Tanpa Kartu Kredit');
            $table->string('metric_1_label_en', 120)->default('Free Trial Without Credit Card');

            $table->string('metric_2_value', 40)->default('100%');
            $table->string('metric_2_label_id', 120)->default('Dana Langsung ke Rekening Anda (BYOG)');
            $table->string('metric_2_label_en', 120)->default('Direct-to-Merchant Settlement (BYOG)');

            $table->string('metric_3_value', 40)->default('Real-Time');
            $table->string('metric_3_label_id', 120)->default('Laporan Laba Rugi & Multi-Divisi');
            $table->string('metric_3_label_en', 120)->default('Real-Time Profit & Loss by Division');

            /** Contact details, social media links, and default bilingual SEO metadata. */
            $table->string('whatsapp_number', 32)->nullable();
            $table->string('support_email', 120)->nullable();
            $table->text('office_address')->nullable();
            $table->string('instagram_url', 255)->nullable();
            $table->string('linkedin_url', 255)->nullable();
            $table->string('youtube_url', 255)->nullable();

            $table->string('seo_meta_title_id', 160)->nullable();
            $table->string('seo_meta_title_en', 160)->nullable();
            $table->text('seo_meta_description_id')->nullable();
            $table->text('seo_meta_description_en')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('landing_site_settings');
    }
};

