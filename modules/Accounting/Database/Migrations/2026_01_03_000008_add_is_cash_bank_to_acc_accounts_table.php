<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds indexed is_cash_bank flag to acc_accounts and backfills standard Cash (1101) and Bank (1102) accounts.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('acc_accounts', function (Blueprint $table): void {
            $table->boolean('is_cash_bank')
                ->default(false)
                ->after('is_system');

            $table->index(['company_id', 'is_cash_bank'], 'acc_accounts_company_cash_bank_index');
        });

        /** Automatically classify standard Cash (1101) and Bank (1102) accounts and sub-accounts as Cash & Bank. */
        DB::table('acc_accounts')
            ->where('type', 'asset')
            ->where(static function ($query): void {
                $query->whereIn('code', ['1101', '1102'])
                    ->orWhere('code', 'like', '1101.%')
                    ->orWhere('code', 'like', '1102.%');
            })
            ->update(['is_cash_bank' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('acc_accounts', function (Blueprint $table): void {
            $table->dropIndex('acc_accounts_company_cash_bank_index');
            $table->dropColumn('is_cash_bank');
        });
    }
};

