<?php

declare(strict_types=1);

namespace Modules\Core\Filament\Resources;

use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Modules\Core\Enums\ContactType;
use Modules\Core\Filament\Resources\ContactResource\Pages\CreateContact;
use Modules\Core\Filament\Resources\ContactResource\Pages\EditContact;
use Modules\Core\Filament\Resources\ContactResource\Pages\ListContacts;
use Modules\Core\Filament\Resources\ContactResource\RelationManagers\InteractionsRelationManager;
use Modules\Core\Models\Contact;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use UnitEnum;

/**
 * Tenant-scoped CRM resource for managing unified customer, vendor, and member contacts.
 */
class ContactResource extends Resource
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to view and manage CRM contacts.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageContacts;
    }
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = Contact::class;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Kontak';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Kontak';

    /**
     * Sort order inside the Kontak navigation group.
     */
    protected static ?int $navigationSort = 1;

    /**
     * Define the create/edit form schema for Contact records.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Contact Profile')
                    ->columns(2)
                    ->schema([
                        TextInput::make('code')
                            ->required()
                            ->scopedUnique(ignoreRecord: true)
                            ->maxLength(32),
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('email')
                            ->email()
                            ->nullable()
                            ->maxLength(255),
                        TextInput::make('phone')
                            ->tel()
                            ->nullable()
                            ->maxLength(30),
                        Textarea::make('address')
                            ->nullable()
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
                Section::make('Klasifikasi Kontak')
                    ->columns(2)
                    ->schema([
                        Select::make('type')
                            ->label('Tipe Kontak')
                            ->required()
                            ->default(ContactType::Customer->value)
                            ->options(ContactType::options()),
                        Select::make('lead_stage')
                            ->label('Tahap Relasi')
                            ->nullable()
                            ->options([
                                'new' => 'New Lead',
                                'contacted' => 'Contacted',
                                'qualified' => 'Qualified',
                                'won' => 'Won',
                                'lost' => 'Lost',
                            ]),
                        TextInput::make('points_balance')
                            ->label('Saldo Poin')
                            ->numeric()
                            ->default('0.00')
                            ->minValue(0),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema and filters for Contact records.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone')
                    ->searchable(),
                TextColumn::make('type')
                    ->label('Tipe Kontak')
                    ->badge()
                    ->formatStateUsing(static fn (ContactType $state): string => $state->label())
                    ->color(static fn (ContactType $state): string => $state->color())
                    ->sortable(),
                TextColumn::make('lead_stage')
                    ->badge()
                    ->placeholder('-'),
                TextColumn::make('points_balance')
                    ->numeric(2)
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('Tipe Kontak')
                    ->options(ContactType::options()),
                TernaryFilter::make('is_customer')->label('Customer'),
                TernaryFilter::make('is_vendor')->label('Vendor'),
                SelectFilter::make('lead_stage')
                    ->options([
                        'new' => 'New Lead',
                        'contacted' => 'Contacted',
                        'qualified' => 'Qualified',
                        'won' => 'Won',
                        'lost' => 'Lost',
                    ]),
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
     * Register relation managers for CRM contact follow-ups.
     *
     * @return array<int, class-string>
     */
    public static function getRelations(): array
    {
        return [
            InteractionsRelationManager::class,
        ];
    }

    /**
     * Register pages belonging to the Contact resource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListContacts::route('/'),
            'create' => CreateContact::route('/create'),
            'edit' => EditContact::route('/{record}/edit'),
        ];
    }
}
