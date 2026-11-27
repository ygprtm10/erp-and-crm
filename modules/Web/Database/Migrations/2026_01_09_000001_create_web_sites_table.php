<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the web_sites table storing per-tenant public company profile and storefront settings.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('web_sites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->string('site_title', 150);
            $table->string('tagline', 255)->nullable();
            $table->text('about_text')->nullable();
            $table->string('logo_path', 255)->nullable();
            $table->string('hero_image_path', 255)->nullable();
            $table->string('accent_color', 20)->default('slate');
            $table->string('whatsapp_number', 30)->nullable();
            $table->string('instagram_url', 255)->nullable();
            $table->text('address_display')->nullable();
            $table->string('opening_hours', 255)->nullable();
            $table->string('meta_description', 255)->nullable();
            $table->boolean('is_published')->default(false);
            $table->boolean('enable_online_order')->default(true);
            $table->boolean('enable_whatsapp_inquiry')->default(true);
            $table->timestamps();

            $table->index(['company_id', 'is_published'], 'web_sites_company_published_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('web_sites');
    }
};

