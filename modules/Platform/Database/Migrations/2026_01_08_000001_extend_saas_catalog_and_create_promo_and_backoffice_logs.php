<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Extends saas_bundles, saas_modules, and saas_subscriptions and creates promo code, webhook log, and admin audit log tables.
 */
return new class extends Migration
{
    /**
     * Run the migrations idempotently with strict DECIMAL(19, 4) monetary columns.
     */
    public function up(): void
    {
        /** 1. Extend saas_bundles with bilingual copy, promo pricing, popularity badge, and centralized feature highlights. */
        if (Schema::hasTable('saas_bundles')) {
            Schema::table('saas_bundles', function (Blueprint $table): void {
                if (! Schema::hasColumn('saas_bundles', 'name_en')) {
                    $table->string('name_en', 120)->nullable()->after('name');
                }

                if (! Schema::hasColumn('saas_bundles', 'description_id')) {
                    $table->text('description_id')->nullable()->after('name_en');
                }

                if (! Schema::hasColumn('saas_bundles', 'description_en')) {
                    $table->text('description_en')->nullable()->after('description_id');
                }

                if (! Schema::hasColumn('saas_bundles', 'yearly_price')) {
                    $table->decimal('yearly_price', 19, 4)->default('0.0000')->after('annual_price');
                }

                if (! Schema::hasColumn('saas_bundles', 'promo_monthly_price')) {
                    $table->decimal('promo_monthly_price', 19, 4)->nullable()->after('yearly_price');
                }

                if (! Schema::hasColumn('saas_bundles', 'promo_yearly_price')) {
                    $table->decimal('promo_yearly_price', 19, 4)->nullable()->after('promo_monthly_price');
                }

                if (! Schema::hasColumn('saas_bundles', 'promo_badge_id')) {
                    $table->string('promo_badge_id', 80)->nullable()->after('promo_yearly_price');
                }

                if (! Schema::hasColumn('saas_bundles', 'promo_badge_en')) {
                    $table->string('promo_badge_en', 80)->nullable()->after('promo_badge_id');
                }

                if (! Schema::hasColumn('saas_bundles', 'promo_starts_at')) {
                    $table->timestamp('promo_starts_at')->nullable()->after('promo_badge_en');
                }

                if (! Schema::hasColumn('saas_bundles', 'promo_ends_at')) {
                    $table->timestamp('promo_ends_at')->nullable()->after('promo_starts_at');
                }

                if (! Schema::hasColumn('saas_bundles', 'is_popular')) {
                    $table->boolean('is_popular')->default(false)->after('promo_ends_at');
                }

                if (! Schema::hasColumn('saas_bundles', 'badge_label_id')) {
                    $table->string('badge_label_id', 60)->nullable()->after('is_popular');
                }

                if (! Schema::hasColumn('saas_bundles', 'badge_label_en')) {
                    $table->string('badge_label_en', 60)->nullable()->after('badge_label_id');
                }

                if (! Schema::hasColumn('saas_bundles', 'feature_highlights')) {
                    $table->json('feature_highlights')->nullable()->after('badge_label_en');
                }

                if (! Schema::hasColumn('saas_bundles', 'sort_order')) {
                    $table->unsignedSmallInteger('sort_order')->default(0)->after('feature_highlights');
                }

                if (! Schema::hasColumn('saas_bundles', 'show_on_landing')) {
                    $table->boolean('show_on_landing')->default(true)->after('is_active');
                }
            });

            /** Backfill yearly_price from annual_price for existing bundles so both columns stay synchronized. */
            DB::table('saas_bundles')
                ->where('yearly_price', '0.0000')
                ->where('annual_price', '>', 0)
                ->update(['yearly_price' => DB::raw('annual_price')]);
        }

        /** 2. Extend saas_modules with bilingual copy, yearly/promo pricing, sorting, and visibility flags. */
        if (Schema::hasTable('saas_modules')) {
            Schema::table('saas_modules', function (Blueprint $table): void {
                if (! Schema::hasColumn('saas_modules', 'name_en')) {
                    $table->string('name_en', 120)->nullable()->after('name');
                }

                if (! Schema::hasColumn('saas_modules', 'description_id')) {
                    $table->text('description_id')->nullable()->after('name_en');
                }

                if (! Schema::hasColumn('saas_modules', 'description_en')) {
                    $table->text('description_en')->nullable()->after('description_id');
                }

                if (! Schema::hasColumn('saas_modules', 'yearly_price')) {
                    $table->decimal('yearly_price', 19, 4)->nullable()->after('monthly_price');
                }

                if (! Schema::hasColumn('saas_modules', 'promo_monthly_price')) {
                    $table->decimal('promo_monthly_price', 19, 4)->nullable()->after('yearly_price');
                }

                if (! Schema::hasColumn('saas_modules', 'promo_yearly_price')) {
                    $table->decimal('promo_yearly_price', 19, 4)->nullable()->after('promo_monthly_price');
                }

                if (! Schema::hasColumn('saas_modules', 'promo_starts_at')) {
                    $table->timestamp('promo_starts_at')->nullable()->after('promo_yearly_price');
                }

                if (! Schema::hasColumn('saas_modules', 'promo_ends_at')) {
                    $table->timestamp('promo_ends_at')->nullable()->after('promo_starts_at');
                }

                if (! Schema::hasColumn('saas_modules', 'sort_order')) {
                    $table->unsignedSmallInteger('sort_order')->default(0)->after('required_modules');
                }

                if (! Schema::hasColumn('saas_modules', 'is_active')) {
                    $table->boolean('is_active')->default(true)->after('sort_order');
                }

                if (! Schema::hasColumn('saas_modules', 'show_on_landing')) {
                    $table->boolean('show_on_landing')->default(true)->after('is_active');
                }
            });
        }

        /** 3. Create saas_promo_codes table for subscription voucher discounts. */
        if (! Schema::hasTable('saas_promo_codes')) {
            Schema::create('saas_promo_codes', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 40)->unique();
                $table->string('name', 120);
                $table->string('description_id', 255)->nullable();
                $table->string('description_en', 255)->nullable();
                $table->string('discount_type', 20)->default('percentage');
                $table->decimal('discount_value', 19, 4)->default('0.0000');
                $table->decimal('max_discount_amount', 19, 4)->nullable();
                $table->decimal('min_transaction_amount', 19, 4)->default('0.0000');
                $table->string('applicable_target', 20)->default('all');
                $table->json('applicable_bundle_ids')->nullable();
                $table->json('applicable_cycles')->nullable();
                $table->unsignedInteger('max_total_uses')->nullable();
                $table->unsignedInteger('used_count')->default(0);
                $table->unsignedSmallInteger('max_uses_per_company')->default(1);
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->boolean('show_banner_on_pricing')->default(false)->index();
                $table->timestamps();
            });
        }

        /** 4. Create saas_promo_code_redemptions table tracking per-company usage tied to SUB-* invoices. */
        if (! Schema::hasTable('saas_promo_code_redemptions')) {
            Schema::create('saas_promo_code_redemptions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('promo_code_id')->constrained('saas_promo_codes')->cascadeOnDelete();
                $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('subscription_invoice_id')->nullable()->constrained('saas_subscriptions')->nullOnDelete();
                $table->decimal('discount_amount', 19, 4)->default('0.0000');
                $table->timestamp('redeemed_at')->useCurrent();
                $table->timestamps();

                $table->index(['promo_code_id', 'company_id']);
            });
        }

        /** 5. Extend saas_subscriptions with promo discount audit snapshot columns. */
        if (Schema::hasTable('saas_subscriptions')) {
            Schema::table('saas_subscriptions', function (Blueprint $table): void {
                if (! Schema::hasColumn('saas_subscriptions', 'promo_code_id')) {
                    $table->foreignId('promo_code_id')
                        ->nullable()
                        ->after('bundle_id')
                        ->constrained('saas_promo_codes')
                        ->nullOnDelete();
                }

                if (! Schema::hasColumn('saas_subscriptions', 'promo_code_snapshot')) {
                    $table->string('promo_code_snapshot', 40)->nullable()->after('promo_code_id');
                }

                if (! Schema::hasColumn('saas_subscriptions', 'base_amount')) {
                    $table->decimal('base_amount', 19, 4)->nullable()->after('amount');
                }

                if (! Schema::hasColumn('saas_subscriptions', 'bundle_promo_discount')) {
                    $table->decimal('bundle_promo_discount', 19, 4)->default('0.0000')->after('base_amount');
                }

                if (! Schema::hasColumn('saas_subscriptions', 'promo_code_discount')) {
                    $table->decimal('promo_code_discount', 19, 4)->default('0.0000')->after('bundle_promo_discount');
                }
            });
        }

        /** 6. Create platform_webhook_logs table for auditing incoming Platform Midtrans webhooks safely. */
        if (! Schema::hasTable('platform_webhook_logs')) {
            Schema::create('platform_webhook_logs', function (Blueprint $table): void {
                $table->id();
                $table->string('gateway', 32)->default('midtrans');
                $table->string('order_id', 100)->nullable()->index();
                $table->string('transaction_status', 40)->nullable();
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->boolean('signature_valid')->default(false);
                $table->string('processed_status', 32)->default('received')->index();
                $table->text('error_message')->nullable();
                $table->json('payload')->nullable();
                $table->timestamp('received_at')->useCurrent()->index();
                $table->timestamps();
            });
        }

        /** 7. Create platform_audit_logs table for tracking Super Admin actions across /backoffice. */
        if (! Schema::hasTable('platform_audit_logs')) {
            Schema::create('platform_audit_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('admin_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 80)->index();
                $table->string('subject_type', 120)->nullable();
                $table->unsignedBigInteger('subject_id')->nullable();
                $table->string('summary', 255);
                $table->json('metadata')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamp('created_at')->useCurrent()->index();
            });
        }
    }

    /**
     * Reverse the migrations cleanly.
     */
    public function down(): void
    {
        Schema::dropIfExists('platform_audit_logs');
        Schema::dropIfExists('platform_webhook_logs');

        if (Schema::hasTable('saas_subscriptions')) {
            Schema::table('saas_subscriptions', function (Blueprint $table): void {
                if (Schema::hasColumn('saas_subscriptions', 'promo_code_id')) {
                    $table->dropConstrainedForeignId('promo_code_id');
                }

                $columns = array_values(array_filter([
                    'promo_code_snapshot',
                    'base_amount',
                    'bundle_promo_discount',
                    'promo_code_discount',
                ], static fn (string $column): bool => Schema::hasColumn('saas_subscriptions', $column)));

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        Schema::dropIfExists('saas_promo_code_redemptions');
        Schema::dropIfExists('saas_promo_codes');

        if (Schema::hasTable('saas_modules')) {
            Schema::table('saas_modules', function (Blueprint $table): void {
                $columns = array_values(array_filter([
                    'name_en',
                    'description_id',
                    'description_en',
                    'yearly_price',
                    'promo_monthly_price',
                    'promo_yearly_price',
                    'promo_starts_at',
                    'promo_ends_at',
                    'sort_order',
                    'is_active',
                    'show_on_landing',
                ], static fn (string $column): bool => Schema::hasColumn('saas_modules', $column)));

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('saas_bundles')) {
            Schema::table('saas_bundles', function (Blueprint $table): void {
                $columns = array_values(array_filter([
                    'name_en',
                    'description_id',
                    'description_en',
                    'yearly_price',
                    'promo_monthly_price',
                    'promo_yearly_price',
                    'promo_badge_id',
                    'promo_badge_en',
                    'promo_starts_at',
                    'promo_ends_at',
                    'is_popular',
                    'badge_label_id',
                    'badge_label_en',
                    'feature_highlights',
                    'sort_order',
                    'show_on_landing',
                ], static fn (string $column): bool => Schema::hasColumn('saas_bundles', $column)));

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
