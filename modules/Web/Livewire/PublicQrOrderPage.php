<?php

declare(strict_types=1);

namespace Modules\Web\Livewire;

use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Modules\Core\Enums\ProductType;
use Modules\Core\Models\Category;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Services\PricingCalculatorService;
use Modules\Transaction\Models\PosTable;
use Modules\Web\Data\CatalogProductData;
use Modules\Web\Data\CatalogVariantData;
use Modules\Web\Filament\Support\WebLabels;
use Modules\Web\Services\QrOrderService;

/**
 * Full-page public Livewire 4 table QR menu enabling guests to send self-orders straight to the KDS queue.
 */
#[Layout('web::layouts.public')]
class PublicQrOrderPage extends Component
{
    private const MONEY_SCALE = 4;

    private const QUANTITY_SCALE = 2;

    /**
     * Resolved POS table primary key.
     */
    public int $tableId;

    /**
     * Resolved tenant company ID.
     */
    public int $companyId;

    /**
     * Optional selected category ID filter.
     */
    public ?int $selectedCategoryId = null;

    /**
     * Guest cart state keyed by product_variant_id with quantity and per-item kitchen note.
     *
     * @var array<int, array{qty: int, notes: string}>
     */
    public array $cart = [];

    /**
     * Optional guest name for kitchen callouts.
     */
    public string $customerName = '';

    /**
     * Optional general order notes.
     */
    public string $orderNotes = '';

    /**
     * Confirmation payload displayed once the order reaches the kitchen queue.
     *
     * @var array{
     *     order_number: string,
     *     table_number: string,
     *     order_status_label: string,
     *     formatted_grand_total: string,
     *     items: list<array{name: string, qty: string, notes: string|null, kitchen_status_label: string}>
     * }|null
     */
    public ?array $submittedOrder = null;

    /**
     * Friendly error message when cart validation or submission fails.
     */
    public ?string $errorMessage = null;

    /**
     * Resolve the table via QrOrderService on mount (returns 404 if token invalid or module inactive).
     */
    public function mount(string $qrToken): void
    {
        $table = app(QrOrderService::class)->resolveTableByToken($qrToken);

        $this->tableId = (int) $table->getKey();
        $this->companyId = (int) $table->company_id;
    }

    /**
     * Return pre-formatted outlet, branch, and table header metadata.
     *
     * @return array{company_name: string, branch_name: string, table_number: string, capacity: int}
     */
    #[Computed]
    public function tableInfo(): array
    {
        $table = $this->resolveTable();

        return [
            'company_name' => $table->company?->name ?? 'Outlet',
            'branch_name' => $table->branch?->name ?? 'Cabang Utama',
            'table_number' => $table->table_number,
            'capacity' => $table->capacity,
        ];
    }

