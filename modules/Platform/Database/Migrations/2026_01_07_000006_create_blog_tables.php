<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations to create bilingual SEO blog_categories and blog_posts tables.
     */
    public function up(): void
    {
        if (! Schema::hasTable('blog_categories')) {
            Schema::create('blog_categories', function (Blueprint $table): void {
                $table->id();
                $table->string('slug', 120)->unique();
                $table->string('name_id', 120);
                $table->string('name_en', 120);
                $table->text('description_id')->nullable();
                $table->text('description_en')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('blog_posts')) {
            Schema::create('blog_posts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('blog_category_id')
                    ->constrained('blog_categories')
                    ->cascadeOnDelete();
                $table->foreignId('author_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->string('slug', 180)->unique();
                $table->string('title_id', 220);
                $table->string('title_en', 220);
                $table->text('excerpt_id');
                $table->text('excerpt_en');
                $table->longText('content_id');
                $table->longText('content_en');
                $table->string('cover_image_path', 255)->nullable();
                $table->string('status', 20)->default('draft')->index();
                $table->timestamp('published_at')->nullable()->index();
                $table->boolean('is_featured')->default(false);
                $table->unsignedSmallInteger('reading_time_minutes')->default(3);
                $table->unsignedBigInteger('views_count')->default(0);
                $table->string('meta_title_id', 160)->nullable();
                $table->string('meta_title_en', 160)->nullable();
                $table->text('meta_description_id')->nullable();
                $table->text('meta_description_en')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('blog_posts');
        Schema::dropIfExists('blog_categories');
    }
};

