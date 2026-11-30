<?php

declare(strict_types=1);

namespace Modules\Membership\Database\Seeders;

use App\Models\Company;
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

/**
 * Idempotently seeds membership plans, subscriptions, freeze logs, and check-ins strictly for membership-enabled tenants.
 */
class MembershipDemoSeeder extends Seeder
{
    /**
     * Run the database seeds strictly in local and testing environments.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $this->seedGymSehat();
        $this->seedKostHarmoni();
        $this->seedBimbelCerdas();
        $this->seedGayaStudio();
        $this->seedNusantaraGroup();
    }

    /**
     * Seed Gym Sehat with 3 canonical plans (duration, visit_quota, hybrid), 3 members (2 active + 1 frozen), and check-ins.
     */
    private function seedGymSehat(): void
    {
        $company = $this->resolveMembershipCompany('gym-sehat');

        if (! $company instanceof Company) {
            return;
        }

        $companyId = (int) $company->getKey();
        $branchId = $this->resolveMainBranchId($companyId);
        $ownerId = $this->resolveOwnerId($company);

        $monthlyVariantId = $this->findVariantId($companyId, 'GYM-MONTHLY-01');
        $visitVariantId = $this->findVariantId($companyId, 'GYM-VISIT-10');

        $monthlyPlan = $this->upsertPlan($companyId, 'GYM-MONTHLY-30', [
            'product_variant_id' => $monthlyVariantId,
            'name' => 'Paket Bulanan 30 Hari',
            'description' => 'Akses penuh fasilitas gym selama 30 hari dengan fasilitas cuti/freeze.',
            'plan_type' => MembershipPlanType::Duration,
            'duration_days' => 30,
            'visit_quota' => null,
            'price' => '350000.0000',
            'allow_freeze' => true,
            'max_freeze_days' => 14,
        ]);

        $visitPlan = $this->upsertPlan($companyId, 'GYM-VISIT-10', [
            'product_variant_id' => $visitVariantId,
            'name' => 'Paket Kuota 10 Kunjungan',
            'description' => 'Paket fleksibel berbasis kuota 10 kali kunjungan tanpa batas tanggal.',
            'plan_type' => MembershipPlanType::VisitQuota,
            'duration_days' => null,
            'visit_quota' => 10,
            'price' => '450000.0000',
            'allow_freeze' => false,
            'max_freeze_days' => 0,
        ]);

        $vipPlan = $this->upsertPlan($companyId, 'GYM-VIP-HYBRID', [
            'product_variant_id' => null,
            'name' => 'Paket VIP 90 Hari + 30 Kunjungan',
            'description' => 'Kombinasi masa aktif 90 hari dan kuota 30 kunjungan kelas/PT VIP.',
            'plan_type' => MembershipPlanType::Hybrid,
            'duration_days' => 90,
            'visit_quota' => 30,
            'price' => '1200000.0000',
            'allow_freeze' => true,
            'max_freeze_days' => 21,
        ]);

        $member1 = $this->ensureMemberContact($companyId, 'MEM-001', 'Andi Pratama', 'andi@example.com', '081399998888');
        $member2 = $this->ensureMemberContact($companyId, 'MEM-002', 'Siti Rahma', 'siti.member@example.com', '081377776666');
        $member3 = $this->ensureMemberContact($companyId, 'MEM-003', 'Doni Kusuma', 'doni.member@example.com', '081355554444');

        $now = now();

        $sub1 = $this->upsertSubscription($companyId, 'MBR-00001', [
            'contact_id' => $member1->getKey(),
            'membership_plan_id' => $monthlyPlan->getKey(),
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
        ]);

        $sub2 = $this->upsertSubscription($companyId, 'MBR-00002', [
            'contact_id' => $member2->getKey(),
            'membership_plan_id' => $visitPlan->getKey(),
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
        ]);

        $sub3 = $this->upsertSubscription($companyId, 'MBR-00003', [
            'contact_id' => $member3->getKey(),
            'membership_plan_id' => $vipPlan->getKey(),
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
        ]);

        $this->ensureFreezeLog($companyId, $sub3, $ownerId);

        $this->upsertCheckIn($companyId, $branchId, $sub1, $ownerId, [
            'method' => CheckInMethod::QrScan,
            'visits_deducted' => 0,
            'checked_in_at' => $now->copy()->subDays(2)->setTime(8, 30),
            'checked_out_at' => $now->copy()->subDays(2)->setTime(10, 0),
            'notes' => 'Demo check-in Member 1 via QR Scan.',
        ]);

        $this->upsertCheckIn($companyId, $branchId, $sub2, $ownerId, [
            'method' => CheckInMethod::Manual,
            'visits_deducted' => 1,
            'checked_in_at' => $now->copy()->subDay()->setTime(17, 15),
            'checked_out_at' => $now->copy()->subDay()->setTime(18, 45),
            'notes' => 'Demo check-in Member 2 via Manual Frontdesk.',
        ]);
    }

