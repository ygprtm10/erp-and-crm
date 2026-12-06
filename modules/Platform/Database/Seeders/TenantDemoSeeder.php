<?php

declare(strict_types=1);

namespace Modules\Platform\Database\Seeders;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Enums\BusinessType;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Events\CompanyRegistered;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\SaasModule;

/**
 * Seeds 10 isolated industry demo tenants, owner accounts, BYOG/manual settings, manual payment methods, and modules.
 */
class TenantDemoSeeder extends Seeder
{
    /**
     * Run the database seeds strictly in local and testing environments.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        /** Ensure module catalog exists if this seeder is executed standalone. */
        if (SaasModule::query()->count() === 0) {
            $this->call(SaasModuleSeeder::class);
        }

        $moduleIdsBySlug = SaasModule::query()->pluck('id', 'slug');

        $demoTenants = [
            [
                'owner' => [
                    'name' => 'Owner Toko Maju',
                    'email' => 'owner@test.com',
                    'phone' => '081200000001',
                ],
                'company' => [
                    'name' => 'Toko Maju',
                    'slug' => 'toko-maju',
                    'business_type' => BusinessType::Retail->value,
                ],
                'settings' => [
                    'payment_gateway_mode' => PaymentGatewayMode::ManualOnly,
                    'midtrans_is_production' => false,
                    'midtrans_merchant_id' => null,
                    'midtrans_server_key' => null,
                    'midtrans_client_key' => null,
                    'midtrans_enabled_core_channels' => MidtransCoreChannel::values(),
                    'enable_pph21' => false,
                    'enable_bpjs_kesehatan' => false,
                    'enable_bpjs_ketenagakerjaan' => false,
                ],
                'bank' => ['bank_name' => 'BCA', 'account_number' => '1100223301', 'qris_nmid' => 'ID1020000000001'],
                'module_slugs' => ['pos', 'inventory', 'accounting'],
            ],
            [
                'owner' => [
                    'name' => 'Owner Gym Sehat',
                    'email' => 'owner2@test.com',
                    'phone' => '081200000002',
                ],
                'company' => [
                    'name' => 'Gym Sehat',
                    'slug' => 'gym-sehat',
                    'business_type' => BusinessType::Gym->value,
                ],
                'settings' => [
                    'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans,
                    'midtrans_is_production' => false,
                    'midtrans_merchant_id' => 'DEMO-GYM-M01',
                    'midtrans_server_key' => 'SB-Mid-server-demo-gym-sehat',
                    'midtrans_client_key' => 'SB-Mid-client-demo-gym-sehat',
                    'midtrans_enabled_core_channels' => MidtransCoreChannel::values(),
                    'enable_pph21' => false,
                    'enable_bpjs_kesehatan' => false,
                    'enable_bpjs_ketenagakerjaan' => false,
                ],
                'bank' => ['bank_name' => 'Mandiri', 'account_number' => '1100223302', 'qris_nmid' => 'ID1020000000002'],
                'module_slugs' => ['membership', 'accounting', 'web'],
            ],
            [
                'owner' => [
                    'name' => 'Owner Kilat Laundry',
                    'email' => 'laundry@test.com',
                    'phone' => '081200000003',
                ],
                'company' => [
                    'name' => 'Kilat Laundry',
                    'slug' => 'kilat-laundry',
                    'business_type' => BusinessType::Laundry->value,
                ],
                'settings' => [
                    'payment_gateway_mode' => PaymentGatewayMode::ManualOnly,
                    'midtrans_is_production' => false,
                    'midtrans_merchant_id' => null,
                    'midtrans_server_key' => null,
                    'midtrans_client_key' => null,
                    'midtrans_enabled_core_channels' => MidtransCoreChannel::values(),
                    'enable_pph21' => false,
                    'enable_bpjs_kesehatan' => false,
                    'enable_bpjs_ketenagakerjaan' => false,
                ],
                'bank' => ['bank_name' => 'BRI', 'account_number' => '1100223303', 'qris_nmid' => 'ID1020000000003'],
                'module_slugs' => ['laundry', 'pos', 'accounting', 'web'],
            ],
            [
                'owner' => [
                    'name' => 'Owner Kost Harmoni',
                    'email' => 'kost@test.com',
                    'phone' => '081200000004',
                ],
                'company' => [
                    'name' => 'Kost Harmoni',
                    'slug' => 'kost-harmoni',
                    'business_type' => BusinessType::Kost->value,
                ],
                'settings' => [
                    'payment_gateway_mode' => PaymentGatewayMode::ManualOnly,
                    'midtrans_is_production' => false,
                    'midtrans_merchant_id' => null,
                    'midtrans_server_key' => null,
                    'midtrans_client_key' => null,
                    'midtrans_enabled_core_channels' => MidtransCoreChannel::values(),
                    'enable_pph21' => false,
                    'enable_bpjs_kesehatan' => false,
                    'enable_bpjs_ketenagakerjaan' => false,
                ],
                'bank' => ['bank_name' => 'BNI', 'account_number' => '1100223304', 'qris_nmid' => 'ID1020000000004'],
                'module_slugs' => ['membership', 'accounting', 'web'],
            ],
            [
                'owner' => [
                    'name' => 'Owner Bimbel Cerdas',
                    'email' => 'bimbel@test.com',
                    'phone' => '081200000005',
                ],
                'company' => [
                    'name' => 'Bimbel Cerdas',
                    'slug' => 'bimbel-cerdas',
                    'business_type' => BusinessType::Bimbel->value,
                ],
                'settings' => [
                    'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans,
                    'midtrans_is_production' => false,
                    'midtrans_merchant_id' => 'DEMO-BIMBEL-M01',
                    'midtrans_server_key' => 'SB-Mid-server-demo-bimbel-cerdas',
                    'midtrans_client_key' => 'SB-Mid-client-demo-bimbel-cerdas',
                    'midtrans_enabled_core_channels' => MidtransCoreChannel::values(),
                    'enable_pph21' => false,
                    'enable_bpjs_kesehatan' => false,
                    'enable_bpjs_ketenagakerjaan' => false,
                ],
                'bank' => ['bank_name' => 'BCA', 'account_number' => '1100223305', 'qris_nmid' => 'ID1020000000005'],
                'module_slugs' => ['membership', 'hris', 'kpi', 'accounting', 'web'],
            ],
            [
                'owner' => [
                    'name' => 'Direktur PT Sinergi Karya',
                    'email' => 'office@test.com',
                    'phone' => '081200000006',
                ],
                'company' => [
                    'name' => 'PT Sinergi Karya',
                    'slug' => 'sinergi-karya',
                    'business_type' => BusinessType::Office->value,
                ],
                'settings' => [
                    'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans,
                    'midtrans_is_production' => false,
                    'midtrans_merchant_id' => 'DEMO-SINERGI-M01',
                    'midtrans_server_key' => 'SB-Mid-server-demo-sinergi-karya',
                    'midtrans_client_key' => 'SB-Mid-client-demo-sinergi-karya',
                    'midtrans_enabled_core_channels' => MidtransCoreChannel::values(),
                    'enable_pph21' => true,
                    'enable_bpjs_kesehatan' => true,
                    'enable_bpjs_ketenagakerjaan' => true,
                ],
                'bank' => ['bank_name' => 'Mandiri', 'account_number' => '1100223306', 'qris_nmid' => 'ID1020000000006'],
                'module_slugs' => ['hris', 'iot', 'kpi', 'accounting'],
            ],
            [
                'owner' => [
                    'name' => 'Owner Prima Service',
                    'email' => 'jasa@test.com',
                    'phone' => '081200000007',
                ],
                'company' => [
                    'name' => 'Prima Service',
                    'slug' => 'prima-service',
                    'business_type' => BusinessType::Service->value,
                ],
                'settings' => [
                    'payment_gateway_mode' => PaymentGatewayMode::ManualOnly,
                    'midtrans_is_production' => false,
                    'midtrans_merchant_id' => null,
                    'midtrans_server_key' => null,
                    'midtrans_client_key' => null,
                    'midtrans_enabled_core_channels' => MidtransCoreChannel::values(),
                    'enable_pph21' => false,
                    'enable_bpjs_kesehatan' => false,
                    'enable_bpjs_ketenagakerjaan' => false,
                ],
                'bank' => ['bank_name' => 'BCA', 'account_number' => '1100223307', 'qris_nmid' => 'ID1020000000007'],
                'module_slugs' => ['inventory', 'accounting', 'web', 'hris', 'kpi'],
            ],
            [
                'owner' => [
                    'name' => 'Owner Kopi Nusantara',
                    'email' => 'cafe@test.com',
                    'phone' => '081200000008',
                ],
                'company' => [
                    'name' => 'Kopi Nusantara',
                    'slug' => 'kopi-nusantara',
                    'business_type' => BusinessType::Fnb->value,
                ],
                'settings' => [
                    'payment_gateway_mode' => PaymentGatewayMode::ManualOnly,
                    'midtrans_is_production' => false,
                    'midtrans_merchant_id' => null,
                    'midtrans_server_key' => null,
                    'midtrans_client_key' => null,
                    'midtrans_enabled_core_channels' => MidtransCoreChannel::values(),
                    'enable_pph21' => false,
                    'enable_bpjs_kesehatan' => false,
                    'enable_bpjs_ketenagakerjaan' => false,
                ],
                'bank' => ['bank_name' => 'BRI', 'account_number' => '1100223308', 'qris_nmid' => 'ID1020000000008'],
                'module_slugs' => ['pos', 'qr_order', 'inventory', 'accounting', 'web', 'hris'],
            ],
            [
                'owner' => [
                    'name' => 'Owner Gaya Studio',
                    'email' => 'salon@test.com',
                    'phone' => '081200000009',
                ],
                'company' => [
                    'name' => 'Gaya Studio',
                    'slug' => 'gaya-studio',
                    'business_type' => BusinessType::Retail->value,
                ],
                'settings' => [
                    'payment_gateway_mode' => PaymentGatewayMode::ManualOnly,
                    'midtrans_is_production' => false,
                    'midtrans_merchant_id' => null,
                    'midtrans_server_key' => null,
                    'midtrans_client_key' => null,
                    'midtrans_enabled_core_channels' => MidtransCoreChannel::values(),
                    'enable_pph21' => false,
                    'enable_bpjs_kesehatan' => false,
                    'enable_bpjs_ketenagakerjaan' => false,
                ],
                'bank' => ['bank_name' => 'BNI', 'account_number' => '1100223309', 'qris_nmid' => 'ID1020000000009'],
                'module_slugs' => ['pos', 'inventory', 'membership', 'hris', 'kpi', 'accounting', 'web'],
            ],
            [
                'owner' => [
                    'name' => 'Direktur Nusantara Group',
                    'email' => 'enterprise@test.com',
                    'phone' => '081200000010',
                ],
                'company' => [
                    'name' => 'Nusantara Group',
                    'slug' => 'nusantara-group',
                    'business_type' => BusinessType::Hybrid->value,
                ],
                'settings' => [
                    'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans,
                    'midtrans_is_production' => false,
                    'midtrans_merchant_id' => 'DEMO-NUSANTARA-M01',
                    'midtrans_server_key' => 'SB-Mid-server-demo-nusantara-group',
                    'midtrans_client_key' => 'SB-Mid-client-demo-nusantara-group',
                    'midtrans_enabled_core_channels' => MidtransCoreChannel::values(),
                    'enable_pph21' => false,
                    'enable_bpjs_kesehatan' => false,
                    'enable_bpjs_ketenagakerjaan' => false,
                ],
                'bank' => ['bank_name' => 'BCA', 'account_number' => '1100223310', 'qris_nmid' => 'ID1020000000010'],
                'module_slugs' => [
                    'accounting',
                    'inventory',
                    'pos',
                    'qr_order',
                    'hris',
                    'kpi',
                    'iot',
                    'membership',
                    'laundry',
                    'web',
                ],
            ],
        ];

