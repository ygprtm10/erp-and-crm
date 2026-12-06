<?php

declare(strict_types=1);

namespace Modules\Transaction\Livewire;

use App\Models\Company;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Services\PaymentGatewayResolver;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentGatewayMode;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Transaction\Services\PublicOnlinePaymentUiService;
use Modules\Transaction\Support\OrderUiContext;
use RuntimeException;

/**
 * Guest-accessible Filament 5 payment portal scoped strictly to an active tenant company and order number.
 */
class PublicOrderPaymentPage extends Page
{
    use WithFileUploads;

    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'transaction::livewire.public-order-payment-page';

    /**
     * Fallback page title used before mount resolves the order and company.
     */
    protected static ?string $title = 'Pembayaran Pesanan';

    /**
     * Resolved tenant company primary key.
     */
    public int $companyId;

    /**
     * Resolved tenant company slug for public links.
     */
    public string $companySlug;

    /**
     * Resolved tenant display name.
     */
    public string $companyName;

    /**
     * Resolved order primary key scoped to the company.
     */
    public int $orderId;

    /**
     * Public order reference number displayed on the receipt header.
     */
    public string $orderNumber;

    /**
     * Active payment tab selector ('midtrans' or 'manual').
     */
    public string $selectedPaymentMode = 'manual';

    /**
     * Active BYOG Midtrans tab selector ('snap' or 'core_api').
     */
    public string $selectedMidtransTab = 'snap';

    /**
     * Selected Direct-to-Channel Midtrans Snap channel slug (e.g. 'qris', 'mandiri_va', or 'all').
     */
    public string $selectedSnapChannel = 'all';

    /**
     * Selected tenant manual receiving method (bank transfer or static QRIS) ID.
     */
    public ?int $manualPaymentMethodId = null;

    /**
     * Transfer amount entered by the customer for manual payment verification.
     */
    public string $manualAmount = '';

    /**
     * Sender account holder or payer name submitted alongside manual transfer proof.
     */
    public string $senderName = '';

    /**
     * Optional customer note submitted alongside manual transfer proof.
     */
    public string $senderNote = '';

    /**
     * Uploaded proof image temporary file instance handled by Livewire WithFileUploads.
     */
    public mixed $proofImage = null;

    /**
     * Success banner message shown after manual payment proof upload.
     */
    public ?string $proofSuccessMessage = null;

    /**
     * Validation or domain error message shown on manual proof submission.
     */
    public ?string $proofErrorMessage = null;

    /**
     * Validation or gateway error message shown on BYOG Midtrans generation.
     */
    public ?string $onlineErrorMessage = null;

    /**
     * Pre-formatted BYOG Midtrans payment instruction payload (client_key only, never server_key).
     *
     * @var array{
     *     payment_id?: int,
     *     gateway_reference: string|null,
     *     payment_mode: string,
     *     payment_channel: string,
     *     channel_label: string,
     *     formatted_amount?: string,
     *     snap_token: string|null,
     *     snap_js_url: string|null,
     *     snap_client_key: string|null,
     *     payment_url: string|null,
     *     qris_string: string|null,
     *     qris_image_url: string|null,
     *     va_bank: string|null,
     *     va_number: string|null,
     *     expires_at_label: string|null,
     *     expires_at_formatted: string|null,
     *     expires_at_iso: string|null,
     *     is_expired: bool,
     *     payment_status: string
     * }|null
     */
    public ?array $onlineInstruction = null;

    /**
     * Register the public /pay/{companySlug}/{orderNumber} route path inside the pay panel.
     */
    public static function getRoutePath(Panel $panel): string
    {
        return '/{companySlug}/{orderNumber}';
    }

    /**
     * Keep this dynamic customer portal out of panel navigation menus.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    /**
     * Allow unauthenticated guest access to the public payment portal.
     */
    public static function canAccess(): bool
    {
        return true;
    }

    /**
     * Suppress Filament's default page heading in favor of the custom receipt header section.
     */
    public function getHeading(): string
    {
        return '';
    }

    /**
     * Return the browser document title scoped to the current order and merchant.
     */
    public function getTitle(): string|Htmlable
    {
        return "Pembayaran {$this->orderNumber} - {$this->companyName}";
    }

    /**
     * Ensure the guest payment panel context is active even during standalone Livewire component tests.
     */
    public function boot(): void
    {
        if (Filament::getCurrentPanel()?->getId() !== 'pay') {
            Filament::setCurrentPanel(Filament::getPanel('pay'));
        }
    }

