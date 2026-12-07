<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations to create bilingual help_categories and help_articles tables.
     */
    public function up(): void
    {
        if (! Schema::hasTable('help_categories')) {
            Schema::create('help_categories', function (Blueprint $table): void {
                $table->id();
                $table->string('slug', 120)->unique();
                $table->string('icon', 60)->default('heroicon-o-book-open');
                $table->string('name_id', 120);
                $table->string('name_en', 120);
                $table->text('description_id')->nullable();
                $table->text('description_en')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('help_articles')) {
            Schema::create('help_articles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('help_category_id')
                    ->constrained('help_categories')
                    ->cascadeOnDelete();
                $table->string('slug', 180)->unique();
                $table->string('title_id', 220);
                $table->string('title_en', 220);
                $table->text('summary_id')->nullable();
                $table->text('summary_en')->nullable();
                $table->longText('content_id');
                $table->longText('content_en');
                $table->string('cover_image_path', 255)->nullable();
                $table->boolean('is_popular')->default(false);
                $table->boolean('is_published')->default(true);
                $table->unsignedInteger('sort_order')->default(0);
                $table->unsignedBigInteger('views_count')->default(0);
                $table->unsignedBigInteger('helpful_yes_count')->default(0);
                $table->unsignedBigInteger('helpful_no_count')->default(0);
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('help_articles');
        Schema::dropIfExists('help_categories');
    }
};

