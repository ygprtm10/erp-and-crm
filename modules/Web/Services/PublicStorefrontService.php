<?php

declare(strict_types=1);

namespace Modules\Web\Services;

use App\Models\Company;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Services\PricingCalculatorService;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Web\Data\CatalogProductData;
use Modules\Web\Data\CatalogVariantData;
use Modules\Web\Models\WebSite;

/**
 * Provides public storefront resolution, web catalog pricing, and public web checkout operations.
 */
class PublicStorefrontService
{
    /**
     * Inject Core pricing and Transaction order creation services.
     */
    public function __construct(
        private readonly PricingCalculatorService $pricingCalculatorService,
        private readonly OrderCreationService $orderCreationService,
    ) {}

    /**
     * Resolve an active tenant company whose Web module is active and whose storefront is published.
     */
    public function resolvePublishedCompany(string $companySlug): Company
    {
        $normalizedSlug = trim($companySlug);

        if ($normalizedSlug === '') {
            throw (new ModelNotFoundException)->setModel(Company::class);
        }

        $company = Company::query()
            ->where('slug', $normalizedSlug)
            ->where('is_active', true)
            ->first();

        if (! $company instanceof Company || ! $company->hasActiveModule('web')) {
            throw (new ModelNotFoundException)->setModel(Company::class);
        }

        $webSite = WebSite::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('is_published', true)
            ->first();

        if (! $webSite instanceof WebSite) {
            throw (new ModelNotFoundException)->setModel(Company::class);
        }

        $company->setRelation('webSite', $webSite);

        return $company;
    }

    /**
     * Fetch web-visible products with active variants and effective discounted prices from Core.
     *
     * @return Collection<int, CatalogProductData>
     */
    public function getCatalogProducts(Company $company, ?int $categoryId = null, ?string $search = null): Collection
    {
        $trimmedSearch = $search !== null ? trim($search) : '';

        $products = Product::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('show_on_web', true)
            ->when($categoryId !== null, static fn (Builder $query) => $query->where('category_id', $categoryId))
            ->when($trimmedSearch !== '', static function (Builder $query) use ($trimmedSearch): void {
                $query->where(function (Builder $subQuery) use ($trimmedSearch): void {
                    $subQuery->where('name', 'like', "%{$trimmedSearch}%")
                        ->orWhereHas('variants', static function (Builder $variantQuery) use ($trimmedSearch): void {
                            $variantQuery->withoutGlobalScope('company')
                                ->where('is_active', true)
                                ->where(function (Builder $nested) use ($trimmedSearch): void {
                                    $nested->where('name', 'like', "%{$trimmedSearch}%")
                                        ->orWhere('sku', 'like', "%{$trimmedSearch}%");
                                });
                        });
                });
            })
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
     * Place a public storefront order by upserting a CRM customer contact and delegating to OrderCreationService.
     *
     * @param  array{name: string, phone?: string|null, email?: string|null, address?: string|null}  $customerData
     * @param  list<array{product_variant_id: int, qty: string|int|float, notes?: string|null}>  $items
     */
    public function placePublicWebOrder(
        Company $company,
        array $customerData,
        array $items,
        ?string $voucherCode = null,
        ?string $notes = null,
    ): Order {
        if (! $company->is_active || ! $company->hasActiveModule('web')) {
            throw new DomainException('Company storefront is not active.');
        }

        $webSite = WebSite::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('is_published', true)
            ->first();

        if (! $webSite instanceof WebSite || ! $webSite->enable_online_order) {
            throw new DomainException('Online ordering is disabled for this storefront.');
        }

        $customerName = trim((string) ($customerData['name'] ?? ''));

        if ($customerName === '') {
            throw new InvalidArgumentException('Customer name is required to place a web order.');
        }

        if ($items === []) {
            throw new InvalidArgumentException('At least one product item is required.');
        }

        $this->assertWebCatalogVariants($company, $items);

        return DB::transaction(function () use ($company, $customerData, $customerName, $items, $voucherCode, $notes): Order {
            $contact = $this->findOrCreateCustomerContact($company, $customerName, $customerData);
            $branch = $this->resolveMainBranch($company);

            return $this->orderCreationService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Web,
                items: $items,
                contact: $contact,
                voucherCode: $voucherCode,
                notes: $notes,
                initialStatus: OrderStatus::Pending,
            );
        });
    }

    /**
     * Verify all requested variants exist, are active, and belong to web-published products of the company.
     *
     * @param  list<array{product_variant_id: int, qty: string|int|float, notes?: string|null}>  $items
     */
    private function assertWebCatalogVariants(Company $company, array $items): void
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
                    ->where('show_on_web', true);
            })
            ->count();

        if ($validCount !== count($variantIds)) {
            throw new DomainException('One or more requested items are unavailable on the public storefront.');
        }
    }

    /**
     * Find an existing CRM customer contact by phone/email within the tenant or create a new record.
     *
     * @param  array{name: string, phone?: string|null, email?: string|null, address?: string|null}  $customerData
     */
    private function findOrCreateCustomerContact(Company $company, string $customerName, array $customerData): Contact
    {
        $phone = isset($customerData['phone']) && trim((string) $customerData['phone']) !== ''
            ? trim((string) $customerData['phone'])
            : null;
        $email = isset($customerData['email']) && trim((string) $customerData['email']) !== ''
            ? trim((string) $customerData['email'])
            : null;
        $address = isset($customerData['address']) && trim((string) $customerData['address']) !== ''
            ? trim((string) $customerData['address'])
            : null;

        $existing = null;

        if ($phone !== null || $email !== null) {
            $existing = Contact::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where(function (Builder $query) use ($phone, $email): void {
                    if ($phone !== null && $email !== null) {
                        $query->where('phone', $phone)->orWhere('email', $email);

                        return;
                    }

                    if ($phone !== null) {
                        $query->where('phone', $phone);

                        return;
                    }

                    $query->where('email', $email);
                })
                ->first();
        }

        if ($existing instanceof Contact) {
            $existing->update([
                'is_customer' => true,
                'phone' => $existing->phone ?? $phone,
                'email' => $existing->email ?? $email,
                'address' => $existing->address ?? $address,
            ]);

            return $existing->refresh();
        }

        return Contact::query()
            ->withoutGlobalScope('company')
            ->create([
                'company_id' => $company->getKey(),
                'code' => 'WEB-'.Str::upper(Str::random(8)),
                'name' => $customerName,
                'phone' => $phone,
                'email' => $email,
                'address' => $address,
                'is_customer' => true,
                'is_vendor' => false,
                'is_member' => false,
                'lead_stage' => 'qualified',
            ]);
    }

    /**
     * Resolve the tenant's main branch or fall back to its earliest created branch.
     */
    private function resolveMainBranch(Company $company): Branch
    {
        $branch = Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->first();

        if (! $branch instanceof Branch) {
            throw new DomainException('Company has no active branch configured for storefront orders.');
        }

        return $branch;
    }
}