    /**
     * Resolve the active tenant company and order without auth-bound global scopes, returning 404 when invalid.
     */
    public function mount(string $companySlug, string $orderNumber): void
    {
        $cleanCompanySlug = trim($companySlug);
        $cleanOrderNumber = trim($orderNumber);

        $company = Company::query()
            ->where('slug', $cleanCompanySlug)
            ->where('is_active', true)
            ->first();

        if (! $company instanceof Company) {
            abort(404);
        }

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('order_number', $cleanOrderNumber)
            ->first();

        if (! $order instanceof Order) {
            abort(404);
        }

        $this->companyId = (int) $company->getKey();
        $this->companySlug = $company->slug;
        $this->companyName = $company->name;
        $this->orderId = (int) $order->getKey();
        $this->orderNumber = $order->order_number;

        $summary = $this->orderSummary;
        $this->manualAmount = $this->formatEditableAmount((string) $summary['remaining_balance_raw']);

        $methods = $this->manualMethods;
        $this->manualPaymentMethodId = $methods[0]['id'] ?? null;

        $onlineOptions = $this->onlineOptions;
        $this->selectedMidtransTab = $onlineOptions['default_tab'];
        $this->selectedSnapChannel = $onlineOptions['core_channels'][0]['value'] ?? 'all';
        $this->selectedPaymentMode = $this->hasOnlineOptions ? 'midtrans' : 'manual';

        $activePending = $this->activePendingMidtransPayment;
        if ($activePending !== null) {
            $this->onlineInstruction = $activePending;
        }
    }

    /**
     * Return the public guest download URL for the privacy-safe Sales Invoice PDF.
     */
    #[Computed]
    public function invoicePdfUrl(): string
    {
        return route('transaction.public.order-pdf', [
            'companySlug' => $this->companySlug,
            'orderNumber' => $this->orderNumber,
        ]);
    }

