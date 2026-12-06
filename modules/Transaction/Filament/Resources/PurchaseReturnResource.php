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
use Modules\Transaction\Enums\PurchaseBillStatus;
use Modules\Transaction\Enums\ReturnSettlementMethod;
use Modules\Transaction\Filament\Resources\PurchaseReturnResource\Pages\CreatePurchaseReturn;
use Modules\Transaction\Filament\Resources\PurchaseReturnResource\Pages\ListPurchaseReturns;
use Modules\Transaction\Filament\Resources\PurchaseReturnResource\Pages\ViewPurchaseReturn;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Models\PurchaseReturn;
use Modules\Transaction\Services\PurchaseReturnService;
use UnitEnum;

/**
 * Tenant-scoped Purchase Return resource gated by ManagePurchasing (with CashRefund restricted to RecordPurchasePayments).
 */
class PurchaseReturnResource extends Resource
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to view and create purchase returns.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManagePurchasing;
    }

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = PurchaseReturn::class;

    /**
     * Explicit route slug inside the tenant panel.
     */
    protected static ?string $slug = 'purchase-returns';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnRight;

    /**
     * The sidebar navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Retur Pembelian';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Pembelian';

    /**
     * Sort order inside the Pembelian navigation group.
     */
    protected static ?int $navigationSort = 3;

    /**
     * Return the Indonesian plural model label.
     */
    public static function getPluralModelLabel(): string
    {
        return 'Retur Pembelian';
    }

    /**
     * Return the Indonesian singular model label.
     */
    public static function getModelLabel(): string
    {
        return 'Retur Pembelian';
    }

    /**
     * Eager load relations for table and detail rendering without N+1 queries.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['purchaseBill', 'branch', 'contact', 'tags', 'journal', 'refundAccount', 'items']);
    }

    /**
     * Prevent editing posted purchase returns to preserve stock and AP audit trails.
     */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent deleting posted purchase returns to preserve financial traceability.
     */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the native Filament 5 form schema for recording a Purchase Return.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Retur Pembelian')
                    ->columns(2)
                    ->schema([
                        Select::make('purchase_bill_id')
                            ->label('Tagihan Pembelian Asal')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->options(static fn (): array => PurchaseBill::query()
                                ->with('contact')
                                ->where('status', '!=', PurchaseBillStatus::Cancelled->value)
                                ->latest('id')
                                ->limit(100)
                                ->get()
                                ->mapWithKeys(static fn (PurchaseBill $bill): array => [
                                    $bill->getKey() => $bill->bill_number.' • '.($bill->contact?->name ?? 'Supplier'),
                                ])
                                ->all())
                            ->afterStateUpdated(static function (?string $state, Set $set): void {
                                if ($state === null || $state === '') {
                                    $set('items', []);

                                    return;
                                }

                                $bill = PurchaseBill::query()->with('items')->find((int) $state);
                                if (! $bill instanceof PurchaseBill) {
                                    $set('items', []);

                                    return;
                                }

                                $remaining = app(PurchaseReturnService::class)->getRemainingReturnableQuantities($bill);
                                $defaultItems = [];
                                foreach ($bill->items as $item) {
                                    $left = $remaining[(int) $item->getKey()] ?? '0.0000';
                                    if (bccomp($left, '0.0000', 4) > 0) {
                                        $defaultItems[] = [
                                            'purchase_bill_item_id' => (int) $item->getKey(),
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
                            ->options(static function (): array {
                                $options = [
                                    ReturnSettlementMethod::CreditBalance->value => ReturnSettlementMethod::CreditBalance->label(),
                                ];

                                if (PurchaseBillResource::canManagePurchasePayments()) {
                                    $options[ReturnSettlementMethod::CashRefund->value] = ReturnSettlementMethod::CashRefund->label();
                                }

                                return $options;
                            }),
                        Select::make('refund_account_id')
                            ->label('Akun Kas / Bank Penerima Refund')
                            ->searchable()
                            ->preload()
                            ->visible(static function (Get $get): bool {
                                $tenant = Filament::getTenant();

                                return $tenant instanceof Company
                                    && $tenant->hasActiveModule('accounting')
                                    && PurchaseBillResource::canManagePurchasePayments()
                                    && $get('settlement_method') === ReturnSettlementMethod::CashRefund->value;
                            })
                            ->required(static function (Get $get): bool {
                                $tenant = Filament::getTenant();

                                return $tenant instanceof Company
                                    && $tenant->hasActiveModule('accounting')
                                    && PurchaseBillResource::canManagePurchasePayments()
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

                Section::make('Item Diretur ke Supplier')
                    ->schema([
                        Repeater::make('items')
                            ->label('Daftar Item Retur')
                            ->required()
                            ->minItems(1)
                            ->columns(3)
                            ->schema([
                                Select::make('purchase_bill_item_id')
                                    ->label('Item Tagihan Pembelian')
                                    ->required()
                                    ->columnSpan(2)
                                    ->options(static function (Get $get): array {
                                        $billId = (int) ($get('../../purchase_bill_id') ?? 0);
                                        if ($billId <= 0) {
                                            return [];
                                        }

                                        $bill = PurchaseBill::query()->with('items')->find($billId);
                                        if (! $bill instanceof PurchaseBill) {
                                            return [];
                                        }

                                        $remaining = app(PurchaseReturnService::class)->getRemainingReturnableQuantities($bill);
                                        $options = [];
                                        foreach ($bill->items as $item) {
                                            $left = $remaining[(int) $item->getKey()] ?? '0.0000';
                                            if (bccomp($left, '0.0000', 4) > 0) {
                                                $leftLabel = rtrim(rtrim($left, '0'), '.');
                                                $options[(int) $item->getKey()] = "{$item->item_name} (Maks: {$leftLabel} {$item->unit})";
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
     * Define the read-only detail infolist schema for viewing a PurchaseReturn.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Detail Retur Pembelian')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('return_number')->label('No. Retur')->badge(),
                        TextEntry::make('purchaseBill.bill_number')->label('Tagihan Asal')->badge()->color('gray'),
                        TextEntry::make('return_date')->label('Tanggal Retur')->date(),
                        TextEntry::make('contact.name')->label('Supplier / Vendor'),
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
                                TextEntry::make('unit_cost')->label('Harga Beli')->money('IDR'),
                                TextEntry::make('subtotal')->label('Subtotal')->money('IDR'),
                            ]),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema for PurchaseReturn records.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('return_date', 'desc')
            ->columns([
                TextColumn::make('return_number')->label('No. Retur')->badge()->searchable()->sortable(),
                TextColumn::make('purchaseBill.bill_number')->label('No. Tagihan')->badge()->color('gray')->searchable(),
                TextColumn::make('contact.name')->label('Supplier')->searchable(),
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
     * Register Filament pages belonging to PurchaseReturnResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListPurchaseReturns::route('/'),
            'create' => CreatePurchaseReturn::route('/create'),
            'view' => ViewPurchaseReturn::route('/{record}'),
        ];
    }
}

