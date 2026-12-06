<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources;

use App\Models\Company;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Accounting\Models\Account;
use Modules\Core\Support\TagFormHelper;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\ReturnSettlementMethod;
use Modules\Transaction\Filament\Resources\SalesReturnResource\Pages\CreateSalesReturn;
use Modules\Transaction\Filament\Resources\SalesReturnResource\Pages\ListSalesReturns;
use Modules\Transaction\Filament\Resources\SalesReturnResource\Pages\ViewSalesReturn;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderItem;
use Modules\Transaction\Models\SalesReturn;
use Modules\Transaction\Services\SalesReturnService;
use UnitEnum;

/**
 * Tenant-scoped Sales Return resource gated by ManageSalesBasic permission with conditional Stock-In and AR/Cash journals.
 */
class SalesReturnResource extends Resource
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to view and record sales returns.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageSalesBasic;
    }

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = SalesReturn::class;

    /**
     * Explicit route slug inside the tenant panel.
     */
    protected static ?string $slug = 'sales-returns';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    /**
     * The sidebar navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Retur Penjualan';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Penjualan';

    /**
     * Sort order inside the Penjualan navigation group.
     */
    protected static ?int $navigationSort = 5;

    /**
     * Return the Indonesian plural model label.
     */
    public static function getPluralModelLabel(): string
    {
        return 'Retur Penjualan';
    }

    /**
     * Return the Indonesian singular model label.
     */
    public static function getModelLabel(): string
    {
        return 'Retur Penjualan';
    }

    /**
     * Eager load relations for table and detail rendering without N+1 queries.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['order', 'branch', 'contact', 'tags', 'journal', 'refundAccount', 'items']);
    }

    /**
     * Prevent editing posted sales returns to preserve stock and accounting audit integrity.
     */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent deleting posted sales returns to preserve financial traceability.
     */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the native Filament 5 form schema for recording a Sales Return.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Retur Penjualan')
                    ->columns(2)
                    ->schema([
                        Select::make('order_id')
                            ->label('Tagihan Penjualan Asal')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->options(static fn (): array => Order::query()
                                ->with('contact')
                                ->where('order_status', '!=', OrderStatus::Cancelled->value)
                                ->latest('id')
                                ->limit(100)
                                ->get()
                                ->mapWithKeys(static fn (Order $order): array => [
                                    $order->getKey() => $order->order_number.' • '.($order->contact?->name ?? 'Umum'),
                                ])
                                ->all())
                            ->afterStateUpdated(static function (?string $state, Set $set): void {
                                if ($state === null || $state === '') {
                                    $set('items', []);

                                    return;
                                }

                                $order = Order::query()->with('items')->find((int) $state);
                                if (! $order instanceof Order) {
                                    $set('items', []);

                                    return;
                                }

                                $remaining = app(SalesReturnService::class)->getRemainingReturnableQuantities($order);
                                $defaultItems = [];
                                foreach ($order->items as $item) {
                                    $left = $remaining[(int) $item->getKey()] ?? '0.0000';
                                    if (bccomp($left, '0.0000', 4) > 0) {
                                        $defaultItems[] = [
                                            'order_item_id' => (int) $item->getKey(),
                                            'quantity' => bcadd($left, '0', 2),
                                        ];
                                    }
                                }

                                $set('items', $defaultItems);
                            }),
                        DatePicker::make('return_date')
                            ->label('Tanggal Retur')
                            ->required()
                            ->default(static fn () => now()->toDateString()),
                        Select::make('settlement_method')
                            ->label('Metode Penyelesaian')
                            ->required()
                            ->live()
                            ->default(ReturnSettlementMethod::CreditBalance->value)
                            ->options(ReturnSettlementMethod::options()),
                        Select::make('refund_account_id')
                            ->label('Akun Kas / Bank Pengembalian')
                            ->searchable()
                            ->preload()
                            ->visible(static function (Get $get): bool {
                                $tenant = Filament::getTenant();

                                return $tenant instanceof Company
                                    && $tenant->hasActiveModule('accounting')
                                    && $get('settlement_method') === ReturnSettlementMethod::CashRefund->value;
                            })
                            ->required(static function (Get $get): bool {
                                $tenant = Filament::getTenant();

                                return $tenant instanceof Company
                                    && $tenant->hasActiveModule('accounting')
                                    && $get('settlement_method') === ReturnSettlementMethod::CashRefund->value;
                            })
                            ->options(static fn (): array => Account::query()
                                ->where('is_cash_bank', true)
                                ->orderBy('code')
                                ->get()
                                ->mapWithKeys(static fn (Account $account): array => [
                                    $account->getKey() => "{$account->code} - {$account->name}",
                                ])
                                ->all()),
                        TagFormHelper::makeTagSelect('tag_ids', 'Tag / Divisi (Kosongkan untuk mewarisi Tag tagihan asal)')
                            ->columnSpanFull(),
                        Textarea::make('reason')
                            ->label('Alasan Retur')
                            ->rows(2)
                            ->nullable()
                            ->columnSpanFull(),
                    ]),

                Section::make('Item Diretur')
                    ->schema([
                        Repeater::make('items')
                            ->label('Daftar Item Retur')
                            ->required()
                            ->minItems(1)
                            ->columns(3)
                            ->schema([
                                Select::make('order_item_id')
                                    ->label('Item Tagihan')
                                    ->required()
                                    ->columnSpan(2)
                                    ->options(static function (Get $get): array {
                                        $orderId = (int) ($get('../../order_id') ?? 0);
                                        if ($orderId <= 0) {
                                            return [];
                                        }

                                        $order = Order::query()->with('items')->find($orderId);
                                        if (! $order instanceof Order) {
                                            return [];
                                        }

                                        $remaining = app(SalesReturnService::class)->getRemainingReturnableQuantities($order);
                                        $options = [];
                                        foreach ($order->items as $item) {
                                            $left = $remaining[(int) $item->getKey()] ?? '0.0000';
                                            if (bccomp($left, '0.0000', 4) > 0) {
                                                $leftLabel = rtrim(rtrim($left, '0'), '.');
                                                $options[(int) $item->getKey()] = "{$item->item_name_snapshot} (Maks: {$leftLabel} {$item->unit_snapshot})";
                                            }
                                        }

                                        return $options;
                                    }),
                                TextInput::make('quantity')
                                    ->label('Qty Retur')
                                    ->numeric()
                                    ->required()
                                    ->minValue(0.01)
                                    ->step('0.01')
                                    ->extraInputAttributes(['class' => 'tabular-nums']),
                            ]),
                    ]),
            ]);
    }

    /**
     * Define the read-only detail infolist schema for viewing a SalesReturn.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Detail Retur Penjualan')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('return_number')->label('No. Retur')->badge(),
                        TextEntry::make('order.order_number')->label('Tagihan Asal')->badge()->color('gray'),
                        TextEntry::make('return_date')->label('Tanggal Retur')->date(),
                        TextEntry::make('contact.name')->label('Pelanggan')->placeholder('Umum / Walk-in'),
                        TextEntry::make('settlement_method')
                            ->label('Metode Penyelesaian')
                            ->badge()
                            ->formatStateUsing(static fn (ReturnSettlementMethod $state): string => $state->label())
                            ->color(static fn (ReturnSettlementMethod $state): string => $state->color()),
                        TextEntry::make('total_amount')->label('Total Retur')->money('IDR')->weight('bold'),
                        TextEntry::make('refundAccount.name')->label('Akun Refund')->placeholder('-'),
                        TextEntry::make('journal.journal_number')->label('No. Jurnal')->badge()->color('success')->placeholder('-'),
                        TextEntry::make('tags.name')->label('Tag / Divisi')->badge()->separator(',')->placeholder('-'),
                        TextEntry::make('reason')->label('Alasan Retur')->placeholder('-')->columnSpanFull(),
                    ]),
                Section::make('Rincian Item Retur')
                    ->schema([
                        RepeatableEntry::make('items')
                            ->label('')
                            ->columns(4)
                            ->schema([
                                TextEntry::make('item_name')->label('Item'),
                                TextEntry::make('quantity')->label('Qty Retur')->numeric(2),
                                TextEntry::make('unit_price')->label('Harga Satuan')->money('IDR'),
                                TextEntry::make('subtotal')->label('Subtotal')->money('IDR'),
                            ]),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema for SalesReturn records.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('return_date', 'desc')
            ->columns([
                TextColumn::make('return_number')->label('No. Retur')->badge()->searchable()->sortable(),
                TextColumn::make('order.order_number')->label('No. Tagihan')->badge()->color('gray')->searchable(),
                TextColumn::make('contact.name')->label('Pelanggan')->placeholder('Umum')->searchable(),
                TextColumn::make('return_date')->label('Tanggal')->date()->sortable(),
                TextColumn::make('settlement_method')
                    ->label('Penyelesaian')
                    ->badge()
                    ->formatStateUsing(static fn (ReturnSettlementMethod $state): string => $state->label())
                    ->color(static fn (ReturnSettlementMethod $state): string => $state->color()),
                TagFormHelper::makeTagsColumn(),
                TextColumn::make('total_amount')
                    ->label('Total Retur')
                    ->money('IDR')
                    ->extraAttributes(['class' => 'tabular-nums font-semibold'])
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('settlement_method')
                    ->label('Metode Penyelesaian')
                    ->options(ReturnSettlementMethod::options()),
                TagFormHelper::makeTagFilter(),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * Register Filament pages belonging to SalesReturnResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListSalesReturns::route('/'),
            'create' => CreateSalesReturn::route('/create'),
            'view' => ViewSalesReturn::route('/{record}'),
        ];
    }
}