    /**
     * Resolve privacy-safe order header, line items, totals, confirmed payments, and proof history in tenant timezone.
     *
     * @return array{
     *     order_number: string,
     *     created_at_label: string,
     *     order_status_label: string,
     *     payment_status: string,
     *     payment_status_label: string,
     *     payment_badge_color: string,
     *     is_paid: bool,
     *     is_cancelled: bool,
     *     is_payable: bool,
     *     formatted_subtotal: string,
     *     formatted_discount: string,
     *     has_discount: bool,
     *     formatted_tax: string,
     *     has_tax: bool,
     *     formatted_grand_total: string,
     *     formatted_paid_total: string,
     *     formatted_remaining_balance: string,
     *     remaining_balance_raw: string,
     *     items: list<array{name: string, qty: string, unit: string, formatted_unit_price: string, formatted_subtotal: string}>,
     *     confirmed_payments: list<array{id: int, method_label: string, gateway_reference: string|null, formatted_amount: string, paid_at_label: string}>,
     *     proof_history: list<array{id: int, method_label: string, formatted_amount: string, sender_name: string, uploaded_at_label: string, status: string, status_label: string, rejection_reason: string|null}>,
     *     latest_rejected_reason: string|null
     * }
     */
    #[Computed]
    public function orderSummary(): array
    {
        $company = Company::query()->findOrFail($this->companyId);
        $gatewayResolver = app(PaymentGatewayResolver::class);

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->with([
                'items',
                'payments' => static fn ($query) => $query
                    ->withoutGlobalScope('company')
                    ->with('manualPaymentMethod')
                    ->latest('id'),
            ])
            ->where('company_id', $this->companyId)
            ->findOrFail($this->orderId);

        $paidTotal = '0.0000';
        $confirmedPayments = [];
        $proofHistory = [];
        $hasWaitingVerification = false;
        $latestRejectedReason = null;
        $checkedLatestManual = false;

        foreach ($order->payments as $payment) {
            if ($payment->status === PaymentTransactionStatus::Paid) {
                $paidTotal = bcadd($paidTotal, (string) $payment->amount, 4);
                $confirmedPayments[] = [
                    'id' => (int) $payment->getKey(),
                    'method_label' => (string) ($payment->manualPaymentMethod?->label ?? strtoupper((string) ($payment->payment_channel ?? $payment->payment_method->value))),
                    'gateway_reference' => $payment->gateway_reference,
                    'formatted_amount' => OrderUiContext::formatRupiah((string) $payment->amount),
                    'paid_at_label' => $gatewayResolver->formatDateTimeForCompany($company, $payment->paid_at, '-'),
                ];
            }

            if ($payment->status === PaymentTransactionStatus::WaitingVerification) {
                $hasWaitingVerification = true;
            }

            if ($payment->gateway_mode === PaymentGatewayMode::Manual && (filled($payment->proof_image_path) || $payment->status === PaymentTransactionStatus::WaitingVerification || $payment->status === PaymentTransactionStatus::Rejected)) {
                if (! $checkedLatestManual) {
                    $checkedLatestManual = true;
                    if ($payment->status === PaymentTransactionStatus::Rejected && filled($payment->rejection_reason)) {
                        $latestRejectedReason = (string) $payment->rejection_reason;
                    }
                }

                $proofHistory[] = [
                    'id' => (int) $payment->getKey(),
                    'method_label' => (string) ($payment->manualPaymentMethod?->label ?? strtoupper($payment->payment_method->value)),
                    'formatted_amount' => OrderUiContext::formatRupiah((string) $payment->amount),
                    'sender_name' => (string) ($payment->sender_name ?? '-'),
                    'uploaded_at_label' => $gatewayResolver->formatDateTimeForCompany($company, $payment->proof_uploaded_at, '-'),
                    'status' => $payment->status->value,
                    'status_label' => match ($payment->status) {
                        PaymentTransactionStatus::WaitingVerification => 'Menunggu Verifikasi Penjual',
                        PaymentTransactionStatus::Paid => 'Disetujui',
                        PaymentTransactionStatus::Rejected => 'Ditolak',
                        default => ucfirst($payment->status->value),
                    },
                    'rejection_reason' => $payment->rejection_reason,
                ];
            }
        }

        $grandTotal = bcadd((string) $order->grand_total, '0', 4);
        $returnedCredit = bcadd((string) ($order->returned_credit_amount ?? '0.0000'), '0', 4);
        $remainingRaw = bcsub($grandTotal, bcadd($paidTotal, $returnedCredit, 4), 4);
        if (bccomp($remainingRaw, '0.0000', 4) < 0) {
            $remainingRaw = '0.0000';
        }

        $isPaid = $order->payment_status === PaymentStatus::Paid;
        $isCancelled = $order->order_status === OrderStatus::Cancelled;
        $isPayable = ! $isPaid
            && ! $isCancelled
            && $order->payment_status !== PaymentStatus::Refunded
            && bccomp($remainingRaw, '0.0000', 4) > 0;

        [$paymentStatusLabel, $paymentBadgeColor] = match (true) {
            $isPaid => ['Lunas', 'success'],
            $isCancelled => ['Dibatalkan', 'danger'],
            $hasWaitingVerification => ['Menunggu Verifikasi', 'warning'],
            $order->payment_status === PaymentStatus::Partial => ['Sebagian', 'info'],
            $order->payment_status === PaymentStatus::Refunded => ['Refund', 'gray'],
            default => ['Belum Lunas', 'warning'],
        };

        return [
            'order_number' => $order->order_number,
            'created_at_label' => $gatewayResolver->formatDateTimeForCompany($company, $order->created_at, '-'),
            'order_status_label' => OrderUiContext::formatOrderStatusLabel($order->order_status),
            'payment_status' => $order->payment_status->value,
            'payment_status_label' => $paymentStatusLabel,
            'payment_badge_color' => $paymentBadgeColor,
            'is_paid' => $isPaid,
            'is_cancelled' => $isCancelled,
            'is_payable' => $isPayable,
            'formatted_subtotal' => OrderUiContext::formatRupiah((string) $order->subtotal),
            'formatted_discount' => OrderUiContext::formatRupiah((string) $order->discount_total),
            'has_discount' => bccomp((string) $order->discount_total, '0.0000', 4) > 0,
            'formatted_tax' => OrderUiContext::formatRupiah((string) $order->tax_total),
            'has_tax' => bccomp((string) $order->tax_total, '0.0000', 4) > 0,
            'formatted_grand_total' => OrderUiContext::formatRupiah($grandTotal),
            'formatted_paid_total' => OrderUiContext::formatRupiah($paidTotal),
            'formatted_remaining_balance' => OrderUiContext::formatRupiah($remainingRaw),
            'remaining_balance_raw' => $remainingRaw,
            'items' => $order->items->map(static fn ($item): array => [
                'name' => $item->item_name_snapshot,
                'qty' => rtrim(rtrim((string) $item->qty, '0'), '.'),
                'unit' => $item->unit_snapshot,
                'formatted_unit_price' => OrderUiContext::formatRupiah((string) $item->unit_price),
                'formatted_subtotal' => OrderUiContext::formatRupiah((string) $item->subtotal),
            ])->values()->all(),
            'confirmed_payments' => $confirmedPayments,
            'proof_history' => $proofHistory,
            'latest_rejected_reason' => $latestRejectedReason,
        ];
    }

