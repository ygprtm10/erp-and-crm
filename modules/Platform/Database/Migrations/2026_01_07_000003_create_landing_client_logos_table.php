<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations to create the landing_client_logos table.
     */
    public function up(): void
    {
        if (Schema::hasTable('landing_client_logos')) {
            return;
        }

        Schema::create('landing_client_logos', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('industry', 80)->nullable();
            $table->string('logo_path', 255)->nullable();
            $table->string('website_url', 255)->nullable();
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
        Schema::dropIfExists('landing_client_logos');
    }
};