    /**
     * Load menu categories available for QR ordering at this outlet.
     *
     * @return list<array{id: int, name: string}>
     */
    #[Computed]
    public function categories(): array
    {
        return Category::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $this->companyId)
            ->whereHas('products', static function (Builder $query): void {
                $query->withoutGlobalScope('company')
                    ->where(function (Builder $sub): void {
                        $sub->where('type', ProductType::Menu->value)
                            ->orWhere(function (Builder $goods): void {
                                $goods->where('type', ProductType::Goods->value)
                                    ->where('show_on_web', true);
                            });
                    });
            })
            ->orderBy('name')
            ->get()
            ->map(static fn (Category $category): array => [
                'id' => (int) $category->getKey(),
                'name' => $category->name,
            ])
            ->values()
            ->all();
    }

    /**
     * Load orderable menu items and active discounted variants from QrOrderService.
     *
     * @return list<array{
     *     id: int,
     *     name: string,
     *     category_name: string|null,
     *     variants: list<array{
     *         id: int,
     *         name: string,
     *         formatted_final_price: string,
     *         formatted_base_price: string,
     *         has_discount: bool,
     *         cart_qty: int
     *     }>
     * }>
     */
    #[Computed]
    public function menuItems(): array
    {
        $table = $this->resolveTable();

        /** @var Collection<int, CatalogProductData> $products */
        $products = app(QrOrderService::class)->getMenuProducts($table, $this->selectedCategoryId);

        return $products
            ->map(function (CatalogProductData $productData): array {
                $variants = $productData->variants
                    ->map(function (CatalogVariantData $variantData): array {
                        $variantId = (int) $variantData->variant->getKey();
                        $hasDiscount = bccomp($variantData->pricing->discountAmount, '0.0000', self::MONEY_SCALE) > 0;

                        return [
                            'id' => $variantId,
                            'name' => $variantData->variant->name,
                            'formatted_final_price' => WebLabels::formatRupiah($variantData->pricing->finalPrice),
                            'formatted_base_price' => WebLabels::formatRupiah($variantData->pricing->basePrice),
                            'has_discount' => $hasDiscount,
                            'cart_qty' => (int) ($this->cart[$variantId]['qty'] ?? 0),
                        ];
                    })
                    ->values()
                    ->all();

                return [
                    'id' => (int) $productData->product->getKey(),
                    'name' => $productData->product->name,
                    'category_name' => $productData->product->category?->name,
                    'variants' => $variants,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Compute pre-formatted QR cart summary and total with bcmath precision.
     *
     * @return array{
     *     has_items: bool,
     *     total_qty: int,
     *     formatted_subtotal: string,
     *     items: list<array{variant_id: int, name: string, qty: int, notes: string, formatted_line_total: string}>
     * }
     */
    #[Computed]
    public function cartSummary(): array
    {
        if ($this->cart === []) {
            return [
                'has_items' => false,
                'total_qty' => 0,
                'formatted_subtotal' => WebLabels::formatRupiah('0.0000'),
                'items' => [],
            ];
        }

        $variants = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->with(['product' => static fn ($query) => $query->withoutGlobalScope('company')])
            ->where('company_id', $this->companyId)
            ->whereIn('id', array_keys($this->cart))
            ->get()
            ->keyBy('id');

        $pricingService = app(PricingCalculatorService::class);
        $lines = [];
        $subtotal = '0.0000';
        $totalQty = 0;

        foreach ($this->cart as $variantId => $entry) {
            /** @var ProductVariant|null $variant */
            $variant = $variants->get($variantId);

            if (! $variant instanceof ProductVariant || $variant->product === null) {
                continue;
            }

            $qty = max(1, (int) ($entry['qty'] ?? 1));
            $pricing = $pricingService->calculateVariantPrice($variant);
            $lineTotal = bcmul(bcadd((string) $qty, '0', self::QUANTITY_SCALE), $pricing->finalPrice, self::MONEY_SCALE);
            $subtotal = bcadd($subtotal, $lineTotal, self::MONEY_SCALE);
            $totalQty += $qty;

            $lines[] = [
                'variant_id' => $variantId,
                'name' => "{$variant->product->name} - {$variant->name}",
                'qty' => $qty,
                'notes' => (string) ($entry['notes'] ?? ''),
                'formatted_line_total' => WebLabels::formatRupiah($lineTotal),
            ];
        }

        return [
            'has_items' => $lines !== [],
            'total_qty' => $totalQty,
            'formatted_subtotal' => WebLabels::formatRupiah($subtotal),
            'items' => $lines,
        ];
    }

    /**
     * Filter menu items by category ID.
     */
    public function selectCategory(?int $categoryId): void
    {
        $this->selectedCategoryId = $categoryId;
        unset($this->menuItems);
    }

    /**
     * Increment a menu variant quantity in the table cart.
     */
    public function incrementItem(int $variantId): void
    {
        $this->errorMessage = null;
        $current = $this->cart[$variantId] ?? ['qty' => 0, 'notes' => ''];
        $current['qty'] = ((int) $current['qty']) + 1;
        $this->cart[$variantId] = $current;

        unset($this->menuItems, $this->cartSummary);
    }

    /**
     * Decrement a menu variant quantity in the table cart or remove at zero.
     */
    public function decrementItem(int $variantId): void
    {
        if (! isset($this->cart[$variantId])) {
            return;
        }

        $nextQty = ((int) $this->cart[$variantId]['qty']) - 1;

        if ($nextQty <= 0) {
            unset($this->cart[$variantId]);
        } else {
            $this->cart[$variantId]['qty'] = $nextQty;
        }

        unset($this->menuItems, $this->cartSummary);
    }

    /**
     * Submit the table cart to the kitchen queue via QrOrderService.
     */
    public function submitTableOrder(): void
    {
        $this->errorMessage = null;

        if ($this->cart === []) {
            $this->errorMessage = 'Silakan pilih minimal satu menu sebelum mengirim pesanan ke dapur.';

            return;
        }

        $items = [];
        foreach ($this->cart as $variantId => $entry) {
            $items[] = [
                'product_variant_id' => (int) $variantId,
                'qty' => bcadd((string) max(1, (int) ($entry['qty'] ?? 1)), '0', self::QUANTITY_SCALE),
                'notes' => trim((string) ($entry['notes'] ?? '')) !== '' ? trim((string) $entry['notes']) : null,
            ];
        }

        try {
            $order = app(QrOrderService::class)->submitTableOrder(
                table: $this->resolveTable(),
                items: $items,
                customerName: trim($this->customerName) !== '' ? trim($this->customerName) : null,
                notes: trim($this->orderNotes) !== '' ? trim($this->orderNotes) : null,
            );

            $this->submittedOrder = [
                'order_number' => $order->order_number,
                'table_number' => $this->tableInfo['table_number'],
                'order_status_label' => WebLabels::orderStatusLabel($order->order_status),
                'formatted_grand_total' => WebLabels::formatRupiah((string) $order->grand_total),
                'items' => $order->items->map(static fn ($item): array => [
                    'name' => $item->item_name_snapshot,
                    'qty' => rtrim(rtrim((string) $item->qty, '0'), '.'),
                    'notes' => $item->notes,
                    'kitchen_status_label' => WebLabels::kitchenStatusLabel($item->kitchen_status),
                ])->values()->all(),
            ];

            $this->cart = [];
            $this->orderNotes = '';
            unset($this->menuItems, $this->cartSummary);
        } catch (DomainException|InvalidArgumentException $exception) {
            $this->errorMessage = $exception->getMessage();
        }
    }

    /**
     * Render the public table QR ordering view.
     */
    public function render(): \Illuminate\View\View
    {
        return view('web::livewire.public-qr-order-page')
            ->layoutData([
                'title' => 'Pesan Meja '.$this->tableInfo['table_number'].' - '.$this->tableInfo['company_name'],
            ]);
    }

    /**
     * Resolve the bound PosTable model with company and branch relations.
     */
    private function resolveTable(): PosTable
    {
        return PosTable::query()
            ->withoutGlobalScope('company')
            ->with([
                'company',
                'branch' => static fn ($query) => $query->withoutGlobalScope('company'),
            ])
            ->findOrFail($this->tableId);
    }
}