    /**
     * Resolve the active unexpired BYOG Midtrans pending payment for locking payment method selection (State B).
     *
     * @return array{
     *     payment_id: int,
     *     gateway_reference: string|null,
     *     payment_mode: string,
     *     payment_channel: string,
     *     channel_label: string,
     *     formatted_amount: string,
     *     snap_token: string|null,
     *     snap_js_url: string|null,
     *     snap_client_key: string|null,
     *     payment_url: string|null,
     *     qris_string: string|null,
     *     qris_image_url: string|null,
     *     va_bank: string|null,
     *     va_number: string|null,
     *     expires_at_label: string|null,
     *     expires_at_formatted: string|null,
     *     expires_at_iso: string|null,
     *     is_expired: bool,
     *     payment_status: string
     * }|null
     */
    #[Computed]
    public function activePendingMidtransPayment(): ?array
    {
        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $this->companyId)
            ->find($this->orderId);

        if (! $order instanceof Order || $order->payment_status === PaymentStatus::Paid || $order->order_status === OrderStatus::Cancelled) {
            return null;
        }

        $pendingPayment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $this->companyId)
            ->where('order_id', $this->orderId)
            ->where('gateway_mode', PaymentGatewayMode::OwnMidtrans->value)
            ->where('status', PaymentTransactionStatus::Pending->value)
            ->where(static function ($query): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->latest('id')
            ->first();

        if (! $pendingPayment instanceof Payment) {
            return null;
        }

        $company = Company::query()->find($this->companyId);
        if (! $company instanceof Company) {
            return null;
        }

        return app(PublicOnlinePaymentUiService::class)->formatInstructionForPayment($pendingPayment, $order, $company);
    }

    /**
     * Resolve an active manual payment waiting for seller verification to prevent duplicate proof uploads (State C).
     *
     * @return array{
     *     id: int,
     *     method_label: string,
     *     type_label: string,
     *     account_holder: string|null,
     *     account_number: string|null,
     *     formatted_amount: string,
     *     sender_name: string,
     *     sender_note: string|null,
     *     uploaded_at_label: string
     * }|null
     */
    #[Computed]
    public function activeWaitingManualPayment(): ?array
    {
        $waitingPayment = Payment::query()
            ->withoutGlobalScope('company')
            ->with('manualPaymentMethod')
            ->where('company_id', $this->companyId)
            ->where('order_id', $this->orderId)
            ->where('gateway_mode', PaymentGatewayMode::Manual->value)
            ->where('status', PaymentTransactionStatus::WaitingVerification->value)
            ->latest('id')
            ->first();

        if (! $waitingPayment instanceof Payment) {
            return null;
        }

        $company = Company::query()->find($this->companyId);
        $gatewayResolver = app(PaymentGatewayResolver::class);
        $method = $waitingPayment->manualPaymentMethod;

        return [
            'id' => (int) $waitingPayment->getKey(),
            'method_label' => (string) ($method?->label ?? strtoupper($waitingPayment->payment_method->value)),
            'type_label' => $method?->type->label() ?? 'Transfer Manual',
            'account_holder' => $method?->account_holder,
            'account_number' => $method?->account_number,
            'formatted_amount' => OrderUiContext::formatRupiah((string) $waitingPayment->amount),
            'sender_name' => (string) ($waitingPayment->sender_name ?? '-'),
            'sender_note' => $waitingPayment->sender_note,
            'uploaded_at_label' => $company instanceof Company
                ? $gatewayResolver->formatDateTimeForCompany($company, $waitingPayment->proof_uploaded_at, '-')
                : '-',
        ];
    }

    /**
     * Determine the single mutually exclusive UI state for the right payment column.
     */
    #[Computed]
    public function paymentViewState(): string
    {
        $summary = $this->orderSummary;

        if ($summary['is_paid']) {
            return 'paid';
        }

        if ($summary['is_cancelled']) {
            return 'cancelled';
        }

        if ($this->activePendingMidtransPayment !== null) {
            return 'pending_midtrans';
        }

        if ($this->activeWaitingManualPayment !== null) {
            return 'waiting_verification';
        }

        return 'select_method';
    }

    /**
     * Resolve active manual transfer bank and static QRIS receiving methods registered by the tenant.
     *
     * @return list<array{
     *     id: int,
     *     type: string,
     *     type_label: string,
     *     label: string,
     *     bank_name: string|null,
     *     account_number: string|null,
     *     account_holder: string,
     *     qris_nmid: string|null,
     *     qris_image_url: string|null,
     *     instructions: string|null,
     *     is_primary: bool
     * }>
     */
    #[Computed]
    public function manualMethods(): array
    {
        return CompanyBankAccount::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $this->companyId)
            ->where('is_active', true)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->get()
            ->map(static fn (CompanyBankAccount $method): array => [
                'id' => (int) $method->getKey(),
                'type' => $method->type->value,
                'type_label' => $method->type->label(),
                'label' => $method->label,
                'bank_name' => $method->bank_name,
                'account_number' => $method->account_number,
                'account_holder' => $method->account_holder,
                'qris_nmid' => $method->qris_nmid,
                'qris_image_url' => filled($method->qris_image_path)
                    ? Storage::disk('public')->url((string) $method->qris_image_path)
                    : null,
                'instructions' => $method->instructions,
                'is_primary' => (bool) $method->is_primary,
            ])
            ->values()
            ->all();
    }

    /**
     * Resolve permitted BYOG Midtrans online payment options for the tenant company.
     *
     * @return array{
     *     allows_snap: bool,
     *     allows_core_api: bool,
     *     default_tab: string,
     *     core_channels: list<array{value: string, label: string, is_va: bool}>
     * }
     */
    #[Computed]
    public function onlineOptions(): array
    {
        $company = Company::query()->findOrFail($this->companyId);

        return app(PublicOnlinePaymentUiService::class)->resolveOptionsForCompany($company);
    }

    /**
     * Determine whether the tenant company accepts BYOG Midtrans online payments.
     */
    #[Computed]
    public function hasOnlineOptions(): bool
    {
        $options = $this->onlineOptions;

        return $options['allows_snap'] || $options['allows_core_api'];
    }

    /**
     * Switch the active customer payment mode tab between BYOG Midtrans and manual verification.
     */
    public function selectPaymentMode(string $mode): void
    {
        if (in_array($mode, ['midtrans', 'manual'], true)) {
            $this->selectedPaymentMode = $mode;
        }
    }

    /**
     * Switch the active Midtrans channel tab between Snap and Core API.
     */
    public function selectMidtransTab(string $tab): void
    {
        if (in_array($tab, ['snap', 'core_api'], true)) {
            $this->selectedMidtransTab = $tab;
        }
    }

    /**
     * Select a specific Midtrans Snap Direct-to-Channel method from the public checkout grid.
     */
    public function selectSnapChannel(string $channel): void
    {
        $this->selectedSnapChannel = $channel;
    }

    /**
     * Generate a Direct-to-Channel Snap token using the currently selected channel and open Snap modal.
     */
    public function payViaSelectedSnapChannel(): void
    {
        $channelType = $this->selectedSnapChannel !== '' && $this->selectedSnapChannel !== 'all'
            ? 'snap:'.$this->selectedSnapChannel
            : 'snap';

        $this->payViaMidtrans($channelType);
    }

    /**
     * Generate a tenant BYOG Midtrans payment instruction, lock method selection, and open Snap modal.
     */
    public function payViaMidtrans(string $channelType): void
    {
        $this->onlineErrorMessage = null;
        $this->selectedPaymentMode = 'midtrans';
        $this->selectedMidtransTab = ($channelType === 'snap' || str_starts_with($channelType, 'snap:') || $channelType === 'gopay')
            ? 'snap'
            : 'core_api';

        $company = Company::query()->findOrFail($this->companyId);
        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $this->companyId)
            ->findOrFail($this->orderId);

        try {
            $this->onlineInstruction = app(PublicOnlinePaymentUiService::class)
                ->generateAndFormatInstruction($order, $company, $channelType);

            if (
                ($this->onlineInstruction['payment_mode'] ?? '') === 'snap'
                && filled($this->onlineInstruction['snap_token'] ?? null)
            ) {
                $this->dispatch(
                    'open-midtrans-snap',
                    snapToken: (string) ($this->onlineInstruction['snap_token'] ?? ''),
                    snapJsUrl: (string) ($this->onlineInstruction['snap_js_url'] ?? ''),
                    clientKey: (string) ($this->onlineInstruction['snap_client_key'] ?? ''),
                    paymentUrl: (string) ($this->onlineInstruction['payment_url'] ?? ''),
                );
            }

            $this->resetComputedPaymentCaches();
        } catch (DomainException|InvalidArgumentException|RuntimeException $exception) {
            $this->onlineErrorMessage = $exception->getMessage();
            $this->resetComputedPaymentCaches();
        }
    }

    /**
     * Actively synchronize pending Midtrans payments for this order, then refresh order summary and state lock.
     */
    public function refreshOrderState(): void
    {
        $this->onlineErrorMessage = null;

        $pendingQuery = Payment::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $this->companyId)
            ->where('order_id', $this->orderId)
            ->where('gateway_mode', PaymentGatewayMode::OwnMidtrans->value)
            ->where('status', PaymentTransactionStatus::Pending->value);

        $reference = is_array($this->onlineInstruction)
            ? trim((string) ($this->onlineInstruction['gateway_reference'] ?? ''))
            : '';

        if ($reference !== '') {
            $pendingPayment = (clone $pendingQuery)->where('gateway_reference', $reference)->first()
                ?? $pendingQuery->latest('id')->first();
        } else {
            $pendingPayment = $pendingQuery->latest('id')->first();
        }

        $syncedPayment = null;

        if ($pendingPayment instanceof Payment) {
            try {
                $syncedPayment = app(OrderPaymentService::class)->syncPaymentStatusFromMidtrans($pendingPayment);
            } catch (DomainException $exception) {
                $this->onlineErrorMessage = $exception->getMessage();
            }
        }

        $this->resetComputedPaymentCaches();

        if ($this->onlineInstruction !== null) {
            $this->onlineInstruction['payment_status'] = $this->orderSummary['payment_status'];

            if ($syncedPayment instanceof Payment) {
                $company = Company::query()->find($this->companyId);
                if ($company instanceof Company) {
                    $resolver = app(PaymentGatewayResolver::class);
                    $tenantTimezone = $resolver->resolveTenantTimezone($company);
                    $formattedExpires = $resolver->formatDateTimeForCompany($company, $syncedPayment->expires_at, '') ?: null;

                    $this->onlineInstruction['expires_at_label'] = $formattedExpires;
                    $this->onlineInstruction['expires_at_formatted'] = $formattedExpires;
                    $this->onlineInstruction['expires_at_iso'] = $syncedPayment->expires_at?->copy()->timezone($tenantTimezone)->toIso8601String();
                }

                $this->onlineInstruction['is_expired'] = $syncedPayment->status === PaymentTransactionStatus::Failed
                    || ($syncedPayment->expires_at !== null && $syncedPayment->expires_at->isPast());
            }
        }

        if ($this->orderSummary['is_paid']) {
            $this->onlineInstruction = null;

            Notification::make()
                ->title("Pembayaran pesanan {$this->orderNumber} berhasil dikonfirmasi Lunas.")
                ->success()
                ->send();

            return;
        }

        if ($syncedPayment instanceof Payment && $syncedPayment->status === PaymentTransactionStatus::Failed) {
            $this->onlineInstruction = null;

            Notification::make()
                ->title('Pembayaran Midtrans sebelumnya telah kedaluwarsa atau dibatalkan. Silakan pilih metode lain.')
                ->warning()
                ->send();
        }
    }

    /**
     * Cancel the customer's active pending Midtrans payment without cancelling the order so another method can be chosen.
     */
    public function cancelActivePendingPayment(): void
    {
        $this->onlineErrorMessage = null;

        $pendingPayment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $this->companyId)
            ->where('order_id', $this->orderId)
            ->where('gateway_mode', PaymentGatewayMode::OwnMidtrans->value)
            ->where('status', PaymentTransactionStatus::Pending->value)
            ->latest('id')
            ->first();

        if (! $pendingPayment instanceof Payment) {
            $this->onlineInstruction = null;
            $this->resetComputedPaymentCaches();

            Notification::make()
                ->title('Tidak ada pembayaran Midtrans aktif yang perlu dibatalkan.')
                ->info()
                ->send();

            return;
        }

        try {
            app(OrderPaymentService::class)->cancelPendingMidtransPayment(
                payment: $pendingPayment,
                reason: 'Dibatalkan oleh pelanggan untuk ganti metode pembayaran',
            );

            $this->onlineInstruction = null;
            $this->resetComputedPaymentCaches();

            Notification::make()
                ->title('Pembayaran dibatalkan. Silakan pilih metode pembayaran lain.')
                ->warning()
                ->send();
        } catch (DomainException $exception) {
            $this->onlineErrorMessage = $exception->getMessage();

            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Validate and submit a manual bank transfer or static QRIS payment proof for seller review.
     */
    public function submitManualProof(): void
    {
        $this->proofErrorMessage = null;
        $this->proofSuccessMessage = null;

        $summary = $this->orderSummary;
        if (! $summary['is_payable']) {
            $this->proofErrorMessage = 'Pesanan ini sudah lunas atau tidak dapat menerima pembayaran baru.';

            return;
        }

        if ($this->activePendingMidtransPayment !== null || $this->activeWaitingManualPayment !== null) {
            $this->proofErrorMessage = 'Masih terdapat pembayaran aktif atau bukti menunggu verifikasi.';

            return;
        }

        $validated = $this->validate([
            'manualPaymentMethodId' => ['required', 'integer'],
            'manualAmount' => ['required', 'numeric', 'min:1'],
            'senderName' => ['required', 'string', 'max:120'],
            'senderNote' => ['nullable', 'string', 'max:500'],
            'proofImage' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [
            'manualPaymentMethodId.required' => 'Pilih rekening bank atau QRIS tujuan pembayaran.',
            'manualAmount.required' => 'Masukkan nominal transfer sesuai pembayaran Anda.',
            'manualAmount.min' => 'Nominal transfer minimal Rp 1.',
            'senderName.required' => 'Masukkan nama pengirim / pemilik rekening pengirim.',
            'proofImage.required' => 'Unggah foto bukti transfer atau screenshot QRIS.',
            'proofImage.image' => 'Bukti pembayaran harus berupa gambar.',
            'proofImage.mimes' => 'Format gambar harus JPG, PNG, atau WEBP.',
            'proofImage.max' => 'Ukuran maksimal gambar bukti pembayaran adalah 2 MB.',
        ]);

        if (! $this->proofImage instanceof TemporaryUploadedFile) {
            $this->proofErrorMessage = 'File bukti pembayaran tidak valid.';

            return;
        }

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $this->companyId)
            ->findOrFail($this->orderId);

        $storedPath = $this->proofImage->store("payment-proofs/{$this->companyId}", 'public');

        try {
            app(OrderPaymentService::class)->submitManualPaymentProof(
                order: $order,
                manualPaymentMethodId: (int) $validated['manualPaymentMethodId'],
                amount: (string) $validated['manualAmount'],
                proofImagePath: (string) $storedPath,
                senderName: (string) $validated['senderName'],
                senderNote: isset($validated['senderNote']) && trim((string) $validated['senderNote']) !== ''
                    ? trim((string) $validated['senderNote'])
                    : null,
            );

            $this->proofImage = null;
            $this->senderNote = '';
            $this->proofSuccessMessage = 'Bukti Pembayaran Diterima — Menunggu Verifikasi Penjual';
            $this->resetComputedPaymentCaches();

            Notification::make()
                ->title('Bukti Pembayaran Diterima — Menunggu Verifikasi Penjual')
                ->success()
                ->send();
        } catch (DomainException|InvalidArgumentException $exception) {
            Storage::disk('public')->delete((string) $storedPath);
            $this->proofErrorMessage = $exception->getMessage();
        }
    }

    /**
     * Clear cached computed properties after any payment mutation.
     */
    private function resetComputedPaymentCaches(): void
    {
        unset(
            $this->orderSummary,
            $this->activePendingMidtransPayment,
            $this->activeWaitingManualPayment,
            $this->paymentViewState,
        );
    }

    /**
     * Format decimal amounts cleanly for pre-filling numeric inputs without unnecessary trailing zeroes.
     */
    private function formatEditableAmount(string $decimalAmount): string
    {
        $trimmed = rtrim(rtrim($decimalAmount, '0'), '.');

        return $trimmed !== '' ? $trimmed : '0';
    }
}
