<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Accounting\Models\Account;
use Modules\Core\Models\Branch;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Enums\CompanyRole;
use Modules\Platform\Filament\Pages\Tenancy\RegisterCompanyPage;
use Modules\Platform\Models\CompanyModule;
use Tests\TestCase;

/**
 * Feature tests enforcing the anti-trial-abuse policy: only an owner's first company receives the 14-day free trial.
 */
class AntiTrialAbuseTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure creating a second company by the same owner provisions branch & COA cleanly but starts on Starter without a second free trial.
     */
    public function test_second_company_by_same_owner_starts_on_starter_without_second_free_trial(): void
    {
        /** Arrange a verified user and seeded SaaS module catalog. */
        $this->seed(SaasModuleSeeder::class);
        $owner = User::factory()->create();

        Filament::setCurrentPanel(Filament::getPanel('app'));

        /** Act 1: Register first company — receives 14-day free trial. */
        Livewire::actingAs($owner)
            ->test(RegisterCompanyPage::class)
            ->fillForm([
                'name' => 'Usaha Pertama',
                'timezone' => 'Asia/Jakarta',
            ])
            ->call('register')
            ->assertHasNoFormErrors();

        $firstCompany = Company::query()->where('slug', 'usaha-pertama')->firstOrFail();
        $this->assertNotNull($firstCompany->trial_ends_at);
        $this->assertTrue($firstCompany->isOnActiveTrial());
        $this->assertTrue($firstCompany->hasActiveModule('accounting'));
        $this->assertTrue($firstCompany->hasActiveModule('inventory'));
        $this->assertTrue($firstCompany->hasActiveModule('pos'));

        /** Act 2: Same owner registers a second company ("Usaha Kedua"). */
        Livewire::actingAs($owner)
            ->test(RegisterCompanyPage::class)
            ->fillForm([
                'name' => 'Usaha Kedua',
                'timezone' => 'Asia/Makassar',
            ])
            ->call('register')
            ->assertHasNoFormErrors()
            ->assertRedirect('/app/usaha-kedua');

        $secondCompany = Company::query()->where('slug', 'usaha-kedua')->firstOrFail();

        /** Assert second company has Owner role, Pusat branch, and full 20-account COA. */
        $this->assertSame(CompanyRole::Owner, $owner->roleForCompany($secondCompany));
        $this->assertTrue(
            Branch::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $secondCompany->getKey())
                ->where('name', 'Pusat')
                ->exists(),
        );
        $this->assertSame(
            20,
            Account::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $secondCompany->getKey())
                ->count(),
        );

        /** Assert second company receives NO second free trial and starts cleanly on Starter. */
        $this->assertNull($secondCompany->trial_ends_at);
        $this->assertFalse($secondCompany->isOnActiveTrial());
        $this->assertFalse($secondCompany->hasExpiredTrial());
        $this->assertSame('Starter', $secondCompany->subscriptionStatusLabel());
        $this->assertSame(
            0,
            CompanyModule::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $secondCompany->getKey())
                ->count(),
        );
        $this->assertFalse($secondCompany->hasActiveModule('accounting'));
        $this->assertFalse($secondCompany->hasActiveModule('inventory'));
        $this->assertFalse($secondCompany->hasActiveModule('pos'));
    }
}

