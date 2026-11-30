<?php

declare(strict_types=1);

namespace Modules\Web\Filament\Pages;

use App\Concerns\RequiresModule;
use App\Models\Company;
use BackedEnum;
use Carbon\Carbon;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Models\Account;
use Modules\Core\Enums\ProductType;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Hris\Models\Employee;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderItem;
use Modules\Transaction\Models\OrderStage;
use Modules\Transaction\Models\Payment;
use Modules\Web\Filament\Support\WebLabels;
use Modules\Web\Models\LaundryStageTemplate;
use Modules\Web\Services\LaundryOperationsService;
use UnitEnum;

/**
 * Operational laundry board for intake, stage/rack progression, and pickup settlement.
 */
class LaundryOperationsPage extends Page
{
    use RequiresModule;

    /**
     * Filter queue by stage name, 'all' active orders, or 'completed'.
     */
    public string $stageFilter = 'all';

    /**
     * Search filter matching order number, rack location, or customer name.
     */
    public string $search = '';

    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'web::filament.pages.laundry-operations';

    /**
     * Expand the laundry board across full width for operational table clarity.
     */
    protected Width|string|null $maxContentWidth = Width::Full;

    /**
     * The sidebar navigation icon for this page.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Papan Operasional Laundry';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Operasional Laundry';

    /**
     * Sort order inside the Operasional Laundry navigation group.
     */
    protected static ?int $navigationSort = 2;

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Papan Operasional Laundry';

    /**
     * Return the required module slug controlling access to this page.
     */
    public static function requiredModuleSlug(): string
    {
        return 'laundry';
    }

