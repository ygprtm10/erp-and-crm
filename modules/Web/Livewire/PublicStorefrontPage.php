<?php

declare(strict_types=1);

namespace Modules\Web\Livewire;

use App\Models\Company;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Modules\Core\Models\Category;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Services\PricingCalculatorService;
use Modules\Web\Data\CatalogProductData;
use Modules\Web\Data\CatalogVariantData;
use Modules\Web\Enums\WebAccentColor;
use Modules\Web\Filament\Support\WebLabels;
use Modules\Web\Models\WebBanner;
use Modules\Web\Models\WebSite;
use Modules\Web\Services\PublicStorefrontService;

/**
 * Full-page public Livewire 4 storefront displaying company profile, banners, discounted catalog, and checkout.
 */
#[Layout('web::layouts.public')]
class PublicStorefrontPage extends Component
{
    private const MONEY_SCALE = 4;

    private const QUANTITY_SCALE = 2;

    /**
     * Resolved tenant company ID.
     */
    public int $companyId;

    /**
     * Resolved tenant slug for URL generation.
     */
    public string $companySlug;

    /**
     * Optional active category filter ID.
     */
    public ?int $selectedCategoryId = null;

    /**
     * Catalog search keyword.
     */
    public string $search = '';

    /**
     * Shopping cart quantities keyed by product_variant_id.
     *
     * @var array<int, string>
     */
    public array $cart = [];

    /**
     * Customer checkout name input.
     */
    public string $customerName = '';

    /**
     * Customer checkout phone number input.
     */
    public string $customerPhone = '';

    /**
     * Customer checkout email input.
     */
    public string $customerEmail = '';

    /**
     * Customer checkout address input.
     */
    public string $customerAddress = '';

    /**
     * Optional promotional voucher code input.
     */
    public string $voucherCode = '';

    /**
     * Optional customer order notes.
     */
    public string $orderNotes = '';

    /**
     * Pre-formatted confirmation payload after a successful web checkout.
     *
     * @var array{order_number: string, formatted_grand_total: string, track_url: string}|null
     */
    public ?array $submittedOrder = null;

    /**
     * Friendly validation or domain error message for storefront checkout.
     */
    public ?string $errorMessage = null;

    /**
     * Resolve and authorize the published tenant company on mount (throws 404 when inactive/draft).
     */
    public function mount(Company $company): void
    {
        $resolved = app(PublicStorefrontService::class)->resolvePublishedCompany($company->slug);

        $this->companyId = (int) $resolved->getKey();
        $this->companySlug = $resolved->slug;
    }

    /**
     * Provide site branding, contact metadata, and static accent utility classes.
     *
     * @return array{
     *     site_title: string,
     *     tagline: string|null,
     *     about_text: string|null,
     *     address_display: string|null,
     *     opening_hours: string|null,
     *     whatsapp_url: string|null,
     *     instagram_url: string|null,
     *     enable_online_order: bool,
     *     has_laundry_module: bool,
     *     track_url: string,
     *     accent_button_classes: string,
     *     accent_badge_classes: string,
     *     meta_description: string|null
     * }
     */
    #[Computed]
    public function siteInfo(): array
    {
        $company = $this->resolveCompany();
        $site = WebSite::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $this->companyId)
            ->firstOrFail();

        $accent = $site->accent_color instanceof WebAccentColor ? $site->accent_color : WebAccentColor::Slate;
        $whatsappDigits = preg_replace('/\D+/', '', (string) ($site->whatsapp_number ?? '')) ?? '';
        $whatsappUrl = $site->enable_whatsapp_inquiry && $whatsappDigits !== ''
            ? 'https://wa.me/'.$whatsappDigits
            : null;

