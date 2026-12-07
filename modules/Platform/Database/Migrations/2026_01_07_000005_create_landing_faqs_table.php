<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations to create the landing_faqs table.
     */
    public function up(): void
    {
        if (Schema::hasTable('landing_faqs')) {
            return;
        }

        Schema::create('landing_faqs', function (Blueprint $table): void {
            $table->id();
            $table->string('placement', 20)->default('both')->index();
            $table->string('question_id', 255);
            $table->string('question_en', 255);
            $table->text('answer_id');
            $table->text('answer_en');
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
        Schema::dropIfExists('landing_faqs');
    }
};

