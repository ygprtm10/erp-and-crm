<?php

declare(strict_types=1);

namespace Modules\Web\Services;

use App\Models\Company;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Enums\ProductType;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Services\PricingCalculatorService;
use Modules\Transaction\Enums\KitchenStatus;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PosTableStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderLog;
use Modules\Transaction\Models\PosTable;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Web\Data\CatalogProductData;
use Modules\Web\Data\CatalogVariantData;

/**
 * Handles table QR resolution, menu catalog loading, and customer self-order submission into the kitchen queue.
 */
class QrOrderService
{
    /**
     * Inject Core pricing and Transaction order creation services.
     */
    public function __construct(
        private readonly PricingCalculatorService $pricingCalculatorService,
        private readonly OrderCreationService $orderCreationService,
    ) {}

    /**
     * Resolve a POS table by its unique QR token only when its owning tenant has both qr_order and pos active.
     */
    public function resolveTableByToken(string $qrToken): PosTable
    {
        $normalizedToken = trim($qrToken);

        if ($normalizedToken === '') {
            throw (new ModelNotFoundException)->setModel(PosTable::class);
        }

        $table = PosTable::query()
            ->withoutGlobalScope('company')
            ->with([
                'company',
                'branch' => static fn ($query) => $query->withoutGlobalScope('company'),
            ])
            ->where('qr_token', $normalizedToken)
            ->first();

        if (
            ! $table instanceof PosTable
            || ! $table->company instanceof Company
            || ! $table->company->is_active
            || ! $table->company->hasActiveModule('qr_order')
            || ! $table->company->hasActiveModule('pos')
        ) {
            throw (new ModelNotFoundException)->setModel(PosTable::class);
        }

        return $table;
    }

    /**
     * Retrieve orderable F&B menu items (and web-visible retail goods) with discounted pricing for the table's tenant.
     *
     * @return Collection<int, CatalogProductData>
     */
    public function getMenuProducts(PosTable $table, ?int $categoryId = null): Collection
    {
        $products = Product::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $table->company_id)
            ->where(function (Builder $query): void {
                $query->where('type', ProductType::Menu->value)
                    ->orWhere(function (Builder $goodsQuery): void {
                        $goodsQuery->where('type', ProductType::Goods->value)
                            ->where('show_on_web', true);
                    });
            })
            ->when($categoryId !== null, static fn (Builder $query) => $query->where('category_id', $categoryId))
            ->whereHas('variants', static function (Builder $query): void {
                $query->withoutGlobalScope('company')
                    ->where('is_active', true);
            })
            ->with([
                'category' => static fn ($query) => $query->withoutGlobalScope('company'),
                'variants' => static fn ($query) => $query->withoutGlobalScope('company')
                    ->where('is_active', true)
                    ->orderBy('id'),
            ])
            ->orderBy('name')
            ->get();

        return $products->map(function (Product $product): CatalogProductData {
            $variants = $product->variants->map(fn (ProductVariant $variant): CatalogVariantData => new CatalogVariantData(
                variant: $variant,
                pricing: $this->pricingCalculatorService->calculateVariantPrice($variant),
            ));

            return new CatalogProductData(
                product: $product,
                variants: $variants,
            );
        });
    }

    /**
     * Submit a table QR self-order, queue all items for KDS, mark table occupied, and write an audit log.
     *
     * @param  list<array{product_variant_id: int, qty: string|int|float, notes?: string|null}>  $items
     */
    public function submitTableOrder(
        PosTable $table,
        array $items,
        ?string $customerName = null,
        ?string $notes = null,
    ): Order {
        if ($items === []) {
            throw new InvalidArgumentException('QR order must contain at least one item.');
        }

        $company = Company::query()->find($table->company_id);

        if (
            ! $company instanceof Company
            || ! $company->is_active
            || ! $company->hasActiveModule('qr_order')
            || ! $company->hasActiveModule('pos')
        ) {
            throw new DomainException('QR ordering is not active for this company.');
        }

        $this->assertOrderableMenuVariants($company, $items);

        return DB::transaction(function () use ($table, $company, $items, $customerName, $notes): Order {
            /** Lock the table row so concurrent table orders update occupancy safely. */
            $lockedTable = PosTable::query()
                ->withoutGlobalScope('company')
                ->whereKey($table->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $branch = Branch::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->whereKey($lockedTable->branch_id)
                ->firstOrFail();

            $queuedItems = array_map(
                static fn (array $item): array => [
                    'product_variant_id' => (int) $item['product_variant_id'],
                    'qty' => $item['qty'],
                    'notes' => $item['notes'] ?? null,
                    'kitchen_status' => KitchenStatus::Queued,
                ],
                $items,
            );

            $trimmedCustomer = $customerName !== null && trim($customerName) !== '' ? trim($customerName) : null;
            $trimmedNotes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;
            $combinedNotes = $this->buildOrderNotes($trimmedCustomer, $trimmedNotes);

            $order = $this->orderCreationService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::QrOrder,
                items: $queuedItems,
                posTable: $lockedTable,
                notes: $combinedNotes,
                initialStatus: OrderStatus::Pending,
            );

            $lockedTable->update([
                'status' => PosTableStatus::Occupied,
            ]);

            OrderLog::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $company->getKey(),
                    'order_id' => $order->getKey(),
                    'event' => 'qr_order_submitted',
                    'payload' => [
                        'pos_table_id' => $lockedTable->getKey(),
                        'table_number' => $lockedTable->table_number,
                        'customer_name' => $trimmedCustomer,
                        'items_count' => count($queuedItems),
                    ],
                    'created_by' => null,
                ]);

            return $order->fresh(['items', 'posTable', 'branch', 'logs']);
        });
    }

    /**
     * Validate that all requested variants belong to active menu or web-visible goods products of the company.
     *
     * @param  list<array{product_variant_id: int, qty: string|int|float, notes?: string|null}>  $items
     */
    private function assertOrderableMenuVariants(Company $company, array $items): void
    {
        $variantIds = array_values(array_unique(array_map(
            static fn (array $item): int => (int) ($item['product_variant_id'] ?? 0),
            $items,
        )));

        $validCount = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->whereIn('id', $variantIds)
            ->where('is_active', true)
            ->whereHas('product', static function (Builder $query) use ($company): void {
                $query->withoutGlobalScope('company')
                    ->where('company_id', $company->getKey())
                    ->where(function (Builder $productQuery): void {
                        $productQuery->where('type', ProductType::Menu->value)
                            ->orWhere(function (Builder $goodsQuery): void {
                                $goodsQuery->where('type', ProductType::Goods->value)
                                    ->where('show_on_web', true);
                            });
                    });
            })
            ->count();

        if ($validCount !== count($variantIds)) {
            throw new DomainException('One or more requested items are not available on the table menu.');
        }
    }

    /**
     * Combine optional table guest name and kitchen notes cleanly into a single string.
     */
    private function buildOrderNotes(?string $customerName, ?string $notes): ?string
    {
        if ($customerName === null) {
            return $notes;
        }

        if ($notes === null) {
            return "Atas nama: {$customerName}";
        }

        return "Atas nama: {$customerName} | {$notes}";
    }
}

