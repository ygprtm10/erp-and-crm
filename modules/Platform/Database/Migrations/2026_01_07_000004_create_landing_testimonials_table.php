<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations to create the landing_testimonials table.
     */
    public function up(): void
    {
        if (Schema::hasTable('landing_testimonials')) {
            return;
        }

        Schema::create('landing_testimonials', function (Blueprint $table): void {
            $table->id();
            $table->string('author_name', 120);
            $table->string('author_role_id', 120);
            $table->string('author_role_en', 120);
            $table->string('company_name', 140);
            $table->text('quote_id');
            $table->text('quote_en');
            $table->unsignedTinyInteger('rating')->default(5);
            $table->string('avatar_path', 255)->nullable();
            $table->boolean('is_featured')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('landing_testimonials');
    }
};

