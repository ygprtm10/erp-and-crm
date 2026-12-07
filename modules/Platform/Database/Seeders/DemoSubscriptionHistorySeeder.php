<?php

declare(strict_types=1);

namespace Modules\Platform\Database\Seeders;

use App\Models\Company;
use Illuminate\Database\Seeder;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasSubscription;

/**
 * Idempotently seeds realistic historical paid SUB-... invoices across the last 3 months for /backoffice revenue dashboards.
 */
class DemoSubscriptionHistorySeeder extends Seeder
{
    /**
     * Run the database seeds strictly in local and testing environments.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $bundlesBySlug = SaasBundle::query()->get()->keyBy('slug');
        $companiesBySlug = Company::query()
            ->whereIn('slug', ['rusunawa-sejahtera', 'toko-maju', 'cv-mandiri-jasa'])
            ->get()
            ->keyBy('slug');

        $samples = [
            [
                'order_number' => 'SUB-DEMO-RSN-001',
                'company_slug' => 'rusunawa-sejahtera',
                'bundle_slug' => 'elite',
                'billing_cycle' => 'yearly',
                'duration_months' => 12,
                'base_amount' => '2790000.0000',
                'amount' => '2790000.0000',
                'channel' => MidtransCoreChannel::BcaVa->value,
                'paid_at' => now()->subMonthsNoOverflow(2)->startOfMonth()->addDays(4),
            ],
            [
                'order_number' => 'SUB-DEMO-TKM-001',
                'company_slug' => 'toko-maju',
                'bundle_slug' => 'elite',
                'billing_cycle' => 'monthly',
                'duration_months' => 1,
                'base_amount' => '279000.0000',
                'amount' => '279000.0000',
                'channel' => MidtransCoreChannel::Qris->value,
                'paid_at' => now()->subMonthNoOverflow()->startOfMonth()->addDays(6),
            ],
            [
                'order_number' => 'SUB-DEMO-JSA-001',
                'company_slug' => 'cv-mandiri-jasa',
                'bundle_slug' => 'pro',
                'billing_cycle' => 'yearly',
                'duration_months' => 12,
                'base_amount' => '1990000.0000',
                'amount' => '1990000.0000',
                'channel' => MidtransCoreChannel::BniVa->value,
                'paid_at' => now()->subMonthNoOverflow()->startOfMonth()->addDays(11),
            ],
            [
                'order_number' => 'SUB-DEMO-TKM-002',
                'company_slug' => 'toko-maju',
                'bundle_slug' => 'elite',
                'billing_cycle' => 'monthly',
                'duration_months' => 1,
                'base_amount' => '279000.0000',
                'amount' => '279000.0000',
                'channel' => MidtransCoreChannel::Gopay->value,
                'paid_at' => now()->startOfMonth()->addDays(1),
            ],
        ];

        foreach ($samples as $sample) {
            /** @var Company|null $company */
            $company = $companiesBySlug->get($sample['company_slug']);
            /** @var SaasBundle|null $bundle */
            $bundle = $bundlesBySlug->get($sample['bundle_slug']);

            if (! $company instanceof Company || ! $bundle instanceof SaasBundle) {
                continue;
            }

            $paidAt = $sample['paid_at']->isFuture() ? now()->subHour() : $sample['paid_at'];

            $invoice = SaasSubscription::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    ['order_number' => $sample['order_number']],
                    [
                        'company_id' => $company->getKey(),
                        'bundle_id' => $bundle->getKey(),
                        'module_ids' => $bundle->module_ids,
                        'amount' => $sample['amount'],
                        'base_amount' => $sample['base_amount'],
                        'bundle_promo_discount' => '0.0000',
                        'promo_code_discount' => '0.0000',
                        'duration_months' => $sample['duration_months'],
                        'billing_cycle' => $sample['billing_cycle'],
                        'status' => SubscriptionStatus::Paid,
                        'payment_mode' => MidtransPaymentMode::Snap,
                        'payment_channel' => $sample['channel'],
                        'paid_at' => $paidAt,
                    ],
                );

            /** Align created_at with historical payment date for realistic Backoffice chart reporting. */
            if ($invoice->created_at === null || ! $invoice->created_at->isSameDay($paidAt)) {
                $invoice->forceFill(['created_at' => $paidAt])->saveQuietly();
            }
        }
    }
}
