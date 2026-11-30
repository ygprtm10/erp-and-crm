<?php

declare(strict_types=1);

namespace Modules\Platform\Listeners;

use Illuminate\Support\Facades\DB;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Events\CompanyRegistered;
use Modules\Platform\Models\CompanySetting;

/**
 * Provisions default manual-only company settings upon company registration (Zero Fund Holding).
 */
class InitializeTenantPlatformDefaults
{
    /**
     * Create the initial per-column company_settings row defaulting to manual_only mode.
     */
    public function handle(CompanyRegistered $event): void
    {
        $companyId = $event->company->getKey();

        DB::transaction(function () use ($companyId): void {
            /** Provision default per-column settings defaulting to manual_only direct tenant collection. */
            CompanySetting::query()
                ->withoutGlobalScope('company')
                ->firstOrCreate(
                    ['company_id' => $companyId],
                    [
                        'currency' => 'IDR',
                        'tax_rate' => '0.00',
                        'timezone' => 'Asia/Jakarta',
                        'payment_gateway_mode' => PaymentGatewayMode::ManualOnly,
                        'midtrans_is_production' => false,
                        'invoice_prefix' => 'INV-',
                        'enable_pph21' => false,
                        'enable_bpjs_kesehatan' => false,
                        'enable_bpjs_ketenagakerjaan' => false,
                        'bpjs_jkk_rate' => '0.0024',
                    ],
                );
        });
    }
}