    /**
     * Register the "Terima Cucian Baru" header modal action.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('openIntakePage')
                ->label('Terima Cucian')
                ->icon(Heroicon::OutlinedInboxArrowDown)
                ->color('primary')
                ->url(static fn (): string => LaundryIntakePage::getUrl()),
            Action::make('createLaundryOrder')
                ->label('Input Cepat (Modal)')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->color('gray')
                ->modalHeading('Terima Cucian Baru')
                ->modalDescription('Catat order laundry kiloan atau satuan beserta estimasi selesai.')
                ->schema([
                    Select::make('contact_id')
                        ->label('Pelanggan')
                        ->required()
                        ->searchable()
                        ->options(fn (): array => $this->customerOptions()),
                    Select::make('branch_id')
                        ->label('Cabang')
                        ->required()
                        ->default(fn (): ?int => $this->defaultBranchId())
                        ->options(fn (): array => $this->branchOptions()),
                    Select::make('product_variant_id')
                        ->label('Layanan Laundry')
                        ->required()
                        ->searchable()
                        ->options(fn (): array => $this->laundryVariantOptions()),
                    TextInput::make('qty')
                        ->label('Berat / Jumlah')
                        ->numeric()
                        ->required()
                        ->minValue(0.01)
                        ->step('0.01')
                        ->default('1.00')
                        ->helperText('Mendukung berat desimal seperti 3.50 kg.'),
                    DateTimePicker::make('estimated_ready_at')
                        ->label('Estimasi Selesai')
                        ->required()
                        ->default(static fn () => now()->addDays(2)),
                    Textarea::make('notes')
                        ->label('Catatan Cucian')
                        ->rows(2)
                        ->nullable(),
                    Toggle::make('pay_now')
                        ->label('Lunasi Sekarang (Bayar di Muka)')
                        ->live()
                        ->default(false),
                    Select::make('payment_method')
                        ->label('Metode Pembayaran')
                        ->options([
                            PaymentMethod::Cash->value => 'Tunai (Cash)',
                            PaymentMethod::Qris->value => 'QRIS',
                            PaymentMethod::Transfer->value => 'Transfer Bank',
                        ])
                        ->default(PaymentMethod::Cash->value)
                        ->visible(static fn (Get $get): bool => (bool) $get('pay_now'))
                        ->required(static fn (Get $get): bool => (bool) $get('pay_now')),
                    Select::make('payment_account_id')
                        ->label('Akun Kas / Bank Penerima')
                        ->nullable()
                        ->options(fn (): array => $this->assetAccountOptions())
                        ->default(fn (): ?int => $this->defaultCashAccountId())
                        ->visible(fn (Get $get): bool => (bool) $get('pay_now') && $this->hasAccountingModule()),
                ])
                ->action(function (array $data): void {
                    $tenant = Filament::getTenant();

                    if (! $tenant instanceof Company) {
                        return;
                    }

                    $payNow = (bool) ($data['pay_now'] ?? false);
                    $paymentMethod = $payNow && ! empty($data['payment_method'])
                        ? PaymentMethod::from((string) $data['payment_method'])
                        : null;
                    $paymentAccountId = $payNow && ! empty($data['payment_account_id'])
                        ? (int) $data['payment_account_id']
                        : null;

                    try {
                        $order = app(LaundryOperationsService::class)->createLaundryOrder(
                            company: $tenant,
                            branchId: (int) $data['branch_id'],
                            contactId: (int) $data['contact_id'],
                            items: [
                                [
                                    'product_variant_id' => (int) $data['product_variant_id'],
                                    'qty' => (string) $data['qty'],
                                    'notes' => $data['notes'] ?? null,
                                ],
                            ],
                            estimatedReadyAt: Carbon::parse((string) $data['estimated_ready_at']),
                            notes: $data['notes'] ?? null,
                            payNow: $payNow,
                            paymentMethod: $paymentMethod,
                            paymentAccountId: $paymentAccountId,
                        );

                        unset($this->laundryOrders, $this->summaryMetrics);

                        Notification::make()
                            ->title("Nota laundry {$order->order_number} berhasil dibuat.")
                            ->success()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()
                            ->title('Gagal membuat order laundry')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }

    /**
     * Define the modal action to move a laundry order to the next workflow stage and assign a rack location.
     */
    public function advanceStageAction(): Action
    {
        return Action::make('advanceStage')
            ->label('Lanjut Tahap & Atur Rak')
            ->modalHeading('Perbarui Tahap & Lokasi Rak Laundry')
            ->schema([
                Select::make('stage_name')
                    ->label('Tahap Berikutnya')
                    ->required()
                    ->options(fn (): array => $this->stageOptions()),
                TextInput::make('rack_location')
                    ->label('Lokasi Rak (Opsional)')
                    ->placeholder('Contoh: RAK-A2')
                    ->maxLength(64)
                    ->default(fn (): ?string => $this->resolveMountedOrder()?->rack_location),
                Select::make('handled_by_employee_id')
                    ->label('Petugas Penanggung Jawab (Opsional)')
                    ->nullable()
                    ->searchable()
                    ->options(fn (): array => $this->employeeOptions()),
                Textarea::make('notes')
                    ->label('Catatan Proses')
                    ->rows(2)
                    ->nullable(),
            ])
            ->action(function (array $data, array $arguments): void {
                $order = $this->resolveTenantOrder((int) ($arguments['orderId'] ?? 0));

                if (! $order instanceof Order) {
                    Notification::make()
                        ->title('Nota laundry tidak ditemukan.')
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    $stage = app(LaundryOperationsService::class)->advanceLaundryStage(
                        order: $order,
                        stageName: (string) $data['stage_name'],
                        handledByEmployeeId: ! empty($data['handled_by_employee_id']) ? (int) $data['handled_by_employee_id'] : null,
                        rackLocation: $data['rack_location'] ?? null,
                        notes: $data['notes'] ?? null,
                    );

                    unset($this->laundryOrders, $this->summaryMetrics);

                    Notification::make()
                        ->title("Nota {$order->order_number} pindah ke tahap {$stage->stage_name}.")
                        ->success()
                        ->send();
                } catch (DomainException|InvalidArgumentException $exception) {
                    Notification::make()
                        ->title('Gagal memindahkan tahap')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * Define the modal action to settle any remaining laundry balance and mark the order as picked up.
     */
    public function markPickedUpAction(): Action
    {
        return Action::make('markPickedUp')
            ->label('Bayar & Diambil')
            ->modalHeading('Konfirmasi Pengambilan & Pelunasan Laundry')
            ->modalDescription(function (array $arguments): string {
                $order = $this->resolveTenantOrder((int) ($arguments['orderId'] ?? 0));

                if (! $order instanceof Order) {
                    return 'Nota tidak ditemukan.';
                }

                if ($order->payment_status === PaymentStatus::Paid) {
                    return "Nota {$order->order_number} sudah lunas dan siap diserahkan ke pelanggan.";
                }

                $remainingBalance = $this->resolveOrderRemainingBalance($order);

                return "Nota {$order->order_number} memiliki sisa tagihan ".WebLabels::formatRupiah($remainingBalance).' yang perlu dilunasi saat pengambilan.';
            })
            ->schema([
                Toggle::make('collect_remaining_payment')
                    ->label('Catat Pelunasan Sisa Tagihan Sekarang')
                    ->live()
                    ->default(function (): bool {
                        $order = $this->resolveMountedOrder();

                        return $order instanceof Order && $order->payment_status !== PaymentStatus::Paid;
                    }),
                Select::make('payment_method')
                    ->label('Metode Pembayaran')
                    ->options([
                        PaymentMethod::Cash->value => 'Tunai (Cash)',
                        PaymentMethod::Qris->value => 'QRIS',
                        PaymentMethod::Transfer->value => 'Transfer Bank',
                    ])
                    ->default(PaymentMethod::Cash->value)
                    ->visible(static fn (Get $get): bool => (bool) $get('collect_remaining_payment'))
                    ->required(static fn (Get $get): bool => (bool) $get('collect_remaining_payment')),
                Select::make('payment_account_id')
                    ->label('Akun Kas / Bank Penerima')
                    ->nullable()
                    ->options(fn (): array => $this->assetAccountOptions())
                    ->default(fn (): ?int => $this->defaultCashAccountId())
                    ->visible(fn (Get $get): bool => (bool) $get('collect_remaining_payment') && $this->hasAccountingModule()),
            ])
            ->action(function (array $data, array $arguments): void {
                $order = $this->resolveTenantOrder((int) ($arguments['orderId'] ?? 0));

                if (! $order instanceof Order) {
                    Notification::make()
                        ->title('Nota laundry tidak ditemukan.')
                        ->danger()
                        ->send();

                    return;
                }

                $collectRemaining = (bool) ($data['collect_remaining_payment'] ?? false);
                $paymentMethod = $collectRemaining && ! empty($data['payment_method'])
                    ? PaymentMethod::from((string) $data['payment_method'])
                    : null;
                $paymentAccountId = $collectRemaining && ! empty($data['payment_account_id'])
                    ? (int) $data['payment_account_id']
                    : null;

                try {
                    $completed = app(LaundryOperationsService::class)->markPickedUp(
                        order: $order,
                        collectRemainingPayment: $collectRemaining,
                        paymentMethod: $paymentMethod,
                        paymentAccountId: $paymentAccountId,
                    );

                    unset($this->laundryOrders, $this->summaryMetrics);

                    Notification::make()
                        ->title("Nota {$completed->order_number} selesai diambil pelanggan.")
                        ->success()
                        ->send();
                } catch (DomainException|InvalidArgumentException $exception) {
                    Notification::make()
                        ->title('Gagal memproses pengambilan')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * Compute active laundry queue summary metrics for the header fieldsets.
     *
     * @return array{active_orders: int, ready_orders: int, unpaid_orders: int, completed_today: int}
     */
    #[Computed]
    public function summaryMetrics(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'active_orders' => 0,
                'ready_orders' => 0,
                'unpaid_orders' => 0,
                'completed_today' => 0,
            ];
        }

        $companyId = (int) $tenant->getKey();

        $activeOrders = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('channel', OrderChannel::Laundry->value)
            ->whereIn('order_status', [
                OrderStatus::Pending->value,
                OrderStatus::Processing->value,
                OrderStatus::Cooking->value,
                OrderStatus::Served->value,
            ])
            ->count();

        $readyOrders = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('channel', OrderChannel::Laundry->value)
            ->where('order_status', OrderStatus::Served->value)
            ->count();

        $unpaidOrders = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('channel', OrderChannel::Laundry->value)
            ->where('order_status', '!=', OrderStatus::Cancelled->value)
            ->whereIn('payment_status', [PaymentStatus::Unpaid->value, PaymentStatus::Partial->value])
            ->count();

        $completedToday = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('channel', OrderChannel::Laundry->value)
            ->where('order_status', OrderStatus::Completed->value)
            ->whereBetween('picked_up_at', [now()->startOfDay(), now()->endOfDay()])
            ->count();

        return [
            'active_orders' => $activeOrders,
            'ready_orders' => $readyOrders,
            'unpaid_orders' => $unpaidOrders,
            'completed_today' => $completedToday,
        ];
    }

    /**
     * Return stage filter choices combining active tenant templates with status buckets.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function stageFilterOptions(): array
    {
        $options = [
            'all' => 'Semua Antrean Aktif',
        ];

        foreach ($this->stageOptions() as $name => $label) {
            $options[$name] = $label;
        }

        $options['completed'] = 'Sudah Diambil (Selesai)';

        return $options;
    }

    /**
     * Load and format filtered laundry orders for the operational board.
     *
     * @return list<array{
     *     id: int,
     *     order_number: string,
     *     customer_name: string,
     *     items_summary: string,
     *     current_stage: string,
     *     rack_location: string,
     *     estimated_ready: string,
     *     formatted_total: string,
     *     formatted_remaining_balance: string,
     *     has_remaining_balance: bool,
     *     order_status_label: string,
     *     order_status_color: string,
     *     payment_status_label: string,
     *     payment_status_color: string,
     *     is_completed: bool
     * }>
     */
    #[Computed]
    public function laundryOrders(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        $searchTerm = trim($this->search);

        $orders = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->where('channel', OrderChannel::Laundry->value)
            ->when($this->stageFilter === 'completed', static function (Builder $query): void {
                $query->where('order_status', OrderStatus::Completed->value);
            }, static function (Builder $query): void {
                $query->whereIn('order_status', [
                    OrderStatus::Pending->value,
                    OrderStatus::Processing->value,
                    OrderStatus::Cooking->value,
                    OrderStatus::Served->value,
                ]);
            })
            ->when($searchTerm !== '', static function (Builder $query) use ($searchTerm): void {
                $like = '%'.$searchTerm.'%';
                $query->where(function (Builder $sub) use ($like): void {
                    $sub->where('order_number', 'like', $like)
                        ->orWhere('rack_location', 'like', $like)
                        ->orWhereHas('contact', static fn (Builder $c) => $c->withoutGlobalScope('company')->where('name', 'like', $like));
                });
            })
            ->with([
                'contact' => static fn ($query) => $query->withoutGlobalScope('company'),
                'items' => static fn ($query) => $query->withoutGlobalScope('company'),
                'payments' => static fn ($query) => $query->withoutGlobalScope('company'),
                'stages' => static fn ($query) => $query->withoutGlobalScope('company')->orderBy('id'),
            ])
            ->orderByDesc('id')
            ->get();

        $formatted = [];

        foreach ($orders as $order) {
            /** @var OrderStage|null $latestStage */
            $latestStage = $order->stages->last();
            $currentStage = $latestStage instanceof OrderStage ? $latestStage->stage_name : 'Diterima';

            if (! in_array($this->stageFilter, ['all', 'completed'], true) && $currentStage !== $this->stageFilter) {
                continue;
            }

            $itemSummaryParts = $order->items
                ->map(static fn (OrderItem $item): string => $item->qty.' '.$item->unit_snapshot.' '.$item->item_name_snapshot)
                ->all();

            $remainingBalance = $this->resolveOrderRemainingBalance($order);

            $formatted[] = [
                'id' => (int) $order->getKey(),
                'order_number' => $order->order_number,
                'customer_name' => $order->contact?->name ?? 'Pelanggan Walk-In',
                'items_summary' => $itemSummaryParts !== [] ? implode(', ', $itemSummaryParts) : '-',
                'current_stage' => $currentStage,
                'rack_location' => $order->rack_location ?: '-',
                'estimated_ready' => $order->estimated_ready_at?->format('d M Y H:i') ?? '-',
                'formatted_total' => WebLabels::formatRupiah((string) $order->grand_total),
                'formatted_remaining_balance' => WebLabels::formatRupiah($remainingBalance),
                'has_remaining_balance' => bccomp($remainingBalance, '0.0000', 4) > 0,
                'order_status_label' => WebLabels::orderStatusLabel($order->order_status),
                'order_status_color' => WebLabels::orderStatusColor($order->order_status),
                'payment_status_label' => WebLabels::paymentStatusLabel($order->payment_status),
                'payment_status_color' => WebLabels::paymentStatusColor($order->payment_status),
                'is_completed' => $order->order_status === OrderStatus::Completed,
            ];
        }

        return $formatted;
    }

    /**
     * Resolve the laundry order targeted by the currently mounted Filament modal action.
     */
    private function resolveMountedOrder(): ?Order
    {
        $arguments = $this->getMountedAction()?->getArguments() ?? [];

        return $this->resolveTenantOrder((int) ($arguments['orderId'] ?? 0));
    }

    /**
     * Resolve a laundry order scoped strictly to the active tenant.
     */
    private function resolveTenantOrder(int $orderId): ?Order
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || $orderId <= 0) {
            return null;
        }

        return Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->where('channel', OrderChannel::Laundry->value)
            ->find($orderId);
    }

    /**
     * Determine whether the active tenant has the accounting module enabled.
     */
    private function hasAccountingModule(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company && $tenant->hasActiveModule('accounting');
    }

    /**
     * Return selectable customer contacts for the active tenant.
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
            ->pluck('name', 'id')
            ->all();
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
     * Return active service/laundry product variants for intake selection.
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
                $variant->getKey() => sprintf(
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
     * Return stage name options from active tenant laundry stage templates or canonical defaults.
     *
     * @return array<string, string>
     */
    private function stageOptions(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        $templates = LaundryStageTemplate::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->pluck('name', 'name')
            ->all();

        if ($templates !== []) {
            return $templates;
        }

        return [
            'Diterima' => 'Diterima',
            'Proses Cuci' => 'Proses Cuci',
            'Pengeringan' => 'Pengeringan',
            'Setrika & Packing' => 'Setrika & Packing',
            'Siap Diambil' => 'Siap Diambil',
        ];
    }

    /**
     * Return selectable employees for optional stage handler assignment.
     *
     * @return array<int, string>
     */
    private function employeeOptions(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        return Employee::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->orderBy('full_name')
            ->pluck('full_name', 'id')
            ->all();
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
                $account->getKey() => "{$account->code} - {$account->name}",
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

    /**
     * Compute the remaining unpaid balance on a laundry order using bcmath precision.
     */
    private function resolveOrderRemainingBalance(Order $order): string
    {
        $paidTotal = '0.0000';

        $payments = $order->relationLoaded('payments')
            ? $order->payments
            : $order->payments()->withoutGlobalScope('company')->get();

        /** @var Payment $payment */
        foreach ($payments as $payment) {
            if ($payment->status === PaymentTransactionStatus::Paid) {
                $paidTotal = bcadd($paidTotal, bcadd((string) $payment->amount, '0', 4), 4);
            }
        }

        $remaining = bcsub(bcadd((string) $order->grand_total, '0', 4), $paidTotal, 4);

        return bccomp($remaining, '0.0000', 4) > 0 ? $remaining : '0.0000';
    }
}