        $activateModules = app(ActivateCompanyModulesAction::class);

        foreach ($demoTenants as $tenantData) {
            $this->seedTenant($tenantData, $moduleIdsBySlug->all(), $activateModules);
        }
    }

    /**
     * Idempotently create or update one demo tenant owner, company, settings, manual payment methods, and modules.
     *
     * @param  array{
     *     owner: array{name: string, email: string, phone: string},
     *     company: array{name: string, slug: string, business_type: string},
     *     settings: array<string, mixed>,
     *     bank: array{bank_name: string, account_number: string, qris_nmid: string},
     *     module_slugs: array<int, string>
     * }  $tenantData
     * @param  array<string, int>  $moduleIdsBySlug
     */
    private function seedTenant(
        array $tenantData,
        array $moduleIdsBySlug,
        ActivateCompanyModulesAction $activateModules,
    ): void {
        /** Create or update the tenant owner without granting Super Admin privileges. */
        $user = User::query()->firstOrNew(['email' => $tenantData['owner']['email']]);
        $user->name = $tenantData['owner']['name'];
        $user->phone = $tenantData['owner']['phone'];
        $user->email_verified_at ??= now();
        $user->password = Hash::make('password');
        $user->is_super_admin = false;
        $user->save();

        /** Create or update the tenant Company record. */
        $company = Company::query()->updateOrCreate(
            ['slug' => $tenantData['company']['slug']],
            [
                'name' => $tenantData['company']['name'],
                'business_type' => $tenantData['company']['business_type'],
                'is_active' => true,
            ],
        );

        /** Attach the owner strictly to their designated company via company_user idempotently. */
        $company->users()->syncWithoutDetaching([
            $user->getKey() => ['is_owner' => true],
        ]);

        /** Provision default branch and initial settings via Platform registration event. */
        CompanyRegistered::dispatch($company);

        /** Enforce the target BYOG/manual payment gateway and HRIS statutory default configuration idempotently. */
        CompanySetting::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $company->getKey()],
                $tenantData['settings'],
            );

        /** Seed at least 1 active bank transfer account and 1 active static QRIS method for direct customer payments. */
        CompanyBankAccount::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                [
                    'company_id' => $company->getKey(),
                    'label' => $tenantData['bank']['bank_name'].' Operasional',
                ],
                [
                    'type' => ManualPaymentMethodType::BankTransfer,
                    'bank_name' => $tenantData['bank']['bank_name'],
                    'account_number' => $tenantData['bank']['account_number'],
                    'account_holder' => $company->name,
                    'instructions' => 'Transfer tepat sesuai nominal tagihan dan unggah bukti transfer.',
                    'is_active' => true,
                    'is_primary' => true,
                ],
            );

        CompanyBankAccount::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                [
                    'company_id' => $company->getKey(),
                    'label' => 'QRIS Kasir Utama',
                ],
                [
                    'type' => ManualPaymentMethodType::QrisStatic,
                    'bank_name' => null,
                    'account_number' => null,
                    'account_holder' => $company->name,
                    'qris_image_path' => 'tenant-qris/demo-qris-'.$company->slug.'.png',
                    'qris_nmid' => $tenantData['bank']['qris_nmid'],
                    'instructions' => 'Scan QRIS di atas menggunakan aplikasi e-wallet atau mobile banking Anda, lalu unggah bukti bayar.',
                    'is_active' => true,
                    'is_primary' => false,
                ],
            );

        $moduleIds = array_values(array_filter(array_map(
            static fn (string $slug): ?int => $moduleIdsBySlug[$slug] ?? null,
            $tenantData['module_slugs'],
        )));

        /** Remove stale module entitlements from prior seed revisions before activating the exact matrix. */
        CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->whereNotIn('module_id', $moduleIds)
            ->delete();

        $activateModules->execute(
            company: $company,
            moduleIds: $moduleIds,
            expiresAt: now()->addYear(),
            status: CompanyModuleStatus::Active,
        );
    }
}
