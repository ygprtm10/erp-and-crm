<?php

declare(strict_types=1);

namespace Modules\Accounting\Filament\Pages;

use App\Concerns\RequiresModule;
use App\Models\Company;
use App\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Services\CashBankService;
use Modules\Core\Support\TagFormHelper;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use UnitEnum;

/**
 * Native Filament 5 Kledo-style Cash & Bank workspace displaying real-time balances, transfers, receipts, disbursements, and mutations.
 *
 * @property-read Schema $form
 */
class CashBankPage extends Page
{
    use RequiresCompanyPermission;
    use RequiresModule;

    /**
     * Return the CompanyPermission required to access Cash & Bank operations.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageCashBank;
    }

    /**
     * Livewire filter state storing selected cash/bank account ID and date range.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'accounting::filament.pages.cash-bank';

    /**
     * Explicit route slug inside the tenant panel.
     */
    protected static ?string $slug = 'cash-bank';

    /**
     * The sidebar navigation icon for this page.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingLibrary;

    /**
     * The navigation label shown in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Kas & Bank';

    /**
     * The navigation group in the tenant sidebar positioned between Biaya and Produk & Inventori.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Kas & Bank';

    /**
     * Sort order inside the Kas & Bank navigation group.
     */
    protected static ?int $navigationSort = 1;

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Kas & Bank';

    /**
     * Return the required module slug controlling access to this page.
     */
    public static function requiredModuleSlug(): string
    {
        return 'accounting';
    }

    /**
     * Initialize default month date range and first available Cash & Bank account on mount.
     */
    public function mount(): void
    {
        $firstCashAccountId = Account::query()
            ->where('is_cash_bank', true)
            ->orderBy('code')
            ->value('id');

        $this->form->fill([
            'account_id' => $firstCashAccountId !== null ? (int) $firstCashAccountId : null,
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
        ]);
    }

    /**
     * Bind the default schema state path for mutation filters.
     */
    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    /**
     * Define the mutation filter schema using native Filament components.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Filter Mutasi Rekening')
                    ->columns(3)
                    ->schema([
                        Select::make('account_id')
                            ->label('Akun Kas / Bank')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->options(static fn (): array => static::cashBankAccountOptions()),
                        DatePicker::make('start_date')
                            ->label('Dari Tanggal')
                            ->required(),
                        DatePicker::make('end_date')
                            ->label('Sampai Tanggal')
                            ->required(),
                    ])
                    ->footerActions([
                        Action::make('applyMutationFilter')
                            ->label('Tampilkan Mutasi')
                            ->icon(Heroicon::OutlinedFunnel)
                            ->color('primary')
                            ->submit('cash-bank-filter-form'),
                    ])
                    ->footerActionsAlignment(Alignment::End),
            ]);
    }

    /**
     * Expose Transfer Uang, Terima Uang, and Kirim Uang modal actions in the page header.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('transferFunds')
                ->label('Transfer Uang')
                ->icon(Heroicon::OutlinedArrowsRightLeft)
                ->color('primary')
                ->modalHeading('Transfer Antar Rekening Kas & Bank')
                ->modalSubmitActionLabel('Proses Transfer')
                ->schema([
                    Select::make('from_account_id')
                        ->label('Dari Akun Kas / Bank')
                        ->required()
                        ->searchable()
                        ->preload()
                        ->options(static fn (): array => static::cashBankAccountOptions()),
                    Select::make('to_account_id')
                        ->label('Ke Akun Kas / Bank')
                        ->required()
                        ->searchable()
                        ->preload()
                        ->options(static fn (): array => static::cashBankAccountOptions()),
                    DatePicker::make('date')
                        ->label('Tanggal Transfer')
                        ->required()
                        ->default(static fn () => now()->toDateString()),
                    TextInput::make('amount')
                        ->label('Nominal (IDR)')
                        ->numeric()
                        ->required()
                        ->minValue(0.01)
                        ->prefix('IDR'),
                    TagFormHelper::makeTagSelect('tag_ids', 'Tag / Divisi (Opsional)'),
                    TextInput::make('reference')
                        ->label('Nomor Referensi (Opsional)')
                        ->nullable()
                        ->maxLength(100),
                    Textarea::make('notes')
                        ->label('Catatan')
                        ->rows(2)
                        ->nullable(),
                ])
                ->action(function (array $data, Action $action): void {
                    $tenant = Filament::getTenant();
                    /** @var User|null $actor */
                    $actor = Auth::user();

