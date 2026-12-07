<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Tenant\Pages;

use App\Models\Company;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;
use Modules\Core\Models\Tag;
use Modules\Platform\Actions\UpdateCompanySettingsAction;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Enums\WhatsAppLogStatus;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Services\CompanyLogoService;
use Modules\Platform\Services\FonnteWhatsAppService;
use UnitEnum;

/**
 * Allows the active tenant to configure general preferences, Fonnte token, and BYOG Midtrans / manual payment mode.
 *
 * @property-read Schema $form
 */
class CompanySettingsPage extends Page
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to modify tenant settings and integration keys.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageCompanySettings;
    }
    /**
     * Livewire form state container for company settings.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'platform::filament.tenant.pages.company-settings';

    /**
     * The sidebar navigation icon for this page.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    /**
     * The navigation label shown in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Pengaturan Perusahaan';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Langganan & Pengaturan';

    /**
     * Sort order inside the Langganan & Pengaturan navigation group.
     */
    protected static ?int $navigationSort = 2;

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Pengaturan Perusahaan';

    /**
     * Populate the settings form with the active tenant's current configuration.
     */
    public function mount(): void
    {
        /** @var Company $tenant */
        $tenant = Filament::getTenant();
        $settings = $this->resolveCurrentTenantSettings();

        $this->form->fill([
            'logo_path' => $tenant->logo_path,
            'currency' => $settings->currency,
            'tax_rate' => $settings->tax_rate,
            'timezone' => $settings->timezone,
            'phone' => $settings->phone,
            'address' => $settings->address,
            'invoice_prefix' => $settings->invoice_prefix,
            'default_pos_tag_id' => $settings->default_pos_tag_id,
            'fonnte_token' => $settings->fonnte_token,
            'payment_gateway_mode' => $settings->payment_gateway_mode->value,
            'midtrans_is_production' => $settings->midtrans_is_production,
            'midtrans_merchant_id' => $settings->midtrans_merchant_id,
            'midtrans_server_key' => $settings->midtrans_server_key,
            'midtrans_client_key' => $settings->midtrans_client_key,
            'midtrans_enabled_core_channels' => $settings->resolvedEnabledCoreChannels(),
            'midtrans_expiry_minutes' => $settings->resolvedMidtransExpiryMinutes(),
        ]);
    }

    /**
     * Bind the default schema state path and model context for the settings form.
     */
    public function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->operation('edit')
            ->model($this->resolveCurrentTenantSettings())
            ->statePath('data');
    }

    /**
     * Define the company settings form schema.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Identitas & Logo Perusahaan')
                    ->columns(1)
                    ->schema([
                        FileUpload::make('logo_path')
                            ->label('Logo Perusahaan')
                            ->disk('public')
                            ->directory(fn (): string => 'company-logos/'.$this->getCompanyId())
                            ->visibility('public')
                            ->image()
                            ->acceptedFileTypes(['image/png', 'image/jpeg'])
                            ->maxSize(2048)
                            ->imagePreviewHeight('100')
                            ->openable()
                            ->nullable()
                            ->columnSpanFull()
                            ->helperText('Format PNG/JPG, maks. 2 MB. Logo ini otomatis tampil di Tagihan/Invoice PDF, Penawaran, PO, Laporan Keuangan PDF, Struk POS, dan halaman bayar /pay.'),
                    ]),

                Section::make('Preferensi Umum')
                    ->columns(2)
                    ->schema([
                        Select::make('currency')
                            ->label('Mata Uang Default')
                            ->required()
                            ->options([
                                'IDR' => 'IDR - Rupiah Indonesia',
                                'USD' => 'USD - Dolar AS',
                                'SGD' => 'SGD - Dolar Singapura',
                            ]),
                        TextInput::make('tax_rate')
                            ->label('Tarif Pajak Default (%)')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue(100)
                            ->step('0.01'),
                        Select::make('timezone')
                            ->label('Zona Waktu')
                            ->required()
                            ->options([
                                'Asia/Jakarta' => 'Asia/Jakarta (WIB)',
                                'Asia/Makassar' => 'Asia/Makassar (WITA)',
                                'Asia/Jayapura' => 'Asia/Jayapura (WIT)',
                                'UTC' => 'UTC',
                            ]),
                        TextInput::make('invoice_prefix')
                            ->label('Prefix Nomor Tagihan')
                            ->required()
                            ->maxLength(20),
                        TextInput::make('phone')
                            ->label('Nomor WhatsApp / Telepon Usaha')
                            ->nullable()
                            ->maxLength(32)
                            ->placeholder('Contoh: 081234567890')
                            ->columnSpan(static fn (): int => static::hasActivePosModule() ? 1 : 2),
                        Select::make('default_pos_tag_id')
                            ->label('Tag / Divisi Default Kasir POS')
                            ->placeholder('Tanpa Tag Default')
                            ->nullable()
                            ->searchable()
                            ->preload()
                            ->helperText('Otomatis dipilih di layar Kasir POS agar transaksi kasir langsung masuk ke divisi laporan Laba Rugi yang tepat.')
                            ->visible(static fn (): bool => static::hasActivePosModule())
                            ->options(static fn (): array => Tag::query()
                                ->where('is_active', true)
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all()),
                        Textarea::make('address')
                            ->label('Alamat Usaha')
                            ->nullable()
                            ->rows(3)
                            ->maxLength(500)
                            ->columnSpanFull()
                            ->placeholder('Alamat lengkap usaha Anda untuk tercetak pada faktur & profil perusahaan'),
                    ]),

                Section::make('Integrasi WhatsApp (Fonnte)')
                    ->columns(1)
                    ->schema([
                        TextInput::make('fonnte_token')
                            ->label('Fonnte API Token')
                            ->password()
                            ->revealable()
                            ->nullable()
                            ->columnSpanFull()
                            ->helperText('Disimpan terenkripsi untuk pengiriman notifikasi WhatsApp otomatis.'),
                    ]),

                Section::make('Pengaturan Pembayaran Pelanggan (Zero Fund Holding)')
                    ->description('Seluruh pembayaran pelanggan masuk langsung ke rekening bank/QRIS milik Anda atau akun Midtrans BYOG milik usaha Anda sendiri.')
                    ->columns(2)
                    ->schema([
                        Select::make('payment_gateway_mode')
                            ->label('Mode Pembayaran Pelanggan')
                            ->required()
                            ->live()
                            ->columnSpanFull()
                            ->helperText('Pilih Manual Saja (direkomendasikan jika belum punya akun Midtrans) atau BYOG untuk memakai akun Midtrans milik usaha Anda.')
                            ->options([
                                PaymentGatewayMode::ManualOnly->value => PaymentGatewayMode::ManualOnly->label(),
                                PaymentGatewayMode::OwnMidtrans->value => PaymentGatewayMode::OwnMidtrans->label(),
                            ]),
                        Toggle::make('midtrans_is_production')
                            ->label('Production Environment')
                            ->inline(false)
                            ->visible(static fn (Get $get): bool => static::isOwnMidtransSelected($get)),
                        TextInput::make('midtrans_expiry_minutes')
                            ->label('Masa Berlaku Pembayaran (Menit)')
                            ->numeric()
                            ->suffix('menit')
                            ->default(15)
                            ->integer()
                            ->minValue(5)
                            ->maxValue(1440)
                            ->required(static fn (Get $get): bool => static::isOwnMidtransSelected($get))
                            ->visible(static fn (Get $get): bool => static::isOwnMidtransSelected($get))
                            ->helperText('Batas waktu pelanggan menyelesaikan pembayaran Midtrans Snap sebelum otomatis kedaluwarsa.'),
                        TextInput::make('midtrans_merchant_id')
                            ->label('Midtrans Merchant ID')
                            ->visible(static fn (Get $get): bool => static::isOwnMidtransSelected($get))
                            ->maxLength(255),
                        TextInput::make('midtrans_client_key')
                            ->label('Midtrans Client Key')
                            ->visible(static fn (Get $get): bool => static::isOwnMidtransSelected($get))
                            ->required(static fn (Get $get): bool => static::isOwnMidtransSelected($get))
                            ->maxLength(255),
                        TextInput::make('midtrans_server_key')
                            ->label('Midtrans Server Key')
                            ->password()
                            ->revealable()
                            ->visible(static fn (Get $get): bool => static::isOwnMidtransSelected($get))
                            ->required(static fn (Get $get): bool => static::isOwnMidtransSelected($get))
                            ->columnSpanFull()
                            ->helperText('Disimpan terenkripsi dan digunakan untuk memverifikasi tanda tangan webhook Midtrans tenant.'),
                        CheckboxList::make('midtrans_enabled_core_channels')
                            ->label('Metode Pembayaran Midtrans Aktif')
                            ->helperText('Pilih metode pembayaran yang ditampilkan kepada kasir dan pelanggan. Saat dipilih, modal pembayaran Midtrans akan langsung membuka QRIS atau Virtual Account sesuai pilihan.')
                            ->visible(static fn (Get $get): bool => static::isOwnMidtransSelected($get))
                            ->columns(3)
                            ->columnSpanFull()
                            ->options(collect(MidtransCoreChannel::cases())
                                ->mapWithKeys(static fn (MidtransCoreChannel $channel): array => [
                                    $channel->value => $channel->label(),
                                ])
                                ->all()),
                        Placeholder::make('tenant_midtrans_webhook_url')
                            ->label('URL Webhook Transaksi Tenant (BYOG)')
                            ->visible(static fn (Get $get): bool => static::isOwnMidtransSelected($get))
                            ->columnSpanFull()
                            ->content(static function (): string {
                                $tenant = Filament::getTenant();

                                return $tenant instanceof Company
                                    ? 'POST '.route('webhooks.midtrans.transaction.tenant', ['company' => $tenant->slug])
                                    : '-';
                            })
                            ->helperText('Pasang URL webhook ini di dashboard Midtrans milik usaha Anda agar status lunas terbarui otomatis.'),
                    ]),
            ]);
    }

    /**
     * Define header actions including manual Fonnte WhatsApp connection testing.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('testFonnteConnection')
                ->label('Uji Koneksi Fonnte')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('gray')
                ->modalHeading('Uji Koneksi WhatsApp (Fonnte)')
                ->modalDescription('Kirim pesan uji coba menggunakan token Fonnte perusahaan Anda yang tersimpan.')
                ->modalSubmitActionLabel('Kirim Pesan Uji')
                ->schema([
                    TextInput::make('recipient_phone')
                        ->label('Nomor WhatsApp Tujuan')
                        ->required()
                        ->maxLength(30)
                        ->placeholder('08123456789'),
                    Textarea::make('test_message')
                        ->label('Pesan Uji')
                        ->rows(3)
                        ->default(static function (): string {
                            $tenant = Filament::getTenant();
                            $companyName = $tenant instanceof Company ? $tenant->name : 'Tenant';

                            return "Uji koneksi Fonnte WhatsApp berhasil untuk {$companyName}.";
                        })
                        ->required(),
                ])
                ->action(function (array $data, Action $action): void {
                    $tenant = Filament::getTenant();

                    if (! $tenant instanceof Company) {
                        $action->halt();

                        return;
                    }

                    $log = app(FonnteWhatsAppService::class)->sendNow(
                        company: $tenant,
                        recipientPhone: (string) ($data['recipient_phone'] ?? ''),
                        message: (string) ($data['test_message'] ?? ''),
                        eventType: WhatsAppEventType::ManualTest,
                    );

                    if ($log->status === WhatsAppLogStatus::Sent) {
                        Notification::make()
                            ->title("Pesan uji berhasil terkirim ke {$log->recipient_phone}.")
                            ->success()
                            ->send();

                        return;
                    }

                    if ($log->status === WhatsAppLogStatus::Skipped) {
                        Notification::make()
                            ->title($log->error_message ?? 'Token Fonnte belum diisi.')
                            ->warning()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title($log->error_message ?? 'Gagal mengirim pesan uji via Fonnte.')
                        ->danger()
                        ->send();
                }),
        ];
    }

    /**
     * Validate form input and persist tenant settings via UpdateCompanySettingsAction.
     */
    public function save(): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return;
        }

        $state = $this->form->getState();
        $logoPath = is_string($state['logo_path'] ?? null) && trim($state['logo_path']) !== ''
            ? trim($state['logo_path'])
            : null;
        unset($state['logo_path']);

        try {
            app(UpdateCompanySettingsAction::class)->execute($tenant, $state);
            app(CompanyLogoService::class)->updateCompanyLogo($tenant, $logoPath);
            $tenant->refresh();

            Notification::make()
                ->title('Pengaturan perusahaan berhasil disimpan.')
                ->success()
                ->send();
        } catch (InvalidArgumentException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Return the active tenant company primary key for isolating uploaded company logos.
     */
    public function getCompanyId(): int
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company ? (int) $tenant->getKey() : 0;
    }

    /**
     * Determine whether the active tenant has an active POS module entitlement.
     */
    private static function hasActivePosModule(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company && $tenant->hasActiveModule('pos');
    }

    /**
     * Determine whether the tenant selected own_midtrans mode in the live form state.
     */
    private static function isOwnMidtransSelected(Get $get): bool
    {
        $mode = $get('payment_gateway_mode');

        return $mode === PaymentGatewayMode::OwnMidtrans
            || $mode === PaymentGatewayMode::OwnMidtrans->value;
    }

    /**
     * Load or provision the active tenant's CompanySetting record.
     */
    private function resolveCurrentTenantSettings(): CompanySetting
    {
        /** @var Company $tenant */
        $tenant = Filament::getTenant();

        return CompanySetting::query()
            ->withoutGlobalScope('company')
            ->firstOrCreate(
                ['company_id' => $tenant->getKey()],
                [
                    'currency' => 'IDR',
                    'tax_rate' => '0.00',
                    'timezone' => 'Asia/Jakarta',
                    'payment_gateway_mode' => PaymentGatewayMode::ManualOnly,
                    'midtrans_is_production' => false,
                    'invoice_prefix' => 'INV-',
                ],
            );
    }
}
