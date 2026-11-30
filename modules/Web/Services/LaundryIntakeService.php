<?php

declare(strict_types=1);

namespace Modules\Web\Services;

use App\Models\Company;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Accounting\Models\Account;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Services\PricingCalculatorService;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Services\MidtransPaymentGeneratorService;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Transaction\Services\OrderStageService;
use Modules\Web\Models\LaundryStageTemplate;
use Throwable;

/**
 * Handles counter intake of laundry orders with decimal/integer unit validation, initial stage creation, and 3 payment schemes.
 */
class LaundryIntakeService
{
    public const PAYMENT_PAY_LATER = 'pay_later';

    public const PAYMENT_PARTIAL_DP = 'partial_dp';

    public const PAYMENT_FULL_NOW = 'full_now';

    private const MONEY_SCALE = 4;

    private const QUANTITY_SCALE = 2;

    /**
     * Units that allow fractional decimal quantities (e.g. 2.50 kg).
     *
     * @var list<string>
     */
    private const DECIMAL_ALLOWED_UNITS = [
        'kg',
        'gram',
        'liter',
        'm2',
    ];

    /**
     * Inject unified order, stage, payment, pricing, and BYOG Midtrans services.
     */
    public function __construct(
        private readonly OrderCreationService $orderCreationService,
        private readonly OrderStageService $orderStageService,
        private readonly OrderPaymentService $orderPaymentService,
        private readonly PricingCalculatorService $pricingCalculatorService,
        private readonly MidtransPaymentGeneratorService $midtransPaymentGeneratorService,
    ) {}