                    if (! $tenant instanceof Company) {
                        return;
                    }

                    try {
                        app(CashBankService::class)->transferFunds(
                            company: $tenant,
                            actor: $actor,
                            fromAccountId: (int) ($data['from_account_id'] ?? 0),
                            toAccountId: (int) ($data['to_account_id'] ?? 0),
                            amount: (string) ($data['amount'] ?? '0'),
                            date: Carbon::parse((string) ($data['date'] ?? now()->toDateString())),
                            reference: filled($data['reference'] ?? null) ? trim((string) $data['reference']) : null,
                            notes: filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                            tagIds: is_array($data['tag_ids'] ?? null) ? $data['tag_ids'] : [],
                        );

                        $this->refreshComputedData();

                        Notification::make()->title('Transfer antar rekening berhasil dicatat.')->success()->send();
                    } catch (InvalidArgumentException|DomainException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                        $action->halt();
                    }
                }),
            Action::make('receiveMoney')
                ->label('Terima Uang')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->modalHeading('Catat Penerimaan Uang')
                ->modalSubmitActionLabel('Simpan Penerimaan')
                ->schema([
                    Select::make('cash_account_id')
                        ->label('Masuk ke Akun Kas / Bank')
                        ->required()
                        ->searchable()
                        ->preload()
                        ->options(static fn (): array => static::cashBankAccountOptions()),
                    Select::make('contra_account_id')
                        ->label('Akun Lawan / Sumber Dana')
                        ->required()
                        ->searchable()
                        ->preload()
                        ->options(static fn (): array => static::allAccountOptions()),
                    DatePicker::make('date')
                        ->label('Tanggal')
                        ->required()
                        ->default(static fn () => now()->toDateString()),
                    TextInput::make('amount')
                        ->label('Nominal (IDR)')
                        ->numeric()
                        ->required()
                        ->minValue(0.01)
                        ->prefix('IDR'),
                    TagFormHelper::makeTagSelect('tag_ids', 'Tag / Divisi (Opsional)'),
                    TextInput::make('reference')
                        ->label('Nomor Referensi (Opsional)')
                        ->nullable()
                        ->maxLength(100),
                    Textarea::make('notes')
                        ->label('Catatan')
                        ->rows(2)
                        ->nullable(),
                ])
                ->action(function (array $data, Action $action): void {
                    $tenant = Filament::getTenant();
                    /** @var User|null $actor */
                    $actor = Auth::user();

                    if (! $tenant instanceof Company) {
                        return;
                    }

                    try {
                        app(CashBankService::class)->receiveMoney(
                            company: $tenant,
                            actor: $actor,
                            cashAccountId: (int) ($data['cash_account_id'] ?? 0),
                            contraAccountId: (int) ($data['contra_account_id'] ?? 0),
                            amount: (string) ($data['amount'] ?? '0'),
                            date: Carbon::parse((string) ($data['date'] ?? now()->toDateString())),
                            reference: filled($data['reference'] ?? null) ? trim((string) $data['reference']) : null,
                            notes: filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                            tagIds: is_array($data['tag_ids'] ?? null) ? $data['tag_ids'] : [],
                        );

                        $this->refreshComputedData();

                        Notification::make()->title('Penerimaan uang berhasil dicatat ke buku besar.')->success()->send();
                    } catch (InvalidArgumentException|DomainException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                        $action->halt();
                    }
                }),
            Action::make('spendMoney')
                ->label('Kirim Uang')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('gray')
                ->modalHeading('Catat Pengeluaran / Kirim Uang')
                ->modalSubmitActionLabel('Simpan Pengeluaran')
                ->schema([
                    Select::make('cash_account_id')
                        ->label('Keluar dari Akun Kas / Bank')
                        ->required()
                        ->searchable()
                        ->preload()
                        ->options(static fn (): array => static::cashBankAccountOptions()),
                    Select::make('contra_account_id')
                        ->label('Akun Tujuan / Beban')
                        ->required()
                        ->searchable()
                        ->preload()
                        ->options(static fn (): array => static::allAccountOptions()),
                    DatePicker::make('date')
                        ->label('Tanggal')
                        ->required()
                        ->default(static fn () => now()->toDateString()),
                    TextInput::make('amount')
                        ->label('Nominal (IDR)')
                        ->numeric()
                        ->required()
                        ->minValue(0.01)
                        ->prefix('IDR'),
                    TagFormHelper::makeTagSelect('tag_ids', 'Tag / Divisi (Opsional)'),
                    TextInput::make('reference')
                        ->label('Nomor Referensi (Opsional)')
                        ->nullable()
                        ->maxLength(100),
                    Textarea::make('notes')
                        ->label('Catatan')
                        ->rows(2)
                        ->nullable(),
                ])
                ->action(function (array $data, Action $action): void {
                    $tenant = Filament::getTenant();
                    /** @var User|null $actor */
                    $actor = Auth::user();

                    if (! $tenant instanceof Company) {
                        return;
                    }

                    try {
                        app(CashBankService::class)->spendMoney(
                            company: $tenant,
                            actor: $actor,
                            cashAccountId: (int) ($data['cash_account_id'] ?? 0),
                            contraAccountId: (int) ($data['contra_account_id'] ?? 0),
                            amount: (string) ($data['amount'] ?? '0'),
                            date: Carbon::parse((string) ($data['date'] ?? now()->toDateString())),
                            reference: filled($data['reference'] ?? null) ? trim((string) $data['reference']) : null,
                            notes: filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                            tagIds: is_array($data['tag_ids'] ?? null) ? $data['tag_ids'] : [],
                        );

                        $this->refreshComputedData();

                        Notification::make()->title('Pengeluaran uang berhasil dicatat ke buku besar.')->success()->send();
                    } catch (InvalidArgumentException|DomainException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                        $action->halt();
                    }
                }),
        ];
    }

    /**
     * Select an account card to inspect its chronological mutation ledger immediately.
     */
    public function selectAccount(int $accountId): void
    {
        $this->data['account_id'] = $accountId;
        $this->refreshComputedData();
    }

    /**
     * Validate filter form state and refresh computed mutation data.
     */
    public function applyFilters(): void
    {
        $this->form->getState();
        $this->refreshComputedData();
    }

    /**
     * Return real-time Cash & Bank balances and total balance summary for Blade rendering.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function balancesData(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'accounts' => [],
                'total_balance' => '0.0000',
                'formatted_total_balance' => 'Rp 0,00',
            ];
        }

        return app(CashBankService::class)->getAccountBalances($tenant);
    }

    /**
     * Return the active selected account ID for highlighting its card in Blade.
     */
    #[Computed]
    public function selectedAccountId(): ?int
    {
        $raw = $this->data['account_id'] ?? null;

        return $raw !== null && $raw !== '' ? (int) $raw : null;
    }

    /**
     * Return chronological mutation ledger for the currently selected Cash & Bank account.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function mutationsData(): ?array
    {
        $tenant = Filament::getTenant();
        $accountId = $this->selectedAccountId;

        if (! $tenant instanceof Company || $accountId === null || $accountId <= 0) {
            return null;
        }

        $start = Carbon::parse((string) ($this->data['start_date'] ?? now()->startOfMonth()->toDateString()));
        $end = Carbon::parse((string) ($this->data['end_date'] ?? now()->endOfMonth()->toDateString()));

        try {
            return app(CashBankService::class)->getAccountMutations($tenant, $accountId, $start, $end);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Clear cached computed properties after any mutation or filter change.
     */
    private function refreshComputedData(): void
    {
        unset($this->balancesData, $this->selectedAccountId, $this->mutationsData);
    }

    /**
     * Return tenant Cash & Bank COA options keyed by account ID.
     *
     * @return array<int, string>
     */
    private static function cashBankAccountOptions(): array
    {
        return Account::query()
            ->where('is_cash_bank', true)
            ->orderBy('code')
            ->get()
            ->mapWithKeys(static fn (Account $account): array => [
                $account->getKey() => "{$account->code} - {$account->name}",
            ])
            ->all();
    }

    /**
     * Return all tenant COA options keyed by account ID.
     *
     * @return array<int, string>
     */
    private static function allAccountOptions(): array
    {
        return Account::query()
            ->orderBy('code')
            ->get()
            ->mapWithKeys(static fn (Account $account): array => [
                $account->getKey() => "{$account->code} - {$account->name}",
            ])
            ->all();
    }
}

