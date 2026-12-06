<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Pages;

use App\Concerns\RequiresModule;
use App\Models\Company;
use App\Models\User;
use BackedEnum;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Models\Account;
use Modules\Core\Models\Category;
use Modules\Core\Models\Contact;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\Tag;
use Modules\Core\Services\PricingCalculatorService;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Services\PaymentGatewayResolver;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentGatewayMode;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Enums\PosShiftStatus;
use Modules\Transaction\Filament\Resources\PosShiftResource;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Models\PosShift;
use Modules\Transaction\Services\MidtransPaymentGeneratorService;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use RuntimeException;
use UnitEnum;

/**
 * Interactive 2-column POS cashier page gated by the pos module subscription.
 */
class PosCashierPage extends Page
{
    use RequiresCompanyPermission;
    use RequiresModule;

    /**
     * Return the CompanyPermission required to operate the dedicated POS cashier panel.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::AccessPos;
    }

    private const MONEY_SCALE = 4;

    private const QUANTITY_SCALE = 2;

    private const LOW_STOCK_THRESHOLD = '5.00';

    /**
     * Measurement units that allow fractional/decimal quantities in the cashier cart.
     *
     * @var list<string>
     */
    private const DECIMAL_UNITS = ['kg', 'g', 'gr', 'gram', 'l', 'lt', 'liter', 'ml', 'm', 'meter', 'cm'];

    /**
     * Product search keyword bound to the catalog filter input.
     */
    public string $search = '';

    /**
     * Optional active product category filter ID for the catalog grid.
     */
    public ?int $selectedCategoryId = null;

    /**
     * Cart items keyed by product_variant_id.
     *
     * @var array<int, array{variant_id: int, qty: string}>
     */
    public array $cart = [];

    /**
     * Optional selected customer contact ID.
     */
    public ?int $contactId = null;

    /**
     * Optional selected Tag / Division ID attached to POS orders (defaults to company_settings.default_pos_tag_id).
     */
    public ?int $selectedTagId = null;

    /**
     * Voucher input field value before validation.
     */
    public string $voucherCode = '';

    /**
     * Validated active voucher code applied to the current cart.
     */
    public ?string $appliedVoucherCode = null;

    /**
     * Feedback message displayed below the voucher input.
     */
    public string $voucherFeedback = '';

    /**
     * Indicates whether the current voucher feedback represents a valid voucher.
     */
    public bool $voucherFeedbackValid = false;

    /**
     * Selected payment method slug (cash, qris, or transfer).
     */
    public string $paymentMethod = PaymentMethod::Cash->value;

    /**
     * Optional Accounting asset account ID for payment settlement.
     */
    public ?int $paymentAccountId = null;

    /**
     * Optional cashier order notes.
     */
    public string $orderNotes = '';

    /**
     * Indicates whether the active tenant has subscribed to the inventory module for stock UI and validation.
     */
    public bool $has_inventory_module = false;

    /**
     * Active pending Midtrans online payment state (Snap, Core API QRIS, or Core API VA) displayed after POS checkout.
     *
     * @var array{
     *     order_id: int,
     *     order_number: string,
     *     payment_id: int,
     *     heading: string,
     *     payment_mode: string,
     *     payment_channel: string,
     *     channel_label: string,
     *     gateway_reference: string,
     *     snap_token: string,
     *     snap_js_url: string,
     *     snap_client_key: string,
     *     qris_string: string,
     *     qris_url: string,
     *     va_bank: string,
     *     va_number: string,
     *     payment_url: string|null,
     *     formatted_amount: string,
     *     expires_at_label: string,
     *     expires_at_formatted: string,
     *     expires_at_iso: string|null,
     *     is_expired: bool,
     *     status_label: string,
     *     status_color: string,
     *     is_paid: bool
     * }|null
     */
    public ?array $pendingQrisPayment = null;

    /**
     * Most recently completed POS transaction summary exposing quick 58mm/80mm thermal receipt print links.
     *
     * @var array{
     *     order_id: int,
     *     order_number: string,
     *     formatted_total: string,
     *     receipt_url_80: string,
     *     receipt_url_58: string
     * }|null
     */
    public ?array $lastCompletedOrder = null;

    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'transaction::filament.pages.pos-cashier';

    /**
     * Expand the cashier workspace to full desktop width for optimal two-column ergonomics.
     */
    protected Width|string|null $maxContentWidth = Width::Full;

    /**
     * The sidebar navigation icon for this page.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    /**
     * The navigation label shown in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Kasir POS';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Transaksi & POS';

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Kasir POS';

    /**
     * Return the required module slug controlling access to this page.
     */
    public static function requiredModuleSlug(): string
    {
        return 'pos';
    }

    /**
     * Register this page at the root route of the dedicated /pos/{company:slug} panel.
     */
    public static function getRoutePath(Panel $panel): string
    {
        return '/';
    }

    /**
     * Suppress Filament's default page heading because the compact POS header bar replaces it.
     */
    public function getHeading(): string
    {
        return '';
    }

