<?php

declare(strict_types=1);

namespace Modules\Transaction\Services;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Accounting\Actions\SeedDefaultAccountsAction;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Enums\NormalBalance;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Core\Models\Branch;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Services\StockMovementService;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Enums\ReturnSettlementMethod;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderItem;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Models\SalesReturn;
use Modules\Transaction\Models\SalesReturnItem;

/**
 * Processes Sales Returns atomically with anti over-return checks, AR credit reduction or cash refund, conditional Stock-In, and balanced journals.
 */
class SalesReturnService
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
     * Return remaining returnable quantities keyed by order_item_id for the given Order using bcmath.
     *
     * @return array<int, string>
     */
    public function getRemainingReturnableQuantities(Order $order): array
    {
        $orderItems = OrderItem::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $order->getKey())
            ->get();

        $returnedByItem = $this->sumReturnedQuantitiesByOrderItem((int) $order->getKey());
        $remaining = [];

        foreach ($orderItems as $item) {
            $orderedQty = bcadd((string) $item->qty, '0', self::SCALE);
            $alreadyReturned = $returnedByItem[(int) $item->getKey()] ?? '0.0000';
            $left = bcsub($orderedQty, $alreadyReturned, self::SCALE);
            $remaining[(int) $item->getKey()] = bccomp($left, '0.0000', self::SCALE) > 0 ? $left : '0.0000';
        }

        return $remaining;
    }

    /**
     * Create a Sales Return against an active Order with pessimistic locking, stock restoration, and conditional journal posting.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createReturn(Company $company, Order $order, ?User $actor, array $payload): SalesReturn
    {
        $rawItems = is_array($payload['items'] ?? null) ? array_values($payload['items']) : [];
        if ($rawItems === []) {
            throw new InvalidArgumentException('Retur penjualan harus memiliki minimal satu item.');
        }

        $rawMethod = $payload['settlement_method'] ?? ReturnSettlementMethod::CreditBalance->value;
        $settlementMethod = $rawMethod instanceof ReturnSettlementMethod
            ? $rawMethod
            : ReturnSettlementMethod::tryFrom((string) $rawMethod);

        if (! $settlementMethod instanceof ReturnSettlementMethod) {
            throw new InvalidArgumentException('Metode penyelesaian retur penjualan tidak valid.');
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
            $order,
            $actor,
            $payload,
            $rawItems,
            $settlementMethod,
            $returnDate,
            $reason,
            $returnNumber,
            $hasExplicitTagOverride,
            $explicitTagIds,
        ): SalesReturn {
            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder instanceof Order || (int) $lockedOrder->company_id !== (int) $company->getKey()) {
                throw new DomainException('Tagihan penjualan tidak ditemukan atau bukan milik perusahaan ini.');
            }

            if ($lockedOrder->order_status === OrderStatus::Cancelled) {
                throw new DomainException('Tagihan penjualan yang dibatalkan tidak dapat diretur.');
            }

            $branch = Branch::query()->withoutGlobalScope('company')->find($lockedOrder->branch_id);
            if (! $branch instanceof Branch) {
                throw new DomainException('Cabang asal transaksi tidak ditemukan.');
            }

            $orderItemsById = OrderItem::query()
                ->withoutGlobalScope('company')
                ->with(['variant' => static fn ($q) => $q->withoutGlobalScope('company')->with(['product' => static fn ($pq) => $pq->withoutGlobalScope('company')])])
                ->where('order_id', $lockedOrder->getKey())
                ->get()
                ->keyBy('id');

            $alreadyReturnedByItem = $this->sumReturnedQuantitiesByOrderItem((int) $lockedOrder->getKey());

            $seenOrderItemIds = [];
            $preparedLines = [];
            $totalAmount = '0.0000';
            $totalReturnedCogs = '0.0000';
            $inventoryActive = $company->hasActiveModule('inventory');

            foreach ($rawItems as $row) {
                $orderItemId = (int) ($row['order_item_id'] ?? 0);
                if ($orderItemId <= 0 || in_array($orderItemId, $seenOrderItemIds, true)) {
                    throw new InvalidArgumentException('Setiap baris retur penjualan harus merujuk item tagihan yang unik.');
                }

                $seenOrderItemIds[] = $orderItemId;

                /** @var OrderItem|null $orderItem */
                $orderItem = $orderItemsById->get($orderItemId);
                if (! $orderItem instanceof OrderItem) {
                    throw new DomainException('Item tagihan penjualan tidak ditemukan pada transaksi ini.');
                }

                $returnQty = $this->normalizePositiveDecimal((string) ($row['quantity'] ?? '0'), 'quantity');
                $orderedQty = bcadd((string) $orderItem->qty, '0', self::SCALE);
                $previouslyReturned = $alreadyReturnedByItem[$orderItemId] ?? '0.0000';
                $remainingReturnable = bcsub($orderedQty, $previouslyReturned, self::SCALE);

                if (bccomp($returnQty, $remainingReturnable, self::SCALE) > 0) {
                    throw new DomainException("Kuantitas retur ({$returnQty}) untuk {$orderItem->item_name_snapshot} melebihi sisa yang dapat diretur ({$remainingReturnable}).");
                }

                $effectiveUnitPrice = bccomp((string) $orderItem->discount_amount, '0.0000', self::SCALE) > 0 && bccomp($orderedQty, '0.0000', self::SCALE) > 0
                    ? bcdiv((string) $orderItem->subtotal, $orderedQty, self::SCALE)
                    : bcadd((string) $orderItem->unit_price, '0', self::SCALE);

                $lineSubtotal = bcmul($returnQty, $effectiveUnitPrice, self::SCALE);
                $totalAmount = bcadd($totalAmount, $lineSubtotal, self::SCALE);

                $variant = $orderItem->variant;
                $isStockTracked = $variant instanceof ProductVariant && $variant->product !== null && (bool) $variant->product->track_stock;

                if ($inventoryActive && $isStockTracked) {
                    $lineCogs = bcmul($returnQty, bcadd((string) $orderItem->cost_price_snapshot, '0', self::SCALE), self::SCALE);
                    if (bccomp($lineCogs, '0.0000', self::SCALE) > 0) {
                        $totalReturnedCogs = bcadd($totalReturnedCogs, $lineCogs, self::SCALE);
                    }
                }

                $preparedLines[] = [
                    'order_item' => $orderItem,
                    'variant' => $variant,
                    'track_stock' => $isStockTracked,
                    'quantity' => $returnQty,
                    'unit_price' => $effectiveUnitPrice,
                    'subtotal' => $lineSubtotal,
                ];
            }

            if (bccomp($totalAmount, '0.0000', self::SCALE) <= 0) {
                throw new DomainException('Total nilai retur penjualan harus lebih besar dari nol.');
            }

            $paidSum = $this->sumPaidOrderPayments((int) $lockedOrder->getKey());
            $existingReturnedCredit = bcadd((string) ($lockedOrder->returned_credit_amount ?? '0.0000'), '0', self::SCALE);
            $remainingUnpaid = bcsub(
                bcadd((string) $lockedOrder->grand_total, '0', self::SCALE),
                bcadd($paidSum, $existingReturnedCredit, self::SCALE),
                self::SCALE,
            );
            if (bccomp($remainingUnpaid, '0.0000', self::SCALE) < 0) {
                $remainingUnpaid = '0.0000';
            }

            $accountingActive = $company->hasActiveModule('accounting');
            $refundAccount = null;
            $refundAccountId = isset($payload['refund_account_id']) && $payload['refund_account_id'] !== '' && $payload['refund_account_id'] !== null
                ? (int) $payload['refund_account_id']
                : null;

            if ($settlementMethod === ReturnSettlementMethod::CreditBalance) {
                if (bccomp($totalAmount, $remainingUnpaid, self::SCALE) > 0) {
                    throw new DomainException("Nilai retur Potong Piutang ({$totalAmount}) melebihi sisa piutang tagihan ({$remainingUnpaid}).");
                }

                $newReturnedCredit = bcadd($existingReturnedCredit, $totalAmount, self::SCALE);
                $newRemaining = bcsub($remainingUnpaid, $totalAmount, self::SCALE);

                $orderUpdates = ['returned_credit_amount' => $newReturnedCredit];
                if (bccomp($newRemaining, '0.0000', self::SCALE) <= 0) {
                    $orderUpdates['payment_status'] = bccomp($paidSum, '0.0000', self::SCALE) > 0
                        ? PaymentStatus::Paid
                        : PaymentStatus::Refunded;
                }

                $lockedOrder->update($orderUpdates);
                $refundAccountId = null;
            } else {
                $alreadyCashRefunded = $this->sumCashRefundedOnOrder((int) $lockedOrder->getKey());
                $availableRefundableCash = bcsub($paidSum, $alreadyCashRefunded, self::SCALE);
                if (bccomp($availableRefundableCash, '0.0000', self::SCALE) < 0) {
                    $availableRefundableCash = '0.0000';
                }

                if (bccomp($totalAmount, $availableRefundableCash, self::SCALE) > 0) {
                    throw new DomainException("Nilai Pengembalian Kas/Bank ({$totalAmount}) melebihi jumlah pembayaran pelanggan yang dapat di-refund ({$availableRefundableCash}).");
                }

                if ($accountingActive) {
                    $refundAccount = $this->resolveRefundCashBankAccount($company, $refundAccountId);
                    $refundAccountId = (int) $refundAccount->getKey();
                } elseif ($refundAccountId !== null) {
                    $this->assertAccountBelongsToCompany($company, $refundAccountId);
                }

                $remainingRefundableAfter = bcsub($availableRefundableCash, $totalAmount, self::SCALE);
                if (bccomp($remainingRefundableAfter, '0.0000', self::SCALE) === 0 && bccomp($remainingUnpaid, '0.0000', self::SCALE) === 0) {
                    $lockedOrder->update(['payment_status' => PaymentStatus::Refunded]);
                }
            }

            $salesReturn = SalesReturn::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $company->getKey(),
                    'branch_id' => $branch->getKey(),
                    'order_id' => $lockedOrder->getKey(),
                    'contact_id' => $lockedOrder->contact_id,
                    'return_number' => $returnNumber,
                    'return_date' => $returnDate->toDateString(),
                    'settlement_method' => $settlementMethod,
                    'refund_account_id' => $refundAccountId,
                    'total_amount' => $totalAmount,
                    'reason' => $reason,
                    'created_by' => $actor?->getKey(),
                ]);

            foreach ($preparedLines as $line) {
                /** @var OrderItem $orderItem */
                $orderItem = $line['order_item'];
                /** @var ProductVariant|null $variant */
                $variant = $line['variant'];

                SalesReturnItem::query()->create([
                    'sales_return_id' => $salesReturn->getKey(),
                    'order_item_id' => $orderItem->getKey(),
                    'product_variant_id' => $variant?->getKey(),
                    'item_name' => $orderItem->item_name_snapshot,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'subtotal' => $line['subtotal'],
                ]);

                if ($inventoryActive && $line['track_stock'] && $variant instanceof ProductVariant) {
                    $this->stockMovementService->recordStockIn(
                        company: $company,
                        branch: $branch,
                        variant: $variant,
                        quantity: bcadd($line['quantity'], '0', 2),
                        unitCost: bcadd((string) $orderItem->cost_price_snapshot, '0', self::SCALE),
                        referenceType: SalesReturn::class,
                        referenceId: (int) $salesReturn->getKey(),
                        notes: 'Retur penjualan '.$salesReturn->return_number.' ('.$lockedOrder->order_number.')',
                        updateAverageCost: false,
                    );
                }
            }

            /** Inherit tags from originating Order unless explicitly overridden. */
            $tagIdsToSync = $hasExplicitTagOverride
                ? $explicitTagIds
                : $lockedOrder->tags()
                    ->withoutGlobalScope('company')
                    ->pluck('tags.id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();

            if ($tagIdsToSync !== []) {
                $salesReturn->syncCompanyTags($tagIdsToSync, dispatchEvent: false);
            }

            $resolvedTagIds = $salesReturn->tags()
                ->withoutGlobalScope('company')
                ->pluck('tags.id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($accountingActive) {
                $journalId = $this->postSalesReturnJournal(
                    company: $company,
                    salesReturn: $salesReturn,
                    order: $lockedOrder,
                    branch: $branch,
                    actor: $actor,
                    refundAccount: $refundAccount,
                    totalAmount: $totalAmount,
                    totalReturnedCogs: $totalReturnedCogs,
                    tagIds: $resolvedTagIds,
                );

                $salesReturn->update(['journal_entry_id' => $journalId]);
            }

            return $salesReturn->refresh()->load(['order', 'branch', 'contact', 'items', 'tags', 'journal', 'refundAccount']);
        });
    }

    /**
     * Post balanced Sales Return revenue contra, AR/Cash credit, and optional Inventory/COGS reversal lines.
     *
     * @param  list<int>  $tagIds
     */
    private function postSalesReturnJournal(
        Company $company,
        SalesReturn $salesReturn,
        Order $order,
        Branch $branch,
        ?User $actor,
        ?Account $refundAccount,
        string $totalAmount,
        string $totalReturnedCogs,
        array $tagIds,
    ): int {
        $accounts = $this->resolveSalesReturnAccounts($company);
        $salesReturnAccountId = (int) $accounts['4102']->getKey();
        $arAccountId = (int) $accounts['1104']->getKey();
        $inventoryAccountId = (int) $accounts['1201']->getKey();
        $cogsAccountId = (int) $accounts['5101']->getKey();

        $creditAccountId = $salesReturn->settlement_method === ReturnSettlementMethod::CashRefund && $refundAccount instanceof Account
            ? (int) $refundAccount->getKey()
            : $arAccountId;

        $creditMemo = $salesReturn->settlement_method === ReturnSettlementMethod::CashRefund && $refundAccount instanceof Account
            ? 'Pengembalian dana via '.$refundAccount->name
            : 'Pengurangan Piutang Usaha '.$order->order_number;

        $lines = [
            [
                'account_id' => $salesReturnAccountId,
                'debit' => $totalAmount,
                'credit' => '0.0000',
                'memo' => 'Retur penjualan '.$salesReturn->return_number,
            ],
            [
                'account_id' => $creditAccountId,
                'debit' => '0.0000',
                'credit' => $totalAmount,
                'memo' => $creditMemo,
            ],
        ];

        if (bccomp($totalReturnedCogs, '0.0000', self::SCALE) > 0) {
            $lines[] = [
                'account_id' => $inventoryAccountId,
                'debit' => $totalReturnedCogs,
                'credit' => '0.0000',
                'memo' => 'Pemulihan persediaan '.$salesReturn->return_number,
            ];
            $lines[] = [
                'account_id' => $cogsAccountId,
                'debit' => '0.0000',
                'credit' => $totalReturnedCogs,
                'memo' => 'Pembalikan HPP '.$salesReturn->return_number,
            ];
        }

        $journal = $this->journalPostingService->createAndPostJournal(
            company: $company,
            journalDate: $salesReturn->return_date->toDateString(),
            description: 'Retur penjualan '.$salesReturn->return_number.' ('.$order->order_number.')',
            items: $lines,
            branch: $branch,
            createdBy: $actor,
            referenceType: SalesReturn::class,
            referenceId: (int) $salesReturn->getKey(),
            tagIds: $tagIds,
        );

        return (int) $journal->getKey();
    }

    /**
     * Resolve required Sales Return COA accounts (1101, 1104, 1201, 4102, 5101) with safe fallback creation.
     *
     * @return array<string, Account>
     */
    private function resolveSalesReturnAccounts(Company $company): array
    {
        $codes = ['1101', '1104', '1201', '4102', '5101'];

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

        $fallbacks = [
            '1101' => ['name' => 'Kas', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => true],
            '1104' => ['name' => 'Piutang Usaha', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => false],
            '1201' => ['name' => 'Persediaan Barang', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => false],
            '4102' => ['name' => 'Retur Penjualan', 'type' => AccountType::Revenue, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => false],
            '5101' => ['name' => 'Harga Pokok Penjualan (HPP)', 'type' => AccountType::Expense, 'normal_balance' => NormalBalance::Debit, 'is_cash_bank' => false],
        ];

        $resolved = [];
        foreach ($codes as $code) {
            $account = $accounts->get($code);
            if (! $account instanceof Account) {
                $account = Account::query()
                    ->withoutGlobalScope('company')
                    ->firstOrCreate(
                        ['company_id' => $company->getKey(), 'code' => $code],
                        [
                            'name' => $fallbacks[$code]['name'],
                            'type' => $fallbacks[$code]['type'],
                            'normal_balance' => $fallbacks[$code]['normal_balance'],
                            'is_system' => true,
                            'is_cash_bank' => $fallbacks[$code]['is_cash_bank'],
                        ],
                    );
            }
            $resolved[$code] = $account;
        }

        return $resolved;
    }

    /**
     * Resolve and validate a Cash/Bank COA account for CashRefund settlement, defaulting to 1101 Kas when omitted.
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
                throw new InvalidArgumentException('Akun Kas / Bank pengembalian dana tidak valid atau bukan milik perusahaan ini.');
            }

            return $account;
        }

        return $this->resolveSalesReturnAccounts($company)['1101'];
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
            throw new InvalidArgumentException('Akun pengembalian dana tidak termasuk dalam perusahaan ini.');
        }
    }

    /**
     * Sum already returned quantities per order_item_id across previous Sales Returns using bcmath.
     *
     * @return array<int, string>
     */
    private function sumReturnedQuantitiesByOrderItem(int $orderId): array
    {
        $rows = SalesReturnItem::query()
            ->select(['trx_sales_return_items.order_item_id', 'trx_sales_return_items.quantity'])
            ->join('trx_sales_returns', 'trx_sales_returns.id', '=', 'trx_sales_return_items.sales_return_id')
            ->where('trx_sales_returns.order_id', $orderId)
            ->whereNotNull('trx_sales_return_items.order_item_id')
            ->get();

        $sums = [];
        foreach ($rows as $row) {
            $itemId = (int) $row->order_item_id;
            $sums[$itemId] = bcadd($sums[$itemId] ?? '0.0000', (string) $row->quantity, self::SCALE);
        }

        return $sums;
    }

    /**
     * Sum all confirmed Paid payments on the given Order using bcmath.
     */
    private function sumPaidOrderPayments(int $orderId): string
    {
        $amounts = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $orderId)
            ->where('status', PaymentTransactionStatus::Paid->value)
            ->pluck('amount');

        $total = '0.0000';
        foreach ($amounts as $amount) {
            $total = bcadd($total, (string) $amount, self::SCALE);
        }

        return $total;
    }

    /**
     * Sum total previous CashRefund sales return amounts recorded against the given Order.
     */
    private function sumCashRefundedOnOrder(int $orderId): string
    {
        $amounts = SalesReturn::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $orderId)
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
     * Generate a unique Sales Return reference number prefixed with RET-JUAL-.
     */
    private function generateReturnNumber(): string
    {
        return 'RET-JUAL-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
    }
}

