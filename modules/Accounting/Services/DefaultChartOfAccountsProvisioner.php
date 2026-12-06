<?php

declare(strict_types=1);

namespace Modules\Accounting\Services;

use App\Models\Company;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Enums\NormalBalance;
use Modules\Accounting\Models\Account;

/**
 * Reusable idempotent provisioner for the standard Indonesian UMKM Chart of Accounts across all Kledo-aligned modules.
 */
class DefaultChartOfAccountsProvisioner
{
    /**
     * Standard Indonesian Chart of Accounts definitions covering cash/bank, AR/AP, VAT, inventory, equity, revenue, COGS, and expenses.
     *
     * @return list<array{code: string, name: string, type: AccountType, normal_balance: NormalBalance, is_cash_bank: bool}>
     */
    public function definitions(): array
    {
        return [
            ['code' => '1101', 'name' => 'Kas Tunai', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => true],
            ['code' => '1102', 'name' => 'Bank Utama', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => true],
            ['code' => '1104', 'name' => 'Piutang Usaha', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => false],
            ['code' => '1105', 'name' => 'PPN Masukan', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => false],
            ['code' => '1201', 'name' => 'Persediaan Barang', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => false],
            ['code' => '2101', 'name' => 'Utang Usaha', 'type' => AccountType::Liability, 'normal_balance' => NormalBalance::Credit, 'is_cash_bank' => false],
            ['code' => '2102', 'name' => 'Utang PPh 21', 'type' => AccountType::Liability, 'normal_balance' => NormalBalance::Credit, 'is_cash_bank' => false],
            ['code' => '2103', 'name' => 'Utang BPJS', 'type' => AccountType::Liability, 'normal_balance' => NormalBalance::Credit, 'is_cash_bank' => false],
            ['code' => '2104', 'name' => 'PPN Keluaran', 'type' => AccountType::Liability, 'normal_balance' => NormalBalance::Credit, 'is_cash_bank' => false],
            ['code' => '3101', 'name' => 'Modal Pemilik', 'type' => AccountType::Equity, 'normal_balance' => NormalBalance::Credit, 'is_cash_bank' => false],
            ['code' => '3201', 'name' => 'Laba Ditahan', 'type' => AccountType::Equity, 'normal_balance' => NormalBalance::Credit, 'is_cash_bank' => false],
            ['code' => '4101', 'name' => 'Pendapatan Penjualan', 'type' => AccountType::Revenue, 'normal_balance' => NormalBalance::Credit, 'is_cash_bank' => false],
            ['code' => '4102', 'name' => 'Retur Penjualan', 'type' => AccountType::Revenue, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => false],
            ['code' => '4201', 'name' => 'Pendapatan Selisih Stok', 'type' => AccountType::Revenue, 'normal_balance' => NormalBalance::Credit, 'is_cash_bank' => false],
            ['code' => '4202', 'name' => 'Pendapatan Lain-lain', 'type' => AccountType::Revenue, 'normal_balance' => NormalBalance::Credit, 'is_cash_bank' => false],
            ['code' => '5101', 'name' => 'Harga Pokok Penjualan (HPP)', 'type' => AccountType::Expense, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => false],
            ['code' => '5201', 'name' => 'Beban Pembelian / Jasa', 'type' => AccountType::Expense, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => false],
            ['code' => '6101', 'name' => 'Beban Gaji', 'type' => AccountType::Expense, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => false],
            ['code' => '6102', 'name' => 'Beban Operasional', 'type' => AccountType::Expense, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => false],
            ['code' => '6103', 'name' => 'Beban Selisih & Kerusakan Stok', 'type' => AccountType::Expense, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => false],
        ];
    }

    /**
     * Idempotently provision all standard Indonesian COA records for the given company.
     */
    public function provisionForCompany(Company $company): void
    {
        $this->provisionAndReturn($company);
    }

    /**
     * Idempotently provision standard Indonesian COA records using firstOrCreate on (company_id, code) and return them.
     *
     * @return Collection<int, Account>
     */
    public function provisionAndReturn(Company $company): Collection
    {
        $definitions = $this->definitions();

        return DB::transaction(function () use ($company, $definitions): Collection {
            $accounts = new Collection;

            foreach ($definitions as $definition) {
                $account = Account::query()
                    ->withoutGlobalScope('company')
                    ->firstOrCreate(
                        [
                            'company_id' => $company->getKey(),
                            'code' => $definition['code'],
                        ],
                        [
                            'name' => $definition['name'],
                            'type' => $definition['type'],
                            'normal_balance' => $definition['normal_balance'],
                            'is_system' => true,
                            'is_cash_bank' => $definition['is_cash_bank'],
                        ],
                    );

                /** Ensure legacy seeded cash/bank accounts preserve their cash/bank and system flags. */
                if (! $account->is_system || ($definition['is_cash_bank'] && ! $account->is_cash_bank)) {
                    $account->forceFill([
                        'is_system' => true,
                        'is_cash_bank' => $account->is_cash_bank || $definition['is_cash_bank'],
                    ])->save();
                }

                $accounts->push($account);
            }

            return $accounts;
        });
    }
}

