<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds optional activation and manual backoffice audit metadata columns to company_modules.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('company_modules', function (Blueprint $table): void {
            $table->timestamp('activated_at')->nullable()->after('status');
            $table->string('source', 32)->nullable()->after('limits');
            $table->foreignId('assigned_by')->nullable()->after('source')->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable()->after('assigned_by');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('company_modules', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('assigned_by');
            $table->dropColumn(['activated_at', 'source', 'notes']);
        });
    }
};
