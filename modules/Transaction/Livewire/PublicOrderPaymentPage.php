<?php

declare(strict_types=1);

namespace Modules\Transaction\Livewire;

use App\Models\Company;
use DomainException;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Services\CompanyLogoService;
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
 *
 * @property-read Schema $manualPaymentForm
 */
class PublicOrderPaymentPage extends Page
{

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
     * Livewire form state container for the Filament 5 manual payment confirmation schema.
     *
     * @var array<string, mixed>|null
     */
    public ?array $manualPaymentData = [];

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

        $this->fillDefaultManualPaymentForm();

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
     * Define the native Filament 5 schema for manual payment proof confirmation with image preview.
     */
    public function manualPaymentForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('manualPaymentData')
            ->components([
                Select::make('manual_payment_account_id')
                    ->label('Tujuan Pembayaran')
                    ->required()
                    ->native(false)
                    ->options(fn (): array => collect($this->manualMethods)
                        ->mapWithKeys(static fn (array $method): array => [
                            $method['id'] => "{$method['label']} ({$method['type_label']})",
                        ])
                        ->all())
                    ->validationMessages([
                        'required' => 'Pilih rekening bank atau QRIS tujuan pembayaran.',
                    ]),
                Grid::make(['default' => 1, 'sm' => 2])
                    ->schema([
                        TextInput::make('paid_amount')
                            ->label('Nominal Transfer (IDR)')
                            ->required()
                            ->numeric()
                            ->minValue(1)
                            ->prefix('IDR')
                            ->extraInputAttributes(['class' => 'tabular-nums'])
                            ->validationMessages([
                                'required' => 'Masukkan nominal transfer sesuai pembayaran Anda.',
                                'numeric' => 'Nominal transfer harus berupa angka yang valid.',
                                'min' => 'Nominal transfer minimal Rp 1.',
                            ]),
                        TextInput::make('sender_name')
                            ->label('Nama Pengirim / Pemilik Rekening')
                            ->required()
                            ->maxLength(120)
                            ->placeholder('Contoh: Budi Santoso')
                            ->validationMessages([
                                'required' => 'Masukkan nama pengirim / pemilik rekening pengirim.',
                            ]),
                    ]),
                TextInput::make('notes')
                    ->label('Catatan Tambahan (Opsional)')
                    ->nullable()
                    ->maxLength(500)
                    ->placeholder('Misal: Transfer via BCA Mobile pukul 14:20'),
                FileUpload::make('proof_file')
                    ->label('Foto / Screenshot Bukti Transfer')
                    ->helperText('Format JPG, PNG, atau WEBP. Maksimal 2 MB.')
                    ->image()
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->maxSize(2048)
                    ->imagePreviewHeight('180')
                    ->openable()
                    ->required()
                    ->disk('public')
                    ->directory(fn (): string => "payment-proofs/{$this->companyId}")
                    ->visibility('public')
                    ->validationMessages([
                        'required' => 'Unggah foto bukti transfer atau screenshot QRIS.',
                        'image' => 'Bukti pembayaran harus berupa gambar.',
                        'mimes' => 'Format gambar harus JPG, PNG, atau WEBP.',
                        'mimetypes' => 'Format gambar harus JPG, PNG, atau WEBP.',
                        'max' => 'Ukuran maksimal gambar bukti pembayaran adalah 2 MB.',
                    ]),
            ]);
    }

    /**
     * Return the public URL for the tenant company logo if uploaded and physically present on public storage.
     */
    #[Computed]
    public function companyLogoUrl(): ?string
    {
        $company = Company::query()->find($this->companyId);

        if (! $company instanceof Company) {
            return null;
        }

        return app(CompanyLogoService::class)->getPublicUrl($company);
    }

    /**
     * Return two-letter uppercase monogram initials as a clean fallback when the tenant has no uploaded logo.
     */
    #[Computed]
    public function companyInitials(): string
    {
        $clean = preg_replace('/[^A-Za-z0-9]/', '', $this->companyName) ?: 'CO';

        return strtoupper(substr($clean, 0, 2));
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
     *     has_qris_image: bool,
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
            ->map(static function (CompanyBankAccount $method): array {
                $qrisPath = filled($method->qris_image_path) ? trim((string) $method->qris_image_path) : null;
                $hasQrisImage = $qrisPath !== null && Storage::disk('public')->exists($qrisPath);

                return [
                    'id' => (int) $method->getKey(),
                    'type' => $method->type->value,
                    'type_label' => $method->type->label(),
                    'label' => $method->label,
                    'bank_name' => $method->bank_name,
                    'account_number' => $method->account_number,
                    'account_holder' => $method->account_holder,
                    'qris_nmid' => $method->qris_nmid,
                    'has_qris_image' => $hasQrisImage,
                    'qris_image_url' => $hasQrisImage
                        ? Storage::disk('public')->url($qrisPath)
                        : null,
                    'instructions' => $method->instructions,
                    'is_primary' => (bool) $method->is_primary,
                ];
            })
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

        $validated = $this->manualPaymentForm->getState();

        $storedPath = is_string($validated['proof_file'] ?? null)
            ? trim($validated['proof_file'])
            : '';

        if ($storedPath === '') {
            $this->proofErrorMessage = 'File bukti pembayaran tidak valid.';

            return;
        }

        $rawAmount = trim((string) ($validated['paid_amount'] ?? '0'));
        if (! is_numeric($rawAmount) || bccomp(bcadd($rawAmount, '0', 4), '0.0000', 4) <= 0) {
            Storage::disk('public')->delete($storedPath);
            $this->proofErrorMessage = 'Nominal transfer harus lebih besar dari Rp 0.';

            return;
        }

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $this->companyId)
            ->findOrFail($this->orderId);

        try {
            app(OrderPaymentService::class)->submitManualPaymentProof(
                order: $order,
                manualPaymentMethodId: (int) ($validated['manual_payment_account_id'] ?? 0),
                amount: $rawAmount,
                proofImagePath: $storedPath,
                senderName: trim((string) ($validated['sender_name'] ?? '')),
                senderNote: isset($validated['notes']) && trim((string) $validated['notes']) !== ''
                    ? trim((string) $validated['notes'])
                    : null,
            );

            $this->proofSuccessMessage = 'Bukti Pembayaran Diterima — Menunggu Verifikasi Penjual';
            $this->resetComputedPaymentCaches();
            $this->fillDefaultManualPaymentForm();

            Notification::make()
                ->title('Bukti Pembayaran Diterima — Menunggu Verifikasi Penjual')
                ->success()
                ->send();
        } catch (DomainException|InvalidArgumentException $exception) {
            Storage::disk('public')->delete($storedPath);
            $this->proofErrorMessage = $exception->getMessage();
        }
    }

    /**
     * Populate or reset the manual payment confirmation Filament schema to clean default values.
     */
    private function fillDefaultManualPaymentForm(): void
    {
        $summary = $this->orderSummary;
        $methods = $this->manualMethods;

        $this->manualPaymentForm->fill([
            'manual_payment_account_id' => $methods[0]['id'] ?? null,
            'paid_amount' => $this->formatEditableAmount((string) $summary['remaining_balance_raw']),
            'sender_name' => '',
            'notes' => '',
            'proof_file' => null,
        ]);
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
