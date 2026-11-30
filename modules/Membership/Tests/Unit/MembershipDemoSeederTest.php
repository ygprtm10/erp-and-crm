<?php

declare(strict_types=1);

namespace Modules\Membership\Tests\Unit;

use App\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Models\MemberCheckIn;
use Modules\Membership\Models\MembershipFreezeLog;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Tests\TestCase;

/**
 * Unit tests verifying MembershipDemoSeeder idempotency, multi-industry demo fixtures, and BelongsToCompany isolation.
 */
class MembershipDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure DatabaseSeeder populates all membership-enabled tenants idempotently without enabling Toko Maju.
     */
    public function test_membership_demo_seeder_is_idempotent_and_preserves_module_gating(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();
        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();
        $bimbelCerdas = Company::query()->where('slug', 'bimbel-cerdas')->firstOrFail();
        $gayaStudio = Company::query()->where('slug', 'gaya-studio')->firstOrFail();
        $nusantaraGroup = Company::query()->where('slug', 'nusantara-group')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $this->assertTrue($gymSehat->hasActiveModule('membership'));
        $this->assertTrue($kostHarmoni->hasActiveModule('membership'));
        $this->assertTrue($bimbelCerdas->hasActiveModule('membership'));
        $this->assertTrue($gayaStudio->hasActiveModule('membership'));
        $this->assertTrue($nusantaraGroup->hasActiveModule('membership'));
        $this->assertFalse($tokoMaju->hasActiveModule('membership'));

        $this->assertSame(
            3,
            MembershipPlan::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->count(),
        );
        $this->assertSame(
            0,
            MembershipPlan::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->count(),
        );

        $monthlyPlan = MembershipPlan::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $gymSehat->getKey())
            ->where('code', 'GYM-MONTHLY-30')
            ->firstOrFail();
        $this->assertNotNull($monthlyPlan->product_variant_id);

        $this->assertSame(
            3,
            MemberSubscription::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->count(),
        );

        $sub1 = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('qr_token', 'gym_demo_qr_member_001')
            ->firstOrFail();
        $this->assertSame(MembershipStatus::Active, $sub1->status);

        $sub2 = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('qr_token', 'gym_demo_qr_member_002')
            ->firstOrFail();
        $this->assertSame(MembershipStatus::Active, $sub2->status);
        $this->assertSame(8, $sub2->remaining_visits);

        $sub3 = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('qr_token', 'gym_demo_qr_member_003')
            ->firstOrFail();
        $this->assertSame(MembershipStatus::Frozen, $sub3->status);

        $this->assertSame(
            1,
            MembershipFreezeLog::query()
                ->withoutGlobalScope('company')
                ->where('subscription_id', $sub3->getKey())
                ->whereNull('unfrozen_at')
                ->count(),
        );

        $this->assertSame(
            2,
            MemberCheckIn::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->count(),
        );

        /** Verify Kost Harmoni, Bimbel Cerdas, Gaya Studio, and Nusantara Group membership fixtures. */
        $this->assertSame(2, MembershipPlan::query()->withoutGlobalScope('company')->where('company_id', $kostHarmoni->getKey())->count());
        $this->assertTrue(MemberSubscription::query()->withoutGlobalScope('company')->where('qr_token', 'kost_demo_qr_penghuni_001')->exists());

        $this->assertSame(2, MembershipPlan::query()->withoutGlobalScope('company')->where('company_id', $bimbelCerdas->getKey())->count());
        $this->assertTrue(MemberSubscription::query()->withoutGlobalScope('company')->where('qr_token', 'bimbel_demo_qr_siswa_001')->exists());

        $this->assertSame(1, MembershipPlan::query()->withoutGlobalScope('company')->where('company_id', $gayaStudio->getKey())->count());
        $this->assertTrue(MemberSubscription::query()->withoutGlobalScope('company')->where('qr_token', 'salon_demo_qr_member_001')->exists());

        $this->assertSame(1, MembershipPlan::query()->withoutGlobalScope('company')->where('company_id', $nusantaraGroup->getKey())->count());
        $this->assertTrue(MemberSubscription::query()->withoutGlobalScope('company')->where('qr_token', 'nusantara_demo_qr_member_001')->exists());

        /** Verify BelongsToCompany global scope hides Gym Sehat plans when Toko Maju is active tenant. */
        Filament::setTenant($tokoMaju, isQuiet: true);

        try {
            $this->assertSame(0, MembershipPlan::query()->count());
            $this->assertSame(0, MemberSubscription::query()->count());
        } finally {
            Filament::setTenant(null, isQuiet: true);
        }
    }
}
