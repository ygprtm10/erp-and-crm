<?php

declare(strict_types=1);

namespace Modules\Transaction\Services;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Accounting\Actions\SeedDefaultAccountsAction;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Enums\JournalStatus;
use Modules\Accounting\Enums\NormalBalance;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\StockMovement;
use Modules\Core\Services\StockMovementService;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Transaction\Enums\PurchaseBillStatus;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Models\PurchaseBillItem;
use Modules\Transaction\Models\PurchasePayment;

/**
 * Manages Accounts Payable Purchase Bills with conditional inventory stock-in, balanced AP journals, settlements, and reversals.
 */
class PurchaseBillService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject Core StockMovementService and Accounting services while respecting strict module boundaries.
     */
    public function __construct(
        private readonly StockMovementService $stockMovementService,
        private readonly JournalPostingService $journalPostingService,
        private readonly SeedDefaultAccountsAction $seedDefaultAccountsAction,
    ) {}

    /**
     * Compute subtotal, discount, tax, and grand total for purchase line items strictly via bcmath.
     *
     * @param  list<array{quantity?: string|int|float, unit_cost?: string|int|float}>  $items
     * @return array{subtotal: string, discount_amount: string, tax_amount: string, grand_total: string}
     */
    public function calculateTotals(
        array $items,
        string $discountAmount = '0.0000',
        string $taxAmount = '0.0000',
    ): array {
        $subtotal = '0.0000';

        foreach ($items as $item) {
            $qty = $this->normalizeNonNegativeDecimal((string) ($item['quantity'] ?? '0'), 'quantity');
            $cost = $this->normalizeNonNegativeDecimal((string) ($item['unit_cost'] ?? '0'), 'unit_cost');
            $subtotal = bcadd($subtotal, bcmul($qty, $cost, self::MONEY_SCALE), self::MONEY_SCALE);
        }

        $discount = $this->normalizeNonNegativeDecimal($discountAmount, 'discount_amount');
        $tax = $this->normalizeNonNegativeDecimal($taxAmount, 'tax_amount');

        $afterDiscount = bcsub($subtotal, $discount, self::MONEY_SCALE);
        if (bccomp($afterDiscount, '0.0000', self::MONEY_SCALE) < 0) {
            $afterDiscount = '0.0000';
        }

        return [
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'tax_amount' => $tax,
            'grand_total' => bcadd($afterDiscount, $tax, self::MONEY_SCALE),
        ];
    }

    /**
     * Create a Purchase Bill atomically with conditional Stock-In (inventory active) and balanced AP Journal (accounting active).
     *
     * @param  array<string, mixed>  $payload
     */
    public function createBill(Company $company, ?User $actor, array $payload): PurchaseBill
    {
        $branchId = (int) ($payload['branch_id'] ?? 0);
        $contactId = (int) ($payload['contact_id'] ?? 0);
        $items = is_array($payload['items'] ?? null) ? array_values($payload['items']) : [];

        if ($items === []) {
            throw new InvalidArgumentException('Tagihan pembelian harus memiliki minimal satu item.');
        }

        $branch = Branch::query()->withoutGlobalScope('company')->find($branchId);
        $contact = Contact::query()->withoutGlobalScope('company')->find($contactId);

        if (! $branch instanceof Branch || (int) $branch->company_id !== (int) $company->getKey()) {
            throw new InvalidArgumentException('Cabang tidak valid atau tidak termasuk dalam perusahaan ini.');
        }

        if (! $contact instanceof Contact || (int) $contact->company_id !== (int) $company->getKey()) {
            throw new InvalidArgumentException('Supplier tidak valid atau tidak termasuk dalam perusahaan ini.');
        }

        $expenseAccountId = isset($payload['expense_account_id']) && $payload['expense_account_id'] !== '' && $payload['expense_account_id'] !== null
            ? (int) $payload['expense_account_id']
            : null;

        if ($expenseAccountId !== null) {
            $validExpenseAcc = Account::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->whereKey($expenseAccountId)
                ->exists();

            if (! $validExpenseAcc) {
                throw new InvalidArgumentException('Akun beban/pembelian tidak termasuk dalam perusahaan ini.');
            }
        }

        $billDate = $this->normalizeDate($payload['bill_date'] ?? now());
        $dueDate = $this->normalizeDate($payload['due_date'] ?? $billDate);
        $discountAmount = (string) ($payload['discount_amount'] ?? '0.0000');
        $taxAmount = (string) ($payload['tax_amount'] ?? '0.0000');
        $tagIds = is_array($payload['tag_ids'] ?? null)
            ? $payload['tag_ids']
            : (is_array($payload['tags'] ?? null) ? $payload['tags'] : []);

        return DB::transaction(function () use (
            $company,
            $actor,
            $branch,
            $contact,
            $payload,
            $items,
            $expenseAccountId,
            $billDate,
            $dueDate,
            $discountAmount,
            $taxAmount,
            $tagIds,
        ): PurchaseBill {
            $preparedLines = $this->prepareBillLines($company, $items);
            $totals = $this->calculateTotals($preparedLines, $discountAmount, $taxAmount);

            $bill = PurchaseBill::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $company->getKey(),
                    'branch_id' => $branch->getKey(),
                    'contact_id' => $contact->getKey(),
                    'purchase_order_id' => isset($payload['purchase_order_id']) ? (int) $payload['purchase_order_id'] : null,
                    'bill_number' => filled($payload['bill_number'] ?? null)
                        ? trim((string) $payload['bill_number'])
                        : $this->generateBillNumber(),
                    'supplier_invoice_number' => filled($payload['supplier_invoice_number'] ?? null)
                        ? trim((string) $payload['supplier_invoice_number'])
                        : null,
                    'bill_date' => $billDate->toDateString(),
                    'due_date' => $dueDate->toDateString(),
                    'status' => PurchaseBillStatus::Unpaid,
                    'subtotal' => $totals['subtotal'],
                    'discount_amount' => $totals['discount_amount'],
                    'tax_amount' => $totals['tax_amount'],
                    'grand_total' => $totals['grand_total'],
                    'paid_amount' => '0.0000',
                    'expense_account_id' => $expenseAccountId,
                    'notes' => filled($payload['notes'] ?? null) ? trim((string) $payload['notes']) : null,
                    'created_by' => $actor?->getKey(),
                ]);

            $inventoryActive = $company->hasActiveModule('inventory');
            $inventoryGrossTotal = '0.0000';
            $nonInventoryGrossTotal = '0.0000';

            foreach ($preparedLines as $line) {
                PurchaseBillItem::query()->create([
                    'purchase_bill_id' => $bill->getKey(),
                    'product_variant_id' => $line['product_variant_id'],
                    'item_name' => $line['item_name'],
                    'unit' => $line['unit'],
                    'quantity' => $line['quantity'],
                    'unit_cost' => $line['unit_cost'],
                    'subtotal' => $line['subtotal'],
                ]);

                if ($inventoryActive && $line['variant'] instanceof ProductVariant && $line['track_stock']) {
                    /** Record inbound stock and recalculate moving weighted average cost via bcmath. */
                    $this->stockMovementService->recordStockIn(
                        company: $company,
                        branch: $branch,
                        variant: $line['variant'],
                        quantity: bcadd($line['quantity'], '0', 2),
                        unitCost: $line['unit_cost'],
                        referenceType: PurchaseBill::class,
                        referenceId: (int) $bill->getKey(),
                        notes: 'Pembelian '.$bill->bill_number,
                        updateAverageCost: true,
                    );

                    $inventoryGrossTotal = bcadd($inventoryGrossTotal, $line['subtotal'], self::MONEY_SCALE);
                } else {
                    $nonInventoryGrossTotal = bcadd($nonInventoryGrossTotal, $line['subtotal'], self::MONEY_SCALE);
                }
            }

            if ($tagIds !== []) {
                $bill->syncCompanyTags($tagIds, dispatchEvent: false);
            }

            $resolvedTagIds = $bill->tags()
                ->withoutGlobalScope('company')
                ->pluck('tags.id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($company->hasActiveModule('accounting') && bccomp($totals['grand_total'], '0.0000', self::MONEY_SCALE) > 0) {
                $this->postPurchaseBillJournal(
                    company: $company,
                    bill: $bill,
                    branch: $branch,
                    actor: $actor,
                    inventoryGrossTotal: $inventoryGrossTotal,
                    nonInventoryGrossTotal: $nonInventoryGrossTotal,
                    discountAmount: $totals['discount_amount'],
                    taxAmount: $totals['tax_amount'],
                    grandTotal: $totals['grand_total'],
                    tagIds: $resolvedTagIds,
                );
            }

            return $bill->load(['items', 'tags', 'branch', 'contact', 'payments']);
        });
    }

    /**
     * Record a partial or full payment against an open Purchase Bill and post a balanced AP settlement journal when accounting is active.
     *
     * @param  array<string, mixed>  $payload
     */
    public function recordPayment(PurchaseBill $bill, ?User $actor, array $payload): PurchasePayment
    {
        return DB::transaction(function () use ($bill, $actor, $payload): PurchasePayment {
            $lockedBill = PurchaseBill::query()
                ->withoutGlobalScope('company')
                ->whereKey($bill->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedBill instanceof PurchaseBill) {
                throw new DomainException('Tagihan pembelian tidak ditemukan.');
            }

            if ($lockedBill->status === PurchaseBillStatus::Paid) {
                throw new DomainException('Tagihan pembelian ini sudah lunas.');
            }

            if ($lockedBill->status === PurchaseBillStatus::Cancelled) {
                throw new DomainException('Tagihan pembelian yang dibatalkan tidak dapat dibayar.');
            }

            $company = Company::query()->findOrFail($lockedBill->company_id);

            if ($actor instanceof User && ! $actor->hasCompanyPermission($company, CompanyPermission::RecordPurchasePayments)) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk mencatat pembayaran utang pembelian.');
            }

            $amount = $this->normalizePositiveDecimal((string) ($payload['amount'] ?? '0'), 'amount');
            $remaining = $lockedBill->remainingAmount();

            if (bccomp($amount, $remaining, self::MONEY_SCALE) > 0) {
                throw new DomainException("Nominal pembayaran ({$amount}) melebihi sisa utang ({$remaining}).");
            }

            $paymentDate = $this->normalizeDate($payload['payment_date'] ?? now());
            $paymentMethod = trim((string) ($payload['payment_method'] ?? 'bank_transfer'));
            if (! array_key_exists($paymentMethod, PurchasePayment::METHOD_OPTIONS)) {
                $paymentMethod = 'bank_transfer';
            }

            $paymentAccountId = isset($payload['payment_account_id']) && $payload['payment_account_id'] !== '' && $payload['payment_account_id'] !== null
                ? (int) $payload['payment_account_id']
                : null;

            $accountingActive = $company->hasActiveModule('accounting');
            $paymentAccount = null;

            if ($accountingActive) {
                if ($paymentAccountId !== null) {
                    $paymentAccount = Account::query()
                        ->withoutGlobalScope('company')
                        ->where('company_id', $company->getKey())
                        ->where('is_cash_bank', true)
                        ->find($paymentAccountId);

                    if (! $paymentAccount instanceof Account) {
                        throw new InvalidArgumentException('Akun Kas / Bank tidak valid atau tidak dimiliki perusahaan ini.');
                    }
                } else {
                    $fallbackCode = $paymentMethod === 'cash' ? '1101' : '1102';
                    $accounts = $this->resolveSystemAccounts($company);
                    $paymentAccount = $accounts[$fallbackCode];
                    $paymentAccountId = (int) $paymentAccount->getKey();
                }
            } elseif ($paymentAccountId !== null) {
                $validAccount = Account::query()
                    ->withoutGlobalScope('company')
                    ->where('company_id', $company->getKey())
                    ->whereKey($paymentAccountId)
                    ->exists();

                if (! $validAccount) {
                    throw new InvalidArgumentException('Akun pembayaran tidak termasuk dalam perusahaan ini.');
                }
            }

            $payment = PurchasePayment::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $company->getKey(),
                    'purchase_bill_id' => $lockedBill->getKey(),
                    'payment_number' => filled($payload['payment_number'] ?? null)
                        ? trim((string) $payload['payment_number'])
                        : $this->generatePaymentNumber(),
                    'payment_date' => $paymentDate->toDateString(),
                    'amount' => $amount,
                    'payment_account_id' => $paymentAccountId,
                    'payment_method' => $paymentMethod,
                    'reference_number' => filled($payload['reference_number'] ?? null)
                        ? trim((string) $payload['reference_number'])
                        : null,
                    'notes' => filled($payload['notes'] ?? null) ? trim((string) $payload['notes']) : null,
                    'created_by' => $actor?->getKey(),
                ]);

            $newPaidAmount = bcadd((string) $lockedBill->paid_amount, $amount, self::MONEY_SCALE);
            $totalSettled = bcadd($newPaidAmount, (string) ($lockedBill->returned_credit_amount ?? '0.0000'), self::MONEY_SCALE);
            $newStatus = bccomp($totalSettled, (string) $lockedBill->grand_total, self::MONEY_SCALE) >= 0
                ? PurchaseBillStatus::Paid
                : PurchaseBillStatus::Partial;

            $lockedBill->update([
                'paid_amount' => $newPaidAmount,
                'status' => $newStatus,
            ]);

            if ($accountingActive && $paymentAccount instanceof Account) {
                $systemAccounts = $this->resolveSystemAccounts($company);
                $apAccountId = (int) $systemAccounts['2101']->getKey();
                $branch = Branch::query()->withoutGlobalScope('company')->find($lockedBill->branch_id);
                $billTagIds = $lockedBill->tags()
                    ->withoutGlobalScope('company')
                    ->pluck('tags.id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();

                $this->journalPostingService->createAndPostJournal(
                    company: $company,
                    journalDate: $paymentDate->toDateString(),
                    description: 'Pembayaran utang '.$lockedBill->bill_number.' ('.$payment->payment_number.')',
                    items: [
                        [
                            'account_id' => $apAccountId,
                            'debit' => $amount,
                            'credit' => '0.0000',
                            'memo' => 'Pelunasan Utang Usaha '.$lockedBill->bill_number,
                        ],
                        [
                            'account_id' => (int) $paymentAccount->getKey(),
                            'debit' => '0.0000',
                            'credit' => $amount,
                            'memo' => 'Pembayaran via '.$paymentAccount->name,
                        ],
                    ],
                    branch: $branch,
                    createdBy: $actor,
                    referenceType: PurchasePayment::class,
                    referenceId: (int) $payment->getKey(),
                    tagIds: $billTagIds,
                );
            }

            return $payment->load(['purchaseBill', 'paymentAccount']);
        });
    }

    /**
     * Cancel an unpaid Purchase Bill, safely reversing inbound stock movements and voiding its AP journal.
     */
    public function cancelBill(PurchaseBill $bill, ?User $actor = null, ?string $reason = null): PurchaseBill
    {
        return DB::transaction(function () use ($bill, $actor, $reason): PurchaseBill {
            $lockedBill = PurchaseBill::query()
                ->withoutGlobalScope('company')
                ->whereKey($bill->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedBill instanceof PurchaseBill) {
                throw new DomainException('Tagihan pembelian tidak ditemukan.');
            }

            if ($lockedBill->status === PurchaseBillStatus::Cancelled) {
                throw new DomainException('Tagihan pembelian ini sudah dibatalkan.');
            }

            if (bccomp((string) $lockedBill->paid_amount, '0.0000', self::MONEY_SCALE) > 0) {
                throw new DomainException('Tagihan pembelian yang sudah memiliki pembayaran tidak dapat dibatalkan.');
            }

            $company = Company::query()->findOrFail($lockedBill->company_id);

            if ($actor instanceof User && ! $actor->hasCompanyPermission($company, CompanyPermission::RecordPurchasePayments)) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk membatalkan tagihan pembelian.');
            }

            $branch = Branch::query()->withoutGlobalScope('company')->find($lockedBill->branch_id);

            /** Reverse any inbound stock movements previously created by this Purchase Bill. */
            if ($company->hasActiveModule('inventory') && $branch instanceof Branch) {
                $inboundMovements = StockMovement::query()
                    ->withoutGlobalScope('company')
                    ->where('company_id', $company->getKey())
                    ->where('reference_type', PurchaseBill::class)
                    ->where('reference_id', $lockedBill->getKey())
                    ->get();

                foreach ($inboundMovements as $movement) {
                    $qtyToReverse = bcadd((string) $movement->qty_change, '0', 2);
                    if (bccomp($qtyToReverse, '0.00', 2) <= 0) {
                        continue;
                    }

                    $variant = ProductVariant::query()->withoutGlobalScope('company')->find($movement->product_variant_id);
                    if ($variant instanceof ProductVariant) {
                        $this->stockMovementService->recordStockOut(
                            company: $company,
                            branch: $branch,
                            variant: $variant,
                            quantity: $qtyToReverse,
                            referenceType: PurchaseBill::class,
                            referenceId: (int) $lockedBill->getKey(),
                            notes: 'Pembatalan '.$lockedBill->bill_number,
                        );
                    }
                }
            }

            /** Void posted AP journals originating from this Purchase Bill via JournalPostingService. */
            if ($company->hasActiveModule('accounting')) {
                $postedJournals = Journal::query()
                    ->withoutGlobalScope('company')
                    ->where('company_id', $company->getKey())
                    ->where('reference_type', PurchaseBill::class)
                    ->where('reference_id', $lockedBill->getKey())
                    ->where('status', JournalStatus::Posted->value)
                    ->get();

                foreach ($postedJournals as $journal) {
                    $this->journalPostingService->voidJournal(
                        journal: $journal,
                        voidedBy: $actor,
                        reason: $reason ?? 'Pembatalan tagihan pembelian '.$lockedBill->bill_number,
                    );
                }
            }

            $notesSuffix = filled($reason) ? "\n[Dibatalkan]: ".trim((string) $reason) : '';
            $lockedBill->update([
                'status' => PurchaseBillStatus::Cancelled,
                'notes' => trim(((string) ($lockedBill->notes ?? '')).$notesSuffix) ?: null,
            ]);

            return $lockedBill->refresh();
        });
    }

    /**
     * Post balanced Debit Inventory/Expense (+ Input Tax) and Credit Accounts Payable journal entry.
     *
     * @param  list<int>  $tagIds
     */
    private function postPurchaseBillJournal(
        Company $company,
        PurchaseBill $bill,
        Branch $branch,
        ?User $actor,
        string $inventoryGrossTotal,
        string $nonInventoryGrossTotal,
        string $discountAmount,
        string $taxAmount,
        string $grandTotal,
        array $tagIds,
    ): void {
        $systemAccounts = $this->resolveSystemAccounts($company);
        $inventoryAccountId = (int) $systemAccounts['1201']->getKey();
        $expenseAccountId = $bill->expense_account_id !== null
            ? (int) $bill->expense_account_id
            : (int) $systemAccounts['6102']->getKey();
        $apAccountId = (int) $systemAccounts['2101']->getKey();

        $grossCombined = bcadd($inventoryGrossTotal, $nonInventoryGrossTotal, self::MONEY_SCALE);
        $netBeforeTax = bcsub($grandTotal, $taxAmount, self::MONEY_SCALE);

        if (bccomp($inventoryGrossTotal, '0.0000', self::MONEY_SCALE) > 0 && bccomp($nonInventoryGrossTotal, '0.0000', self::MONEY_SCALE) === 0) {
            $inventoryDebit = $netBeforeTax;
            $expenseDebit = '0.0000';
        } elseif (bccomp($inventoryGrossTotal, '0.0000', self::MONEY_SCALE) === 0) {
            $inventoryDebit = '0.0000';
            $expenseDebit = $netBeforeTax;
        } else {
            /** Allocate discount proportionally while guaranteeing exact bcmath sum equality. */
            $invDiscountShare = bccomp($grossCombined, '0.0000', self::MONEY_SCALE) > 0
                ? bcdiv(bcmul($discountAmount, $inventoryGrossTotal, self::MONEY_SCALE), $grossCombined, self::MONEY_SCALE)
                : '0.0000';
            $inventoryDebit = bcsub($inventoryGrossTotal, $invDiscountShare, self::MONEY_SCALE);
            if (bccomp($inventoryDebit, '0.0000', self::MONEY_SCALE) < 0) {
                $inventoryDebit = '0.0000';
            }
            $expenseDebit = bcsub($netBeforeTax, $inventoryDebit, self::MONEY_SCALE);
        }

        $journalLines = [];

        if (bccomp($inventoryDebit, '0.0000', self::MONEY_SCALE) > 0) {
            $journalLines[] = [
                'account_id' => $inventoryAccountId,
                'debit' => $inventoryDebit,
                'credit' => '0.0000',
                'memo' => 'Persediaan masuk '.$bill->bill_number,
            ];
        }

        if (bccomp($expenseDebit, '0.0000', self::MONEY_SCALE) > 0) {
            $journalLines[] = [
                'account_id' => $expenseAccountId,
                'debit' => $expenseDebit,
                'credit' => '0.0000',
                'memo' => 'Pembelian / beban '.$bill->bill_number,
            ];
        }

        if (bccomp($taxAmount, '0.0000', self::MONEY_SCALE) > 0) {
            $inputTaxAccount = $this->resolveOrCreateInputTaxAccount($company);
            $journalLines[] = [
                'account_id' => (int) $inputTaxAccount->getKey(),
                'debit' => $taxAmount,
                'credit' => '0.0000',
                'memo' => 'PPN Masukan '.$bill->bill_number,
            ];
        }

        $journalLines[] = [
            'account_id' => $apAccountId,
            'debit' => '0.0000',
            'credit' => $grandTotal,
            'memo' => 'Utang Usaha '.$bill->bill_number,
        ];

        if (count($journalLines) < 2) {
            return;
        }

        $this->journalPostingService->createAndPostJournal(
            company: $company,
            journalDate: $bill->bill_date->toDateString(),
            description: 'Tagihan pembelian '.$bill->bill_number,
            items: $journalLines,
            branch: $branch,
            createdBy: $actor,
            referenceType: PurchaseBill::class,
            referenceId: (int) $bill->getKey(),
            tagIds: $tagIds,
        );
    }

    /**
     * Resolve or lazily provision Input VAT (1105 - PPN Masukan) strictly when a bill includes positive tax.
     */
    private function resolveOrCreateInputTaxAccount(Company $company): Account
    {
        return Account::query()
            ->withoutGlobalScope('company')
            ->firstOrCreate(
                [
                    'company_id' => $company->getKey(),
                    'code' => '1105',
                ],
                [
                    'name' => 'PPN Masukan',
                    'type' => AccountType::Asset,
                    'normal_balance' => NormalBalance::Debit,
                    'is_system' => false,
                    'is_cash_bank' => false,
                ],
            );
    }

    /**
     * Resolve required standard COA accounts, provisioning defaults first if absent.
     *
     * @return array<string, Account>
     */
    private function resolveSystemAccounts(Company $company): array
    {
        $codes = ['1101', '1102', '1201', '2101', '6102'];

        $accounts = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->whereIn('code', $codes)
            ->get()
            ->keyBy('code');

        if ($accounts->count() < count($codes)) {
            $this->seedDefaultAccountsAction->execute($company);

            $accounts = Account::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->whereIn('code', $codes)
                ->get()
                ->keyBy('code');
        }

        $resolved = [];
        foreach ($codes as $code) {
            $resolved[$code] = $accounts->get($code);
        }

        return $resolved;
    }

    /**
     * Validate and normalize line items for a Purchase Bill supporting both catalog variants and free-text non-stock items.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array{
     *     product_variant_id: int|null,
     *     variant: ProductVariant|null,
     *     track_stock: bool,
     *     item_name: string,
     *     unit: string,
     *     quantity: string,
     *     unit_cost: string,
     *     subtotal: string
     * }>
     */
    private function prepareBillLines(Company $company, array $items): array
    {
        $prepared = [];

        foreach ($items as $row) {
            $variant = null;
            $variantId = isset($row['product_variant_id']) && $row['product_variant_id'] !== '' && $row['product_variant_id'] !== null
                ? (int) $row['product_variant_id']
                : null;

            if ($variantId !== null) {
                $variant = ProductVariant::query()
                    ->withoutGlobalScope('company')
                    ->with(['product' => static fn ($q) => $q->withoutGlobalScope('company')])
                    ->where('company_id', $company->getKey())
                    ->whereKey($variantId)
                    ->first();

                if (! $variant instanceof ProductVariant || $variant->product === null) {
                    throw new DomainException('Varian produk tidak ditemukan atau bukan milik perusahaan ini.');
                }
            }

            $quantity = $this->normalizePositiveDecimal((string) ($row['quantity'] ?? '0'), 'quantity');
            $rawCost = isset($row['unit_cost']) && $row['unit_cost'] !== null && trim((string) $row['unit_cost']) !== ''
                ? (string) $row['unit_cost']
                : ($variant instanceof ProductVariant ? (string) $variant->cost_price : '0');
            $unitCost = $this->normalizeNonNegativeDecimal($rawCost, 'unit_cost');
            $subtotal = bcmul($quantity, $unitCost, self::MONEY_SCALE);

            $itemName = filled($row['item_name'] ?? null)
                ? trim((string) $row['item_name'])
                : ($variant instanceof ProductVariant
                    ? trim((string) $variant->product->name).(trim((string) $variant->name) !== '' ? ' - '.trim((string) $variant->name) : '')
                    : '');

            if ($itemName === '') {
                throw new InvalidArgumentException('Nama item pembelian wajib diisi jika tidak memilih produk katalog.');
            }

            $unit = filled($row['unit'] ?? null)
                ? trim((string) $row['unit'])
                : ($variant instanceof ProductVariant ? $variant->unit->value : 'pcs');

            $prepared[] = [
                'product_variant_id' => $variant?->getKey() !== null ? (int) $variant->getKey() : null,
                'variant' => $variant,
                'track_stock' => $variant instanceof ProductVariant && (bool) $variant->product->track_stock,
                'item_name' => Str::limit($itemName, 255, ''),
                'unit' => Str::limit($unit, 32, ''),
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'subtotal' => $subtotal,
            ];
        }

        return $prepared;
    }

    /**
     * Normalize date inputs to Carbon instances.
     */
    private function normalizeDate(mixed $date): Carbon
    {
        return $date instanceof CarbonInterface
            ? Carbon::instance($date)
            : Carbon::parse((string) $date);
    }

    /**
     * Validate numeric decimal syntax and enforce strictly positive values at scale 4.
     */
    private function normalizePositiveDecimal(string $value, string $field): string
    {
        $normalized = $this->normalizeNonNegativeDecimal($value, $field);

        if (bccomp($normalized, '0.0000', self::MONEY_SCALE) <= 0) {
            throw new InvalidArgumentException("Field {$field} harus lebih besar dari nol.");
        }

        return $normalized;
    }

    /**
     * Validate numeric decimal syntax and enforce non-negative values at scale 4.
     */
    private function normalizeNonNegativeDecimal(string $value, string $field): string
    {
        $trimmed = trim($value);

        if (! preg_match('/^-?\d+(\.\d+)?$/', $trimmed)) {
            throw new InvalidArgumentException("Format angka desimal tidak valid untuk {$field}.");
        }

        $normalized = bcadd($trimmed, '0', self::MONEY_SCALE);

        if (bccomp($normalized, '0.0000', self::MONEY_SCALE) < 0) {
            throw new InvalidArgumentException("Field {$field} tidak boleh bernilai negatif.");
        }

        return $normalized;
    }

    /**
     * Generate a unique Purchase Bill number prefixed with BILL-.
     */
    private function generateBillNumber(): string
    {
        return 'BILL-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
    }

    /**
     * Generate a unique Purchase Payment number prefixed with PAY-AP-.
     */
    private function generatePaymentNumber(): string
    {
        return 'PAY-AP-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
    }
}

