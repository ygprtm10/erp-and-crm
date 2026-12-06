<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Tenant\Resources;

use App\Models\Company;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Models\Account;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Modules\Platform\Filament\Tenant\Resources\TenantBankAccountResource\Pages\CreateTenantBankAccount;
use Modules\Platform\Filament\Tenant\Resources\TenantBankAccountResource\Pages\EditTenantBankAccount;
use Modules\Platform\Filament\Tenant\Resources\TenantBankAccountResource\Pages\ListTenantBankAccounts;
use Modules\Platform\Models\CompanyBankAccount;
use UnitEnum;

/**
 * Tenant-scoped resource for managing direct manual customer payment methods (bank transfers and static QRIS).
 */
class TenantBankAccountResource extends Resource
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to manage manual bank accounts and static QRIS.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageCompanySettings;
    }
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = CompanyBankAccount::class;

    /**
     * Explicit relationship name on App\Models\Company for Filament tenant scoping.
     */
    protected static ?string $tenantRelationshipName = 'bankAccounts';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingLibrary;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Rekening & QRIS Manual';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Langganan & Pengaturan';

    /**
     * Sort order inside the Langganan & Pengaturan navigation group.
     */
    protected static ?int $navigationSort = 3;

    /**
     * Define the create/edit form schema for tenant manual payment receiving methods.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Metode Pembayaran Manual Pelanggan')
                    ->description('Tambahkan rekening bank atau QRIS statis milik perusahaan Anda agar pelanggan dapat membayar langsung ke akun Anda.')
                    ->columns(2)
                    ->schema([
                        Select::make('type')
                            ->label('Tipe Metode')
                            ->required()
                            ->live()
                            ->default(ManualPaymentMethodType::BankTransfer->value)
                            ->options([
                                ManualPaymentMethodType::BankTransfer->value => ManualPaymentMethodType::BankTransfer->label(),
                                ManualPaymentMethodType::QrisStatic->value => ManualPaymentMethodType::QrisStatic->label(),
                            ]),
                        TextInput::make('label')
                            ->label('Label Tampilan')
                            ->required()
                            ->maxLength(100)
                            ->placeholder('Contoh: BCA Operasional atau QRIS Kasir Utama'),
                        TextInput::make('bank_name')
                            ->label('Nama Bank')
                            ->maxLength(100)
                            ->visible(static fn (Get $get): bool => static::isBankTransfer($get))
                            ->required(static fn (Get $get): bool => static::isBankTransfer($get)),
                        TextInput::make('account_number')
                            ->label('Nomor Rekening')
                            ->maxLength(100)
                            ->visible(static fn (Get $get): bool => static::isBankTransfer($get))
                            ->required(static fn (Get $get): bool => static::isBankTransfer($get)),
                        TextInput::make('account_holder')
                            ->label('Atas Nama Pemilik')
                            ->required()
                            ->maxLength(150),
                        TextInput::make('qris_nmid')
                            ->label('NMID QRIS')
                            ->maxLength(100)
                            ->visible(static fn (Get $get): bool => ! static::isBankTransfer($get))
                            ->nullable(),
                        FileUpload::make('qris_image_path')
                            ->label('Gambar QRIS Statis')
                            ->image()
                            ->disk('public')
                            ->directory('tenant-qris')
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->maxSize(2048)
                            ->imagePreviewHeight('150')
                            ->helperText('Unggah gambar QRIS statis milik usaha Anda (JPG/PNG/WEBP, maks. 2 MB).')
                            ->visible(static fn (Get $get): bool => ! static::isBankTransfer($get))
                            ->nullable()
                            ->columnSpanFull(),
                        Select::make('accounting_account_id')
                            ->label('Akun Buku Besar Tujuan (Opsional)')
                            ->nullable()
                            ->visible(static function (): bool {
                                $tenant = Filament::getTenant();

                                return $tenant instanceof Company && $tenant->hasActiveModule('accounting');
                            })
                            ->options(static fn (): array => Account::query()
                                ->where('company_id', Filament::getTenant()?->getKey())
                                ->where('type', AccountType::Asset->value)
                                ->orderBy('code')
                                ->get()
                                ->mapWithKeys(static fn (Account $account): array => [
                                    $account->getKey() => "{$account->code} - {$account->name}",
                                ])
                                ->all()),
                        Textarea::make('instructions')
                            ->label('Instruksi Pembayaran untuk Pelanggan')
                            ->rows(2)
                            ->nullable()
                            ->columnSpanFull(),
                        Toggle::make('is_active')
                            ->label('Aktif Ditampilkan')
                            ->default(true),
                        Toggle::make('is_primary')
                            ->label('Metode Utama')
                            ->default(false),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema for tenant manual payment methods.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('label')
                    ->label('Label')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('type')
                    ->label('Tipe')
                    ->badge()
                    ->formatStateUsing(static fn (ManualPaymentMethodType $state): string => $state->label()),
                TextColumn::make('bank_name')
                    ->label('Bank')
                    ->placeholder('-'),
                TextColumn::make('account_number')
                    ->label('No. Rekening / NMID')
                    ->state(static fn (CompanyBankAccount $record): string => $record->type === ManualPaymentMethodType::BankTransfer
                        ? (string) ($record->account_number ?? '-')
                        : (string) ($record->qris_nmid ?? '-'))
                    ->copyable(),
                TextColumn::make('account_holder')
                    ->label('Atas Nama')
                    ->searchable(),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
                IconColumn::make('is_primary')
                    ->label('Utama')
                    ->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * Register pages belonging to the TenantBankAccount resource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListTenantBankAccounts::route('/'),
            'create' => CreateTenantBankAccount::route('/create'),
            'edit' => EditTenantBankAccount::route('/{record}/edit'),
        ];
    }

    /**
     * Determine whether the live form state targets a bank transfer method.
     */
    private static function isBankTransfer(Get $get): bool
    {
        $type = $get('type');

        return $type === null
            || $type === ManualPaymentMethodType::BankTransfer
            || $type === ManualPaymentMethodType::BankTransfer->value;
    }
}
