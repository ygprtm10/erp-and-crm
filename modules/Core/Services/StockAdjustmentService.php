<?php

declare(strict_types=1);

namespace Modules\Core\Services;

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
use Modules\Core\Enums\StockAdjustmentReason;
use Modules\Core\Enums\StockMovementType;
use Modules\Core\Models\Branch;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\StockAdjustment;
use Modules\Core\Models\StockAdjustmentItem;
use Modules\Core\Models\StockMovement;

/**
 * Executes atomic Stock Opname / Adjustment reconciliations with pessimistic locking, bcmath precision, and conditional Accounting journals.
 */
class StockAdjustmentService
{
    private const SCALE = 4;

    private const STOCK_SCALE = 2;

    /**
     * Inject Accounting services while respecting strict module boundaries.
     */
    public function __construct(
        private readonly JournalPostingService $journalPostingService,
        private readonly SeedDefaultAccountsAction $seedDefaultAccountsAction,
    ) {}

    /**
     * Record a Stock Opname / Adjustment atomically, updating inv_stocks, inv_stock_movements, Tags, and conditional Accounting journal.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createAdjustment(Company $company, ?User $actor, array $payload): StockAdjustment
    {
        if (! $company->hasActiveModule('inventory')) {
            throw new DomainException('Modul Inventori tidak aktif pada perusahaan ini.');
        }

        $branchId = (int) ($payload['branch_id'] ?? 0);
        $branch = Branch::query()->withoutGlobalScope('company')->find($branchId);

        if (! $branch instanceof Branch || (int) $branch->company_id !== (int) $company->getKey()) {
            throw new InvalidArgumentException('Cabang tidak valid atau tidak termasuk dalam perusahaan ini.');
        }

        $rawReason = $payload['reason'] ?? StockAdjustmentReason::Opname->value;
        $reason = $rawReason instanceof StockAdjustmentReason
            ? $rawReason
            : StockAdjustmentReason::tryFrom((string) $rawReason);

        if (! $reason instanceof StockAdjustmentReason) {
            throw new InvalidArgumentException('Alasan penyesuaian stok tidak valid.');
        }

        $rawItems = is_array($payload['items'] ?? null) ? array_values($payload['items']) : [];
        if ($rawItems === []) {
            throw new InvalidArgumentException('Penyesuaian stok harus memiliki minimal satu item produk.');
        }

        $adjustmentDate = $this->normalizeDate($payload['adjustment_date'] ?? now());
        $notes = filled($payload['notes'] ?? null) ? trim((string) $payload['notes']) : null;
        $tagIds = is_array($payload['tag_ids'] ?? null)
            ? $payload['tag_ids']
            : (is_array($payload['tags'] ?? null) ? $payload['tags'] : []);
        $adjustmentNumber = filled($payload['adjustment_number'] ?? null)
            ? trim((string) $payload['adjustment_number'])
            : $this->generateAdjustmentNumber();

        return DB::transaction(function () use (
            $company,
            $actor,
            $branch,
            $reason,
            $rawItems,
            $adjustmentDate,
            $notes,
            $tagIds,
            $adjustmentNumber,
        ): StockAdjustment {
            $seenVariantIds = [];
            $preparedLines = [];
            $hasAnyDelta = false;
            $totalValueImpact = '0.0000';

            foreach ($rawItems as $row) {
                $variantId = (int) ($row['product_variant_id'] ?? 0);

                if ($variantId <= 0 || in_array($variantId, $seenVariantIds, true)) {
                    throw new InvalidArgumentException('Setiap baris penyesuaian stok harus memilih varian produk yang unik.');
                }

                $seenVariantIds[] = $variantId;

                $variant = ProductVariant::query()
                    ->withoutGlobalScope('company')
                    ->with(['product' => static fn ($q) => $q->withoutGlobalScope('company')])
                    ->where('company_id', $company->getKey())
                    ->whereKey($variantId)
                    ->first();

                if (! $variant instanceof ProductVariant || $variant->product === null) {
                    throw new DomainException('Varian produk tidak ditemukan atau bukan milik perusahaan ini.');
                }

                if (! (bool) $variant->product->track_stock) {
                    throw new DomainException("Produk {$variant->product->name} tidak mengaktifkan pelacakan stok.");
                }

                $countedQty = $this->normalizeNonNegativeDecimal((string) ($row['counted_quantity'] ?? ''), 'counted_quantity');

                $stock = $this->lockOrCreateStock($company, $branch, $variant);
                $systemQty = bcadd((string) $stock->quantity, '0', self::SCALE);
                $quantityDelta = bcsub($countedQty, $systemQty, self::SCALE);
                $unitCost = $this->normalizeNonNegativeDecimal((string) $variant->cost_price, 'unit_cost');
                $valueImpact = bcmul($quantityDelta, $unitCost, self::SCALE);

                if (bccomp($quantityDelta, '0.0000', self::SCALE) !== 0) {
                    $hasAnyDelta = true;
                }

                $totalValueImpact = bcadd($totalValueImpact, $valueImpact, self::SCALE);

                $preparedLines[] = [
                    'variant' => $variant,
                    'stock' => $stock,
                    'system_quantity' => $systemQty,
                    'counted_quantity' => $countedQty,
                    'quantity_delta' => $quantityDelta,
                    'unit_cost' => $unitCost,
                    'value_impact' => $valueImpact,
                ];
            }

            if (! $hasAnyDelta) {
                throw new DomainException('Tidak ada selisih stok pada seluruh item; penyesuaian stok dibatalkan.');
            }

            $adjustment = StockAdjustment::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $company->getKey(),
                    'branch_id' => $branch->getKey(),
                    'adjustment_number' => $adjustmentNumber,
                    'adjustment_date' => $adjustmentDate->toDateString(),
                    'reason' => $reason,
                    'notes' => $notes,
                    'total_value_impact' => $totalValueImpact,
                    'created_by' => $actor?->getKey(),
                ]);

            foreach ($preparedLines as $line) {
                /** @var ProductVariant $variant */
                $variant = $line['variant'];
                /** @var InventoryStock $stock */
                $stock = $line['stock'];

