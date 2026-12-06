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
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Services\FonnteWhatsAppService;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\SalesQuoteStatus;
use Modules\Transaction\Livewire\PublicOrderPaymentPage;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\SalesQuote;
use Modules\Transaction\Models\SalesQuoteItem;
use Modules\Transaction\Support\OrderUiContext;
use Throwable;

/**
 * Manages non-posting sales quotations using bcmath precision and atomic conversion into sales invoices.
 */
class SalesQuoteService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject OrderCreationService and FonnteWhatsAppService for quote-to-invoice conversion.
     */
    public function __construct(
        private readonly OrderCreationService $orderCreationService,
        private readonly FonnteWhatsAppService $whatsAppService,
    ) {}

    /**
     * Compute subtotal, discount, tax, and grand total for quotation lines strictly using bcmath.
     *
     * @param  list<array{quantity?: string|int|float, unit_price?: string|int|float}>  $items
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
            $unitPrice = $this->normalizeNonNegativeDecimal((string) ($item['unit_price'] ?? '0'), 'unit_price');
            $lineSubtotal = bcmul($qty, $unitPrice, self::MONEY_SCALE);
            $subtotal = bcadd($subtotal, $lineSubtotal, self::MONEY_SCALE);
        }

        $discount = $this->normalizeNonNegativeDecimal($discountAmount, 'discount_amount');
        $tax = $this->normalizeNonNegativeDecimal($taxAmount, 'tax_amount');

        $afterDiscount = bcsub($subtotal, $discount, self::MONEY_SCALE);
        if (bccomp($afterDiscount, '0.0000', self::MONEY_SCALE) < 0) {
            $afterDiscount = '0.0000';
        }

        $grandTotal = bcadd($afterDiscount, $tax, self::MONEY_SCALE);

        return [
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'tax_amount' => $tax,
            'grand_total' => $grandTotal,
        ];
    }

    /**
     * Create a sales quotation without touching inventory stocks, accounting journals, or payments.
     *
     * @param  list<array{product_variant_id: int, quantity: string|int|float, unit_price?: string|int|float|null}>  $items
     * @param  array<int, int|string>  $tagIds
     */
    public function createQuote(
        Company $company,
        Branch $branch,
        array $items,
        ?Contact $contact = null,
        ?CarbonInterface $quoteDate = null,
        ?CarbonInterface $validUntil = null,
        string $discountAmount = '0.0000',
        string $taxAmount = '0.0000',
        ?string $notes = null,
        ?string $terms = null,
        ?User $createdBy = null,
        array $tagIds = [],
        ?string $quoteNumber = null,
        SalesQuoteStatus $status = SalesQuoteStatus::Draft,
    ): SalesQuote {
        $this->assertRelationsOwnership($company, $branch, $contact);

        if ($items === []) {
            throw new InvalidArgumentException('Penawaran penjualan harus memiliki minimal satu item.');
        }

        return DB::transaction(function () use (
            $company,
            $branch,
            $items,
            $contact,
            $quoteDate,
            $validUntil,
            $discountAmount,
            $taxAmount,
            $notes,
            $terms,
            $createdBy,
            $tagIds,
            $quoteNumber,
            $status,
        ): SalesQuote {
            $preparedItems = $this->prepareQuoteLines($company, $items);
            $totals = $this->calculateTotals($preparedItems, $discountAmount, $taxAmount);

            $quote = SalesQuote::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $company->getKey(),
                    'branch_id' => $branch->getKey(),
                    'contact_id' => $contact?->getKey(),
                    'quote_number' => $quoteNumber ?? $this->generateQuoteNumber(),
                    'quote_date' => ($quoteDate ?? now())->toDateString(),
                    'valid_until' => $validUntil?->toDateString(),
                    'status' => $status,
                    'subtotal' => $totals['subtotal'],
                    'discount_amount' => $totals['discount_amount'],
                    'tax_amount' => $totals['tax_amount'],
                    'grand_total' => $totals['grand_total'],
                    'notes' => $notes,
                    'terms' => $terms,
                    'created_by' => $createdBy?->getKey(),
                ]);

            foreach ($preparedItems as $line) {
                SalesQuoteItem::query()->create([
                    'sales_quote_id' => $quote->getKey(),
                    'product_variant_id' => $line['product_variant_id'],
                    'item_name' => $line['item_name'],
                    'unit' => $line['unit'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'subtotal' => $line['subtotal'],
                ]);
            }

            if ($tagIds !== []) {
                $quote->syncCompanyTags($tagIds, dispatchEvent: false);
            }

            return $quote->load(['items', 'tags', 'branch', 'contact']);
        });
    }

    /**
     * Update an unconverted sales quotation, recalculating line and header totals with bcmath.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array{product_variant_id: int, quantity: string|int|float, unit_price?: string|int|float|null}>  $items
     * @param  array<int, int|string>  $tagIds
     */
    public function updateQuote(
        SalesQuote $quote,
        array $attributes,
        array $items,
        array $tagIds = [],
    ): SalesQuote {
        if ($quote->status === SalesQuoteStatus::Converted) {
            throw new DomainException('Penawaran yang sudah dikonversi menjadi tagihan tidak dapat diubah.');
        }

        if ($items === []) {
            throw new InvalidArgumentException('Penawaran penjualan harus memiliki minimal satu item.');
        }

        return DB::transaction(function () use ($quote, $attributes, $items, $tagIds): SalesQuote {
            $lockedQuote = SalesQuote::query()
                ->withoutGlobalScope('company')
                ->whereKey($quote->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedQuote->status === SalesQuoteStatus::Converted) {
                throw new DomainException('Penawaran yang sudah dikonversi menjadi tagihan tidak dapat diubah.');
            }

            $company = Company::query()->findOrFail($lockedQuote->company_id);
            $branchId = (int) ($attributes['branch_id'] ?? $lockedQuote->branch_id);
            $branch = Branch::query()->withoutGlobalScope('company')->findOrFail($branchId);
            $contactId = isset($attributes['contact_id']) && $attributes['contact_id'] !== null && $attributes['contact_id'] !== ''
                ? (int) $attributes['contact_id']
                : null;
            $contact = $contactId !== null
                ? Contact::query()->withoutGlobalScope('company')->findOrFail($contactId)
                : null;

            $this->assertRelationsOwnership($company, $branch, $contact);

            $preparedItems = $this->prepareQuoteLines($company, $items);
            $discountAmount = (string) ($attributes['discount_amount'] ?? '0.0000');
            $taxAmount = (string) ($attributes['tax_amount'] ?? '0.0000');
            $totals = $this->calculateTotals($preparedItems, $discountAmount, $taxAmount);

            $lockedQuote->update([
                'branch_id' => $branch->getKey(),
                'contact_id' => $contact?->getKey(),
                'quote_date' => $attributes['quote_date'] ?? $lockedQuote->quote_date->toDateString(),
                'valid_until' => $attributes['valid_until'] ?? null,
                'subtotal' => $totals['subtotal'],
                'discount_amount' => $totals['discount_amount'],
                'tax_amount' => $totals['tax_amount'],
                'grand_total' => $totals['grand_total'],
                'notes' => $attributes['notes'] ?? null,
                'terms' => $attributes['terms'] ?? null,
            ]);

            $lockedQuote->items()->delete();
            foreach ($preparedItems as $line) {
                SalesQuoteItem::query()->create([
                    'sales_quote_id' => $lockedQuote->getKey(),
                    'product_variant_id' => $line['product_variant_id'],
                    'item_name' => $line['item_name'],
                    'unit' => $line['unit'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'subtotal' => $line['subtotal'],
                ]);
            }

            $lockedQuote->syncCompanyTags($tagIds, dispatchEvent: false);

            return $lockedQuote->refresh()->load(['items', 'tags', 'branch', 'contact']);
        });
    }

    /**
     * Mark a draft sales quotation as sent to the customer.
     */
    public function markAsSent(SalesQuote $quote): SalesQuote
    {
        if ($quote->status !== SalesQuoteStatus::Draft) {
            throw new DomainException('Hanya penawaran berstatus Draft yang dapat ditandai terkirim.');
        }

        $quote->update(['status' => SalesQuoteStatus::Sent]);

        return $quote->refresh();
    }

    /**
     * Mark an unconverted sales quotation as rejected.
     */
    public function markAsRejected(SalesQuote $quote): SalesQuote
    {
        if ($quote->status === SalesQuoteStatus::Converted) {
            throw new DomainException('Penawaran yang sudah dikonversi tidak dapat ditandai ditolak.');
        }

        $quote->update(['status' => SalesQuoteStatus::Rejected]);

        return $quote->refresh();
    }

    /**
     * Atomically convert an open SalesQuote into a sales invoice Order, copying items, totals, and tags.
     */
    public function convertToOrder(
        SalesQuote $quote,
        ?User $actor = null,
        ?CarbonInterface $dueDate = null,
        bool $sendWhatsapp = false,
    ): Order {
        $order = DB::transaction(function () use ($quote, $actor, $dueDate): Order {
            $lockedQuote = SalesQuote::query()
                ->withoutGlobalScope('company')
                ->whereKey($quote->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedQuote instanceof SalesQuote) {
                throw new DomainException('Penawaran penjualan tidak ditemukan.');
            }

            if (! $lockedQuote->status->canConvert() || $lockedQuote->converted_order_id !== null) {
                throw new DomainException('Penawaran ini tidak dapat dikonversi karena sudah dikonversi, ditolak, atau kedaluwarsa.');
            }

            $lockedQuote->load([
                'company',
                'branch' => static fn ($q) => $q->withoutGlobalScope('company'),
                'contact' => static fn ($q) => $q->withoutGlobalScope('company'),
                'items',
                'tags' => static fn ($q) => $q->withoutGlobalScope('company'),
            ]);

            if (! $lockedQuote->company instanceof Company || ! $lockedQuote->branch instanceof Branch) {
                throw new DomainException('Data perusahaan atau cabang penawaran tidak valid.');
            }

            $orderItems = $lockedQuote->items
                ->map(static fn (SalesQuoteItem $item): array => [
                    'product_variant_id' => (int) $item->product_variant_id,
                    'qty' => bcadd((string) $item->quantity, '0', 2),
                    'unit_price' => (string) $item->unit_price,
                ])
                ->values()
                ->all();

            if ($orderItems === []) {
                throw new DomainException('Penawaran tidak memiliki item untuk dikonversi.');
            }

            $tagIds = $lockedQuote->tags
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            $notesParts = ["Konversi dari Penawaran {$lockedQuote->quote_number}"];
            if (filled($lockedQuote->notes)) {
                $notesParts[] = trim((string) $lockedQuote->notes);
            }

            $createdOrder = $this->orderCreationService->createOrder(
                company: $lockedQuote->company,
                branch: $lockedQuote->branch,
                channel: OrderChannel::Invoice,
                items: $orderItems,
                contact: $lockedQuote->contact,
                createdBy: $actor,
                notes: implode(' — ', $notesParts),
                dueDate: $dueDate ?? now()->addDays(7),
                initialStatus: OrderStatus::Pending,
                tagIds: $tagIds,
                manualDiscountTotal: (string) $lockedQuote->discount_amount,
                manualTaxTotal: (string) $lockedQuote->tax_amount,
            );

            $lockedQuote->update([
                'status' => SalesQuoteStatus::Converted,
                'converted_order_id' => $createdOrder->getKey(),
            ]);

            return $createdOrder;
        });

        if ($sendWhatsapp) {
            $this->sendInvoicePaymentLinkViaWhatsApp($order);
        }

        return $order;
    }

    /**
     * Safely send the official /pay/{companySlug}/{orderNumber} link via tenant Fonnte WhatsApp without failing conversion.
     */
    private function sendInvoicePaymentLinkViaWhatsApp(Order $order): void
    {
        try {
            $order->loadMissing([
                'company',
                'contact' => static fn ($q) => $q->withoutGlobalScope('company'),
            ]);

            $company = $order->company;
            $contact = $order->contact;
            $phone = trim((string) ($contact?->phone ?? ''));

            if (! $company instanceof Company || $phone === '') {
                return;
            }

            $payUrl = PublicOrderPaymentPage::getUrl([
                'companySlug' => $company->slug,
                'orderNumber' => $order->order_number,
            ], panel: 'pay');

            $formattedTotal = OrderUiContext::formatRupiah((string) $order->grand_total);
            $dueLabel = $order->due_date?->format('d M Y') ?? '-';
            $customerName = $contact?->name ?? 'Pelanggan';

            $message = implode("\n", [
                "Halo {$customerName}, tagihan penjualan dari *{$company->name}* telah diterbitkan.",
                "No. Tagihan: *{$order->order_number}*",
                "Total Tagihan: *{$formattedTotal}*",
                "Jatuh Tempo: *{$dueLabel}*",
                '',
                "Silakan selesaikan pembayaran melalui tautan resmi berikut:\n{$payUrl}",
            ]);

            $this->whatsAppService->sendNow(
                company: $company,
                recipientPhone: $phone,
                message: $message,
                eventType: WhatsAppEventType::InvoiceCreated,
                referenceType: Order::class,
                referenceId: (int) $order->getKey(),
            );
        } catch (Throwable) {
            /** Never abort quote conversion if WhatsApp delivery encounters a transport or config error. */
        }
    }

    /**
     * Validate tenant ownership for branch and optional contact.
     */
    private function assertRelationsOwnership(Company $company, Branch $branch, ?Contact $contact): void
    {
        $companyId = (int) $company->getKey();

        if ((int) $branch->company_id !== $companyId) {
            throw new InvalidArgumentException('Cabang tidak termasuk dalam perusahaan aktif.');
        }

        if ($contact instanceof Contact && (int) $contact->company_id !== $companyId) {
            throw new InvalidArgumentException('Kontak tidak termasuk dalam perusahaan aktif.');
        }
    }

    /**
     * Resolve catalog variants and build strict bcmath line item payloads.
     *
     * @param  list<array{product_variant_id: int, quantity: string|int|float, unit_price?: string|int|float|null}>  $items
     * @return list<array{
     *     product_variant_id: int,
     *     item_name: string,
     *     unit: string,
     *     quantity: string,
     *     unit_price: string,
     *     subtotal: string
     * }>
     */
    private function prepareQuoteLines(Company $company, array $items): array
    {
        $prepared = [];

        foreach ($items as $row) {
            $variantId = (int) ($row['product_variant_id'] ?? 0);

            $variant = ProductVariant::query()
                ->withoutGlobalScope('company')
                ->with(['product' => static fn ($q) => $q->withoutGlobalScope('company')])
                ->where('company_id', $company->getKey())
                ->whereKey($variantId)
                ->first();

            if (! $variant instanceof ProductVariant || $variant->product === null) {
                throw new DomainException('Varian produk/jasa tidak ditemukan untuk perusahaan ini.');
            }

            $quantity = $this->normalizePositiveDecimal((string) ($row['quantity'] ?? '0'), 'quantity');
            $rawPrice = isset($row['unit_price']) && $row['unit_price'] !== null && trim((string) $row['unit_price']) !== ''
                ? (string) $row['unit_price']
                : (string) $variant->selling_price;
            $unitPrice = $this->normalizeNonNegativeDecimal($rawPrice, 'unit_price');
            $lineSubtotal = bcmul($quantity, $unitPrice, self::MONEY_SCALE);

            $productName = trim((string) $variant->product->name);
            $variantName = trim((string) $variant->name);
            $itemName = $variantName !== '' ? "{$productName} - {$variantName}" : $productName;

            $prepared[] = [
                'product_variant_id' => (int) $variant->getKey(),
                'item_name' => $itemName,
                'unit' => $variant->unit->value,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'subtotal' => $lineSubtotal,
            ];
        }

        return $prepared;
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
     * Generate a unique quotation number prefixed with QUO-.
     */
    private function generateQuoteNumber(): string
    {
        return 'QUO-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
    }
}

