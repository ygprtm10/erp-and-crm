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
use Modules\Accounting\Models\Account;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Core\Models\Branch;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Services\StockMovementService;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Transaction\Enums\PurchaseBillStatus;
use Modules\Transaction\Enums\ReturnSettlementMethod;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Models\PurchaseBillItem;
use Modules\Transaction\Models\PurchaseReturn;
use Modules\Transaction\Models\PurchaseReturnItem;

/**
 * Processes Purchase Returns atomically with anti over-return checks, RBAC CashRefund enforcement, conditional Stock-Out, and balanced AP journals.
 */
class PurchaseReturnService
{
    private const SCALE = 4;

    /**
     * Inject Core inventory and Accounting services while maintaining strict module boundaries.
     */
    public function __construct(
        private readonly StockMovementService $stockMovementService,
        private readonly JournalPostingService $journalPostingService,
        private readonly SeedDefaultAccountsAction $seedDefaultAccountsAction,
    ) {}

    /**
     * Return remaining returnable quantities keyed by purchase_bill_item_id for the given PurchaseBill using bcmath.
     *
     * @return array<int, string>
     */
    public function getRemainingReturnableQuantities(PurchaseBill $bill): array
    {
        $billItems = PurchaseBillItem::query()
            ->where('purchase_bill_id', $bill->getKey())
            ->get();

        $returnedByItem = $this->sumReturnedQuantitiesByBillItem((int) $bill->getKey());
        $remaining = [];

        foreach ($billItems as $item) {
            $billedQty = bcadd((string) $item->quantity, '0', self::SCALE);
            $alreadyReturned = $returnedByItem[(int) $item->getKey()] ?? '0.0000';
            $left = bcsub($billedQty, $alreadyReturned, self::SCALE);
            $remaining[(int) $item->getKey()] = bccomp($left, '0.0000', self::SCALE) > 0 ? $left : '0.0000';
        }

        return $remaining;
    }

