<?php

declare(strict_types=1);

namespace Modules\Transaction\Services;

use App\Models\Company;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Modules\Core\Models\Branch;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Services\CompanyLogoService;
use Modules\Platform\Services\PaymentGatewayResolver;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Models\PurchaseOrder;
use Modules\Transaction\Models\SalesQuote;

/**
 * Prepares pre-formatted document datasets and renders Dompdf PDFs and thermal POS receipts without Blade PHP logic.
 */
class DocumentPrintService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject PaymentGatewayResolver for consistent tenant timezone date/time formatting.
     */
    public function __construct(
        private readonly PaymentGatewayResolver $gatewayResolver,
    ) {}

    /**
     * Build a pre-formatted Sales Invoice PDF payload for internal tenant or privacy-safe public guest downloads.
     *
     * @return array<string, mixed>
     */
    public function buildOrderInvoiceData(Order $order, Company $company, bool $isPublic = false): array
    {
        $order->loadMissing([
            'branch' => static fn ($q) => $q->withoutGlobalScope('company'),
            'contact' => static fn ($q) => $q->withoutGlobalScope('company'),
            'items' => static fn ($q) => $q->withoutGlobalScope('company'),
            'payments' => static fn ($q) => $q->withoutGlobalScope('company')->with('manualPaymentMethod'),
            'tags' => static fn ($q) => $q->withoutGlobalScope('company'),
        ]);

        $companyProfile = $this->resolveCompanyProfile($company, $order->branch);

        $paidTotal = '0.0000';
        $paymentRows = [];
        foreach ($order->payments as $payment) {
            if ($payment->status !== PaymentTransactionStatus::Paid) {
                continue;
            }

            $paidTotal = bcadd($paidTotal, (string) $payment->amount, self::MONEY_SCALE);
            $paymentRows[] = [
                'method_label' => (string) ($payment->manualPaymentMethod?->label ?? $this->formatPaymentMethodLabel($payment->payment_method)),
                'reference' => $payment->gateway_reference ?: '-',
                'paid_at' => $this->gatewayResolver->formatDateTimeForCompany($company, $payment->paid_at, '-'),
                'amount_formatted' => $this->formatRupiah((string) $payment->amount),
            ];
        }

        $returnedCredit = bcadd((string) ($order->returned_credit_amount ?? '0.0000'), '0', self::MONEY_SCALE);
        $grandTotal = bcadd((string) $order->grand_total, '0', self::MONEY_SCALE);
        $settledTotal = bcadd($paidTotal, $returnedCredit, self::MONEY_SCALE);
        $remaining = bcsub($grandTotal, $settledTotal, self::MONEY_SCALE);
        if (bccomp($remaining, '0.0000', self::MONEY_SCALE) < 0) {
            $remaining = '0.0000';
        }

        $items = [];
        $lineNumber = 1;
        foreach ($order->items as $item) {
            $items[] = [
                'no' => $lineNumber++,
                'name' => (string) $item->item_name_snapshot,
                'qty' => $this->formatQuantity((string) $item->qty),
                'unit' => (string) $item->unit_snapshot,
                'unit_price_formatted' => $this->formatRupiah((string) $item->unit_price),
                'subtotal_formatted' => $this->formatRupiah((string) $item->subtotal),
            ];
        }

        $bankAccounts = [];
        if (bccomp($remaining, '0.0000', self::MONEY_SCALE) > 0 && $order->order_status !== OrderStatus::Cancelled) {
            $bankAccounts = CompanyBankAccount::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('is_active', true)
                ->orderByDesc('is_primary')
                ->orderBy('id')
                ->get()
                ->map(static fn (CompanyBankAccount $account): array => [
                    'label' => $account->label,
                    'type_label' => $account->type->label(),
                    'bank_name' => $account->bank_name ?: $account->label,
                    'account_number' => $account->account_number ?: ($account->qris_nmid ?: '-'),
                    'account_holder' => $account->account_holder,
                    'instructions' => $account->instructions,
                ])
                ->all();
        }

        [$statusLabel, $statusTone] = match (true) {
            $order->order_status === OrderStatus::Cancelled => ['Dibatalkan', 'danger'],
            $order->payment_status === PaymentStatus::Paid => ['Lunas', 'success'],
            $order->payment_status === PaymentStatus::Partial => ['Dibayar Sebagian', 'warning'],
            $order->payment_status === PaymentStatus::Refunded => ['Retur / Refund', 'neutral'],
            default => ['Belum Lunas', 'warning'],
        };

        $tags = $isPublic
            ? []
            : $order->tags->pluck('name')->values()->all();

        return [
            'document_title' => 'TAGIHAN PENJUALAN (INVOICE)',
            'document_number' => $order->order_number,
            'document_date' => $this->gatewayResolver->formatDateTimeForCompany($company, $order->created_at, '-'),
            'due_date' => $order->due_date?->format('d M Y') ?? '-',
            'status_label' => $statusLabel,
            'status_tone' => $statusTone,
            'company' => $companyProfile,
            'party_heading' => 'Ditagihkan Kepada',
            'party_name' => $order->contact?->name ?? 'Pelanggan Umum / Walk-in',
            'party_phone' => $isPublic ? null : ($order->contact?->phone ?: null),
            'party_email' => $isPublic ? null : ($order->contact?->email ?: null),
            'party_address' => $isPublic ? null : ($order->contact?->address ?: null),
            'tags' => $tags,
            'items' => $items,
            'subtotal_formatted' => $this->formatRupiah((string) $order->subtotal),
            'has_discount' => bccomp((string) $order->discount_total, '0.0000', self::MONEY_SCALE) > 0,
            'discount_formatted' => $this->formatRupiah((string) $order->discount_total),
            'has_tax' => bccomp((string) $order->tax_total, '0.0000', self::MONEY_SCALE) > 0,
            'tax_formatted' => $this->formatRupiah((string) $order->tax_total),
            'grand_total_formatted' => $this->formatRupiah($grandTotal),
            'paid_total_formatted' => $this->formatRupiah($paidTotal),
            'has_returned_credit' => bccomp($returnedCredit, '0.0000', self::MONEY_SCALE) > 0,
            'returned_credit_formatted' => $this->formatRupiah($returnedCredit),
            'remaining_formatted' => $this->formatRupiah($remaining),
            'payments' => $paymentRows,
            'bank_accounts' => $bankAccounts,
            'notes' => $isPublic ? null : ($order->notes ?: null),
            'generated_at' => $this->gatewayResolver->formatDateTimeForCompany($company, now(), now()->format('d M Y H:i')),
        ];
    }

    /**
     * Build a pre-formatted Sales Quotation PDF payload.
     *
     * @return array<string, mixed>
     */
    public function buildSalesQuoteData(SalesQuote $quote, Company $company): array
    {
        $quote->loadMissing([
            'branch' => static fn ($q) => $q->withoutGlobalScope('company'),
            'contact' => static fn ($q) => $q->withoutGlobalScope('company'),
            'items',
            'tags' => static fn ($q) => $q->withoutGlobalScope('company'),
        ]);

        $items = [];
        $lineNumber = 1;
        foreach ($quote->items as $item) {
            $items[] = [
                'no' => $lineNumber++,
                'name' => (string) $item->item_name,
                'qty' => $this->formatQuantity((string) $item->quantity),
                'unit' => (string) $item->unit,
                'unit_price_formatted' => $this->formatRupiah((string) $item->unit_price),
                'subtotal_formatted' => $this->formatRupiah((string) $item->subtotal),
            ];
        }

        return [
            'document_title' => 'PENAWARAN PENJUALAN (QUOTATION)',
            'document_number' => $quote->quote_number,
            'document_date' => $quote->quote_date->format('d M Y'),
            'valid_until' => $quote->valid_until?->format('d M Y') ?? '-',
            'status_label' => $quote->status->label(),
            'status_tone' => $this->mapSemanticTone($quote->status->color()),
            'company' => $this->resolveCompanyProfile($company, $quote->branch),
            'party_heading' => 'Penawaran Untuk',
            'party_name' => $quote->contact?->name ?? 'Calon Pelanggan',
            'party_phone' => $quote->contact?->phone ?: null,
            'party_email' => $quote->contact?->email ?: null,
            'party_address' => $quote->contact?->address ?: null,
            'tags' => $quote->tags->pluck('name')->values()->all(),
            'items' => $items,
            'subtotal_formatted' => $this->formatRupiah((string) $quote->subtotal),
            'has_discount' => bccomp((string) $quote->discount_amount, '0.0000', self::MONEY_SCALE) > 0,
            'discount_formatted' => $this->formatRupiah((string) $quote->discount_amount),
            'has_tax' => bccomp((string) $quote->tax_amount, '0.0000', self::MONEY_SCALE) > 0,
            'tax_formatted' => $this->formatRupiah((string) $quote->tax_amount),
            'grand_total_formatted' => $this->formatRupiah((string) $quote->grand_total),
            'notes' => $quote->notes ?: null,
            'terms' => $quote->terms ?: null,
            'generated_at' => $this->gatewayResolver->formatDateTimeForCompany($company, now(), now()->format('d M Y H:i')),
        ];
    }

    /**
     * Build a pre-formatted Purchase Order PDF payload.
     *
     * @return array<string, mixed>
     */
    public function buildPurchaseOrderData(PurchaseOrder $po, Company $company): array
    {
        $po->loadMissing([
            'branch' => static fn ($q) => $q->withoutGlobalScope('company'),
            'contact' => static fn ($q) => $q->withoutGlobalScope('company'),
            'items',
            'tags' => static fn ($q) => $q->withoutGlobalScope('company'),
        ]);

        $items = [];
        $lineNumber = 1;
        foreach ($po->items as $item) {
            $items[] = [
                'no' => $lineNumber++,
                'name' => (string) $item->item_name,
                'qty' => $this->formatQuantity((string) $item->quantity),
                'unit' => (string) $item->unit,
                'unit_price_formatted' => $this->formatRupiah((string) $item->unit_cost),
                'subtotal_formatted' => $this->formatRupiah((string) $item->subtotal),
            ];
        }

        return [
            'document_title' => 'PESANAN PEMBELIAN (PURCHASE ORDER)',
            'document_number' => $po->po_number,
            'document_date' => $po->po_date->format('d M Y'),
            'expected_date' => $po->expected_date?->format('d M Y') ?? '-',
            'status_label' => $po->status->label(),
            'status_tone' => $this->mapSemanticTone($po->status->color()),
            'company' => $this->resolveCompanyProfile($company, $po->branch),
            'party_heading' => 'Kepada Supplier / Vendor',
            'party_name' => $po->contact?->name ?? 'Supplier',
            'party_phone' => $po->contact?->phone ?: null,
            'party_email' => $po->contact?->email ?: null,
            'party_address' => $po->contact?->address ?: null,
            'delivery_branch' => $po->branch?->name ?? $company->name,
            'delivery_address' => $po->branch?->address ?: '-',
            'tags' => $po->tags->pluck('name')->values()->all(),
            'items' => $items,
            'subtotal_formatted' => $this->formatRupiah((string) $po->subtotal),
            'has_discount' => bccomp((string) $po->discount_amount, '0.0000', self::MONEY_SCALE) > 0,
            'discount_formatted' => $this->formatRupiah((string) $po->discount_amount),
            'has_tax' => bccomp((string) $po->tax_amount, '0.0000', self::MONEY_SCALE) > 0,
            'tax_formatted' => $this->formatRupiah((string) $po->tax_amount),
            'grand_total_formatted' => $this->formatRupiah((string) $po->grand_total),
            'notes' => $po->notes ?: null,
            'generated_at' => $this->gatewayResolver->formatDateTimeForCompany($company, now(), now()->format('d M Y H:i')),
        ];
    }

    /**
     * Build a pre-formatted Purchase Bill PDF payload.
     *
     * @return array<string, mixed>
     */
    public function buildPurchaseBillData(PurchaseBill $bill, Company $company): array
    {
        $bill->loadMissing([
            'branch' => static fn ($q) => $q->withoutGlobalScope('company'),
            'contact' => static fn ($q) => $q->withoutGlobalScope('company'),
            'purchaseOrder' => static fn ($q) => $q->withoutGlobalScope('company'),
            'items',
            'tags' => static fn ($q) => $q->withoutGlobalScope('company'),
        ]);

        $items = [];
        $lineNumber = 1;
        foreach ($bill->items as $item) {
            $items[] = [
                'no' => $lineNumber++,
                'name' => (string) $item->item_name,
                'qty' => $this->formatQuantity((string) $item->quantity),
                'unit' => (string) $item->unit,
                'unit_price_formatted' => $this->formatRupiah((string) $item->unit_cost),
                'subtotal_formatted' => $this->formatRupiah((string) $item->subtotal),
            ];
        }

        $returnedCredit = bcadd((string) ($bill->returned_credit_amount ?? '0.0000'), '0', self::MONEY_SCALE);

        return [
            'document_title' => 'TAGIHAN PEMBELIAN (PURCHASE BILL)',
            'document_number' => $bill->bill_number,
            'supplier_invoice_number' => $bill->supplier_invoice_number ?: '-',
            'po_reference' => $bill->purchaseOrder?->po_number ?: '-',
            'document_date' => $bill->bill_date->format('d M Y'),
            'due_date' => $bill->due_date->format('d M Y'),
            'status_label' => $bill->status->label(),
            'status_tone' => $this->mapSemanticTone($bill->status->color()),
            'company' => $this->resolveCompanyProfile($company, $bill->branch),
            'party_heading' => 'Tagihan Dari Supplier',
            'party_name' => $bill->contact?->name ?? 'Supplier',
            'party_phone' => $bill->contact?->phone ?: null,
            'party_email' => $bill->contact?->email ?: null,
            'party_address' => $bill->contact?->address ?: null,
            'tags' => $bill->tags->pluck('name')->values()->all(),
            'items' => $items,
            'subtotal_formatted' => $this->formatRupiah((string) $bill->subtotal),
            'has_discount' => bccomp((string) $bill->discount_amount, '0.0000', self::MONEY_SCALE) > 0,
            'discount_formatted' => $this->formatRupiah((string) $bill->discount_amount),
            'has_tax' => bccomp((string) $bill->tax_amount, '0.0000', self::MONEY_SCALE) > 0,
            'tax_formatted' => $this->formatRupiah((string) $bill->tax_amount),
            'grand_total_formatted' => $this->formatRupiah((string) $bill->grand_total),
            'paid_total_formatted' => $this->formatRupiah((string) $bill->paid_amount),
            'has_returned_credit' => bccomp($returnedCredit, '0.0000', self::MONEY_SCALE) > 0,
            'returned_credit_formatted' => $this->formatRupiah($returnedCredit),
            'remaining_formatted' => $this->formatRupiah($bill->remainingAmount()),
            'notes' => $bill->notes ?: null,
            'generated_at' => $this->gatewayResolver->formatDateTimeForCompany($company, now(), now()->format('d M Y H:i')),
        ];
    }

    /**
     * Build a pre-formatted 58mm or 80mm thermal POS receipt view payload.
     *
     * @return array<string, mixed>
     */
    public function buildPosReceiptData(
        Order $order,
        Company $company,
        int $widthMm = 80,
        bool $autoPrint = false,
    ): array {
        $order->loadMissing([
            'branch' => static fn ($q) => $q->withoutGlobalScope('company'),
            'contact' => static fn ($q) => $q->withoutGlobalScope('company'),
            'posShift.user',
            'items' => static fn ($q) => $q->withoutGlobalScope('company'),
            'payments' => static fn ($q) => $q->withoutGlobalScope('company')->with('manualPaymentMethod'),
            'logs' => static fn ($q) => $q->withoutGlobalScope('company')->with('creator'),
        ]);

        $normalizedWidth = $widthMm === 58 ? 58 : 80;
        $companyProfile = $this->resolveCompanyProfile($company, $order->branch);

        $cashierName = $order->posShift?->user?->name
            ?? $order->logs->firstWhere('created_by', '!=', null)?->creator?->name
            ?? 'Kasir';

        $paidTotal = '0.0000';
        $methodLabels = [];
        foreach ($order->payments as $payment) {
            if ($payment->status !== PaymentTransactionStatus::Paid) {
                continue;
            }

            $paidTotal = bcadd($paidTotal, (string) $payment->amount, self::MONEY_SCALE);
            $methodLabels[] = (string) ($payment->manualPaymentMethod?->label ?? $this->formatPaymentMethodLabel($payment->payment_method));
        }

        $grandTotal = bcadd((string) $order->grand_total, '0', self::MONEY_SCALE);
        $changeAmount = bcsub($paidTotal, $grandTotal, self::MONEY_SCALE);
        if (bccomp($changeAmount, '0.0000', self::MONEY_SCALE) < 0) {
            $changeAmount = '0.0000';
        }

        $items = [];
        foreach ($order->items as $item) {
            $items[] = [
                'name' => (string) $item->item_name_snapshot,
                'qty_unit' => $this->formatQuantity((string) $item->qty).' '.$item->unit_snapshot,
                'unit_price_formatted' => $this->formatRupiah((string) $item->unit_price),
                'subtotal_formatted' => $this->formatRupiah((string) $item->subtotal),
            ];
        }

        return [
            'width_mm' => $normalizedWidth,
            'is_58mm' => $normalizedWidth === 58,
            'is_80mm' => $normalizedWidth === 80,
            'auto_print' => $autoPrint,
            'url_58mm' => route('transaction.print.pos-receipt', [
                'company' => $company->slug,
                'orderId' => $order->getKey(),
                'width' => 58,
            ]),
            'url_80mm' => route('transaction.print.pos-receipt', [
                'company' => $company->slug,
                'orderId' => $order->getKey(),
                'width' => 80,
            ]),
            'company' => $companyProfile,
            'order_number' => $order->order_number,
            'transaction_date' => $this->gatewayResolver->formatDateTimeForCompany($company, $order->created_at, '-'),
            'cashier_name' => $cashierName,
            'customer_name' => $order->contact?->name ?? 'Umum / Walk-in',
            'items' => $items,
            'subtotal_formatted' => $this->formatRupiah((string) $order->subtotal),
            'has_discount' => bccomp((string) $order->discount_total, '0.0000', self::MONEY_SCALE) > 0,
            'discount_formatted' => $this->formatRupiah((string) $order->discount_total),
            'has_tax' => bccomp((string) $order->tax_total, '0.0000', self::MONEY_SCALE) > 0,
            'tax_formatted' => $this->formatRupiah((string) $order->tax_total),
            'grand_total_formatted' => $this->formatRupiah($grandTotal),
            'payment_method_label' => $methodLabels !== [] ? implode(', ', array_unique($methodLabels)) : 'Belum Dibayar',
            'paid_formatted' => $this->formatRupiah($paidTotal),
            'change_formatted' => $this->formatRupiah($changeAmount),
            'footer_note' => 'Terima kasih atas kunjungan Anda. Barang yang sudah dibeli sesuai ketentuan toko.',
        ];
    }

    /**
     * Render a Zero-PHP Blade view into a Dompdf binary PDF HTTP response.
     *
     * @param  array<string, mixed>  $data
     */
    public function renderPdfResponse(string $viewName, array $data, string $filename, bool $download = false): Response
    {
        $html = view($viewName, $data)->render();

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $pdfBinary = $dompdf->output();
        $disposition = $download ? 'attachment' : 'inline';

        return response($pdfBinary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "{$disposition}; filename=\"{$filename}\"",
        ]);
    }

    /**
     * Format a bcmath decimal string into Indonesian Rupiah display text without floating-point casts.
     */
    public function formatRupiah(string $amount): string
    {
        $trimmed = trim($amount);
        if (! preg_match('/^-?\d+(\.\d+)?$/', $trimmed)) {
            return 'Rp 0';
        }

        $isNegative = str_starts_with($trimmed, '-');
        $unsigned = $isNegative ? substr($trimmed, 1) : $trimmed;
        $rounded = $this->roundDecimalString($unsigned, 0);
        $grouped = $this->insertThousandsSeparator($rounded, '.');

        return ($isNegative && $rounded !== '0' ? '-' : '').'Rp '.$grouped;
    }

    /**
     * Format a bcmath decimal quantity string cleanly without trailing zeroes or floating-point casts.
     */
    public function formatQuantity(string $quantity): string
    {
        $trimmed = trim($quantity);
        if (! preg_match('/^-?\d+(\.\d+)?$/', $trimmed)) {
            return '0';
        }

        $normalized = bcadd($trimmed, '0', 2);
        [$intPart, $decPart] = explode('.', $normalized);
        $isNegative = str_starts_with($intPart, '-');
        $unsignedInt = $isNegative ? substr($intPart, 1) : $intPart;
        $groupedInt = $this->insertThousandsSeparator($unsignedInt, '.');
        $trimmedDec = rtrim($decPart, '0');
        $formatted = $trimmedDec !== '' ? "{$groupedInt},{$trimmedDec}" : $groupedInt;

        return $isNegative ? '-'.$formatted : $formatted;
    }

    /**
     * Resolve display identity, Base64 logo Data URI, branch address, phone, and currency from Company, Branch, and CompanySetting.
     *
     * @return array{name: string, branch_name: string|null, address: string, phone: string, currency: string, logo_data_uri: string|null}
     */
    private function resolveCompanyProfile(Company $company, ?Branch $preferredBranch = null): array
    {
        $setting = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->first();

        $branch = $preferredBranch ?? Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->first();

        return [
            'name' => $company->name,
            'branch_name' => $branch?->name,
            'address' => $branch?->address ?: ($setting?->address ?: '-'),
            'phone' => $branch?->phone ?: ($setting?->phone ?: '-'),
            'currency' => $setting?->currency ?: 'IDR',
            'logo_data_uri' => app(CompanyLogoService::class)->getPdfDataUri($company),
        ];
    }

    /**
     * Map Filament badge color strings into PDF stylesheet tone tokens.
     */
    private function mapSemanticTone(string $color): string
    {
        return match ($color) {
            'success' => 'success',
            'danger' => 'danger',
            'warning' => 'warning',
            'info', 'primary' => 'info',
            default => 'neutral',
        };
    }

    /**
     * Return Indonesian payment method label for receipts and invoices.
     */
    private function formatPaymentMethodLabel(PaymentMethod $method): string
    {
        return match ($method) {
            PaymentMethod::Cash => 'Tunai (Cash)',
            PaymentMethod::Transfer => 'Transfer Bank',
            PaymentMethod::Qris => 'QRIS',
            PaymentMethod::Va => 'Virtual Account',
        };
    }

    /**
     * Round a non-negative decimal string half-up to the requested scale using bcmath only.
     */
    private function roundDecimalString(string $unsignedValue, int $scale): string
    {
        $half = $scale === 0 ? '0.5' : '0.'.str_repeat('0', $scale).'5';

        return bcadd($unsignedValue, $half, $scale);
    }

    /**
     * Insert thousands separators into an unsigned integer digit string without float conversion.
     */
    private function insertThousandsSeparator(string $digits, string $separator): string
    {
        $reversed = strrev($digits);
        $chunks = str_split($reversed, 3);

        return strrev(implode($separator, $chunks));
    }
}
