<?php

declare(strict_types=1);

namespace Modules\Web\Filament\Pages;

use App\Concerns\RequiresModule;
use App\Models\Company;
use App\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Models\Account;
use Modules\Core\Enums\ProductType;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Services\PricingCalculatorService;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderStage;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Services\MidtransPaymentGeneratorService;
use Modules\Web\Filament\Support\WebLabels;
use Modules\Web\Livewire\PublicOrderPaymentPage;
use Modules\Web\Services\LaundryIntakeService;
use RuntimeException;
use UnitEnum;

/**
 * Counter intake Filament 5 page ("Terima Cucian") for creating laundry orders independently of POS.
 *
 * @property-read Schema $form
 */
class LaundryIntakePage extends Page
{
    use RequiresModule;

    /**
     * Livewire form state container bound to the intake Filament Schema.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * Pre-formatted receipt summary displayed after a laundry order is created.
     *
     * @var array{
     *     order_id: int,
     *     order_number: string,
     *     customer_name: string,
     *     customer_phone: string,
     *     stage_name: string,
     *     estimated_ready_label: string,
     *     payment_status_label: string,
     *     payment_status_color: string,
     *     formatted_grand_total: string,
     *     formatted_paid_amount: string,
     *     formatted_remaining_balance: string,
     *     has_remaining_balance: bool,
     *     pay_url: string,
     *     tracker_url: string,
     *     can_generate_byog_snap: bool,
     *     byog_snap_url: string|null
     * }|null
     */
    public ?array $createdReceipt = null;

    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'web::filament.pages.laundry-intake';

    /**
     * Expand page width for comfortable multi-item laundry intake entry.
     */
    protected Width|string|null $maxContentWidth = Width::Full;

    /**
     * The sidebar navigation icon for this page.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    /**
     * The navigation label displayed at the top of the Operasional Laundry group.
     */
    protected static ?string $navigationLabel = 'Terima Cucian';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Operasional Laundry';

    /**
     * Place Terima Cucian first inside the Operasional Laundry navigation group.
     */
    protected static ?int $navigationSort = 1;

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Terima Cucian';

    /**
     * Return the required module slug controlling access to this page (POS is not required).
     */
    public static function requiredModuleSlug(): string
    {
        return 'laundry';
    }

    /**
     * Initialize default form values for branch, initial item row, ready estimate, and payment option.
     */
    public function mount(): void
    {
        $this->fillInitialFormState();
    }

