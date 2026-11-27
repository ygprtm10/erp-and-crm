<?php

declare(strict_types=1);

namespace Modules\Membership\Database\Seeders;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Seeder;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Membership\Enums\CheckInMethod;
use Modules\Membership\Enums\MembershipPlanType;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Models\MemberCheckIn;
use Modules\Membership\Models\MembershipFreezeLog;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Models\SaasModule;

/**
 * Idempotently seeds Gym Sehat membership plans, member subscriptions, freeze state, and check-in history.
 */
class MembershipDemoSeeder extends Seeder
{
    /**
     * Run the database seeds in local/testing environments.
     */
    public function run(): void
    {
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->first();

        if (! $gymSehat instanceof Company) {
            return;
        }

        /** Ensure Gym Sehat has the membership module active without modifying Toko Maju entitlements. */
        if (! $gymSehat->hasActiveModule('membership')) {
            $membershipModule = SaasModule::query()->where('slug', 'membership')->first();

            if ($membershipModule instanceof SaasModule) {
                app(ActivateCompanyModulesAction::class)->execute(
                    company: $gymSehat,
                    moduleIds: [$membershipModule->getKey()],
                    expiresAt: now()->addYear(),
                    status: CompanyModuleStatus::Active,
                );
            }
        }

        $companyId = (int) $gymSehat->getKey();
        $mainBranch = Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('is_main', true)
            ->first();

        $branchId = $mainBranch?->getKey();

        $monthlyVariant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('sku', 'GYM-MONTHLY-01')
            ->first();

        $plans = $this->seedPlans($companyId, $monthlyVariant?->getKey());
        $contacts = $this->seedContacts($companyId);
        $subscriptions = $this->seedSubscriptions($companyId, $branchId, $plans, $contacts);

        $ownerUser = User::query()->where('email', 'owner2@test.com')->first();
        $this->seedFreezeLog($companyId, $subscriptions['frozen'], $ownerUser?->getKey());
        $this->seedCheckIns($companyId, $branchId, $subscriptions, $ownerUser?->getKey());
    }