    /**
     * Create a Purchase Return against an active PurchaseBill with pessimistic locking, stock deduction, and conditional AP journal posting.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createReturn(Company $company, PurchaseBill $bill, ?User $actor, array $payload): PurchaseReturn
    {
        $rawItems = is_array($payload['items'] ?? null) ? array_values($payload['items']) : [];
        if ($rawItems === []) {
            throw new InvalidArgumentException('Retur pembelian harus memiliki minimal satu item.');
        }

        $rawMethod = $payload['settlement_method'] ?? ReturnSettlementMethod::CreditBalance->value;
        $settlementMethod = $rawMethod instanceof ReturnSettlementMethod
            ? $rawMethod
            : ReturnSettlementMethod::tryFrom((string) $rawMethod);

        if (! $settlementMethod instanceof ReturnSettlementMethod) {
            throw new InvalidArgumentException('Metode penyelesaian retur pembelian tidak valid.');
        }

        if ($settlementMethod === ReturnSettlementMethod::CashRefund
            && $actor instanceof User
            && ! $actor->hasCompanyPermission($company, CompanyPermission::RecordPurchasePayments)) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk mencatat Pengembalian Kas / Bank pada retur pembelian.');
        }

        $returnDate = $this->normalizeDate($payload['return_date'] ?? now());
        $reason = filled($payload['reason'] ?? null) ? trim((string) $payload['reason']) : null;
        $returnNumber = filled($payload['return_number'] ?? null)
            ? trim((string) $payload['return_number'])
            : $this->generateReturnNumber();

        $hasExplicitTagOverride = array_key_exists('tag_ids', $payload) || array_key_exists('tags', $payload);
        $explicitTagIds = is_array($payload['tag_ids'] ?? null)
            ? $payload['tag_ids']
            : (is_array($payload['tags'] ?? null) ? $payload['tags'] : []);

        return DB::transaction(function () use (
            $company,
            $bill,
            $actor,
            $payload,
            $rawItems,
            $settlementMethod,
            $returnDate,
            $reason,
            $returnNumber,
            $hasExplicitTagOverride,
            $explicitTagIds,
        ): PurchaseReturn {
            $lockedBill = PurchaseBill::query()
                ->withoutGlobalScope('company')
                ->whereKey($bill->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedBill instanceof PurchaseBill || (int) $lockedBill->company_id !== (int) $company->getKey()) {
                throw new DomainException('Tagihan pembelian tidak ditemukan atau bukan milik perusahaan ini.');
            }

            if ($lockedBill->status === PurchaseBillStatus::Cancelled) {
                throw new DomainException('Tagihan pembelian yang dibatalkan tidak dapat diretur.');
            }

            $branch = Branch::query()->withoutGlobalScope('company')->find($lockedBill->branch_id);
            if (! $branch instanceof Branch) {
                throw new DomainException('Cabang asal tagihan pembelian tidak ditemukan.');
            }

            $billItemsById = PurchaseBillItem::query()
                ->with(['variant' => static fn ($q) => $q->withoutGlobalScope('company')->with(['product' => static fn ($pq) => $pq->withoutGlobalScope('company')])])
                ->where('purchase_bill_id', $lockedBill->getKey())
                ->get()
                ->keyBy('id');

            $alreadyReturnedByItem = $this->sumReturnedQuantitiesByBillItem((int) $lockedBill->getKey());

            $seenBillItemIds = [];
            $preparedLines = [];
            $totalAmount = '0.0000';
            $inventoryReturnTotal = '0.0000';
            $nonInventoryReturnTotal = '0.0000';
            $inventoryActive = $company->hasActiveModule('inventory');

            foreach ($rawItems as $row) {
                $billItemId = (int) ($row['purchase_bill_item_id'] ?? 0);
                if ($billItemId <= 0 || in_array($billItemId, $seenBillItemIds, true)) {
                    throw new InvalidArgumentException('Setiap baris retur pembelian harus merujuk item tagihan yang unik.');
                }

                $seenBillItemIds[] = $billItemId;

                /** @var PurchaseBillItem|null $billItem */
                $billItem = $billItemsById->get($billItemId);
                if (! $billItem instanceof PurchaseBillItem) {
                    throw new DomainException('Item tagihan pembelian tidak ditemukan pada tagihan ini.');
                }

                $returnQty = $this->normalizePositiveDecimal((string) ($row['quantity'] ?? '0'), 'quantity');
                $billedQty = bcadd((string) $billItem->quantity, '0', self::SCALE);
                $previouslyReturned = $alreadyReturnedByItem[$billItemId] ?? '0.0000';
                $remainingReturnable = bcsub($billedQty, $previouslyReturned, self::SCALE);

                if (bccomp($returnQty, $remainingReturnable, self::SCALE) > 0) {
                    throw new DomainException("Kuantitas retur ({$returnQty}) untuk {$billItem->item_name} melebihi sisa yang dapat diretur ({$remainingReturnable}).");
                }

                $unitCost = bcadd((string) $billItem->unit_cost, '0', self::SCALE);
                $lineSubtotal = bcmul($returnQty, $unitCost, self::SCALE);
                $totalAmount = bcadd($totalAmount, $lineSubtotal, self::SCALE);

                $variant = $billItem->variant;
                $isStockTracked = $variant instanceof ProductVariant && $variant->product !== null && (bool) $variant->product->track_stock;

                if ($inventoryActive && $isStockTracked) {
                    $inventoryReturnTotal = bcadd($inventoryReturnTotal, $lineSubtotal, self::SCALE);
                } else {
                    $nonInventoryReturnTotal = bcadd($nonInventoryReturnTotal, $lineSubtotal, self::SCALE);
                }

