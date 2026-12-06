<?php

declare(strict_types=1);

namespace Modules\Accounting\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\CashBankService;
use Modules\Core\Models\Tag;
use Modules\Platform\Models\CompanySetting;
use Tests\TestCase;

/**
 * Verifies Cash & Bank real-time balances, Transfer/Receive/Spend balanced double-entry journals, running-balance mutations, and module/tenant guards.
 */
class CashBankWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament tenant context after each test case.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    /**
     * Verify Transfer, Receive Money, and Spend Money update real-time balances and running-balance mutation ledgers accurately via bcmath.
     */
    public function test_cash_bank_transfer_receive_spend_and_running_balance_mutations_are_bcmath_exact(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $cashAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', '1101')->firstOrFail();
        $bankAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', '1102')->firstOrFail();
        $equityAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', '3101')->firstOrFail();
        $expenseAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', '6102')->firstOrFail();
        $warungTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('slug', 'warung')->firstOrFail();

        $this->assertTrue($cashAccount->is_cash_bank);
        $this->assertTrue($bankAccount->is_cash_bank);
        $this->assertFalse($expenseAccount->is_cash_bank);

        $service = app(CashBankService::class);
        $before = $service->getAccountBalances($rusunawa);
        $cashBefore = collect($before['accounts'])->firstWhere('code', '1101')['balance'];
        $bankBefore = collect($before['accounts'])->firstWhere('code', '1102')['balance'];

        /** 1. Transfer 500,000 from Bank -> Kas (total Cash & Bank must stay unchanged). */
        $transferJournal = $service->transferFunds(
            company: $rusunawa,
            actor: $owner,
            fromAccountId: (int) $bankAccount->getKey(),
            toAccountId: (int) $cashAccount->getKey(),
            amount: '500000.0000',
            date: now(),
            reference: 'TRF-TEST-1',
            notes: 'Tarik tunai kas kecil',
            tagIds: [(int) $warungTag->getKey()],
        );
        $this->assertSame('500000.0000', $this->sumJournalColumn($transferJournal, 'debit'));
        $this->assertSame('500000.0000', $this->sumJournalColumn($transferJournal, 'credit'));
        $this->assertSame([(int) $warungTag->getKey()], $transferJournal->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());

        $afterTransfer = $service->getAccountBalances($rusunawa);
        $this->assertSame($before['total_balance'], $afterTransfer['total_balance']);
        $this->assertSame(bcadd($cashBefore, '500000.0000', 4), collect($afterTransfer['accounts'])->firstWhere('code', '1101')['balance']);
        $this->assertSame(bcsub($bankBefore, '500000.0000', 4), collect($afterTransfer['accounts'])->firstWhere('code', '1102')['balance']);

        /** 2. Receive 1,250,000 into Bank from Equity (3101). */
        $receiveJournal = $service->receiveMoney(
            company: $rusunawa,
            actor: $owner,
            cashAccountId: (int) $bankAccount->getKey(),
            contraAccountId: (int) $equityAccount->getKey(),
            amount: '1250000.0000',
            date: now(),
            reference: 'RCV-TEST-1',
            notes: 'Tambahan modal kerja',
        );
        $this->assertSame('1250000.0000', $this->sumJournalColumn($receiveJournal, 'debit'));

        /** 3. Spend 175,000 from Kas to Beban Operasional (6102) with Warung Tag. */
        $spendJournal = $service->spendMoney(
            company: $rusunawa,
            actor: $owner,
            cashAccountId: (int) $cashAccount->getKey(),
            contraAccountId: (int) $expenseAccount->getKey(),
            amount: '175000.0000',
            date: now(),
            reference: 'SPD-TEST-1',
            notes: 'Beli kantong plastik warung',
            tagIds: [(int) $warungTag->getKey()],
        );
        $this->assertSame('175000.0000', $this->sumJournalColumn($spendJournal, 'credit'));
        $this->assertSame([(int) $warungTag->getKey()], $spendJournal->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());

        /** 4. Verify closing balance in getAccountMutations equals live getAccountBalances for Kas. */
        $afterAll = $service->getAccountBalances($rusunawa);
        $expectedCashFinal = bcsub(bcadd($cashBefore, '500000.0000', 4), '175000.0000', 4);
        $this->assertSame($expectedCashFinal, collect($afterAll['accounts'])->firstWhere('code', '1101')['balance']);

        $mutations = $service->getAccountMutations($rusunawa, (int) $cashAccount->getKey(), now()->startOfMonth(), now()->endOfMonth());
        $this->assertSame($expectedCashFinal, $mutations['closing_balance']);
        $this->assertNotEmpty($mutations['mutations']);
        $lastMutation = end($mutations['mutations']);
        $this->assertSame($expectedCashFinal, $lastMutation['running_balance']);
    }

    /**
     * Verify CashBankService rejects same-account transfers, non-cash accounts, and cross-tenant accounts, and CashBankPage enforces the accounting module gate.
     */
    public function test_cash_bank_enforces_validation_cross_tenant_isolation_and_module_gate(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $rusunawaCash = Account::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', '1101')->firstOrFail();
        $rusunawaExpense = Account::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', '6102')->firstOrFail();
        $tokoCash = Account::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('code', '1101')->firstOrFail();

        $service = app(CashBankService::class);

        /** Same-account transfer rejected. */
        $sameRejected = false;
        try {
            $service->transferFunds($rusunawa, $rusunawaOwner, (int) $rusunawaCash->getKey(), (int) $rusunawaCash->getKey(), '10000.0000', now());
        } catch (InvalidArgumentException) {
            $sameRejected = true;
        }
        $this->assertTrue($sameRejected);

        /** Non-cash account used as transfer destination rejected. */
        $nonCashRejected = false;
        try {
            $service->transferFunds($rusunawa, $rusunawaOwner, (int) $rusunawaCash->getKey(), (int) $rusunawaExpense->getKey(), '10000.0000', now());
        } catch (InvalidArgumentException) {
            $nonCashRejected = true;
        }
        $this->assertTrue($nonCashRejected);

        /** Cross-tenant account rejected. */
        $crossTenantRejected = false;
        try {
            $service->transferFunds($rusunawa, $rusunawaOwner, (int) $rusunawaCash->getKey(), (int) $tokoCash->getKey(), '10000.0000', now());
        } catch (InvalidArgumentException) {
            $crossTenantRejected = true;
        }
        $this->assertTrue($crossTenantRejected);

        /** CashBankPage returns 200 for tenant with active accounting module. */
        $this->actingAs($rusunawaOwner)
            ->get('/app/'.$rusunawa->slug.'/cash-bank')
            ->assertOk()
            ->assertSee('Ringkasan Saldo Kas & Bank');

        /** CashBankPage returns 403 Forbidden for Starter tenant without accounting module. */
        $starterUser = User::factory()->create(['email' => 'starter-cb@test.com']);
        $starterCompany = Company::query()->create([
            'name' => 'Starter Tanpa Akuntansi',
            'slug' => 'starter-tanpa-akuntansi',
            'active_modules' => [],
        ]);
        $starterCompany->users()->attach($starterUser->getKey());
        CompanySetting::query()->withoutGlobalScope('company')->create(['company_id' => $starterCompany->getKey()]);

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($starterUser)
            ->get('/app/'.$starterCompany->slug.'/cash-bank')
            ->assertForbidden();
    }

    /**
     * Sum a decimal column across a Journal's line items using bcmath precision.
     */
    private function sumJournalColumn(Journal $journal, string $column): string
    {
        $journal->loadMissing('items');
        $total = '0.0000';
        foreach ($journal->items as $item) {
            $total = bcadd($total, (string) $item->{$column}, 4);
        }

        return $total;
    }
}