    /**
     * Seed Kost Harmoni with 30-day & 90-day room rental plans and 2 active tenants.
     */
    private function seedKostHarmoni(): void
    {
        $company = $this->resolveMembershipCompany('kost-harmoni');

        if (! $company instanceof Company) {
            return;
        }

        $companyId = (int) $company->getKey();
        $branchId = $this->resolveMainBranchId($companyId);
        $ownerId = $this->resolveOwnerId($company);

        $monthlyPlan = $this->upsertPlan($companyId, 'KOST-MONTHLY-30', [
            'product_variant_id' => $this->findVariantId($companyId, 'KST-KAMAR-AC'),
            'name' => 'Sewa Kamar Bulanan (30 Hari)',
            'description' => 'Sewa kamar AC dengan kamar mandi dalam dan akses Wi-Fi 30 hari.',
            'plan_type' => MembershipPlanType::Duration,
            'duration_days' => 30,
            'visit_quota' => null,
            'price' => '1500000.0000',
            'allow_freeze' => false,
            'max_freeze_days' => 0,
        ]);

        $quarterlyPlan = $this->upsertPlan($companyId, 'KOST-QUARTERLY-90', [
            'product_variant_id' => $this->findVariantId($companyId, 'KST-KAMAR-3BLN'),
            'name' => 'Sewa Kamar Triwulan (90 Hari)',
            'description' => 'Paket hemat sewa kamar kost 3 bulan (90 hari).',
            'plan_type' => MembershipPlanType::Duration,
            'duration_days' => 90,
            'visit_quota' => null,
            'price' => '4200000.0000',
            'allow_freeze' => false,
            'max_freeze_days' => 0,
        ]);

        $resident1 = $this->ensureMemberContact($companyId, 'KST-001', 'Raka Pratama', 'raka.kost@example.com', '081366661111');
        $resident2 = $this->ensureMemberContact($companyId, 'KST-002', 'Nadia Putri', 'nadia.kost@example.com', '081366662222');

        $now = now();

        $sub1 = $this->upsertSubscription($companyId, 'KST-MBR-001', [
            'contact_id' => $resident1->getKey(),
            'membership_plan_id' => $monthlyPlan->getKey(),
            'branch_id' => $branchId,
            'qr_token' => 'kost_demo_qr_penghuni_001',
            'status' => MembershipStatus::Active,
            'starts_at' => $now->copy()->subDays(10),
            'expires_at' => $now->copy()->addDays(20),
            'remaining_visits' => null,
            'total_visits_used' => 1,
            'notes' => 'Penghuni kamar A-101 paket bulanan.',
        ]);

        $this->upsertSubscription($companyId, 'KST-MBR-002', [
            'contact_id' => $resident2->getKey(),
            'membership_plan_id' => $quarterlyPlan->getKey(),
            'branch_id' => $branchId,
            'qr_token' => 'kost_demo_qr_penghuni_002',
            'status' => MembershipStatus::Active,
            'starts_at' => $now->copy()->subDays(15),
            'expires_at' => $now->copy()->addDays(75),
            'remaining_visits' => null,
            'total_visits_used' => 0,
            'notes' => 'Penghuni kamar A-204 paket triwulan.',
        ]);

        $this->upsertCheckIn($companyId, $branchId, $sub1, $ownerId, [
            'method' => CheckInMethod::QrScan,
            'visits_deducted' => 0,
            'checked_in_at' => $now->copy()->subDay()->setTime(19, 0),
            'checked_out_at' => null,
            'notes' => 'Check-in gerbang penghuni Kost Harmoni.',
        ]);
    }

