<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations to create the landing_media_slots table for managed website image placeholders.
     */
    public function up(): void
    {
        if (Schema::hasTable('landing_media_slots')) {
            return;
        }

        Schema::create('landing_media_slots', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 80)->unique();
            $table->string('page_group', 32)->index();
            $table->string('title_id', 140);
            $table->string('title_en', 140);
            $table->text('upload_instruction_id');
            $table->text('upload_instruction_en');
            $table->string('recommended_size', 40);
            $table->string('aspect_ratio', 20);
            $table->string('image_path', 255)->nullable();
            $table->string('alt_text_id', 200)->nullable();
            $table->string('alt_text_en', 200)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('landing_media_slots');
    }
};

