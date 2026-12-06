<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds optional default_pos_tag_id foreign key to company_settings for automatic POS transaction tagging.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('company_settings', function (Blueprint $table): void {
            $table->foreignId('default_pos_tag_id')
                ->nullable()
                ->after('invoice_prefix')
                ->constrained('tags')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('company_settings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('default_pos_tag_id');
        });
    }
};