    /**
     * Seed Bimbel Cerdas with regular 30-day & private 12-session plans and 2 active students.
     */
    private function seedBimbelCerdas(): void
    {
        $company = $this->resolveMembershipCompany('bimbel-cerdas');

        if (! $company instanceof Company) {
            return;
        }

        $companyId = (int) $company->getKey();
        $branchId = $this->resolveMainBranchId($companyId);
        $ownerId = $this->resolveOwnerId($company);

        $regularPlan = $this->upsertPlan($companyId, 'BMB-REG-30', [
            'product_variant_id' => $this->findVariantId($companyId, 'BMB-REG-30'),
            'name' => 'Bimbel Reguler 30 Hari',
            'description' => 'Akses kelas reguler SMA & UTBK selama 30 hari penuh.',
            'plan_type' => MembershipPlanType::Duration,
            'duration_days' => 30,
            'visit_quota' => null,
            'price' => '450000.0000',
            'allow_freeze' => true,
            'max_freeze_days' => 7,
        ]);

        $privatePlan = $this->upsertPlan($companyId, 'BMB-PRIVAT-12', [
            'product_variant_id' => $this->findVariantId($companyId, 'BMB-PRIVAT-12'),
            'name' => 'Paket Privat 12 Sesi',
            'description' => 'Kuota 12 sesi bimbingan privat intensif satu-lawan-satu.',
            'plan_type' => MembershipPlanType::VisitQuota,
            'duration_days' => null,
            'visit_quota' => 12,
            'price' => '1200000.0000',
            'allow_freeze' => false,
            'max_freeze_days' => 0,
        ]);

        $student1 = $this->ensureMemberContact($companyId, 'SIS-001', 'Farhan Hakim', 'farhan.siswa@example.com', '081377771111');
        $student2 = $this->ensureMemberContact($companyId, 'SIS-002', 'Alya Ramadhani', 'alya.siswa@example.com', '081377772222');

        $now = now();

        $sub1 = $this->upsertSubscription($companyId, 'BMB-MBR-001', [
            'contact_id' => $student1->getKey(),
            'membership_plan_id' => $regularPlan->getKey(),
            'branch_id' => $branchId,
            'qr_token' => 'bimbel_demo_qr_siswa_001',
            'status' => MembershipStatus::Active,
            'starts_at' => $now->copy()->subDays(7),
            'expires_at' => $now->copy()->addDays(23),
            'remaining_visits' => null,
            'total_visits_used' => 3,
            'notes' => 'Siswa aktif kelas reguler UTBK.',
        ]);

        $sub2 = $this->upsertSubscription($companyId, 'BMB-MBR-002', [
            'contact_id' => $student2->getKey(),
            'membership_plan_id' => $privatePlan->getKey(),
            'branch_id' => $branchId,
            'qr_token' => 'bimbel_demo_qr_siswa_002',
            'status' => MembershipStatus::Active,
            'starts_at' => $now->copy()->subDays(4),
            'expires_at' => null,
            'remaining_visits' => 10,
            'total_visits_used' => 2,
            'notes' => 'Siswa aktif paket privat 12 sesi.',
        ]);

        $this->upsertCheckIn($companyId, $branchId, $sub2, $ownerId, [
            'method' => CheckInMethod::QrScan,
            'visits_deducted' => 1,
            'checked_in_at' => $now->copy()->subDay()->setTime(15, 30),
            'checked_out_at' => $now->copy()->subDay()->setTime(17, 0),
            'notes' => 'Absensi masuk sesi privat Matematika.',
        ]);

        $this->upsertCheckIn($companyId, $branchId, $sub1, $ownerId, [
            'method' => CheckInMethod::Manual,
            'visits_deducted' => 0,
            'checked_in_at' => $now->copy()->subDays(2)->setTime(16, 0),
            'checked_out_at' => $now->copy()->subDays(2)->setTime(18, 0),
            'notes' => 'Kehadiran kelas reguler Bimbel Cerdas.',
        ]);
    }

