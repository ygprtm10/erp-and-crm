<?php

declare(strict_types=1);

namespace Modules\Platform\Database\Seeders;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\CompanyRole;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Events\CompanyRegistered;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\SaasModule;

/**
 * Seeds 3 realistic Kledo-aligned demo tenants, owner accounts, BYOG/manual settings, manual payment methods, and modules.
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
                    'name' => 'Owner Rusunawa Sejahtera',
                    'email' => 'rusunawa@test.com',
                    'phone' => '081200000001',
                ],
                'company' => [
                    'name' => 'Rusunawa Sejahtera',
                    'slug' => 'rusunawa-sejahtera',
                ],
                'settings' => [
                    'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans,
                    'midtrans_is_production' => false,
                    'midtrans_merchant_id' => 'DEMO-RUSUN-M01',
                    'midtrans_server_key' => 'SB-Mid-server-demo-rusunawa-sejahtera',
                    'midtrans_client_key' => 'SB-Mid-client-demo-rusunawa-sejahtera',
                    'midtrans_enabled_core_channels' => MidtransCoreChannel::values(),
                ],
                'bank' => ['bank_name' => 'BCA', 'account_number' => '1100223301', 'qris_nmid' => 'ID1020000000001'],
                'module_slugs' => ['accounting', 'inventory', 'pos'],
                'staff' => [
                    [
                        'name' => 'Admin Keuangan Rusunawa',
                        'email' => 'keuangan.rusunawa@test.com',
                        'phone' => '081200000101',
                        'role' => CompanyRole::FinanceAdmin,
                    ],
                    [
                        'name' => 'Staf Gudang Rusunawa',
                        'email' => 'gudang.rusunawa@test.com',
                        'phone' => '081200000102',
                        'role' => CompanyRole::WarehouseStaff,
                    ],
                    [
                        'name' => 'Kasir Warung Rusunawa',
                        'email' => 'kasir.rusunawa@test.com',
                        'phone' => '081200000103',
                        'role' => CompanyRole::Cashier,
                    ],
                ],
            ],
            [
                'owner' => [
                    'name' => 'Owner Toko Maju',
                    'email' => 'owner@test.com',
                    'phone' => '081200000002',
                ],
                'company' => [
                    'name' => 'Toko Maju',
                    'slug' => 'toko-maju',
                ],
                'settings' => [
                    'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans,
                    'midtrans_is_production' => false,
                    'midtrans_merchant_id' => 'DEMO-TOKO-M01',
                    'midtrans_server_key' => 'SB-Mid-server-demo-toko-maju',
                    'midtrans_client_key' => 'SB-Mid-client-demo-toko-maju',
                    'midtrans_enabled_core_channels' => MidtransCoreChannel::values(),
                ],
                'bank' => ['bank_name' => 'Mandiri', 'account_number' => '1100223302', 'qris_nmid' => 'ID1020000000002'],
                'module_slugs' => ['accounting', 'inventory', 'pos'],
            ],
            [
                'owner' => [
                    'name' => 'Owner CV Mandiri Jasa',
                    'email' => 'jasa@test.com',
                    'phone' => '081200000003',
                ],
                'company' => [
                    'name' => 'CV Mandiri Jasa',
                    'slug' => 'cv-mandiri-jasa',
                ],
                'settings' => [
                    'payment_gateway_mode' => PaymentGatewayMode::ManualOnly,
                    'midtrans_is_production' => false,
                    'midtrans_merchant_id' => null,
                    'midtrans_server_key' => null,
                    'midtrans_client_key' => null,
                    'midtrans_enabled_core_channels' => MidtransCoreChannel::values(),
                ],
                'bank' => ['bank_name' => 'BRI', 'account_number' => '1100223303', 'qris_nmid' => 'ID1020000000003'],
                'module_slugs' => ['accounting', 'inventory'],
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
     *     company: array{name: string, slug: string},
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
                'is_active' => true,
            ],
        );

        /** Attach the owner strictly to their designated company via company_user idempotently with Owner role. */
        $company->users()->syncWithoutDetaching([
            $user->getKey() => [
                'role' => CompanyRole::Owner->value,
                'is_owner' => true,
            ],
        ]);

        /** Seed optional demo staff accounts with explicit CompanyRole assignments idempotently. */
        foreach ($tenantData['staff'] ?? [] as $staffData) {
            /** @var CompanyRole $staffRole */
            $staffRole = $staffData['role'];
            $staffUser = User::query()->firstOrNew(['email' => $staffData['email']]);
            $staffUser->name = $staffData['name'];
            $staffUser->phone = $staffData['phone'];
            $staffUser->email_verified_at ??= now();
            $staffUser->password = Hash::make('password');
            $staffUser->is_super_admin = false;
            $staffUser->save();

            $company->users()->syncWithoutDetaching([
                $staffUser->getKey() => [
                    'role' => $staffRole->value,
                    'is_owner' => $staffRole === CompanyRole::Owner,
                ],
            ]);
        }

        /** Provision default branch and initial settings via Platform registration event. */
        CompanyRegistered::dispatch($company);

        /** Enforce the target BYOG/manual payment gateway configuration idempotently. */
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