    /**
     * Seed the three canonical gym membership plans for Gym Sehat.
     *
     * @return array{monthly: MembershipPlan, visit: MembershipPlan, vip: MembershipPlan}
     */
    private function seedPlans(int $companyId, ?int $monthlyVariantId): array
    {
        $monthly = MembershipPlan::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'code' => 'GYM-MONTHLY-30'],
                [
                    'product_variant_id' => $monthlyVariantId,
                    'name' => 'Paket Bulanan 30 Hari',
                    'description' => 'Akses penuh fasilitas gym selama 30 hari dengan fasilitas cuti/freeze.',
                    'plan_type' => MembershipPlanType::Duration,
                    'duration_days' => 30,
                    'visit_quota' => null,
                    'price' => '350000.0000',
                    'allow_freeze' => true,
                    'max_freeze_days' => 14,
                    'is_active' => true,
                ],
            );

        $visit = MembershipPlan::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'code' => 'GYM-VISIT-10'],
                [
                    'product_variant_id' => null,
                    'name' => 'Paket Kuota 10 Kunjungan',
                    'description' => 'Paket fleksibel berbasis kuota 10 kali kunjungan tanpa batas tanggal.',
                    'plan_type' => MembershipPlanType::VisitQuota,
                    'duration_days' => null,
                    'visit_quota' => 10,
                    'price' => '450000.0000',
                    'allow_freeze' => false,
                    'max_freeze_days' => 0,
                    'is_active' => true,
                ],
            );

        $vip = MembershipPlan::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'code' => 'GYM-VIP-HYBRID'],
                [
                    'product_variant_id' => null,
                    'name' => 'Paket VIP 90 Hari + 30 Kunjungan',
                    'description' => 'Kombinasi masa aktif 90 hari dan kuota 30 kunjungan kelas/PT VIP.',
                    'plan_type' => MembershipPlanType::Hybrid,
                    'duration_days' => 90,
                    'visit_quota' => 30,
                    'price' => '1200000.0000',
                    'allow_freeze' => true,
                    'max_freeze_days' => 21,
                    'is_active' => true,
                ],
            );

        return [
            'monthly' => $monthly,
            'visit' => $visit,
            'vip' => $vip,
        ];
    }

    /**
     * Ensure three member contacts exist for Gym Sehat.
     *
     * @return array{member1: Contact, member2: Contact, member3: Contact}
     */
    private function seedContacts(int $companyId): array
    {
        $member1 = Contact::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'code' => 'MEM-001'],
                [
                    'name' => 'Andi Pratama',
                    'email' => 'andi@example.com',
                    'phone' => '081399998888',
                    'is_customer' => true,
                    'is_vendor' => false,
                    'is_member' => true,
                ],
            );

        $member2 = Contact::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'code' => 'MEM-002'],
                [
                    'name' => 'Siti Rahma',
                    'email' => 'siti.member@example.com',
                    'phone' => '081377776666',
                    'is_customer' => true,
                    'is_vendor' => false,
                    'is_member' => true,
                ],
            );

        $member3 = Contact::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'code' => 'MEM-003'],
                [
                    'name' => 'Doni Kusuma',
                    'email' => 'doni.member@example.com',
                    'phone' => '081355554444',
                    'is_customer' => true,
                    'is_vendor' => false,
                    'is_member' => true,
                ],
            );

        return [
            'member1' => $member1,
            'member2' => $member2,
            'member3' => $member3,
        ];
    }

    /**
     * Seed active and frozen member subscriptions with deterministic demo QR tokens.
     *
     * @param  array{monthly: MembershipPlan, visit: MembershipPlan, vip: MembershipPlan}  $plans
     * @param  array{member1: Contact, member2: Contact, member3: Contact}  $contacts
     * @return array{active_monthly: MemberSubscription, active_visit: MemberSubscription, frozen: MemberSubscription}
     */
    private function seedSubscriptions(
        int $companyId,
        ?int $branchId,
        array $plans,
        array $contacts,
    ): array {
        $now = now();

        $activeMonthly = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'member_code' => 'MBR-00001'],
                [
                    'contact_id' => $contacts['member1']->getKey(),
                    'membership_plan_id' => $plans['monthly']->getKey(),
                    'branch_id' => $branchId,
                    'qr_token' => 'gym_demo_qr_member_001',
                    'status' => MembershipStatus::Active,
                    'starts_at' => $now->copy()->subDays(5),
                    'expires_at' => $now->copy()->addDays(25),
                    'remaining_visits' => null,
                    'total_visits_used' => 1,
                    'frozen_at' => null,
                    'freeze_ends_at' => null,
                    'total_frozen_days' => 0,
                    'notes' => 'Demo member aktif paket bulanan.',
                ],
            );

        $activeVisit = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'member_code' => 'MBR-00002'],
                [
                    'contact_id' => $contacts['member2']->getKey(),
                    'membership_plan_id' => $plans['visit']->getKey(),
                    'branch_id' => $branchId,
                    'qr_token' => 'gym_demo_qr_member_002',
                    'status' => MembershipStatus::Active,
                    'starts_at' => $now->copy()->subDays(3),
                    'expires_at' => null,
                    'remaining_visits' => 8,
                    'total_visits_used' => 2,
                    'frozen_at' => null,
                    'freeze_ends_at' => null,
                    'total_frozen_days' => 0,
                    'notes' => 'Demo member aktif paket kuota kunjungan.',
                ],
            );

        $frozenVip = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'member_code' => 'MBR-00003'],
                [
                    'contact_id' => $contacts['member3']->getKey(),
                    'membership_plan_id' => $plans['vip']->getKey(),
                    'branch_id' => $branchId,
                    'qr_token' => 'gym_demo_qr_member_003',
                    'status' => MembershipStatus::Frozen,
                    'starts_at' => $now->copy()->subDays(15),
                    'expires_at' => $now->copy()->addDays(75),
                    'remaining_visits' => 26,
                    'total_visits_used' => 4,
                    'frozen_at' => $now->copy()->subDays(2),
                    'freeze_ends_at' => $now->copy()->addDays(5),
                    'total_frozen_days' => 0,
                    'notes' => 'Demo member VIP dalam status cuti/freeze.',
                ],
            );

        return [
            'active_monthly' => $activeMonthly,
            'active_visit' => $activeVisit,
            'frozen' => $frozenVip,
        ];
    }

    /**
     * Ensure an open freeze log exists for the demo frozen subscription so unfreezing works immediately.
     */
    private function seedFreezeLog(int $companyId, MemberSubscription $frozenSubscription, ?int $userId): void
    {
        $exists = MembershipFreezeLog::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('subscription_id', $frozenSubscription->getKey())
            ->whereNull('unfrozen_at')
            ->exists();

        if ($exists) {
            return;
        }

        MembershipFreezeLog::query()
            ->withoutGlobalScope('company')
            ->create([
                'company_id' => $companyId,
                'subscription_id' => $frozenSubscription->getKey(),
                'frozen_at' => $frozenSubscription->frozen_at ?? now()->subDays(2),
                'planned_unfreeze_at' => $frozenSubscription->freeze_ends_at ?? now()->addDays(5),
                'unfrozen_at' => null,
                'days_extended' => 0,
                'reason' => 'Perjalanan dinas luar kota (data demo).',
                'created_by' => $userId,
            ]);
    }

    /**
     * Seed two completed historical check-in records for Member 1 and Member 2 idempotently.
     *
     * @param  array{active_monthly: MemberSubscription, active_visit: MemberSubscription, frozen: MemberSubscription}  $subscriptions
     */
    private function seedCheckIns(
        int $companyId,
        ?int $branchId,
        array $subscriptions,
        ?int $userId,
    ): void {
        $entries = [
            [
                'subscription' => $subscriptions['active_monthly'],
                'method' => CheckInMethod::QrScan,
                'visits_deducted' => 0,
                'checked_in_at' => now()->subDays(2)->setTime(8, 30),
                'checked_out_at' => now()->subDays(2)->setTime(10, 0),
                'notes' => 'Demo check-in Member 1 via QR Scan.',
            ],
            [
                'subscription' => $subscriptions['active_visit'],
                'method' => CheckInMethod::Manual,
                'visits_deducted' => 1,
                'checked_in_at' => now()->subDay()->setTime(17, 15),
                'checked_out_at' => now()->subDay()->setTime(18, 45),
                'notes' => 'Demo check-in Member 2 via Manual Frontdesk.',
            ],
        ];

        foreach ($entries as $entry) {
            /** @var MemberSubscription $sub */
            $sub = $entry['subscription'];

            MemberCheckIn::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    [
                        'company_id' => $companyId,
                        'subscription_id' => $sub->getKey(),
                        'notes' => $entry['notes'],
                    ],
                    [
                        'contact_id' => $sub->contact_id,
                        'branch_id' => $branchId,
                        'checked_in_at' => $entry['checked_in_at'],
                        'checked_out_at' => $entry['checked_out_at'],
                        'method' => $entry['method'],
                        'visits_deducted' => $entry['visits_deducted'],
                        'checked_in_by' => $userId,
                    ],
                );
        }
    }
}