    /**
     * Seed Gaya Studio with a 5-visit grooming quota plan and 1 active member.
     */
    private function seedGayaStudio(): void
    {
        $company = $this->resolveMembershipCompany('gaya-studio');

        if (! $company instanceof Company) {
            return;
        }

        $companyId = (int) $company->getKey();
        $branchId = $this->resolveMainBranchId($companyId);
        $ownerId = $this->resolveOwnerId($company);

        $groomPlan = $this->upsertPlan($companyId, 'SALON-GROOM-05', [
            'product_variant_id' => $this->findVariantId($companyId, 'SLN-MEMBER-05'),
            'name' => 'Paket Member Grooming 5x Kunjungan',
            'description' => 'Kuota 5x haircut & grooming dengan harga hemat member.',
            'plan_type' => MembershipPlanType::VisitQuota,
            'duration_days' => null,
            'visit_quota' => 5,
            'price' => '275000.0000',
            'allow_freeze' => false,
            'max_freeze_days' => 0,
        ]);

        $member = $this->ensureMemberContact($companyId, 'MEM-SALON-01', 'Reza Mahendra', 'reza.salon@example.com', '081344441111');
        $now = now();

        $sub = $this->upsertSubscription($companyId, 'SLN-MBR-001', [
            'contact_id' => $member->getKey(),
            'membership_plan_id' => $groomPlan->getKey(),
            'branch_id' => $branchId,
            'qr_token' => 'salon_demo_qr_member_001',
            'status' => MembershipStatus::Active,
            'starts_at' => $now->copy()->subDays(12),
            'expires_at' => null,
            'remaining_visits' => 4,
            'total_visits_used' => 1,
            'notes' => 'Member loyal Gaya Studio paket 5x kunjungan.',
        ]);

        $this->upsertCheckIn($companyId, $branchId, $sub, $ownerId, [
            'method' => CheckInMethod::QrScan,
            'visits_deducted' => 1,
            'checked_in_at' => $now->copy()->subDays(5)->setTime(14, 0),
            'checked_out_at' => $now->copy()->subDays(5)->setTime(15, 0),
            'notes' => 'Klaim kuota haircut pertama Gaya Studio.',
        ]);
    }

    /**
     * Seed Nusantara Group with 1 executive membership plan, 1 active member, and 1 check-in.
     */
    private function seedNusantaraGroup(): void
    {
        $company = $this->resolveMembershipCompany('nusantara-group');

        if (! $company instanceof Company) {
            return;
        }

        $companyId = (int) $company->getKey();
        $branchId = $this->resolveMainBranchId($companyId);
        $ownerId = $this->resolveOwnerId($company);

        $clubPlan = $this->upsertPlan($companyId, 'ENT-CLUB-30', [
            'product_variant_id' => $this->findVariantId($companyId, 'ENT-MEM-CLUB'),
            'name' => 'Nusantara Club 30 Hari',
            'description' => 'Keanggotaan eksekutif lintas unit layanan Nusantara Group.',
            'plan_type' => MembershipPlanType::Duration,
            'duration_days' => 30,
            'visit_quota' => null,
            'price' => '500000.0000',
            'allow_freeze' => true,
            'max_freeze_days' => 10,
        ]);

        $member = $this->ensureMemberContact($companyId, 'ENT-CUST-01', 'Ibu Ratna Sari', 'ratna.enterprise@example.com', '081310101010');
        $now = now();

        $sub = $this->upsertSubscription($companyId, 'ENT-MBR-001', [
            'contact_id' => $member->getKey(),
            'membership_plan_id' => $clubPlan->getKey(),
            'branch_id' => $branchId,
            'qr_token' => 'nusantara_demo_qr_member_001',
            'status' => MembershipStatus::Active,
            'starts_at' => $now->copy()->subDays(4),
            'expires_at' => $now->copy()->addDays(26),
            'remaining_visits' => null,
            'total_visits_used' => 1,
            'notes' => 'Demo member aktif Nusantara Group.',
        ]);

        $this->upsertCheckIn($companyId, $branchId, $sub, $ownerId, [
            'method' => CheckInMethod::QrScan,
            'visits_deducted' => 0,
            'checked_in_at' => $now->copy()->subDay()->setTime(10, 0),
            'checked_out_at' => $now->copy()->subDay()->setTime(12, 0),
            'notes' => 'Demo check-in member Nusantara Club.',
        ]);
    }