    /**
     * Create a new laundry order inside an atomic transaction with pessimistic locking and bcmath precision.
     *
     * @param  array{
     *     branch_id?: int|null,
     *     contact_id?: int|null,
     *     items?: list<array{product_variant_id: int, qty: string|int|float, notes?: string|null}>,
     *     estimated_ready_at?: CarbonInterface|string|null,
     *     rack_location?: string|null,
     *     voucher_code?: string|null,
     *     notes?: string|null,
     *     payment_option?: string|null,
     *     payment_method?: PaymentMethod|string|null,
     *     dp_amount?: string|int|float|null,
     *     payment_account_id?: int|null,
     *     company_bank_account_id?: int|null
     * }  $payload
     */
    public function createLaundryOrder(Company $company, User $actor, array $payload): Order
    {
        /** Ensure the tenant is active and subscribed to the independent 'laundry' module (POS is not required). */
        if (! $company->is_active || ! $company->hasActiveModule('laundry')) {
            throw new DomainException('Laundry module is not active for this company.');
        }

        $companyId = (int) $company->getKey();
        $branch = $this->resolveBranch($companyId, isset($payload['branch_id']) ? (int) $payload['branch_id'] : null);
        $contact = $this->resolveRequiredContact($companyId, isset($payload['contact_id']) ? (int) $payload['contact_id'] : null);
        $estimatedReadyAt = $this->resolveRequiredEstimatedReadyAt($payload['estimated_ready_at'] ?? null);

        $rawItems = $payload['items'] ?? [];

        if (! is_array($rawItems) || $rawItems === []) {
            throw new InvalidArgumentException('Laundry order must contain at least one service item.');
        }

        $normalizedItems = $this->validateAndNormalizeItems($companyId, $rawItems);
        $paymentOption = $this->normalizePaymentOption($payload['payment_option'] ?? self::PAYMENT_PAY_LATER);

        $rackLocation = $this->nullableTrimmed($payload['rack_location'] ?? null);
        $notes = $this->nullableTrimmed($payload['notes'] ?? null);
        $voucherCode = $this->nullableTrimmed($payload['voucher_code'] ?? null);

        return DB::transaction(function () use (
            $company,
            $companyId,
            $actor,
            $branch,
            $contact,
            $normalizedItems,
            $estimatedReadyAt,
            $rackLocation,
            $notes,
            $voucherCode,
            $paymentOption,
            $payload,
        ): Order {
            $order = $this->orderCreationService->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Laundry,
                items: $normalizedItems,
                contact: $contact,
                voucherCode: $voucherCode,
                createdBy: $actor,
                notes: $notes,
                estimatedReadyAt: $estimatedReadyAt,
                rackLocation: $rackLocation,
                initialStatus: OrderStatus::Processing,
            );

            /** Lock the newly created order row before recording the initial stage and optional payment. */
            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $initialStageName = $this->resolveInitialStageName($companyId);

            $this->orderStageService->startStage(
                order: $lockedOrder,
                stageName: $initialStageName,
                notes: 'Order laundry diterima di konter',
                actor: $actor,
                rackLocation: $rackLocation,
            );

            if ($paymentOption !== self::PAYMENT_PAY_LATER) {
                $this->applyIntakePayment(
                    companyId: $companyId,
                    order: $lockedOrder,
                    actor: $actor,
                    paymentOption: $paymentOption,
                    payload: $payload,
                );
            }

            return $lockedOrder->fresh(['items.variant.product', 'stages', 'payments', 'contact', 'branch', 'company']);
        });
    }

    /**
     * Quickly create a tenant-scoped customer contact from the intake counter modal.
     */
    public function quickCreateCustomer(Company $company, string $name, string $phone, ?string $email = null): Contact
    {
        if (! $company->is_active || ! $company->hasActiveModule('laundry')) {
            throw new DomainException('Laundry module is not active for this company.');
        }

        $cleanName = trim($name);
        $cleanPhone = trim($phone);
        $cleanEmail = $this->nullableTrimmed($email);

        if ($cleanName === '') {
            throw new InvalidArgumentException('Customer name is required.');
        }

        if ($cleanPhone === '') {
            throw new InvalidArgumentException('Customer WhatsApp/phone number is required.');
        }

        return DB::transaction(function () use ($company, $cleanName, $cleanPhone, $cleanEmail): Contact {
            return Contact::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $company->getKey(),
                    'code' => 'LND-'.Str::upper(Str::random(6)),
                    'name' => $cleanName,
                    'phone' => $cleanPhone,
                    'email' => $cleanEmail,
                    'is_customer' => true,
                    'is_vendor' => false,
                    'is_member' => false,
                    'lead_stage' => 'won',
                    'points_balance' => '0.00',
                ]);
        });
    }

    /**
     * Compute a live pricing breakdown preview (line subtotals, discount, tax, and grand total) using bcmath.
     *
     * @param  list<array{product_variant_id?: int|string|null, qty?: string|int|float|null}>  $items
     * @return array{
     *     lines: list<array{product_variant_id: int, unit: string, unit_price: string, discount_amount: string, line_subtotal: string}>,
     *     subtotal: string,
     *     discount_total: string,
     *     tax_total: string,
     *     grand_total: string,
     *     voucher_error: string|null
     * }
     */
    public function calculatePreviewSummary(Company $company, array $items, ?string $voucherCode = null): array
    {
        $companyId = (int) $company->getKey();
        $lines = [];
        $grossSubtotal = '0.0000';
        $itemDiscountTotal = '0.0000';
        $netItemsSubtotal = '0.0000';

        foreach ($items as $item) {
            $variantId = isset($item['product_variant_id']) ? (int) $item['product_variant_id'] : 0;

            if ($variantId <= 0) {
                continue;
            }

            $variant = ProductVariant::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->whereKey($variantId)
                ->first();

            if (! $variant instanceof ProductVariant) {
                continue;
            }

            $rawQty = trim((string) ($item['qty'] ?? '0'));

            if (! preg_match('/^\d+(\.\d+)?$/', $rawQty)) {
                continue;
            }

            $qty = bcadd($rawQty, '0', self::QUANTITY_SCALE);

            if (bccomp($qty, '0.00', self::QUANTITY_SCALE) <= 0) {
                continue;
            }

            $pricing = $this->pricingCalculatorService->calculateVariantPrice($variant);
            $lineGross = bcmul($qty, $pricing->basePrice, self::MONEY_SCALE);
            $lineDiscount = bcmul($qty, $pricing->discountAmount, self::MONEY_SCALE);
            $lineSubtotal = bcsub($lineGross, $lineDiscount, self::MONEY_SCALE);

            $grossSubtotal = bcadd($grossSubtotal, $lineGross, self::MONEY_SCALE);
            $itemDiscountTotal = bcadd($itemDiscountTotal, $lineDiscount, self::MONEY_SCALE);
            $netItemsSubtotal = bcadd($netItemsSubtotal, $lineSubtotal, self::MONEY_SCALE);

            $lines[] = [
                'product_variant_id' => (int) $variant->getKey(),
                'unit' => $variant->unit->value,
                'unit_price' => $pricing->basePrice,
                'discount_amount' => $lineDiscount,
                'line_subtotal' => $lineSubtotal,
            ];
        }

        $voucherDiscount = '0.0000';
        $voucherError = null;
        $cleanVoucher = $this->nullableTrimmed($voucherCode);

        if ($cleanVoucher !== null && bccomp($netItemsSubtotal, '0.0000', self::MONEY_SCALE) > 0) {
            try {
                $voucherApplication = $this->pricingCalculatorService->applyVoucher(
                    company: $company,
                    voucherCode: $cleanVoucher,
                    orderSubtotal: $netItemsSubtotal,
                );
                $voucherDiscount = $voucherApplication->discountAmount;
            } catch (DomainException|InvalidArgumentException $exception) {
                $voucherError = $exception->getMessage();
            }
        }

        $discountTotal = bcadd($itemDiscountTotal, $voucherDiscount, self::MONEY_SCALE);
        $taxableBase = bcsub($grossSubtotal, $discountTotal, self::MONEY_SCALE);

        if (bccomp($taxableBase, '0.0000', self::MONEY_SCALE) < 0) {
            $taxableBase = '0.0000';
        }

        $taxRate = $this->resolveCompanyTaxRate($companyId);
        $taxTotal = bcdiv(bcmul($taxableBase, $taxRate, self::MONEY_SCALE), '100', self::MONEY_SCALE);
        $grandTotal = bcadd($taxableBase, $taxTotal, self::MONEY_SCALE);

        return [
            'lines' => $lines,
            'subtotal' => $grossSubtotal,
            'discount_total' => $discountTotal,
            'tax_total' => $taxTotal,
            'grand_total' => $grandTotal,
            'voucher_error' => $voucherError,
        ];
    }

    /**
     * Trigger a tenant-owned BYOG Midtrans Snap payment for an intake order without ever using Platform keys.
     */
    public function createByogSnapPayment(Order $order, ?string $amount = null, ?string $channel = null): \Modules\Transaction\Models\Payment
    {
        if ($order->channel !== OrderChannel::Laundry) {
            throw new DomainException('Order is not a laundry transaction.');
        }

        return $this->midtransPaymentGeneratorService->generateSnapPayment($order, $amount, $channel);
    }

    /**
     * Determine whether a ProductUnit permits fractional decimal quantities.
     */
    public static function unitAllowsDecimals(ProductUnit|string $unit): bool
    {
        $slug = $unit instanceof ProductUnit ? $unit->value : strtolower(trim($unit));

        return in_array($slug, self::DECIMAL_ALLOWED_UNITS, true);
    }

    /**
     * Resolve and validate tenant ownership of the branch, falling back to the main branch when omitted.
     */
    private function resolveBranch(int $companyId, ?int $branchId): Branch
    {
        $query = Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId);

        $branch = $branchId !== null && $branchId > 0
            ? $query->whereKey($branchId)->first()
            : $query->orderByDesc('is_main')->orderBy('id')->first();

        if (! $branch instanceof Branch) {
            throw new InvalidArgumentException('Branch does not belong to the specified company.');
        }

        return $branch;
    }

    /**
     * Validate that a customer contact ID is present and belongs strictly to the active tenant.
     */
    private function resolveRequiredContact(int $companyId, ?int $contactId): Contact
    {
        if ($contactId === null || $contactId <= 0) {
            throw new InvalidArgumentException('Customer contact (contact_id) is required for laundry intake.');
        }

        $contact = Contact::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->whereKey($contactId)
            ->first();

        if (! $contact instanceof Contact) {
            throw new InvalidArgumentException('Customer contact does not belong to the specified company.');
        }

        return $contact;
    }

    /**
     * Validate that estimated_ready_at is provided and strictly in the future relative to now.
     */
    private function resolveRequiredEstimatedReadyAt(mixed $value): CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            $readyAt = $value->copy();
        } elseif (is_string($value) && trim($value) !== '') {
            try {
                $readyAt = Carbon::parse($value);
            } catch (Throwable $exception) {
                throw new InvalidArgumentException('Invalid estimated_ready_at format.', previous: $exception);
            }
        } else {
            throw new InvalidArgumentException('Estimated ready time (estimated_ready_at) is required.');
        }

        if ($readyAt->lte(now())) {
            throw new InvalidArgumentException('Estimated ready time must be in the future.');
        }

        return $readyAt;
    }

    /**
     * Validate tenant ownership, active state, and unit-specific quantity rules for all laundry line items.
     *
     * @param  list<array<string, mixed>>  $rawItems
     * @return list<array{product_variant_id: int, qty: string, notes: string|null}>
     */
    private function validateAndNormalizeItems(int $companyId, array $rawItems): array
    {
        $normalized = [];

        foreach ($rawItems as $row) {
            if (! is_array($row)) {
                throw new InvalidArgumentException('Invalid laundry order item payload.');
            }

            $variantId = isset($row['product_variant_id']) ? (int) $row['product_variant_id'] : 0;

            if ($variantId <= 0) {
                throw new InvalidArgumentException('Each laundry item must reference a valid service variant.');
            }

            $variant = ProductVariant::query()
                ->withoutGlobalScope('company')
                ->with(['product' => static fn ($query) => $query->withoutGlobalScope('company')])
                ->where('company_id', $companyId)
                ->whereKey($variantId)
                ->first();

            if (! $variant instanceof ProductVariant || $variant->product === null) {
                throw new DomainException('Selected service variant does not belong to this company.');
            }

            if (! $variant->is_active) {
                throw new DomainException("Service variant [{$variant->sku}] is currently inactive.");
            }

            $rawQty = trim((string) ($row['qty'] ?? '0'));

            if (! preg_match('/^-?\d+(\.\d+)?$/', $rawQty)) {
                throw new InvalidArgumentException('Invalid quantity format for laundry item.');
            }

            $qty = bcadd($rawQty, '0', self::QUANTITY_SCALE);

            if (bccomp($qty, '0.00', self::QUANTITY_SCALE) <= 0) {
                throw new InvalidArgumentException('Laundry item quantity must be greater than zero.');
            }

            /** Enforce whole integer quantities for discrete count units such as pcs/visit/paket. */
            if (! self::unitAllowsDecimals($variant->unit)) {
                $wholeQty = bcadd($qty, '0', 0);

                if (bccomp($qty, $wholeQty, self::QUANTITY_SCALE) !== 0) {
                    throw new InvalidArgumentException("Unit [{$variant->unit->value}] requires a whole integer quantity.");
                }
            }

            $normalized[] = [
                'product_variant_id' => (int) $variant->getKey(),
                'qty' => $qty,
                'notes' => $this->nullableTrimmed($row['notes'] ?? null),
            ];
        }

        return $normalized;
    }

    /**
     * Validate and normalize the intake payment option.
     */
    private function normalizePaymentOption(mixed $option): string
    {
        $normalized = strtolower(trim((string) ($option ?? self::PAYMENT_PAY_LATER)));

        if (! in_array($normalized, [self::PAYMENT_PAY_LATER, self::PAYMENT_PARTIAL_DP, self::PAYMENT_FULL_NOW], true)) {
            throw new InvalidArgumentException("Unsupported laundry intake payment option [{$normalized}].");
        }

        return $normalized;
    }

    /**
     * Record either a partial DP or full immediate manual payment via OrderPaymentService without completing the order.
     *
     * @param  array<string, mixed>  $payload
     */
    private function applyIntakePayment(
        int $companyId,
        Order $order,
        User $actor,
        string $paymentOption,
        array $payload,
    ): void {
        $grandTotal = bcadd((string) $order->grand_total, '0', self::MONEY_SCALE);

        if ($paymentOption === self::PAYMENT_PARTIAL_DP) {
            $rawDp = trim((string) ($payload['dp_amount'] ?? '0'));

            if (! preg_match('/^-?\d+(\.\d+)?$/', $rawDp)) {
                throw new InvalidArgumentException('Invalid decimal format for DP amount.');
            }

            $paymentAmount = bcadd($rawDp, '0', self::MONEY_SCALE);

            if (bccomp($paymentAmount, '0.0000', self::MONEY_SCALE) <= 0) {
                throw new InvalidArgumentException('DP amount must be greater than zero.');
            }

            if (bccomp($paymentAmount, $grandTotal, self::MONEY_SCALE) >= 0) {
                throw new InvalidArgumentException('DP amount must be less than the order grand total; select full payment instead.');
            }
        } else {
            $paymentAmount = $grandTotal;
        }

        $bankAccount = null;
        $bankAccountId = isset($payload['company_bank_account_id']) && $payload['company_bank_account_id'] !== null
            ? (int) $payload['company_bank_account_id']
            : null;

        if ($bankAccountId !== null && $bankAccountId > 0) {
            $bankAccount = CompanyBankAccount::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->whereKey($bankAccountId)
                ->first();

            if (! $bankAccount instanceof CompanyBankAccount) {
                throw new InvalidArgumentException('Selected tenant payment account does not belong to this company.');
            }
        }

        $method = $this->resolveManualPaymentMethod($payload['payment_method'] ?? null, $bankAccount);

        $accountId = isset($payload['payment_account_id']) && $payload['payment_account_id'] !== null
            ? (int) $payload['payment_account_id']
            : ($bankAccount?->accounting_account_id !== null ? (int) $bankAccount->accounting_account_id : null);

        $account = $this->resolvePaymentAccount($companyId, $accountId);
        $methodSuffix = $bankAccount instanceof CompanyBankAccount ? " ({$bankAccount->label})" : '';
        $paymentNote = $paymentOption === self::PAYMENT_PARTIAL_DP
            ? "DP penerimaan cucian di konter{$methodSuffix}"
            : "Pelunasan penerimaan cucian di konter{$methodSuffix}";

        $this->orderPaymentService->recordManualPayment(
            order: $order,
            method: $method,
            amount: $paymentAmount,
            account: $account,
            recordedBy: $actor,
            notes: $paymentNote,
        );
    }

    /**
     * Resolve a supported counter manual payment method (Cash, Transfer, or Static QRIS).
     */
    private function resolveManualPaymentMethod(mixed $methodInput, ?CompanyBankAccount $bankAccount): PaymentMethod
    {
        if ($methodInput instanceof PaymentMethod) {
            $resolved = $methodInput;
        } elseif (is_string($methodInput) && trim($methodInput) !== '') {
            $resolved = PaymentMethod::tryFrom(strtolower(trim($methodInput)));

            if (! $resolved instanceof PaymentMethod) {
                throw new InvalidArgumentException("Unsupported payment method [{$methodInput}].");
            }
        } elseif ($bankAccount instanceof CompanyBankAccount) {
            $resolved = $bankAccount->type === ManualPaymentMethodType::QrisStatic
                ? PaymentMethod::Qris
                : PaymentMethod::Transfer;
        } else {
            throw new InvalidArgumentException('Payment method is required for DP or full payment.');
        }

        if (! in_array($resolved, [PaymentMethod::Cash, PaymentMethod::Transfer, PaymentMethod::Qris], true)) {
            throw new InvalidArgumentException('Counter intake payment supports only Cash, Bank Transfer, or Static QRIS.');
        }

        return $resolved;
    }

    /**
     * Resolve and verify tenant ownership of an optional Accounting asset account.
     */
    private function resolvePaymentAccount(int $companyId, ?int $accountId): ?Account
    {
        if ($accountId === null || $accountId <= 0) {
            return null;
        }

        $account = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->whereKey($accountId)
            ->first();

        if (! $account instanceof Account) {
            throw new InvalidArgumentException('Payment account does not belong to the specified company.');
        }

        return $account;
    }

    /**
     * Resolve the initial active laundry stage name from tenant templates or canonical default.
     */
    private function resolveInitialStageName(int $companyId): string
    {
        $templateName = LaundryStageTemplate::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->value('name');

        return is_string($templateName) && trim($templateName) !== '' ? trim($templateName) : 'Diterima';
    }

    /**
     * Resolve the configured company tax rate percentage as a scale-2 decimal string.
     */
    private function resolveCompanyTaxRate(int $companyId): string
    {
        $taxRate = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->value('tax_rate');

        if ($taxRate === null) {
            return '0.00';
        }

        return bcadd((string) $taxRate, '0', self::QUANTITY_SCALE);
    }

    /**
     * Trim a nullable string and convert empty strings to null.
     */
    private function nullableTrimmed(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}