                StockAdjustmentItem::query()->create([
                    'stock_adjustment_id' => $adjustment->getKey(),
                    'product_variant_id' => $variant->getKey(),
                    'system_quantity' => $line['system_quantity'],
                    'counted_quantity' => $line['counted_quantity'],
                    'quantity_delta' => $line['quantity_delta'],
                    'unit_cost' => $line['unit_cost'],
                    'value_impact' => $line['value_impact'],
                ]);

                if (bccomp($line['quantity_delta'], '0.0000', self::SCALE) === 0) {
                    continue;
                }

                $newStockQty = bcadd((string) $stock->quantity, $line['quantity_delta'], self::STOCK_SCALE);
                if (bccomp($newStockQty, '0.00', self::STOCK_SCALE) < 0) {
                    $newStockQty = '0.00';
                }

                $stock->update(['quantity' => $newStockQty]);

                StockMovement::query()
                    ->withoutGlobalScope('company')
                    ->create([
                        'company_id' => $company->getKey(),
                        'branch_id' => $branch->getKey(),
                        'product_variant_id' => $variant->getKey(),
                        'type' => StockMovementType::Adjustment,
                        'qty_change' => bcadd($line['quantity_delta'], '0', self::STOCK_SCALE),
                        'unit_cost' => $line['unit_cost'],
                        'reference_type' => StockAdjustment::class,
                        'reference_id' => $adjustment->getKey(),
                        'notes' => trim($reason->label().($notes !== null ? ': '.$notes : '')),
                    ]);
            }

            if ($tagIds !== []) {
                $adjustment->syncCompanyTags($tagIds, dispatchEvent: false);
            }

            $resolvedTagIds = $adjustment->tags()
                ->withoutGlobalScope('company')
                ->pluck('tags.id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($company->hasActiveModule('accounting') && bccomp($totalValueImpact, '0.0000', self::SCALE) !== 0) {
                $journalId = $this->postAdjustmentJournal(
                    company: $company,
                    adjustment: $adjustment,
                    branch: $branch,
                    actor: $actor,
                    totalValueImpact: $totalValueImpact,
                    tagIds: $resolvedTagIds,
                );

                $adjustment->update(['journal_entry_id' => $journalId]);
            }

            return $adjustment->refresh()->load(['branch', 'items.variant.product', 'tags', 'journal']);
        });
    }

    /**
     * Post a balanced double-entry journal for positive (surplus) or negative (shrinkage/damage) inventory valuation deltas.
     *
     * @param  list<int>  $tagIds
     */
    private function postAdjustmentJournal(
        Company $company,
        StockAdjustment $adjustment,
        Branch $branch,
        ?User $actor,
        string $totalValueImpact,
        array $tagIds,
    ): int {
        $accounts = $this->resolveAdjustmentAccounts($company);
        $inventoryAccountId = (int) $accounts['1201']->getKey();
        $lossExpenseAccountId = (int) $accounts['6103']->getKey();
        $surplusRevenueAccountId = (int) $accounts['4201']->getKey();

        $isNegative = bccomp($totalValueImpact, '0.0000', self::SCALE) < 0;
        $absoluteImpact = $isNegative ? substr($totalValueImpact, 1) : $totalValueImpact;

        if ($isNegative) {
            /** Negative stock delta: Debit Stock Shrinkage/Damage Expense (6103), Credit Inventory Asset (1201). */
            $lines = [
                [
                    'account_id' => $lossExpenseAccountId,
                    'debit' => $absoluteImpact,
                    'credit' => '0.0000',
                    'memo' => $adjustment->reason->label().' '.$adjustment->adjustment_number,
                ],
                [
                    'account_id' => $inventoryAccountId,
                    'debit' => '0.0000',
                    'credit' => $absoluteImpact,
                    'memo' => 'Pengurangan persediaan '.$adjustment->adjustment_number,
                ],
            ];
        } else {
            /** Positive stock delta: Debit Inventory Asset (1201), Credit Stock Surplus Income (4201). */
            $lines = [
                [
                    'account_id' => $inventoryAccountId,
                    'debit' => $absoluteImpact,
                    'credit' => '0.0000',
                    'memo' => 'Penambahan persediaan '.$adjustment->adjustment_number,
                ],
                [
                    'account_id' => $surplusRevenueAccountId,
                    'debit' => '0.0000',
                    'credit' => $absoluteImpact,
                    'memo' => $adjustment->reason->label().' '.$adjustment->adjustment_number,
                ],
            ];
        }

        $journal = $this->journalPostingService->createAndPostJournal(
            company: $company,
            journalDate: $adjustment->adjustment_date->toDateString(),
            description: 'Penyesuaian stok '.$adjustment->adjustment_number.' ('.$adjustment->reason->label().')',
            items: $lines,
            branch: $branch,
            createdBy: $actor,
            referenceType: StockAdjustment::class,
            referenceId: (int) $adjustment->getKey(),
            tagIds: $tagIds,
        );

        return (int) $journal->getKey();
    }

    /**
     * Resolve Inventory (1201), Stock Surplus Income (4201), and Stock Shrinkage Expense (6103) accounts with safe fallback creation.
     *
     * @return array<string, Account>
     */
    private function resolveAdjustmentAccounts(Company $company): array
    {
        $codes = ['1201', '4201', '6103'];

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
            '1201' => ['name' => 'Persediaan Barang', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit],
            '4201' => ['name' => 'Pendapatan Selisih Stok', 'type' => AccountType::Revenue, 'normal_balance' => NormalBalance::Credit],
            '6103' => ['name' => 'Beban Selisih & Kerusakan Stok', 'type' => AccountType::Expense, 'normal_balance' => NormalBalance::Debit],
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
                            'is_cash_bank' => false,
                        ],
                    );
            }
            $resolved[$code] = $account;
        }

        return $resolved;
    }

    /**
     * Lock or provision the inv_stocks row for the given company, branch, and variant.
     */
    private function lockOrCreateStock(Company $company, Branch $branch, ProductVariant $variant): InventoryStock
    {
        $stock = InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->lockForUpdate()
            ->first();

        if ($stock instanceof InventoryStock) {
            return $stock;
        }

        InventoryStock::query()
            ->withoutGlobalScope('company')
            ->create([
                'company_id' => $company->getKey(),
                'branch_id' => $branch->getKey(),
                'product_variant_id' => $variant->getKey(),
                'quantity' => '0.00',
                'min_stock_alert' => '0.00',
            ]);

        /** @var InventoryStock $created */
        $created = InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        return $created;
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
     * Validate numeric decimal syntax and enforce non-negative values at scale 4.
     */
    private function normalizeNonNegativeDecimal(string $value, string $field): string
    {
        $trimmed = trim($value);

        if (! preg_match('/^-?\d+(\.\d+)?$/', $trimmed)) {
            throw new InvalidArgumentException("Format angka desimal tidak valid untuk {$field}.");
        }

        $normalized = bcadd($trimmed, '0', self::SCALE);

        if (bccomp($normalized, '0.0000', self::SCALE) < 0) {
            throw new InvalidArgumentException("Field {$field} tidak boleh bernilai negatif.");
        }

        return $normalized;
    }

    /**
     * Generate a unique Stock Adjustment reference number prefixed with ADJ-.
     */
    private function generateAdjustmentNumber(): string
    {
        return 'ADJ-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
    }
}