    /**
     * Resolve a tenant only when it exists and has the membership module active.
     */
    private function resolveMembershipCompany(string $slug): ?Company
    {
        $company = Company::query()->where('slug', $slug)->first();

        if (! $company instanceof Company || ! $company->hasActiveModule('membership')) {
            return null;
        }

        return $company;
    }

    /**
     * Resolve the main branch ID for the company.
     */
    private function resolveMainBranchId(int $companyId): ?int
    {
        return Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->value('id');
    }

    /**
     * Resolve the owning user ID for audit fields.
     */
    private function resolveOwnerId(Company $company): ?int
    {
        $owner = $company->users()->orderBy('users.id')->first();

        return $owner?->getKey();
    }

    /**
     * Find a product variant ID by SKU scoped to the company.
     */
    private function findVariantId(int $companyId, string $sku): ?int
    {
        $id = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('sku', $sku)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Idempotently upsert a membership plan by company and plan code.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function upsertPlan(int $companyId, string $code, array $attributes): MembershipPlan
    {
        return MembershipPlan::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'code' => $code],
                array_merge($attributes, ['is_active' => true]),
            );
    }

    /**
     * Idempotently ensure a CRM contact flagged as a member exists.
     */
    private function ensureMemberContact(int $companyId, string $code, string $name, string $email, string $phone): Contact
    {
        return Contact::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'code' => $code],
                [
                    'name' => $name,
                    'email' => $email,
                    'phone' => $phone,
                    'is_customer' => true,
                    'is_vendor' => false,
                    'is_member' => true,
                ],
            );
    }

    /**
     * Idempotently upsert a member subscription by company and member code.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function upsertSubscription(int $companyId, string $memberCode, array $attributes): MemberSubscription
    {
        return MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'member_code' => $memberCode],
                array_merge([
                    'frozen_at' => null,
                    'freeze_ends_at' => null,
                    'total_frozen_days' => 0,
                ], $attributes),
            );
    }

    /**
     * Ensure an open freeze log exists for a frozen subscription.
     */
    private function ensureFreezeLog(int $companyId, MemberSubscription $frozenSubscription, ?int $userId): void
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
     * Idempotently upsert a member check-in record keyed by subscription and note label.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function upsertCheckIn(
        int $companyId,
        ?int $branchId,
        MemberSubscription $subscription,
        ?int $userId,
        array $attributes,
    ): void {
        MemberCheckIn::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                [
                    'company_id' => $companyId,
                    'subscription_id' => $subscription->getKey(),
                    'notes' => $attributes['notes'],
                ],
                [
                    'contact_id' => $subscription->contact_id,
                    'branch_id' => $branchId,
                    'checked_in_at' => $attributes['checked_in_at'],
                    'checked_out_at' => $attributes['checked_out_at'],
                    'method' => $attributes['method'],
                    'visits_deducted' => $attributes['visits_deducted'],
                    'checked_in_by' => $userId,
                ],
            );
    }
}