    /**
     * Bind the default schema state path to the Livewire data array.
     */
    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    /**
     * Define the native Filament 5 form schema across 4 structured operational sections.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('1. Pelanggan & Cabang')
                    ->description('Pilih cabang konter dan pelanggan terdaftar, atau tambahkan pelanggan baru secara cepat.')
                    ->columns(2)
                    ->schema([
                        Select::make('branch_id')
                            ->label('Cabang')
                            ->required()
                            ->searchable()
                            ->options(fn (): array => $this->branchOptions())
                            ->default(fn (): ?int => $this->defaultBranchId()),
                        Select::make('contact_id')
                            ->label('Pelanggan (Wajib untuk Nota & WhatsApp)')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->placeholder('Cari nama atau nomor WhatsApp...')
                            ->options(fn (): array => $this->customerOptions())
                            ->getSearchResultsUsing(fn (string $search): array => $this->searchCustomers($search))
                            ->getOptionLabelUsing(fn (mixed $value): ?string => $this->resolveCustomerLabel($value))
                            ->createOptionModalHeading('Tambah Pelanggan Laundry Baru')
                            ->createOptionForm([
                                TextInput::make('name')
                                    ->label('Nama Pelanggan')
                                    ->required()
                                    ->maxLength(150)
                                    ->placeholder('Contoh: Ibu Rina'),
                                TextInput::make('phone')
                                    ->label('Nomor WhatsApp / HP')
                                    ->required()
                                    ->tel()
                                    ->maxLength(30)
                                    ->placeholder('Contoh: 081234567890'),
                            ])
                            ->createOptionUsing(function (array $data): ?int {
                                $tenant = Filament::getTenant();

                                if (! $tenant instanceof Company) {
                                    return null;
                                }

                                $contact = app(LaundryIntakeService::class)->quickCreateCustomer(
                                    company: $tenant,
                                    name: (string) ($data['name'] ?? ''),
                                    phone: (string) ($data['phone'] ?? ''),
                                );

                                Notification::make()
                                    ->title("Pelanggan {$contact->name} berhasil ditambahkan.")
                                    ->success()
                                    ->send();

                                return (int) $contact->getKey();
                            })
                            ->createOptionAction(static fn (Action $action): Action => $action
                                ->label('+ Tambah Pelanggan')
                                ->tooltip('Tambah Pelanggan Baru')
                                ->icon(Heroicon::OutlinedUserPlus)),
                    ]),

                Section::make('2. Daftar Layanan & Item Cucian')
                    ->description('Tambahkan layanan kiloan (desimal) maupun satuan, serta kode voucher bila ada.')
                    ->schema([
                        Repeater::make('items')
                            ->label('Item Layanan Cucian')
                            ->required()
                            ->minItems(1)
                            ->defaultItems(1)
                            ->live()
                            ->columns(4)
                            ->schema([
                                Select::make('product_variant_id')
                                    ->label('Layanan Cucian')
                                    ->required()
                                    ->searchable()
                                    ->live()
                                    ->options(fn (): array => $this->laundryVariantOptions())
                                    ->afterStateUpdated(function (Set $set, mixed $state): void {
                                        $variant = $this->findTenantVariant((int) ($state ?? 0));

                                        if ($variant instanceof ProductVariant) {
                                            $defaultQty = LaundryIntakeService::unitAllowsDecimals($variant->unit)
                                                ? '1.00'
                                                : '1';
                                            $set('qty', $defaultQty);
                                        }
                                    }),
                                TextInput::make('qty')
                                    ->label('Berat / Jumlah')
                                    ->numeric()
                                    ->required()
                                    ->live(debounce: 250)
                                    ->default('1.00')
                                    ->minValue(0.01)
                                    ->step(function (Get $get): string {
                                        $variant = $this->findTenantVariant((int) ($get('product_variant_id') ?? 0));

                                        if ($variant instanceof ProductVariant && ! LaundryIntakeService::unitAllowsDecimals($variant->unit)) {
                                            return '1';
                                        }

                                        return '0.01';
                                    })
                                    ->helperText(function (Get $get): string {
                                        $variant = $this->findTenantVariant((int) ($get('product_variant_id') ?? 0));

                                        if (! $variant instanceof ProductVariant) {
                                            return 'Pilih layanan terlebih dahulu.';
                                        }

                                        return LaundryIntakeService::unitAllowsDecimals($variant->unit)
                                            ? "Satuan: {$variant->unit->value} (mendukung desimal, misal 2.50)"
                                            : "Satuan: {$variant->unit->value} (bilangan bulat)";
                                    }),
                                TextEntry::make('line_preview')
                                    ->label('Harga & Subtotal')
                                    ->state(function (Get $get): string {
                                        return $this->formatLinePreview(
                                            (int) ($get('product_variant_id') ?? 0),
                                            (string) ($get('qty') ?? '0'),
                                        );
                                    }),
                                TextInput::make('notes')
                                    ->label('Catatan Item')
                                    ->nullable()
                                    ->maxLength(255)
                                    ->placeholder('Pisah putih, noda kerah...'),
                            ]),
                        TextInput::make('voucher_code')
                            ->label('Kode Voucher (Opsional)')
                            ->nullable()
                            ->live(debounce: 300)
                            ->maxLength(64)
                            ->placeholder('Masukkan kode promo bila ada'),
                    ]),

                Section::make('3. Jadwal & Catatan Cucian')
                    ->description('Tentukan estimasi selesai, rak awal (opsional), dan instruksi penanganan khusus.')
                    ->columns(2)
                    ->schema([
                        DateTimePicker::make('estimated_ready_at')
                            ->label('Estimasi Selesai')
                            ->required()
                            ->minDate(static fn () => now()->addMinute())
                            ->default(static fn () => now()->addDays(2))
                            ->hintActions([
                                Action::make('presetExpress')
                                    ->label('+1 Hari Express')
                                    ->color('info')
                                    ->action(static fn (Set $set) => $set('estimated_ready_at', now()->addDay()->format('Y-m-d H:i:s'))),
                                Action::make('presetReguler')
                                    ->label('+2 Hari Reguler')
                                    ->color('gray')
                                    ->action(static fn (Set $set) => $set('estimated_ready_at', now()->addDays(2)->format('Y-m-d H:i:s'))),
                                Action::make('presetThreeDays')
                                    ->label('+3 Hari')
                                    ->color('gray')
                                    ->action(static fn (Set $set) => $set('estimated_ready_at', now()->addDays(3)->format('Y-m-d H:i:s'))),
                            ]),
                        TextInput::make('rack_location')
                            ->label('Lokasi Rak Awal (Opsional)')
                            ->nullable()
                            ->maxLength(64)
                            ->placeholder('Contoh: RAK-A1'),
                        Textarea::make('notes')
                            ->label('Catatan Khusus Cucian')
                            ->rows(2)
                            ->nullable()
                            ->placeholder('Catatan pewangi, noda membandel, jumlah helai baju, dll.')
                            ->columnSpanFull(),
                    ]),

                Section::make('4. Opsi Pembayaran')
                    ->description('Pilih skema bayar nanti saat ambil, uang muka (DP), atau pelunasan di muka.')
                    ->columns(2)
                    ->schema([
                        Radio::make('payment_option')
                            ->label('Skema Pembayaran')
                            ->required()
                            ->live()
                            ->default(LaundryIntakeService::PAYMENT_PAY_LATER)
                            ->options([
                                LaundryIntakeService::PAYMENT_PAY_LATER => 'Bayar Nanti (Saat Ambil)',
                                LaundryIntakeService::PAYMENT_PARTIAL_DP => 'Bayar DP (Sebagian)',
                                LaundryIntakeService::PAYMENT_FULL_NOW => 'Bayar Lunas Sekarang',
                            ])
                            ->descriptions([
                                LaundryIntakeService::PAYMENT_PAY_LATER => 'Pelanggan membayar saat pengambilan atau lewat link /pay/...',
                                LaundryIntakeService::PAYMENT_PARTIAL_DP => 'Catat uang muka tunai / transfer / QRIS statis di konter.',
                                LaundryIntakeService::PAYMENT_FULL_NOW => 'Catat pelunasan penuh; cucian tetap berstatus diproses.',
                            ])
                            ->columnSpanFull(),
                        Select::make('payment_channel_choice')
                            ->label('Metode Pembayaran Konter')
                            ->options(fn (): array => $this->counterPaymentChannelOptions())
                            ->default('cash')
                            ->live()
                            ->visible(static fn (Get $get): bool => in_array(
                                (string) $get('payment_option'),
                                [LaundryIntakeService::PAYMENT_PARTIAL_DP, LaundryIntakeService::PAYMENT_FULL_NOW],
                                true,
                            ))
                            ->required(static fn (Get $get): bool => in_array(
                                (string) $get('payment_option'),
                                [LaundryIntakeService::PAYMENT_PARTIAL_DP, LaundryIntakeService::PAYMENT_FULL_NOW],
                                true,
                            ))
                            ->afterStateUpdated(function (Set $set, mixed $state): void {
                                $accountId = $this->resolveDefaultAccountForChannelChoice((string) ($state ?? 'cash'));
                                if ($accountId !== null) {
                                    $set('payment_account_id', $accountId);
                                }
                            }),
                        Select::make('payment_account_id')
                            ->label('Akun Kas / Bank Penerima')
                            ->nullable()
                            ->options(fn (): array => $this->assetAccountOptions())
                            ->default(fn (): ?int => $this->defaultCashAccountId())
                            ->visible(fn (Get $get): bool => $this->hasAccountingModule() && in_array(
                                (string) $get('payment_option'),
                                [LaundryIntakeService::PAYMENT_PARTIAL_DP, LaundryIntakeService::PAYMENT_FULL_NOW],
                                true,
                            )),
                        TextInput::make('dp_amount')
                            ->label('Nominal DP')
                            ->numeric()
                            ->minValue(1)
                            ->prefix('IDR')
                            ->live(debounce: 250)
                            ->visible(static fn (Get $get): bool => (string) $get('payment_option') === LaundryIntakeService::PAYMENT_PARTIAL_DP)
                            ->required(static fn (Get $get): bool => (string) $get('payment_option') === LaundryIntakeService::PAYMENT_PARTIAL_DP)
                            ->helperText(fn (Get $get): string => $this->formatDpRemainingHelper((string) ($get('dp_amount') ?? '0'))),
                    ])
                    ->footerActions([
                        Action::make('submitLaundryIntake')
                            ->label('Simpan & Terbitkan Nota Cucian')
                            ->icon(Heroicon::OutlinedCheckCircle)
                            ->color('primary')
                            ->submit('submitIntake'),
                    ])
                    ->footerActionsAlignment(Alignment::End),
            ]);
    }

    /**
     * Compute live subtotal, discount, tax, and grand total preview via bcmath for the Blade summary section.
     *
     * @return array{
     *     formatted_subtotal: string,
     *     formatted_discount: string,
     *     formatted_tax: string,
     *     formatted_grand_total: string,
     *     grand_total_raw: string,
     *     voucher_error: string|null
     * }
     */
    #[Computed]
    public function pricingPreview(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'formatted_subtotal' => WebLabels::formatRupiah('0.0000'),
                'formatted_discount' => WebLabels::formatRupiah('0.0000'),
                'formatted_tax' => WebLabels::formatRupiah('0.0000'),
                'formatted_grand_total' => WebLabels::formatRupiah('0.0000'),
                'grand_total_raw' => '0.0000',
                'voucher_error' => null,
            ];
        }

        $items = is_array($this->data['items'] ?? null) ? array_values($this->data['items']) : [];
        $voucherCode = isset($this->data['voucher_code']) ? (string) $this->data['voucher_code'] : null;

        $summary = app(LaundryIntakeService::class)->calculatePreviewSummary(
            company: $tenant,
            items: $items,
            voucherCode: $voucherCode,
        );

        return [
            'formatted_subtotal' => WebLabels::formatRupiah($summary['subtotal']),
            'formatted_discount' => WebLabels::formatRupiah($summary['discount_total']),
            'formatted_tax' => WebLabels::formatRupiah($summary['tax_total']),
            'formatted_grand_total' => WebLabels::formatRupiah($summary['grand_total']),
            'grand_total_raw' => $summary['grand_total'],
            'voucher_error' => $summary['voucher_error'],
        ];
    }

    /**
     * Return the URL to the laundry operational queue board for quick navigation after intake.
     */
    #[Computed]
    public function queueBoardUrl(): string
    {
        return LaundryOperationsPage::getUrl();
    }

    /**
     * Validate and submit the intake form through LaundryIntakeService, then populate the confirmation receipt.
     */
    public function submitIntake(): void
    {
        $tenant = Filament::getTenant();
        /** @var User|null $actor */
        $actor = Auth::user();

        if (! $tenant instanceof Company || ! $actor instanceof User) {
            return;
        }

        $state = $this->form->getState();
        [$paymentMethod, $bankAccountId] = $this->parsePaymentChannelChoice((string) ($state['payment_channel_choice'] ?? 'cash'));

        $payload = [
            'branch_id' => isset($state['branch_id']) ? (int) $state['branch_id'] : null,
            'contact_id' => isset($state['contact_id']) ? (int) $state['contact_id'] : null,
            'items' => array_values($state['items'] ?? []),
            'estimated_ready_at' => $state['estimated_ready_at'] ?? null,
            'rack_location' => $state['rack_location'] ?? null,
            'voucher_code' => $state['voucher_code'] ?? null,
            'notes' => $state['notes'] ?? null,
            'payment_option' => (string) ($state['payment_option'] ?? LaundryIntakeService::PAYMENT_PAY_LATER),
            'payment_method' => $paymentMethod,
            'company_bank_account_id' => $bankAccountId,
            'payment_account_id' => isset($state['payment_account_id']) && $state['payment_account_id'] !== null
                ? (int) $state['payment_account_id']
                : null,
            'dp_amount' => $state['dp_amount'] ?? null,
        ];

        try {
            $order = app(LaundryIntakeService::class)->createLaundryOrder($tenant, $actor, $payload);
            $this->createdReceipt = $this->buildCreatedReceipt($tenant, $order);

            Notification::make()
                ->title("Nota laundry {$order->order_number} berhasil diterbitkan.")
                ->success()
                ->send();
        } catch (DomainException|InvalidArgumentException $exception) {
            Notification::make()
                ->title('Gagal menyimpan penerimaan cucian')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Generate a tenant-owned BYOG Midtrans Snap link for the newly created laundry order without using Platform keys.
     */
    public function generateByogSnapForCreatedOrder(): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || $this->createdReceipt === null) {
            return;
        }

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->whereKey((int) $this->createdReceipt['order_id'])
            ->first();

        if (! $order instanceof Order) {
            return;
        }

        try {
            $payment = app(LaundryIntakeService::class)->createByogSnapPayment($order);
            $this->createdReceipt['byog_snap_url'] = $payment->payment_url;

            Notification::make()
                ->title('Tautan Midtrans Snap (BYOG) berhasil dibuat.')
                ->success()
                ->send();
        } catch (DomainException|InvalidArgumentException|RuntimeException $exception) {
            Notification::make()
                ->title('Gagal membuat tautan Midtrans BYOG')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Reset the confirmation panel and restore clean defaults for the next counter intake.
     */
    public function startNewIntake(): void
    {
        $this->createdReceipt = null;
        $this->fillInitialFormState();
        unset($this->pricingPreview);
    }

    /**
     * Fill initial default values into the intake form schema.
     */
    private function fillInitialFormState(): void
    {
        $this->form->fill([
            'branch_id' => $this->defaultBranchId(),
            'contact_id' => null,
            'items' => [
                [
                    'product_variant_id' => $this->defaultLaundryVariantId(),
                    'qty' => '1.00',
                    'notes' => null,
                ],
            ],
            'voucher_code' => null,
            'estimated_ready_at' => now()->addDays(2)->format('Y-m-d H:i:s'),
            'rack_location' => null,
            'notes' => null,
            'payment_option' => LaundryIntakeService::PAYMENT_PAY_LATER,
            'payment_channel_choice' => 'cash',
            'payment_account_id' => $this->defaultCashAccountId(),
            'dp_amount' => null,
        ]);
    }

    /**
     * Build the pre-formatted receipt summary array for the post-submission confirmation panel.
     *
     * @return array{
     *     order_id: int,
     *     order_number: string,
     *     customer_name: string,
     *     customer_phone: string,
     *     stage_name: string,
     *     estimated_ready_label: string,
     *     payment_status_label: string,
     *     payment_status_color: string,
     *     formatted_grand_total: string,
     *     formatted_paid_amount: string,
     *     formatted_remaining_balance: string,
     *     has_remaining_balance: bool,
     *     pay_url: string,
     *     tracker_url: string,
     *     can_generate_byog_snap: bool,
     *     byog_snap_url: string|null
     * }
     */
    private function buildCreatedReceipt(Company $company, Order $order): array
    {
        $paidTotal = '0.0000';

        /** @var Payment $payment */
        foreach ($order->payments as $payment) {
            if ($payment->status === PaymentTransactionStatus::Paid) {
                $paidTotal = bcadd($paidTotal, bcadd((string) $payment->amount, '0', 4), 4);
            }
        }

        $grandTotal = bcadd((string) $order->grand_total, '0', 4);
        $remaining = bcsub($grandTotal, $paidTotal, 4);

        if (bccomp($remaining, '0.0000', 4) < 0) {
            $remaining = '0.0000';
        }

        $hasRemaining = bccomp($remaining, '0.0000', 4) > 0;
        /** @var OrderStage|null $latestStage */
        $latestStage = $order->stages->sortByDesc('id')->first();

        return [
            'order_id' => (int) $order->getKey(),
            'order_number' => $order->order_number,
            'customer_name' => $order->contact?->name ?? '-',
            'customer_phone' => $order->contact?->phone ?? '-',
            'stage_name' => $latestStage instanceof OrderStage ? $latestStage->stage_name : 'Diterima',
            'estimated_ready_label' => $order->estimated_ready_at?->format('d M Y H:i') ?? '-',
            'payment_status_label' => WebLabels::paymentStatusLabel($order->payment_status),
            'payment_status_color' => WebLabels::paymentStatusColor($order->payment_status),
            'formatted_grand_total' => WebLabels::formatRupiah($grandTotal),
            'formatted_paid_amount' => WebLabels::formatRupiah($paidTotal),
            'formatted_remaining_balance' => WebLabels::formatRupiah($remaining),
            'has_remaining_balance' => $hasRemaining,
            'pay_url' => PublicOrderPaymentPage::getUrl([
                'companySlug' => $company->slug,
                'orderNumber' => $order->order_number,
            ], panel: 'pay'),
            'tracker_url' => url("/track/{$company->slug}/{$order->order_number}"),
            'can_generate_byog_snap' => $hasRemaining && app(MidtransPaymentGeneratorService::class)->isAvailableForCompany($company),
            'byog_snap_url' => null,
        ];
    }

    /**
     * Format a single item line preview displaying unit price and subtotal via bcmath.
     */
    private function formatLinePreview(int $variantId, string $rawQty): string
    {
        $variant = $this->findTenantVariant($variantId);

        if (! $variant instanceof ProductVariant) {
            return '-';
        }

        $pricing = app(PricingCalculatorService::class)->calculateVariantPrice($variant);
        $trimmedQty = trim($rawQty);

        if (! preg_match('/^\d+(\.\d+)?$/', $trimmedQty)) {
            return WebLabels::formatRupiah($pricing->finalPrice).' / '.$variant->unit->value;
        }

        $qty = bcadd($trimmedQty, '0', 2);

        if (bccomp($qty, '0.00', 2) <= 0) {
            return WebLabels::formatRupiah($pricing->finalPrice).' / '.$variant->unit->value;
        }

        $lineSubtotal = bcmul($qty, $pricing->finalPrice, 4);

        return WebLabels::formatRupiah($pricing->finalPrice).' × '.$qty.' = '.WebLabels::formatRupiah($lineSubtotal);
    }

    /**
     * Compute helper text displaying remaining balance after a partial DP amount.
     */
    private function formatDpRemainingHelper(string $rawDp): string
    {
        $grandTotal = $this->pricingPreview['grand_total_raw'];
        $trimmed = trim($rawDp);

        if (! preg_match('/^\d+(\.\d+)?$/', $trimmed)) {
            return 'Maksimal di bawah '.WebLabels::formatRupiah($grandTotal);
        }

        $dp = bcadd($trimmed, '0', 4);
        $remaining = bcsub($grandTotal, $dp, 4);

        if (bccomp($remaining, '0.0000', 4) <= 0) {
            return 'Nominal DP harus lebih kecil dari Grand Total ('.WebLabels::formatRupiah($grandTotal).').';
        }

        return 'Sisa tagihan setelah DP: '.WebLabels::formatRupiah($remaining);
    }

    /**
     * Parse the counter payment channel selector into a PaymentMethod and optional CompanyBankAccount ID.
     *
     * @return array{0: PaymentMethod, 1: int|null}
     */
    private function parsePaymentChannelChoice(string $choice): array
    {
        if (str_starts_with($choice, 'bank_account:')) {
            $bankAccountId = (int) substr($choice, strlen('bank_account:'));
            $tenant = Filament::getTenant();

            if ($tenant instanceof Company && $bankAccountId > 0) {
                $bankAccount = CompanyBankAccount::query()
                    ->withoutGlobalScope('company')
                    ->where('company_id', $tenant->getKey())
                    ->whereKey($bankAccountId)
                    ->first();

                if ($bankAccount instanceof CompanyBankAccount) {
                    $method = $bankAccount->type === ManualPaymentMethodType::QrisStatic
                        ? PaymentMethod::Qris
                        : PaymentMethod::Transfer;

                    return [$method, $bankAccountId];
                }
            }
        }

        return match ($choice) {
            PaymentMethod::Transfer->value => [PaymentMethod::Transfer, null],
            PaymentMethod::Qris->value => [PaymentMethod::Qris, null],
            default => [PaymentMethod::Cash, null],
        };
    }

    /**
     * Resolve the default Accounting asset account ID matching the selected payment channel choice.
     */
    private function resolveDefaultAccountForChannelChoice(string $choice): ?int
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || ! $this->hasAccountingModule()) {
            return null;
        }

        if (str_starts_with($choice, 'bank_account:')) {
            $bankAccountId = (int) substr($choice, strlen('bank_account:'));
            $mappedId = CompanyBankAccount::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $tenant->getKey())
                ->whereKey($bankAccountId)
                ->value('accounting_account_id');

            if ($mappedId !== null) {
                return (int) $mappedId;
            }
        }

        $targetCode = $choice === PaymentMethod::Cash->value ? '1101' : '1102';

        $accountId = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->where('code', $targetCode)
            ->value('id');

        return $accountId !== null ? (int) $accountId : $this->defaultCashAccountId();
    }

    /**
     * Build counter payment channel options including Cash and active tenant bank/QRIS accounts.
     *
     * @return array<string, string>
     */
    private function counterPaymentChannelOptions(): array
    {
        $options = [
            PaymentMethod::Cash->value => 'Tunai (Cash)',
        ];

        $tenant = Filament::getTenant();

        if ($tenant instanceof Company) {
            $bankAccounts = CompanyBankAccount::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $tenant->getKey())
                ->where('is_active', true)
                ->orderByDesc('is_primary')
                ->orderBy('id')
                ->get();

            foreach ($bankAccounts as $account) {
                $typeLabel = $account->type === ManualPaymentMethodType::QrisStatic ? 'QRIS Statis' : 'Transfer Bank';
                $options['bank_account:'.$account->getKey()] = "{$typeLabel} — {$account->label}";
            }
        }

        $options[PaymentMethod::Transfer->value] = 'Transfer Bank (Manual)';
        $options[PaymentMethod::Qris->value] = 'QRIS Statis (Manual)';

        return $options;
    }

    /**
     * Return selectable customer contacts formatted with name and WhatsApp/phone number.
     *
     * @return array<int, string>
     */
    private function customerOptions(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        return Contact::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->where('is_customer', true)
            ->orderBy('name')
            ->get()
            ->mapWithKeys(static fn (Contact $contact): array => [
                (int) $contact->getKey() => self::formatContactOption($contact),
            ])
            ->all();
    }

    /**
     * Search tenant customers by name or phone number for searchable Select lookups.
     *
     * @return array<int, string>
     */
    private function searchCustomers(string $search): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        $term = trim($search);

        return Contact::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->where('is_customer', true)
            ->when($term !== '', static function (Builder $query) use ($term): void {
                $like = '%'.$term.'%';
                $query->where(static function (Builder $sub) use ($like): void {
                    $sub->where('name', 'like', $like)
                        ->orWhere('phone', 'like', $like);
                });
            })
            ->orderBy('name')
            ->limit(50)
            ->get()
            ->mapWithKeys(static fn (Contact $contact): array => [
                (int) $contact->getKey() => self::formatContactOption($contact),
            ])
            ->all();
    }

    /**
     * Resolve the display label for a selected customer ID.
     */
    private function resolveCustomerLabel(mixed $value): ?string
    {
        $tenant = Filament::getTenant();
        $contactId = (int) ($value ?? 0);

        if (! $tenant instanceof Company || $contactId <= 0) {
            return null;
        }

        $contact = Contact::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->whereKey($contactId)
            ->first();

        return $contact instanceof Contact ? self::formatContactOption($contact) : null;
    }

    /**
     * Format a CRM customer contact into a readable option label with phone number.
     */
    private static function formatContactOption(Contact $contact): string
    {
        $phone = trim((string) ($contact->phone ?? ''));

        return $phone !== '' ? "{$contact->name} ({$phone})" : $contact->name;
    }

    /**
     * Return selectable branches for the active tenant.
     *
     * @return array<int, string>
     */
    private function branchOptions(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        return Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->orderByDesc('is_main')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Resolve the main branch ID for the active tenant.
     */
    private function defaultBranchId(): ?int
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return null;
        }

        $branchId = Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->value('id');

        return $branchId !== null ? (int) $branchId : null;
    }

    /**
     * Return active service/laundry product variants for the active tenant.
     *
     * @return array<int, string>
     */
    private function laundryVariantOptions(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        return ProductVariant::query()
            ->withoutGlobalScope('company')
            ->with(['product' => static fn ($query) => $query->withoutGlobalScope('company')])
            ->where('company_id', $tenant->getKey())
            ->where('is_active', true)
            ->whereHas('product', static function (Builder $query): void {
                $query->withoutGlobalScope('company')
                    ->where('type', ProductType::Service->value);
            })
            ->orderBy('id')
            ->get()
            ->mapWithKeys(static fn (ProductVariant $variant): array => [
                (int) $variant->getKey() => sprintf(
                    '%s - %s (%s / %s)',
                    $variant->product?->name ?? 'Layanan',
                    $variant->name,
                    WebLabels::formatRupiah((string) $variant->selling_price),
                    $variant->unit->value,
                ),
            ])
            ->all();
    }

    /**
     * Resolve the first active laundry service variant ID for initial form convenience.
     */
    private function defaultLaundryVariantId(): ?int
    {
        $options = $this->laundryVariantOptions();

        return $options !== [] ? (int) array_key_first($options) : null;
    }

    /**
     * Find an active product variant scoped strictly to the active tenant.
     */
    private function findTenantVariant(int $variantId): ?ProductVariant
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || $variantId <= 0) {
            return null;
        }

        return ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->whereKey($variantId)
            ->first();
    }

    /**
     * Determine whether the active tenant has the Accounting module enabled.
     */
    private function hasAccountingModule(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company && $tenant->hasActiveModule('accounting');
    }

    /**
     * Return asset account options when Accounting is active.
     *
     * @return array<int, string>
     */
    private function assetAccountOptions(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || ! $this->hasAccountingModule()) {
            return [];
        }

        return Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->where('type', AccountType::Asset->value)
            ->orderBy('code')
            ->get()
            ->mapWithKeys(static fn (Account $account): array => [
                (int) $account->getKey() => "{$account->code} - {$account->name}",
            ])
            ->all();
    }

    /**
     * Resolve default cash account (1101) ID when Accounting is active.
     */
    private function defaultCashAccountId(): ?int
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || ! $this->hasAccountingModule()) {
            return null;
        }

        $accountId = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->where('code', '1101')
            ->value('id');

        return $accountId !== null ? (int) $accountId : null;
    }
}