        return [
            'site_title' => $site->site_title,
            'tagline' => $site->tagline,
            'about_text' => $site->about_text,
            'address_display' => $site->address_display,
            'opening_hours' => $site->opening_hours,
            'whatsapp_url' => $whatsappUrl,
            'instagram_url' => $site->instagram_url,
            'enable_online_order' => (bool) $site->enable_online_order,
            'has_laundry_module' => $company->hasActiveModule('laundry'),
            'track_url' => route('web.laundry.track', ['company' => $this->companySlug]),
            'accent_button_classes' => WebLabels::publicAccentButtonClasses($accent),
            'accent_badge_classes' => WebLabels::publicAccentBadgeClasses($accent),
            'meta_description' => $site->meta_description,
        ];
    }

    /**
     * Load active promotional banners ordered by sort_order.
     *
     * @return list<array{title: string, subtitle: string|null, cta_label: string|null, cta_url: string|null}>
     */
    #[Computed]
    public function banners(): array
    {
        return WebBanner::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $this->companyId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(static fn (WebBanner $banner): array => [
                'title' => $banner->title,
                'subtitle' => $banner->subtitle,
                'cta_label' => $banner->cta_label,
                'cta_url' => $banner->cta_url,
            ])
            ->values()
            ->all();
    }

    /**
     * Load categories attached to web-visible products of this tenant.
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
                    ->where('show_on_web', true);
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
     * Load filtered web catalog products with pre-formatted effective and strike-through pricing.
     *
     * @return list<array{
     *     id: int,
     *     name: string,
     *     category_name: string|null,
     *     variants: list<array{
     *         id: int,
     *         name: string,
     *         sku: string,
     *         unit: string,
     *         formatted_final_price: string,
     *         formatted_base_price: string,
     *         has_discount: bool
     *     }>
     * }>
     */
    #[Computed]
    public function catalogItems(): array
    {
        $company = $this->resolveCompany();

        /** @var Collection<int, CatalogProductData> $items */
        $items = app(PublicStorefrontService::class)->getCatalogProducts(
            company: $company,
            categoryId: $this->selectedCategoryId,
            search: $this->search,
        );

        return $items
            ->map(static function (CatalogProductData $productData): array {
                $variants = $productData->variants
                    ->map(static function (CatalogVariantData $variantData): array {
                        $hasDiscount = bccomp($variantData->pricing->discountAmount, '0.0000', self::MONEY_SCALE) > 0;

                        return [
                            'id' => (int) $variantData->variant->getKey(),
                            'name' => $variantData->variant->name,
                            'sku' => $variantData->variant->sku,
                            'unit' => $variantData->variant->unit->value,
                            'formatted_final_price' => WebLabels::formatRupiah($variantData->pricing->finalPrice),
                            'formatted_base_price' => WebLabels::formatRupiah($variantData->pricing->basePrice),
                            'has_discount' => $hasDiscount,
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
     * Compute pre-formatted storefront cart lines and subtotal using bcmath precision.
     *
     * @return array{
     *     has_items: bool,
     *     total_qty: int,
     *     formatted_subtotal: string,
     *     items: list<array{variant_id: int, name: string, qty: string, unit: string, formatted_line_total: string}>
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

        foreach ($this->cart as $variantId => $qty) {
            /** @var ProductVariant|null $variant */
            $variant = $variants->get($variantId);

            if (! $variant instanceof ProductVariant || $variant->product === null) {
                continue;
            }

            $normalizedQty = bcadd((string) $qty, '0', self::QUANTITY_SCALE);
            $pricing = $pricingService->calculateVariantPrice($variant);
            $lineTotal = bcmul($normalizedQty, $pricing->finalPrice, self::MONEY_SCALE);
            $subtotal = bcadd($subtotal, $lineTotal, self::MONEY_SCALE);
            $totalQty += (int) ceil((float) $normalizedQty);

            $lines[] = [
                'variant_id' => (int) $variant->getKey(),
                'name' => "{$variant->product->name} - {$variant->name}",
                'qty' => rtrim(rtrim($normalizedQty, '0'), '.'),
                'unit' => $variant->unit->value,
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
     * Filter the storefront catalog by category ID.
     */
    public function selectCategory(?int $categoryId): void
    {
        $this->selectedCategoryId = $categoryId;
        unset($this->catalogItems);
    }

    /**
     * Add one unit of the given product variant to the public storefront cart.
     */
    public function addToCart(int $variantId): void
    {
        $this->errorMessage = null;
        $currentQty = (string) ($this->cart[$variantId] ?? '0.00');
        $this->cart[$variantId] = bcadd($currentQty, '1.00', self::QUANTITY_SCALE);
        unset($this->cartSummary);
    }

    /**
     * Decrease quantity of the given product variant by one or remove when zero.
     */
    public function decrementCart(int $variantId): void
    {
        if (! isset($this->cart[$variantId])) {
            return;
        }

        $nextQty = bcsub((string) $this->cart[$variantId], '1.00', self::QUANTITY_SCALE);

        if (bccomp($nextQty, '0.00', self::QUANTITY_SCALE) <= 0) {
            unset($this->cart[$variantId]);
        } else {
            $this->cart[$variantId] = $nextQty;
        }

        unset($this->cartSummary);
    }

    /**
     * Remove a product variant line from the storefront cart.
     */
    public function removeFromCart(int $variantId): void
    {
        unset($this->cart[$variantId], $this->cartSummary);
    }

    /**
     * Submit the public web order via PublicStorefrontService and display the order summary.
     */
    public function submitOrder(): void
    {
        $this->errorMessage = null;

        if ($this->cart === []) {
            $this->errorMessage = 'Silakan pilih minimal satu produk terlebih dahulu.';

            return;
        }

        if (trim($this->customerName) === '') {
            $this->errorMessage = 'Nama pemesan wajib diisi.';

            return;
        }

        $items = [];
        foreach ($this->cart as $variantId => $qty) {
            $items[] = [
                'product_variant_id' => (int) $variantId,
                'qty' => (string) $qty,
            ];
        }

        try {
            $order = app(PublicStorefrontService::class)->placePublicWebOrder(
                company: $this->resolveCompany(),
                customerData: [
                    'name' => $this->customerName,
                    'phone' => $this->customerPhone !== '' ? $this->customerPhone : null,
                    'email' => $this->customerEmail !== '' ? $this->customerEmail : null,
                    'address' => $this->customerAddress !== '' ? $this->customerAddress : null,
                ],
                items: $items,
                voucherCode: trim($this->voucherCode) !== '' ? trim($this->voucherCode) : null,
                notes: trim($this->orderNotes) !== '' ? trim($this->orderNotes) : null,
            );

            $this->submittedOrder = [
                'order_number' => $order->order_number,
                'formatted_grand_total' => WebLabels::formatRupiah((string) $order->grand_total),
                'track_url' => route('web.laundry.track', [
                    'company' => $this->companySlug,
                    'orderNumber' => $order->order_number,
                ]),
            ];

            $this->cart = [];
            $this->voucherCode = '';
            $this->orderNotes = '';
            unset($this->cartSummary);
        } catch (DomainException|InvalidArgumentException $exception) {
            $this->errorMessage = $exception->getMessage();
        }
    }

    /**
     * Render the public storefront view with dynamic page title and SEO metadata.
     */
    public function render(): \Illuminate\View\View
    {
        return view('web::livewire.public-storefront-page')
            ->layoutData([
                'title' => $this->siteInfo['site_title'],
                'metaDescription' => $this->siteInfo['meta_description'],
            ]);
    }

    /**
     * Resolve the active tenant Company instance.
     */
    private function resolveCompany(): Company
    {
        return Company::query()->findOrFail($this->companyId);
    }
}