    /**
     * Initialize inventory module visibility and default accounting cash account selection on mount.
     */
    public function mount(): void
    {
        $tenant = Filament::getTenant();

        $this->has_inventory_module = $this->hasInventoryModuleEnabled();

        if ($tenant instanceof Company && $tenant->hasActiveModule('accounting')) {
            $cashAccountId = Account::query()
                ->where('code', '1101')
                ->value('id');

            $this->paymentAccountId = $cashAccountId !== null ? (int) $cashAccountId : null;
        }

        if ($tenant instanceof Company) {
            $defaultTagId = CompanySetting::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $tenant->getKey())
                ->value('default_pos_tag_id');

            $this->selectedTagId = $defaultTagId !== null ? (int) $defaultTagId : null;
        }
    }

    /**
     * Return active tenant Tag / Division options for the compact POS cashier selector.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function tagOptions(): array
    {
        return Tag::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Auto-clear any stale paid Midtrans banner and notify cashier right before rendering updated DOM.
     */
    public function rendering(): void
    {
        $this->has_inventory_module = $this->hasInventoryModuleEnabled();

        if ($this->pendingQrisPayment === null) {
            return;
        }

        if (($this->pendingQrisPayment['is_paid'] ?? false) === true) {
            $this->pendingQrisPayment = null;

            return;
        }

        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return;
        }

        $paymentId = (int) ($this->pendingQrisPayment['payment_id'] ?? 0);
        $orderId = (int) ($this->pendingQrisPayment['order_id'] ?? 0);

        $paidOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->whereKey($orderId)
            ->first();

        $isAlreadyPaid = ($paidOrder instanceof Order && $paidOrder->payment_status === PaymentStatus::Paid)
            || Payment::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $tenant->getKey())
                ->whereKey($paymentId)
                ->where('status', PaymentTransactionStatus::Paid->value)
                ->exists();

        if (! $isAlreadyPaid) {
            return;
        }

        if ($paidOrder instanceof Order && $paidOrder->channel === OrderChannel::Pos && $paidOrder->order_status === OrderStatus::Pending) {
            $paidOrder->update(['order_status' => OrderStatus::Completed]);
        }

        $this->pendingQrisPayment = null;
        $this->resetCheckoutCartState();

        if ($paidOrder instanceof Order) {
            $formattedTotal = $this->formatRupiah((string) $paidOrder->grand_total);

            Notification::make()
                ->title("Pembayaran order {$paidOrder->order_number} sebesar {$formattedTotal} telah lunas.")
                ->success()
                ->send();
        }
    }

    /**
     * Resolve the currently authenticated user's open cashier shift for this tenant.
     */
    #[Computed]
    public function activeShift(): ?PosShift
    {
        $tenant = Filament::getTenant();
        /** @var User|null $user */
        $user = Auth::user();

        if (! $tenant instanceof Company || ! $user instanceof User) {
            return null;
        }

        return PosShift::query()
            ->with('branch')
            ->where('company_id', $tenant->getKey())
            ->where('user_id', $user->getKey())
            ->where('status', PosShiftStatus::Open->value)
            ->latest('opened_at')
            ->first();
    }

    /**
     * Return the URL to the Shift Kasir management page inside the main AppPanelProvider.
     */
    #[Computed]
    public function shiftsPageUrl(): string
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company
            ? PosShiftResource::getUrl('index', ['tenant' => $tenant], panel: 'app')
            : '#';
    }

    /**
     * Return the URL back to the tenant dashboard inside the main AppPanelProvider.
     */
    #[Computed]
    public function adminDashboardUrl(): string
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company
            ? Dashboard::getUrl(panel: 'app', tenant: $tenant)
            : '#';
    }

    /**
     * Return presentation-ready metadata and cross-panel URLs for the compact POS workspace header bar.
     *
     * @return array{
     *     company_name: string,
     *     cashier_name: string,
     *     branch_name: string,
     *     has_active_shift: bool,
     *     admin_dashboard_url: string,
     *     shift_management_url: string
     * }
     */
    #[Computed]
    public function workspaceHeader(): array
    {
        $tenant = Filament::getTenant();
        /** @var User|null $user */
        $user = Auth::user();
        $shift = $this->activeShift;

        return [
            'company_name' => $tenant instanceof Company ? $tenant->name : 'POS Workspace',
            'cashier_name' => $user instanceof User ? $user->name : 'Kasir',
            'branch_name' => $shift instanceof PosShift ? (string) ($shift->branch?->name ?? '-') : '-',
            'has_active_shift' => $shift instanceof PosShift,
            'admin_dashboard_url' => $this->adminDashboardUrl,
            'shift_management_url' => $this->shiftsPageUrl,
        ];
    }

    /**
     * Determine whether the active tenant has the accounting module enabled.
     */
    #[Computed]
    public function hasAccountingModule(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company && $tenant->hasActiveModule('accounting');
    }

    /**
     * Return selectable customer contacts for the active tenant.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function customerOptions(): array
    {
        return Contact::query()
            ->where('is_customer', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Return selectable asset accounts when the accounting module is active.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function paymentAccountOptions(): array
    {
        if (! $this->hasAccountingModule) {
            return [];
        }

        return Account::query()
            ->where('type', AccountType::Asset->value)
            ->orderBy('code')
            ->get()
            ->mapWithKeys(static fn (Account $account): array => [
                $account->getKey() => "{$account->code} - {$account->name}",
            ])
            ->all();
    }

    /**
     * Return selectable payment methods supported on the POS screen.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function paymentMethodOptions(): array
    {
        $options = [
            PaymentMethod::Cash->value => 'Tunai (Cash)',
        ];

        $tenant = Filament::getTenant();

        if ($tenant instanceof Company) {
            $resolver = app(PaymentGatewayResolver::class);
            $byogConfig = $resolver->resolveTenantByogConfig($tenant);

            if ($byogConfig['is_own_midtrans'] && app(MidtransPaymentGeneratorService::class)->isAvailableForCompany($tenant)) {
                $enabledChannels = $byogConfig['enabled_channels'];
                $options['snap_midtrans'] = 'Midtrans Snap (Online)';

                foreach (MidtransCoreChannel::cases() as $channel) {
                    if (in_array($channel->value, $enabledChannels, true)) {
                        $options['snap_midtrans:'.$channel->value] = $channel->label().' — Midtrans (Online)';
                    }
                }
            }
        }

        $options[PaymentMethod::Qris->value] = 'QRIS Statis / Manual';
        $options[PaymentMethod::Transfer->value] = 'Transfer Bank';

        return $options;
    }

    /**
     * Return structured manual and tenant BYOG Direct-to-Channel Snap selector cards plus public Snap client config.
     *
     * @return array{
     *     has_online: bool,
     *     is_snap_direct: bool,
     *     manual_methods: list<array{value: string, label: string, subtitle: string}>,
     *     online_methods: list<array{value: string, label: string, subtitle: string}>,
     *     snap_js_url: string,
     *     snap_client_key: string
     * }
     */
    #[Computed]
    public function paymentSelectorConfig(): array
    {
        $manualMethods = [
            [
                'value' => PaymentMethod::Cash->value,
                'label' => 'Tunai (Cash)',
                'subtitle' => 'Lunas di kasir',
            ],
            [
                'value' => PaymentMethod::Qris->value,
                'label' => 'QRIS Statis',
                'subtitle' => 'QRIS manual toko',
            ],
            [
                'value' => PaymentMethod::Transfer->value,
                'label' => 'Transfer Bank',
                'subtitle' => 'Transfer manual',
            ],
        ];

        $onlineMethods = [];
        $hasOnline = false;
        $snapJsUrl = '';
        $snapClientKey = '';

        $tenant = Filament::getTenant();

        if ($tenant instanceof Company) {
            $resolver = app(PaymentGatewayResolver::class);
            $byogConfig = $resolver->resolveTenantByogConfig($tenant);

            if ($byogConfig['is_own_midtrans'] && app(MidtransPaymentGeneratorService::class)->isAvailableForCompany($tenant)) {
                $hasOnline = true;
                $enabledChannels = $byogConfig['enabled_channels'];

                try {
                    $credentials = $resolver->resolveForCompany($tenant);
                    $snapJsUrl = app(PlatformPaymentSettingService::class)->resolveSnapJsUrl($credentials->isProduction);
                    $snapClientKey = $credentials->clientKey;
                } catch (RuntimeException|DomainException) {
                    $snapJsUrl = '';
                    $snapClientKey = '';
                }

                foreach (MidtransCoreChannel::cases() as $channel) {
                    if (in_array($channel->value, $enabledChannels, true)) {
                        $onlineMethods[] = [
                            'value' => 'snap_midtrans:'.$channel->value,
                            'label' => $channel->label(),
                            'subtitle' => 'Midtrans Online',
                        ];
                    }
                }
            }
        }

        return [
            'has_online' => $hasOnline,
            'is_snap_direct' => $hasOnline,
            'manual_methods' => $manualMethods,
            'online_methods' => $onlineMethods,
            'snap_js_url' => $snapJsUrl,
            'snap_client_key' => $snapClientKey,
        ];
    }

    /**
     * Select an active payment method or Direct-to-Channel Midtrans option from the POS cards.
     */
    public function selectPaymentMethod(string $method): void
    {
        $this->paymentMethod = $method;
    }

    /**
     * Return active product categories belonging to the tenant that contain sellable variants.
     *
     * @return list<array{id: int, name: string}>
     */
    #[Computed]
    public function categories(): array
    {
        return Category::query()
            ->whereHas('products.variants', static function (Builder $query): void {
                $query->where('is_active', true);
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (Category $category): array => [
                'id' => (int) $category->getKey(),
                'name' => (string) $category->name,
            ])
            ->values()
            ->all();
    }

    /**
     * Filter the POS catalog grid by the selected category ID (or null for all categories).
     */
    public function selectCategory(?int $categoryId): void
    {
        $this->selectedCategoryId = $categoryId;
        unset($this->catalogItems);
    }

    /**
     * Return searchable active product variants with presentation-ready metadata, pricing, and branch stock.
     *
     * @return list<array{
     *     variant_id: int,
     *     product_name: string,
     *     variant_name: string,
     *     sku: string,
     *     category_id: int|null,
     *     category_name: string|null,
     *     image_url: string|null,
     *     initials: string,
     *     stock_label: string,
     *     stock_color: string,
     *     is_low_stock: bool,
     *     is_out_of_stock: bool,
     *     price_formatted: string,
     *     base_price_formatted: string,
     *     has_discount: bool
     * }>
     */
    #[Computed]
    public function catalogItems(): array
    {
        $shift = $this->activeShift;

        if (! $shift instanceof PosShift) {
            return [];
        }

        $searchTerm = trim($this->search);

        $variants = ProductVariant::query()
            ->with(['product.category'])
            ->where('is_active', true)
            ->when($this->selectedCategoryId !== null, function (Builder $query): void {
                $query->whereHas('product', function (Builder $productQuery): void {
                    $productQuery->where('category_id', $this->selectedCategoryId);
                });
            })
            ->when($searchTerm !== '', function (Builder $query) use ($searchTerm): void {
                $like = '%'.$searchTerm.'%';
                $query->where(function (Builder $sub) use ($like): void {
                    $sub->where('name', 'like', $like)
                        ->orWhere('sku', 'like', $like)
                        ->orWhere('barcode', 'like', $like)
                        ->orWhereHas('product', static function (Builder $productQuery) use ($like): void {
                            $productQuery->where('name', 'like', $like);
                        });
                });
            })
            ->orderBy('id')
            ->limit(36)
            ->get();

        $hasInventoryModule = $this->hasInventoryModuleEnabled();

        $stockByVariant = $hasInventoryModule
            ? InventoryStock::query()
                ->where('branch_id', $shift->branch_id)
                ->whereIn('product_variant_id', $variants->pluck('id')->all())
                ->pluck('quantity', 'product_variant_id')
            : collect();

        $pricingService = app(PricingCalculatorService::class);
        $items = [];

        foreach ($variants as $variant) {
            if ($variant->product === null) {
                continue;
            }

            $pricing = $pricingService->calculateVariantPrice($variant);
            $hasDiscount = bccomp($pricing->discountAmount, '0.0000', self::MONEY_SCALE) > 0;
            $trackStock = $hasInventoryModule && (bool) $variant->product->track_stock;
            $rawQty = $hasInventoryModule ? (string) ($stockByVariant[$variant->getKey()] ?? '0.00') : '0.00';
            $isOutOfStock = $hasInventoryModule && $trackStock && bccomp($rawQty, '0.00', self::QUANTITY_SCALE) <= 0;
            $isLowStock = $hasInventoryModule
                && $trackStock
                && ! $isOutOfStock
                && bccomp($rawQty, self::LOW_STOCK_THRESHOLD, self::QUANTITY_SCALE) <= 0;

            $stockColor = match (true) {
                ! $hasInventoryModule || ! $trackStock => 'gray',
                $isOutOfStock => 'danger',
                $isLowStock => 'warning',
                default => 'success',
            };

            $productName = trim((string) $variant->product->name);
            $variantName = $this->resolveDistinctVariantName($productName, (string) $variant->name);

            $items[] = [
                'variant_id' => (int) $variant->getKey(),
                'product_name' => $productName,
                'variant_name' => $variantName,
                'sku' => (string) $variant->sku,
                'category_id' => $variant->product->category_id !== null ? (int) $variant->product->category_id : null,
                'category_name' => $variant->product->category?->name,
                'image_url' => $variant->product->getImageUrl(),
                'initials' => $variant->product->getInitials(),
                'stock_label' => $hasInventoryModule ? $this->formatStockLabel($trackStock, $rawQty, $variant->unit->value) : '',
                'stock_color' => $stockColor,
                'is_low_stock' => $isLowStock,
                'is_out_of_stock' => $isOutOfStock,
                'price_formatted' => $this->formatRupiah($pricing->finalPrice),
                'base_price_formatted' => $this->formatRupiah($pricing->basePrice),
                'has_discount' => $hasDiscount,
            ];
        }

        return $items;
    }

    /**
     * Return pre-computed cart line items, voucher impact, tax, and grand total using bcmath.
     *
     * @return array{
     *     items: list<array{
     *         variant_id: int,
     *         product_name: string,
     *         variant_name: string,
     *         name: string,
     *         sku: string,
     *         unit: string,
     *         qty: string,
     *         qty_display: string,
     *         allows_decimal: bool,
     *         can_decrement: bool,
     *         can_increment: bool,
     *         image_url: string|null,
     *         initials: string,
     *         formatted_unit_price: string,
     *         formatted_subtotal: string
     *     }>,
     *     has_items: bool,
     *     formatted_subtotal: string,
     *     formatted_discount_total: string,
     *     formatted_tax_total: string,
     *     formatted_grand_total: string,
     *     tax_rate_label: string
     * }
     */
    #[Computed]
    public function cartSummary(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || $this->cart === []) {
            return [
                'items' => [],
                'has_items' => false,
                'formatted_subtotal' => $this->formatRupiah('0.0000'),
                'formatted_discount_total' => $this->formatRupiah('0.0000'),
                'formatted_tax_total' => $this->formatRupiah('0.0000'),
                'formatted_grand_total' => $this->formatRupiah('0.0000'),
                'tax_rate_label' => '0.00%',
            ];
        }

        $pricingService = app(PricingCalculatorService::class);
        $variantIds = array_keys($this->cart);
        $variants = ProductVariant::query()
            ->with('product')
            ->whereIn('id', $variantIds)
            ->get()
            ->keyBy('id');

        $shift = $this->activeShift;
        $hasInventoryModule = $this->hasInventoryModuleEnabled();
        $stockByVariant = $hasInventoryModule && $shift instanceof PosShift
            ? InventoryStock::query()
                ->where('branch_id', $shift->branch_id)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('quantity', 'product_variant_id')
            : collect();

        $lines = [];
        $grossSubtotal = '0.0000';
        $itemDiscountTotal = '0.0000';
        $netItemsSubtotal = '0.0000';

        foreach ($this->cart as $variantId => $entry) {
            /** @var ProductVariant|null $variant */
            $variant = $variants->get($variantId);

            if (! $variant instanceof ProductVariant || $variant->product === null) {
                continue;
            }

            $allowsDecimal = $this->allowsDecimalUnit($variant->unit->value);
            $qty = $this->normalizeQtyForUnit((string) ($entry['qty'] ?? '1.00'), $allowsDecimal) ?? '1.00';
            $pricing = $pricingService->calculateVariantPrice($variant);

            $lineGross = bcmul($qty, $pricing->basePrice, self::MONEY_SCALE);
            $lineDiscount = bcmul($qty, $pricing->discountAmount, self::MONEY_SCALE);
            $lineSubtotal = bcsub($lineGross, $lineDiscount, self::MONEY_SCALE);

            $grossSubtotal = bcadd($grossSubtotal, $lineGross, self::MONEY_SCALE);
            $itemDiscountTotal = bcadd($itemDiscountTotal, $lineDiscount, self::MONEY_SCALE);
            $netItemsSubtotal = bcadd($netItemsSubtotal, $lineSubtotal, self::MONEY_SCALE);

            $trackStock = $hasInventoryModule && (bool) $variant->product->track_stock;
            $availableStock = $hasInventoryModule ? (string) ($stockByVariant[$variant->getKey()] ?? '0.00') : '0.00';
            $nextQty = bcadd($qty, '1.00', self::QUANTITY_SCALE);
            $canIncrement = ! $hasInventoryModule || ! $trackStock || bccomp($nextQty, $availableStock, self::QUANTITY_SCALE) <= 0;
            $canDecrement = $allowsDecimal
                ? bccomp($qty, '0.01', self::QUANTITY_SCALE) > 0
                : bccomp($qty, '1.00', self::QUANTITY_SCALE) > 0;

            $productName = trim((string) $variant->product->name);
            $variantName = $this->resolveDistinctVariantName($productName, (string) $variant->name);

            $lines[] = [
                'variant_id' => (int) $variant->getKey(),
                'product_name' => $productName,
                'variant_name' => $variantName,
                'name' => $variantName !== '' ? "{$productName} - {$variantName}" : $productName,
                'sku' => (string) $variant->sku,
                'unit' => $variant->unit->value,
                'qty' => $qty,
                'qty_display' => $this->formatCartQtyDisplay($qty, $allowsDecimal),
                'allows_decimal' => $allowsDecimal,
                'can_decrement' => $canDecrement,
                'can_increment' => $canIncrement,
                'image_url' => $variant->product->getImageUrl(),
                'initials' => $variant->product->getInitials(),
                'formatted_unit_price' => $this->formatRupiah($pricing->finalPrice),
                'formatted_subtotal' => $this->formatRupiah($lineSubtotal),
            ];
        }

        $voucherDiscount = '0.0000';
        if ($this->appliedVoucherCode !== null && $this->appliedVoucherCode !== '') {
            try {
                $voucherResult = $pricingService->applyVoucher($tenant, $this->appliedVoucherCode, $netItemsSubtotal);
                $voucherDiscount = $voucherResult->discountAmount;
            } catch (DomainException|InvalidArgumentException) {
                $voucherDiscount = '0.0000';
            }
        }

        $discountTotal = bcadd($itemDiscountTotal, $voucherDiscount, self::MONEY_SCALE);
        $taxableBase = bcsub($grossSubtotal, $discountTotal, self::MONEY_SCALE);

        if (bccomp($taxableBase, '0.0000', self::MONEY_SCALE) < 0) {
            $taxableBase = '0.0000';
        }

        $taxRate = $this->resolveTaxRate($tenant);
        $taxTotal = bcdiv(bcmul($taxableBase, $taxRate, self::MONEY_SCALE), '100', self::MONEY_SCALE);
        $grandTotal = bcadd($taxableBase, $taxTotal, self::MONEY_SCALE);

        return [
            'items' => $lines,
            'has_items' => $lines !== [],
            'formatted_subtotal' => $this->formatRupiah($grossSubtotal),
            'formatted_discount_total' => $this->formatRupiah($discountTotal),
            'formatted_tax_total' => $this->formatRupiah($taxTotal),
            'formatted_grand_total' => $this->formatRupiah($grandTotal),
            'tax_rate_label' => $taxRate.'%',
        ];
    }

    /**
     * Add one unit of the selected variant to the active cart or increment its quantity.
     */
    public function addToCart(int $variantId): void
    {
        if (! $this->activeShift instanceof PosShift) {
            Notification::make()
                ->title('Silakan buka shift kasir terlebih dahulu.')
                ->warning()
                ->send();

            return;
        }

        $variant = ProductVariant::query()
            ->with('product')
            ->where('is_active', true)
            ->find($variantId);

        if (! $variant instanceof ProductVariant || $variant->product === null) {
            return;
        }

        $allowsDecimal = $this->allowsDecimalUnit($variant->unit->value);
        $currentQty = $this->normalizeQtyForUnit((string) ($this->cart[$variantId]['qty'] ?? '0.00'), $allowsDecimal) ?? '0.00';
        $newQty = bcadd($currentQty, '1', self::QUANTITY_SCALE);

        if (! $this->hasSufficientStockForQty($variant, $newQty)) {
            return;
        }

        $this->cart[$variantId] = [
            'variant_id' => $variantId,
            'qty' => $newQty,
        ];

        unset($this->cartSummary);
    }

    /**
     * Increment a cart item quantity by 1 using bcmath while respecting available branch stock.
     */
    public function incrementCartItem(int $variantId): void
    {
        if (! isset($this->cart[$variantId]) || ! $this->activeShift instanceof PosShift) {
            return;
        }

        $variant = ProductVariant::query()
            ->with('product')
            ->where('is_active', true)
            ->find($variantId);

        if (! $variant instanceof ProductVariant || $variant->product === null) {
            return;
        }

        $allowsDecimal = $this->allowsDecimalUnit($variant->unit->value);
        $currentQty = $this->normalizeQtyForUnit((string) ($this->cart[$variantId]['qty'] ?? '1.00'), $allowsDecimal) ?? '1.00';
        $newQty = bcadd($currentQty, '1', self::QUANTITY_SCALE);

        if (! $this->hasSufficientStockForQty($variant, $newQty)) {
            return;
        }

        $this->cart[$variantId]['qty'] = $newQty;

        unset($this->cartSummary);
    }

    /**
     * Decrement a cart item quantity by 1 using bcmath, clamping whole-number units at minimum 1.
     */
    public function decrementCartItem(int $variantId): void
    {
        if (! isset($this->cart[$variantId])) {
            return;
        }

        $variant = ProductVariant::query()->find($variantId);
        $allowsDecimal = $variant instanceof ProductVariant && $this->allowsDecimalUnit($variant->unit->value);
        $currentQty = $this->normalizeQtyForUnit((string) ($this->cart[$variantId]['qty'] ?? '1.00'), $allowsDecimal) ?? '1.00';
        $decremented = bcsub($currentQty, '1', self::QUANTITY_SCALE);
        $minimum = $allowsDecimal ? '0.01' : '1.00';

        $this->cart[$variantId]['qty'] = bccomp($decremented, $minimum, self::QUANTITY_SCALE) >= 0
            ? $decremented
            : $minimum;

        unset($this->cartSummary);
    }

    /**
     * Update a cart line quantity, enforcing positive integers for non-decimal units and respecting branch stock.
     */
    public function updateCartItemQuantity(int $variantId, string $qty): void
    {
        if (! isset($this->cart[$variantId])) {
            return;
        }

        $variant = ProductVariant::query()
            ->with('product')
            ->where('is_active', true)
            ->find($variantId);

        if (! $variant instanceof ProductVariant || $variant->product === null) {
            unset($this->cart[$variantId], $this->cartSummary);

            return;
        }

        $allowsDecimal = $this->allowsDecimalUnit($variant->unit->value);
        $normalized = $this->normalizeQtyForUnit($qty, $allowsDecimal);

        if ($normalized === null) {
            if (! $allowsDecimal) {
                Notification::make()
                    ->title('Kuantitas untuk satuan '.$variant->unit->value.' harus berupa bilangan bulat minimal 1.')
                    ->warning()
                    ->send();

                unset($this->cartSummary);

                return;
            }

            unset($this->cart[$variantId], $this->cartSummary);

            return;
        }

        if (! $this->hasSufficientStockForQty($variant, $normalized)) {
            unset($this->cartSummary);

            return;
        }

        $this->cart[$variantId]['qty'] = $normalized;

        unset($this->cartSummary);
    }

    /**
     * Backward-compatible alias delegating cart quantity updates to updateCartItemQuantity.
     */
    public function updateCartQty(int $variantId, string $qty): void
    {
        $this->updateCartItemQuantity($variantId, $qty);
    }

    /**
     * Remove a product variant line from the active cart.
     */
    public function removeFromCart(int $variantId): void
    {
        unset($this->cart[$variantId], $this->cartSummary);
    }

    /**
     * Validate and apply the entered voucher code against the current cart subtotal.
     */
    public function applyVoucher(): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || $this->cart === []) {
            $this->voucherFeedbackValid = false;
            $this->voucherFeedback = 'Tambahkan item ke keranjang sebelum menggunakan voucher.';

            return;
        }

        $netItemsSubtotal = $this->computeNetItemsSubtotal();

        try {
            $result = app(PricingCalculatorService::class)->applyVoucher(
                company: $tenant,
                voucherCode: $this->voucherCode,
                orderSubtotal: $netItemsSubtotal,
            );

            $this->appliedVoucherCode = $result->voucher->code;
            $this->voucherCode = $result->voucher->code;
            $this->voucherFeedbackValid = true;
            $this->voucherFeedback = "Voucher {$result->voucher->code} aktif (-".$this->formatRupiah($result->discountAmount).').';
        } catch (DomainException|InvalidArgumentException $exception) {
            $this->appliedVoucherCode = null;
            $this->voucherFeedbackValid = false;
            $this->voucherFeedback = $exception->getMessage();
        }

        unset($this->cartSummary);
    }

    /**
     * Clear any currently applied voucher from the cashier cart.
     */
    public function clearVoucher(): void
    {
        $this->voucherCode = '';
        $this->appliedVoucherCode = null;
        $this->voucherFeedback = '';
        $this->voucherFeedbackValid = false;

        unset($this->cartSummary);
    }

    /**
     * Create and immediately settle the POS order through OrderCreationService and OrderPaymentService.
     */
    public function checkout(): void
    {
        $tenant = Filament::getTenant();
        $shift = $this->activeShift;
        /** @var User|null $user */
        $user = Auth::user();

        if (! $tenant instanceof Company || ! $shift instanceof PosShift || ! $user instanceof User) {
            Notification::make()
                ->title('Shift kasir aktif diperlukan untuk menyelesaikan transaksi.')
                ->danger()
                ->send();

            return;
        }

        if ($this->cart === []) {
            Notification::make()
                ->title('Keranjang masih kosong.')
                ->warning()
                ->send();

            return;
        }

        $itemsPayload = array_values(array_map(static fn (array $entry): array => [
            'product_variant_id' => (int) $entry['variant_id'],
            'qty' => (string) $entry['qty'],
        ], $this->cart));

        $contact = $this->contactId !== null
            ? Contact::query()->find($this->contactId)
            : null;

        $paymentAccount = $this->hasAccountingModule && $this->paymentAccountId !== null
            ? Account::query()->where('type', AccountType::Asset->value)->find($this->paymentAccountId)
            : null;

        $selectedTagIds = $this->selectedTagId !== null && $this->selectedTagId > 0
            ? [$this->selectedTagId]
            : [];

        try {
            if ($this->isOnlineMidtransMethod($this->paymentMethod)) {
                $order = app(OrderCreationService::class)->createOrder(
                    company: $tenant,
                    branch: $shift->branch,
                    channel: OrderChannel::Pos,
                    items: $itemsPayload,
                    contact: $contact,
                    posShift: $shift,
                    voucherCode: $this->appliedVoucherCode,
                    createdBy: $user,
                    notes: trim($this->orderNotes) !== '' ? trim($this->orderNotes) : null,
                    initialStatus: OrderStatus::Pending,
                    tagIds: $selectedTagIds,
                );

                $generator = app(MidtransPaymentGeneratorService::class);
                $payment = match (true) {
                    $this->paymentMethod === 'snap_midtrans' => $generator->generateSnapPayment($order),
                    str_starts_with($this->paymentMethod, 'snap_midtrans:') => $generator->generateSnapPayment(
                        order: $order,
                        selectedChannel: substr($this->paymentMethod, 14),
                    ),
                    $this->paymentMethod === 'qris_midtrans' => $generator->generateQrisPayment($order),
                    $this->paymentMethod === 'gopay_midtrans' => $generator->generateSnapPayment(
                        order: $order,
                        selectedChannel: MidtransCoreChannel::Gopay,
                    ),
                    default => $generator->generateVirtualAccountPayment(
                        $order,
                        $this->resolveVaChannelFromMethod($this->paymentMethod),
                    ),
                };

                $this->populatePendingMidtransPanel($tenant, $order, $payment);
                $this->resetCheckoutCartState();

                if ($payment->snap_token) {
                    $this->dispatch(
                        'open-midtrans-snap',
                        snapToken: (string) ($this->pendingQrisPayment['snap_token'] ?? ''),
                        snapJsUrl: (string) ($this->pendingQrisPayment['snap_js_url'] ?? ''),
                        clientKey: (string) ($this->pendingQrisPayment['snap_client_key'] ?? ''),
                        paymentUrl: (string) ($this->pendingQrisPayment['payment_url'] ?? ''),
                        orderNumber: $order->order_number,
                    );
                }

                Notification::make()
                    ->title("Order {$order->order_number} dibuat. Menunggu pembayaran Midtrans.")
                    ->info()
                    ->send();

                return;
            }

            $order = app(OrderCreationService::class)->createOrder(
                company: $tenant,
                branch: $shift->branch,
                channel: OrderChannel::Pos,
                items: $itemsPayload,
                contact: $contact,
                posShift: $shift,
                voucherCode: $this->appliedVoucherCode,
                createdBy: $user,
                notes: trim($this->orderNotes) !== '' ? trim($this->orderNotes) : null,
                initialStatus: OrderStatus::Completed,
                tagIds: $selectedTagIds,
            );

            app(OrderPaymentService::class)->recordManualPayment(
                order: $order,
                method: PaymentMethod::from($this->paymentMethod),
                amount: (string) $order->grand_total,
                account: $paymentAccount,
                recordedBy: $user,
                notes: 'Settled via POS Cashier',
            );

            $this->recordLastCompletedOrder($tenant, $order);
            $this->resetCheckoutCartState();

            Notification::make()
                ->title("Transaksi {$order->order_number} berhasil dibayar.")
                ->success()
                ->send();
        } catch (DomainException|InvalidArgumentException|RuntimeException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Actively synchronize the pending BYOG Midtrans payment status with Midtrans Status API and refresh POS state.
     */
    public function checkQrisPaymentStatus(): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || $this->pendingQrisPayment === null) {
            return;
        }

        $payment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->find((int) $this->pendingQrisPayment['payment_id']);

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->find((int) $this->pendingQrisPayment['order_id']);

        if (! $payment instanceof Payment || ! $order instanceof Order) {
            $this->pendingQrisPayment = null;

            return;
        }

        if ($payment->gateway_mode === PaymentGatewayMode::OwnMidtrans && $payment->status === PaymentTransactionStatus::Pending) {
            try {
                $payment = app(OrderPaymentService::class)->syncPaymentStatusFromMidtrans($payment);
            } catch (DomainException $exception) {
                Notification::make()
                    ->title($exception->getMessage())
                    ->danger()
                    ->send();

                return;
            }
        }

        $payment = $payment->fresh() ?? $payment;
        $order = $order->fresh() ?? $order;

        $gatewayResolver = app(PaymentGatewayResolver::class);
        $tenantTimezone = $gatewayResolver->resolveTenantTimezone($tenant);
        $formattedExpiresAt = $gatewayResolver->formatDateTimeForCompany($tenant, $payment->expires_at);

        $this->pendingQrisPayment['expires_at_label'] = $formattedExpiresAt;
        $this->pendingQrisPayment['expires_at_formatted'] = $formattedExpiresAt;
        $this->pendingQrisPayment['expires_at_iso'] = $payment->expires_at?->copy()->timezone($tenantTimezone)->toIso8601String();

        if ($payment->status === PaymentTransactionStatus::Paid || $order->payment_status === PaymentStatus::Paid) {
            if ($order->channel === OrderChannel::Pos && $order->order_status === OrderStatus::Pending) {
                $order->update(['order_status' => OrderStatus::Completed]);
            }

            $formattedTotal = $this->formatRupiah((string) $order->grand_total);
            $this->recordLastCompletedOrder($tenant, $order);
            $this->pendingQrisPayment = null;
            $this->resetCheckoutCartState();

            Notification::make()
                ->title("Pembayaran order {$order->order_number} sebesar {$formattedTotal} telah lunas.")
                ->success()
                ->send();

            return;
        }

        if ($payment->status === PaymentTransactionStatus::Failed) {
            $this->pendingQrisPayment['status_label'] = 'Gagal / Kedaluwarsa';
            $this->pendingQrisPayment['status_color'] = 'danger';
            $this->pendingQrisPayment['is_expired'] = true;

            Notification::make()
                ->title('Pembayaran kedaluwarsa atau dibatalkan di Midtrans.')
                ->danger()
                ->send();

            return;
        }

        if ($payment->expires_at !== null && $payment->expires_at->isPast()) {
            $this->pendingQrisPayment['status_label'] = 'Kedaluwarsa';
            $this->pendingQrisPayment['status_color'] = 'danger';
            $this->pendingQrisPayment['is_expired'] = true;

            Notification::make()
                ->title("Batas waktu pembayaran {$order->order_number} telah berakhir.")
                ->warning()
                ->send();

            return;
        }

        $this->pendingQrisPayment['is_expired'] = false;

        Notification::make()
            ->title("Order {$order->order_number} masih menunggu pembayaran di Midtrans.")
            ->info()
            ->send();
    }

    /**
     * Cancel the active unpaid online transaction via OrderPaymentService and restore voucher usage.
     */
    public function cancelPendingOnlinePayment(): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || $this->pendingQrisPayment === null) {
            return;
        }

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->find((int) $this->pendingQrisPayment['order_id']);

        if (! $order instanceof Order) {
            $this->pendingQrisPayment = null;

            return;
        }

        try {
            $actor = Auth::user();
            $cancelledOrder = app(OrderPaymentService::class)->cancelPendingOnlineOrder(
                order: $order,
                actor: $actor instanceof User ? $actor : null,
                reason: 'Dibatalkan oleh kasir dari POS',
            );

            $this->pendingQrisPayment = null;
            unset($this->catalogItems);

            Notification::make()
                ->title("Transaksi {$cancelledOrder->order_number} berhasil dibatalkan.")
                ->warning()
                ->send();
        } catch (DomainException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Dismiss the pending QRIS Midtrans panel from the cashier workspace.
     */
    public function dismissQrisPanel(): void
    {
        $this->pendingQrisPayment = null;
    }

    /**
     * Dismiss the completed transaction thermal receipt banner from the cashier workspace.
     */
    public function dismissLastCompletedOrder(): void
    {
        $this->lastCompletedOrder = null;
    }

    /**
     * Store the latest paid POS order details and thermal receipt URLs for immediate cashier printing.
     */
    private function recordLastCompletedOrder(Company $tenant, Order $order): void
    {
        $this->lastCompletedOrder = [
            'order_id' => (int) $order->getKey(),
            'order_number' => $order->order_number,
            'formatted_total' => $this->formatRupiah((string) $order->grand_total),
            'receipt_url_80' => route('transaction.print.pos-receipt', [
                'company' => $tenant->slug,
                'orderId' => $order->getKey(),
                'width' => 80,
                'autoprint' => 1,
            ]),
            'receipt_url_58' => route('transaction.print.pos-receipt', [
                'company' => $tenant->slug,
                'orderId' => $order->getKey(),
                'width' => 58,
                'autoprint' => 1,
            ]),
        ];
    }

    /**
     * Determine whether the selected payment method routes through online Midtrans generation.
     */
    private function isOnlineMidtransMethod(string $method): bool
    {
        if ($method === 'snap_midtrans' || str_starts_with($method, 'snap_midtrans:')) {
            return true;
        }

        if (! str_ends_with($method, '_midtrans')) {
            return false;
        }

        $channelSlug = substr($method, 0, -9);

        return MidtransCoreChannel::tryFrom($channelSlug) instanceof MidtransCoreChannel;
    }

    /**
     * Map a POS VA payment method slug to its MidtransCoreChannel enum.
     */
    private function resolveVaChannelFromMethod(string $method): MidtransCoreChannel
    {
        $channelSlug = str_ends_with($method, '_midtrans') ? substr($method, 0, -9) : $method;
        $channel = MidtransCoreChannel::tryFrom($channelSlug);

        if (! $channel instanceof MidtransCoreChannel || ! $channel->isVirtualAccount()) {
            throw new InvalidArgumentException("Unsupported POS VA payment method [{$method}].");
        }

        return $channel;
    }

    /**
     * Populate the cashier pending Midtrans panel with Snap, QRIS, or VA details using public client_key only.
     */
    private function populatePendingMidtransPanel(Company $tenant, Order $order, Payment $payment): void
    {
        if ($payment->status === PaymentTransactionStatus::Paid || $order->payment_status === PaymentStatus::Paid) {
            $this->pendingQrisPayment = null;

            return;
        }

        $gatewayResolver = app(PaymentGatewayResolver::class);
        $settingService = app(PlatformPaymentSettingService::class);
        $snapJsUrl = $settingService->resolveSnapJsUrl(false);
        $clientKey = '';

        try {
            $credentials = $gatewayResolver->resolveForCompany($tenant);
            $snapJsUrl = $settingService->resolveSnapJsUrl($credentials->isProduction);
            $clientKey = $credentials->clientKey;
        } catch (RuntimeException|DomainException) {
            $clientKey = '';
        }

        $channelSlug = (string) ($payment->payment_channel ?? ($payment->snap_token ? 'snap' : 'qris'));
        $paymentMode = $payment->snap_token ? 'snap' : 'core_api';
        $channelEnum = MidtransCoreChannel::tryFrom($channelSlug);
        $channelLabel = $paymentMode === 'snap'
            ? ($channelEnum instanceof MidtransCoreChannel ? 'Midtrans Snap • '.$channelEnum->label() : 'Midtrans Snap')
            : ($channelEnum?->label() ?? 'QRIS');

        $heading = match (true) {
            $paymentMode === 'snap' => 'Status Pembayaran Midtrans Snap',
            $channelSlug === 'qris' => 'Status Pembayaran QRIS Midtrans',
            default => 'Status Pembayaran Virtual Account Midtrans',
        };

        $tenantTimezone = $gatewayResolver->resolveTenantTimezone($tenant);
        $formattedExpiresAt = $gatewayResolver->formatDateTimeForCompany($tenant, $payment->expires_at);

        $this->pendingQrisPayment = [
            'order_id' => (int) $order->getKey(),
            'order_number' => $order->order_number,
            'payment_id' => (int) $payment->getKey(),
            'heading' => $heading,
            'payment_mode' => $paymentMode,
            'payment_channel' => $channelSlug,
            'channel_label' => $channelLabel,
            'gateway_reference' => (string) ($payment->gateway_reference ?? $order->order_number),
            'snap_token' => (string) ($payment->snap_token ?? ''),
            'snap_js_url' => $snapJsUrl,
            'snap_client_key' => $clientKey,
            'qris_string' => (string) ($payment->qris_string ?? ''),
            'qris_url' => (string) ($payment->qris_url ?? $payment->payment_url ?? ''),
            'va_bank' => strtoupper((string) ($payment->va_bank ?? '')),
            'va_number' => (string) ($payment->va_number ?? ''),
            'payment_url' => $payment->payment_url,
            'formatted_amount' => $this->formatRupiah((string) $payment->amount),
            'expires_at_label' => $formattedExpiresAt,
            'expires_at_formatted' => $formattedExpiresAt,
            'expires_at_iso' => $payment->expires_at?->copy()->timezone($tenantTimezone)->toIso8601String(),
            'is_expired' => $payment->expires_at !== null && $payment->expires_at->isPast(),
            'status_label' => 'Menunggu Pembayaran',
            'status_color' => 'warning',
            'is_paid' => false,
        ];
    }

    /**
     * Reset cart, customer, notes, and voucher state after an order is placed.
     */
    private function resetCheckoutCartState(): void
    {
        $this->cart = [];
        $this->contactId = null;
        $this->orderNotes = '';
        $this->clearVoucher();
        unset($this->catalogItems, $this->cartSummary);
    }

    /**
     * Compute the sum of net item subtotals after variant discounts using bcmath.
     */
    private function computeNetItemsSubtotal(): string
    {
        $pricingService = app(PricingCalculatorService::class);
        $variants = ProductVariant::query()
            ->whereIn('id', array_keys($this->cart))
            ->get()
            ->keyBy('id');

        $netTotal = '0.0000';

        foreach ($this->cart as $variantId => $entry) {
            $variant = $variants->get($variantId);

            if (! $variant instanceof ProductVariant) {
                continue;
            }

            $qty = $this->normalizePositiveQty((string) ($entry['qty'] ?? '1.00')) ?? '1.00';
            $pricing = $pricingService->calculateVariantPrice($variant);
            $lineSubtotal = bcmul($qty, $pricing->finalPrice, self::MONEY_SCALE);
            $netTotal = bcadd($netTotal, $lineSubtotal, self::MONEY_SCALE);
        }

        return $netTotal;
    }

    /**
     * Resolve the configured company tax rate percentage string.
     */
    private function resolveTaxRate(Company $company): string
    {
        $settings = CompanySetting::query()
            ->where('company_id', $company->getKey())
            ->first();

        if (! $settings instanceof CompanySetting || $settings->tax_rate === null) {
            return '0.00';
        }

        return bcadd((string) $settings->tax_rate, '0', self::QUANTITY_SCALE);
    }

    /**
     * Validate and normalize a strictly positive decimal quantity string to 2 decimal places.
     */
    private function normalizePositiveQty(string $value): ?string
    {
        $trimmed = trim($value);

        if (! preg_match('/^\d+(\.\d+)?$/', $trimmed)) {
            return null;
        }

        $normalized = bcadd($trimmed, '0', self::QUANTITY_SCALE);

        return bccomp($normalized, '0.00', self::QUANTITY_SCALE) > 0 ? $normalized : null;
    }

    /**
     * Format a bcmath decimal string as an Indonesian Rupiah display string.
     */
    private function formatRupiah(string $amount): string
    {
        $isNegative = str_starts_with($amount, '-');
        $absolute = $isNegative ? substr($amount, 1) : $amount;
        $formatted = 'Rp '.number_format((float) $absolute, 2, ',', '.');

        return $isNegative ? '-'.$formatted : $formatted;
    }

    /**
     * Return a distinct variant label, omitting redundant duplication when it matches the product name.
     */
    private function resolveDistinctVariantName(string $productName, string $rawVariantName): string
    {
        $trimmedVariant = trim($rawVariantName);

        if ($trimmedVariant === '' || mb_strtolower($trimmedVariant) === mb_strtolower($productName)) {
            return '';
        }

        return $trimmedVariant;
    }

    /**
     * Format branch stock quantity cleanly, stripping trailing .00 on whole numbers and using comma decimals.
     */
    private function formatStockLabel(bool $trackStock, string $rawQty, string $unitValue): string
    {
        if (! $trackStock) {
            return 'Jasa / Non-Stok';
        }

        $normalized = bcadd($rawQty, '0', self::QUANTITY_SCALE);
        [$integerPart, $decimalPart] = explode('.', $normalized);
        $formattedInt = number_format((int) $integerPart, 0, ',', '.');
        $trimmedDecimal = rtrim($decimalPart, '0');
        $formattedQty = $trimmedDecimal !== '' ? "{$formattedInt},{$trimmedDecimal}" : $formattedInt;

        return "{$formattedQty} {$unitValue}";
    }

    /**
     * Determine whether the given measurement unit allows fractional/decimal quantities.
     */
    private function allowsDecimalUnit(string $unit): bool
    {
        return in_array(mb_strtolower(trim($unit)), self::DECIMAL_UNITS, true);
    }

    /**
     * Normalize a cart quantity string according to whether the unit permits decimal values.
     */
    private function normalizeQtyForUnit(string $value, bool $allowsDecimal): ?string
    {
        $normalized = $this->normalizePositiveQty($value);

        if ($normalized === null) {
            return null;
        }

        if ($allowsDecimal) {
            return $normalized;
        }

        $roundedWhole = max(1, (int) round((float) $normalized));

        return bcadd((string) $roundedWhole, '0', self::QUANTITY_SCALE);
    }

    /**
     * Format a normalized cart quantity string for clean UI display without trailing zero padding.
     */
    private function formatCartQtyDisplay(string $qty, bool $allowsDecimal): string
    {
        if (! $allowsDecimal) {
            return (string) max(1, (int) round((float) $qty));
        }

        $trimmed = rtrim(rtrim(bcadd($qty, '0', self::QUANTITY_SCALE), '0'), '.');

        return $trimmed !== '' ? $trimmed : '1';
    }

    /**
     * Determine whether the active Filament tenant has subscribed to the inventory module.
     */
    private function hasInventoryModuleEnabled(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company && $tenant->hasActiveModule('inventory');
    }

    /**
     * Verify that the requested cart quantity does not exceed available branch stock for tracked products.
     */
    private function hasSufficientStockForQty(ProductVariant $variant, string $targetQty): bool
    {
        /** Allow adding and incrementing any catalog item when the inventory module is inactive. */
        if (! $this->hasInventoryModuleEnabled()) {
            return true;
        }

        if ($variant->product === null || ! (bool) $variant->product->track_stock) {
            return true;
        }

        $shift = $this->activeShift;

        if (! $shift instanceof PosShift) {
            return false;
        }

        $availableStock = (string) (InventoryStock::query()
            ->where('branch_id', $shift->branch_id)
            ->where('product_variant_id', $variant->getKey())
            ->value('quantity') ?? '0.00');

        if (bccomp($targetQty, $availableStock, self::QUANTITY_SCALE) > 0) {
            $stockLabel = $this->formatStockLabel(true, $availableStock, $variant->unit->value);

            Notification::make()
                ->title("Stok {$variant->product->name} tidak mencukupi (tersedia: {$stockLabel}).")
                ->warning()
                ->send();

            return false;
        }

        return true;
    }
}
