<?php

declare(strict_types=1);

namespace Modules\Transaction\Services;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Transaction\Enums\PurchaseOrderStatus;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Models\PurchaseOrder;
use Modules\Transaction\Models\PurchaseOrderItem;

/**
 * Manages non-posting Purchase Orders with bcmath precision and atomic conversion into Purchase Bills.
 */
class PurchaseOrderService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject PurchaseBillService for atomic PO-to-Bill conversion.
     */
    public function __construct(
        private readonly PurchaseBillService $purchaseBillService,
    ) {}

    /**
     * Create a non-posting Purchase Order without touching inventory stocks or accounting journals.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<int, int|string>  $tagIds
     */
    public function createOrder(
        Company $company,
        Branch $branch,
        Contact $supplier,
        array $items,
        ?CarbonInterface $poDate = null,
        ?CarbonInterface $expectedDate = null,
        string $discountAmount = '0.0000',
        string $taxAmount = '0.0000',
        ?string $notes = null,
        ?User $createdBy = null,
        array $tagIds = [],
        ?string $poNumber = null,
        PurchaseOrderStatus $status = PurchaseOrderStatus::Draft,
    ): PurchaseOrder {
        $this->assertOwnership($company, $branch, $supplier);

        if ($items === []) {
            throw new InvalidArgumentException('Pesanan pembelian harus memiliki minimal satu item.');
        }

        return DB::transaction(function () use (
            $company,
            $branch,
            $supplier,
            $items,
            $poDate,
            $expectedDate,
            $discountAmount,
            $taxAmount,
            $notes,
            $createdBy,
            $tagIds,
            $poNumber,
            $status,
        ): PurchaseOrder {
            $preparedItems = $this->prepareLines($company, $items);
            $totals = $this->purchaseBillService->calculateTotals($preparedItems, $discountAmount, $taxAmount);

            $po = PurchaseOrder::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $company->getKey(),
                    'branch_id' => $branch->getKey(),
                    'contact_id' => $supplier->getKey(),
                    'po_number' => $poNumber ?? $this->generatePoNumber(),
                    'po_date' => ($poDate ?? now())->toDateString(),
                    'expected_date' => $expectedDate?->toDateString(),
                    'status' => $status,
                    'subtotal' => $totals['subtotal'],
                    'discount_amount' => $totals['discount_amount'],
                    'tax_amount' => $totals['tax_amount'],
                    'grand_total' => $totals['grand_total'],
                    'notes' => $notes,
                    'created_by' => $createdBy?->getKey(),
                ]);

            foreach ($preparedItems as $line) {
                PurchaseOrderItem::query()->create([
                    'purchase_order_id' => $po->getKey(),
                    'product_variant_id' => $line['product_variant_id'],
                    'item_name' => $line['item_name'],
                    'unit' => $line['unit'],
                    'quantity' => $line['quantity'],
                    'unit_cost' => $line['unit_cost'],
                    'subtotal' => $line['subtotal'],
                ]);
            }

            if ($tagIds !== []) {
                $po->syncCompanyTags($tagIds, dispatchEvent: false);
            }

            return $po->load(['items', 'tags', 'branch', 'contact']);
        });
    }

    /**
     * Update an open Purchase Order and recalculate line/header totals using bcmath.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $items
     * @param  array<int, int|string>  $tagIds
     */
    public function updateOrder(
        PurchaseOrder $po,
        array $attributes,
        array $items,
        array $tagIds = [],
    ): PurchaseOrder {
        if (! $po->status->canConvert()) {
            throw new DomainException('Pesanan pembelian yang sudah dikonversi atau dibatalkan tidak dapat diubah.');
        }

        if ($items === []) {
            throw new InvalidArgumentException('Pesanan pembelian harus memiliki minimal satu item.');
        }

        return DB::transaction(function () use ($po, $attributes, $items, $tagIds): PurchaseOrder {
            $lockedPo = PurchaseOrder::query()
                ->withoutGlobalScope('company')
                ->whereKey($po->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedPo->status->canConvert()) {
                throw new DomainException('Pesanan pembelian yang sudah dikonversi atau dibatalkan tidak dapat diubah.');
            }

            $company = Company::query()->findOrFail($lockedPo->company_id);
            $branch = Branch::query()->withoutGlobalScope('company')->findOrFail((int) ($attributes['branch_id'] ?? $lockedPo->branch_id));
            $supplier = Contact::query()->withoutGlobalScope('company')->findOrFail((int) ($attributes['contact_id'] ?? $lockedPo->contact_id));

            $this->assertOwnership($company, $branch, $supplier);

            $preparedItems = $this->prepareLines($company, $items);
            $totals = $this->purchaseBillService->calculateTotals(
                $preparedItems,
                (string) ($attributes['discount_amount'] ?? '0.0000'),
                (string) ($attributes['tax_amount'] ?? '0.0000'),
            );

            $lockedPo->update([
                'branch_id' => $branch->getKey(),
                'contact_id' => $supplier->getKey(),
                'po_date' => $attributes['po_date'] ?? $lockedPo->po_date->toDateString(),
                'expected_date' => $attributes['expected_date'] ?? null,
                'subtotal' => $totals['subtotal'],
                'discount_amount' => $totals['discount_amount'],
                'tax_amount' => $totals['tax_amount'],
                'grand_total' => $totals['grand_total'],
                'notes' => $attributes['notes'] ?? null,
            ]);

            $lockedPo->items()->delete();
            foreach ($preparedItems as $line) {
                PurchaseOrderItem::query()->create([
                    'purchase_order_id' => $lockedPo->getKey(),
                    'product_variant_id' => $line['product_variant_id'],
                    'item_name' => $line['item_name'],
                    'unit' => $line['unit'],
                    'quantity' => $line['quantity'],
                    'unit_cost' => $line['unit_cost'],
                    'subtotal' => $line['subtotal'],
                ]);
            }

            $lockedPo->syncCompanyTags($tagIds, dispatchEvent: false);

            return $lockedPo->refresh()->load(['items', 'tags', 'branch', 'contact']);
        });
    }

    /**
     * Mark a draft Purchase Order as sent to the supplier.
     */
    public function markAsSent(PurchaseOrder $po): PurchaseOrder
    {
        if ($po->status !== PurchaseOrderStatus::Draft) {
            throw new DomainException('Hanya pesanan pembelian berstatus Draft yang dapat ditandai terkirim.');
        }

        $po->update(['status' => PurchaseOrderStatus::Sent]);

        return $po->refresh();
    }

    /**
     * Cancel an unconverted Purchase Order.
     */
    public function cancelOrder(PurchaseOrder $po): PurchaseOrder
    {
        if ($po->status === PurchaseOrderStatus::Converted) {
            throw new DomainException('Pesanan pembelian yang sudah dikonversi menjadi tagihan tidak dapat dibatalkan.');
        }

        $po->update(['status' => PurchaseOrderStatus::Cancelled]);

        return $po->refresh();
    }

    /**
     * Atomically convert an open Purchase Order into a Purchase Bill (triggering conditional stock-in and AP journal).
     */
    public function convertToBill(
        PurchaseOrder $po,
        ?User $actor,
        CarbonInterface $billDate,
        CarbonInterface $dueDate,
        ?string $supplierInvoiceNumber = null,
        ?int $expenseAccountId = null,
    ): PurchaseBill {
        return DB::transaction(function () use ($po, $actor, $billDate, $dueDate, $supplierInvoiceNumber, $expenseAccountId): PurchaseBill {
            $lockedPo = PurchaseOrder::query()
                ->withoutGlobalScope('company')
                ->whereKey($po->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedPo instanceof PurchaseOrder) {
                throw new DomainException('Pesanan pembelian tidak ditemukan.');
            }

            if (! $lockedPo->status->canConvert() || $lockedPo->converted_bill_id !== null) {
                throw new DomainException('Pesanan pembelian ini sudah dikonversi atau dibatalkan.');
            }

            $lockedPo->load([
                'company',
                'items',
                'tags' => static fn ($q) => $q->withoutGlobalScope('company'),
            ]);

            if (! $lockedPo->company instanceof Company) {
                throw new DomainException('Data perusahaan pesanan pembelian tidak valid.');
            }

            $itemsPayload = $lockedPo->items
                ->map(static fn (PurchaseOrderItem $item): array => [
                    'product_variant_id' => $item->product_variant_id,
                    'item_name' => $item->item_name,
                    'unit' => $item->unit,
                    'quantity' => (string) $item->quantity,
                    'unit_cost' => (string) $item->unit_cost,
                ])
                ->values()
                ->all();

            $tagIds = $lockedPo->tags
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            $notesParts = ["Konversi dari PO {$lockedPo->po_number}"];
            if (filled($lockedPo->notes)) {
                $notesParts[] = trim((string) $lockedPo->notes);
            }

            $bill = $this->purchaseBillService->createBill(
                company: $lockedPo->company,
                actor: $actor,
                payload: [
                    'branch_id' => $lockedPo->branch_id,
                    'contact_id' => $lockedPo->contact_id,
                    'purchase_order_id' => $lockedPo->getKey(),
                    'supplier_invoice_number' => $supplierInvoiceNumber,
                    'bill_date' => $billDate,
                    'due_date' => $dueDate,
                    'discount_amount' => (string) $lockedPo->discount_amount,
                    'tax_amount' => (string) $lockedPo->tax_amount,
                    'expense_account_id' => $expenseAccountId,
                    'notes' => implode(' — ', $notesParts),
                    'items' => $itemsPayload,
                    'tag_ids' => $tagIds,
                ],
            );

            $lockedPo->update([
                'status' => PurchaseOrderStatus::Converted,
                'converted_bill_id' => $bill->getKey(),
            ]);

            return $bill;
        });
    }

    /**
     * Validate tenant ownership for branch and supplier contact.
     */
    private function assertOwnership(Company $company, Branch $branch, Contact $supplier): void
    {
        $companyId = (int) $company->getKey();

        if ((int) $branch->company_id !== $companyId) {
            throw new InvalidArgumentException('Cabang tidak termasuk dalam perusahaan aktif.');
        }

        if ((int) $supplier->company_id !== $companyId) {
            throw new InvalidArgumentException('Supplier tidak termasuk dalam perusahaan aktif.');
        }
    }

    /**
     * Validate and normalize line items for a Purchase Order using bcmath.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array{
     *     product_variant_id: int|null,
     *     item_name: string,
     *     unit: string,
     *     quantity: string,
     *     unit_cost: string,
     *     subtotal: string
     * }>
     */
    private function prepareLines(Company $company, array $items): array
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

            $qtyRaw = trim((string) ($row['quantity'] ?? '0'));
            if (! preg_match('/^-?\d+(\.\d+)?$/', $qtyRaw)) {
                throw new InvalidArgumentException('Format kuantitas tidak valid.');
            }
            $quantity = bcadd($qtyRaw, '0', self::MONEY_SCALE);
            if (bccomp($quantity, '0.0000', self::MONEY_SCALE) <= 0) {
                throw new InvalidArgumentException('Kuantitas item harus lebih besar dari nol.');
            }

            $costRaw = isset($row['unit_cost']) && $row['unit_cost'] !== null && trim((string) $row['unit_cost']) !== ''
                ? trim((string) $row['unit_cost'])
                : ($variant instanceof ProductVariant ? (string) $variant->cost_price : '0');
            if (! preg_match('/^-?\d+(\.\d+)?$/', $costRaw)) {
                throw new InvalidArgumentException('Format harga beli tidak valid.');
            }
            $unitCost = bcadd($costRaw, '0', self::MONEY_SCALE);
            if (bccomp($unitCost, '0.0000', self::MONEY_SCALE) < 0) {
                throw new InvalidArgumentException('Harga beli tidak boleh negatif.');
            }

            $itemName = filled($row['item_name'] ?? null)
                ? trim((string) $row['item_name'])
                : ($variant instanceof ProductVariant
                    ? trim((string) $variant->product->name).(trim((string) $variant->name) !== '' ? ' - '.trim((string) $variant->name) : '')
                    : '');

            if ($itemName === '') {
                throw new InvalidArgumentException('Nama item pesanan pembelian wajib diisi.');
            }

            $unit = filled($row['unit'] ?? null)
                ? trim((string) $row['unit'])
                : ($variant instanceof ProductVariant ? $variant->unit->value : 'pcs');

            $prepared[] = [
                'product_variant_id' => $variant?->getKey() !== null ? (int) $variant->getKey() : null,
                'item_name' => Str::limit($itemName, 255, ''),
                'unit' => Str::limit($unit, 32, ''),
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'subtotal' => bcmul($quantity, $unitCost, self::MONEY_SCALE),
            ];
        }

        return $prepared;
    }

    /**
     * Generate a unique Purchase Order number prefixed with PO-.
     */
    private function generatePoNumber(): string
    {
        return 'PO-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
    }
}