                $preparedLines[] = [
                    'bill_item' => $billItem,
                    'variant' => $variant,
                    'track_stock' => $isStockTracked,
                    'quantity' => $returnQty,
                    'unit_cost' => $unitCost,
                    'subtotal' => $lineSubtotal,
                ];
            }

            if (bccomp($totalAmount, '0.0000', self::SCALE) <= 0) {
                throw new DomainException('Total nilai retur pembelian harus lebih besar dari nol.');
            }

            $accountingActive = $company->hasActiveModule('accounting');
            $refundAccount = null;
            $refundAccountId = isset($payload['refund_account_id']) && $payload['refund_account_id'] !== '' && $payload['refund_account_id'] !== null
                ? (int) $payload['refund_account_id']
                : null;

            if ($settlementMethod === ReturnSettlementMethod::CreditBalance) {
                $remainingAp = $lockedBill->remainingAmount();

                if (bccomp($totalAmount, $remainingAp, self::SCALE) > 0) {
                    throw new DomainException("Nilai retur Potong Utang ({$totalAmount}) melebihi sisa utang tagihan ({$remainingAp}).");
                }

                $newReturnedCredit = bcadd((string) ($lockedBill->returned_credit_amount ?? '0.0000'), $totalAmount, self::SCALE);
                $newRemainingAp = bcsub($remainingAp, $totalAmount, self::SCALE);

                $billUpdates = ['returned_credit_amount' => $newReturnedCredit];
                if (bccomp($newRemainingAp, '0.0000', self::SCALE) <= 0) {
                    $billUpdates['status'] = PurchaseBillStatus::Paid;
                }

                $lockedBill->update($billUpdates);
                $refundAccountId = null;
            } else {
                $paidAmount = bcadd((string) $lockedBill->paid_amount, '0', self::SCALE);
                $alreadyCashRefunded = $this->sumCashRefundedOnBill((int) $lockedBill->getKey());
                $availableRefundable = bcsub($paidAmount, $alreadyCashRefunded, self::SCALE);
                if (bccomp($availableRefundable, '0.0000', self::SCALE) < 0) {
                    $availableRefundable = '0.0000';
                }

                if (bccomp($totalAmount, $availableRefundable, self::SCALE) > 0) {
                    throw new DomainException("Nilai Pengembalian Kas/Bank ({$totalAmount}) melebihi nominal yang sudah dibayarkan ke supplier ({$availableRefundable}).");
                }

                if ($accountingActive) {
                    $refundAccount = $this->resolveRefundCashBankAccount($company, $refundAccountId);
                    $refundAccountId = (int) $refundAccount->getKey();
                } elseif ($refundAccountId !== null) {
                    $this->assertAccountBelongsToCompany($company, $refundAccountId);
                }
            }

            $purchaseReturn = PurchaseReturn::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $company->getKey(),
                    'branch_id' => $branch->getKey(),
                    'purchase_bill_id' => $lockedBill->getKey(),
                    'contact_id' => $lockedBill->contact_id,
                    'return_number' => $returnNumber,
                    'return_date' => $returnDate->toDateString(),
                    'settlement_method' => $settlementMethod,
                    'refund_account_id' => $refundAccountId,
                    'total_amount' => $totalAmount,
                    'reason' => $reason,
                    'created_by' => $actor?->getKey(),
                ]);

            foreach ($preparedLines as $line) {
                /** @var PurchaseBillItem $billItem */
                $billItem = $line['bill_item'];
                /** @var ProductVariant|null $variant */
                $variant = $line['variant'];

                PurchaseReturnItem::query()->create([
                    'purchase_return_id' => $purchaseReturn->getKey(),
                    'purchase_bill_item_id' => $billItem->getKey(),
                    'product_variant_id' => $variant?->getKey(),
                    'item_name' => $billItem->item_name,
                    'quantity' => $line['quantity'],
                    'unit_cost' => $line['unit_cost'],
                    'subtotal' => $line['subtotal'],
                ]);

                if ($inventoryActive && $line['track_stock'] && $variant instanceof ProductVariant) {
                    $this->stockMovementService->recordStockOut(
                        company: $company,
                        branch: $branch,
                        variant: $variant,
                        quantity: bcadd($line['quantity'], '0', 2),
                        referenceType: PurchaseReturn::class,
                        referenceId: (int) $purchaseReturn->getKey(),
                        notes: 'Retur pembelian '.$purchaseReturn->return_number.' ('.$lockedBill->bill_number.')',
                    );
                }
            }

            /** Inherit tags from originating PurchaseBill unless explicitly overridden. */
            $tagIdsToSync = $hasExplicitTagOverride
                ? $explicitTagIds
                : $lockedBill->tags()
                    ->withoutGlobalScope('company')
                    ->pluck('tags.id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();

            if ($tagIdsToSync !== []) {
                $purchaseReturn->syncCompanyTags($tagIdsToSync, dispatchEvent: false);
            }

            $resolvedTagIds = $purchaseReturn->tags()
                ->withoutGlobalScope('company')
                ->pluck('tags.id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($accountingActive) {
                $journalId = $this->postPurchaseReturnJournal(
                    company: $company,
                    purchaseReturn: $purchaseReturn,
                    bill: $lockedBill,
                    branch: $branch,
                    actor: $actor,
                    refundAccount: $refundAccount,
                    totalAmount: $totalAmount,
                    inventoryReturnTotal: $inventoryReturnTotal,
                    nonInventoryReturnTotal: $nonInventoryReturnTotal,
                    tagIds: $resolvedTagIds,
                );

                $purchaseReturn->update(['journal_entry_id' => $journalId]);
            }

            return $purchaseReturn->refresh()->load(['purchaseBill', 'branch', 'contact', 'items', 'tags', 'journal', 'refundAccount']);
        });
    }

    /**
     * Post balanced Purchase Return journal: Debit AP (2101) or Cash/Bank, Credit Inventory (1201) and/or Expense.
     *
     * @param  list<int>  $tagIds
     */
    private function postPurchaseReturnJournal(
        Company $company,
        PurchaseReturn $purchaseReturn,
        PurchaseBill $bill,
        Branch $branch,
        ?User $actor,
        ?Account $refundAccount,
        string $totalAmount,
        string $inventoryReturnTotal,
        string $nonInventoryReturnTotal,
        array $tagIds,
    ): int {
        $accounts = $this->resolvePurchaseReturnAccounts($company);
        $apAccountId = (int) $accounts['2101']->getKey();
        $inventoryAccountId = (int) $accounts['1201']->getKey();
        $expenseAccountId = $bill->expense_account_id !== null
            ? (int) $bill->expense_account_id
            : (int) $accounts['6102']->getKey();

        $debitAccountId = $purchaseReturn->settlement_method === ReturnSettlementMethod::CashRefund && $refundAccount instanceof Account
            ? (int) $refundAccount->getKey()
            : $apAccountId;

        $debitMemo = $purchaseReturn->settlement_method === ReturnSettlementMethod::CashRefund && $refundAccount instanceof Account
            ? 'Penerimaan refund supplier via '.$refundAccount->name
            : 'Pengurangan Utang Usaha '.$bill->bill_number;

        $lines = [
            [
                'account_id' => $debitAccountId,
                'debit' => $totalAmount,
                'credit' => '0.0000',
                'memo' => $debitMemo,
            ],
        ];

        if (bccomp($inventoryReturnTotal, '0.0000', self::SCALE) > 0) {
            $lines[] = [
                'account_id' => $inventoryAccountId,
                'debit' => '0.0000',
                'credit' => $inventoryReturnTotal,
                'memo' => 'Pengeluaran persediaan retur '.$purchaseReturn->return_number,
            ];
        }

        if (bccomp($nonInventoryReturnTotal, '0.0000', self::SCALE) > 0) {
            $lines[] = [
                'account_id' => $expenseAccountId,
                'debit' => '0.0000',
                'credit' => $nonInventoryReturnTotal,
                'memo' => 'Pengurangan beban pembelian '.$purchaseReturn->return_number,
            ];
        }

        $journal = $this->journalPostingService->createAndPostJournal(
            company: $company,
            journalDate: $purchaseReturn->return_date->toDateString(),
            description: 'Retur pembelian '.$purchaseReturn->return_number.' ('.$bill->bill_number.')',
            items: $lines,
            branch: $branch,
            createdBy: $actor,
            referenceType: PurchaseReturn::class,
            referenceId: (int) $purchaseReturn->getKey(),
            tagIds: $tagIds,
        );

        return (int) $journal->getKey();
    }

    /**
     * Resolve standard COA accounts needed for Purchase Return journals, seeding defaults when absent.
     *
     * @return array<string, Account>
     */
    private function resolvePurchaseReturnAccounts(Company $company): array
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
     * Resolve and validate a Cash/Bank COA account for CashRefund settlement, defaulting to 1102 Bank when omitted.
     */
    private function resolveRefundCashBankAccount(Company $company, ?int $accountId): Account
    {
        if ($accountId !== null) {
            $account = Account::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('is_cash_bank', true)
                ->find($accountId);

            if (! $account instanceof Account) {
                throw new InvalidArgumentException('Akun Kas / Bank penerima refund tidak valid atau bukan milik perusahaan ini.');
            }

            return $account;
        }

        return $this->resolvePurchaseReturnAccounts($company)['1102'];
    }

    /**
     * Verify an optional account ID belongs to the given company when Accounting module is inactive.
     */
    private function assertAccountBelongsToCompany(Company $company, int $accountId): void
    {
        $exists = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->whereKey($accountId)
            ->exists();

        if (! $exists) {
            throw new InvalidArgumentException('Akun refund tidak termasuk dalam perusahaan ini.');
        }
    }

    /**
     * Sum already returned quantities per purchase_bill_item_id across previous Purchase Returns using bcmath.
     *
     * @return array<int, string>
     */
    private function sumReturnedQuantitiesByBillItem(int $purchaseBillId): array
    {
        $rows = PurchaseReturnItem::query()
            ->select(['trx_purchase_return_items.purchase_bill_item_id', 'trx_purchase_return_items.quantity'])
            ->join('trx_purchase_returns', 'trx_purchase_returns.id', '=', 'trx_purchase_return_items.purchase_return_id')
            ->where('trx_purchase_returns.purchase_bill_id', $purchaseBillId)
            ->whereNotNull('trx_purchase_return_items.purchase_bill_item_id')
            ->get();

        $sums = [];
        foreach ($rows as $row) {
            $itemId = (int) $row->purchase_bill_item_id;
            $sums[$itemId] = bcadd($sums[$itemId] ?? '0.0000', (string) $row->quantity, self::SCALE);
        }

        return $sums;
    }

    /**
     * Sum total previous CashRefund purchase return amounts recorded against the given PurchaseBill.
     */
    private function sumCashRefundedOnBill(int $purchaseBillId): string
    {
        $amounts = PurchaseReturn::query()
            ->withoutGlobalScope('company')
            ->where('purchase_bill_id', $purchaseBillId)
            ->where('settlement_method', ReturnSettlementMethod::CashRefund->value)
            ->pluck('total_amount');

        $total = '0.0000';
        foreach ($amounts as $amount) {
            $total = bcadd($total, (string) $amount, self::SCALE);
        }

        return $total;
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
        $trimmed = trim($value);

        if (! preg_match('/^-?\d+(\.\d+)?$/', $trimmed)) {
            throw new InvalidArgumentException("Format angka desimal tidak valid untuk {$field}.");
        }

        $normalized = bcadd($trimmed, '0', self::SCALE);

        if (bccomp($normalized, '0.0000', self::SCALE) <= 0) {
            throw new InvalidArgumentException("Field {$field} harus lebih besar dari nol.");
        }

        return $normalized;
    }

    /**
     * Generate a unique Purchase Return reference number prefixed with RET-BELI-.
     */
    private function generateReturnNumber(): string
    {
        return 'RET-BELI-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
    }
}

