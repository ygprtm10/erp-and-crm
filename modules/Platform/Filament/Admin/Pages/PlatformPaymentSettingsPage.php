<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Pages;

use App\Models\User;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Modules\Platform\Models\PlatformPaymentSetting;
use Modules\Platform\Services\PlatformAuditLogService;
use Modules\Platform\Services\PlatformPaymentConfigService;
use UnitEnum;

/**
 * Super Admin Backoffice page for configuring Platform Midtrans credentials, Direct-to-Channel options, and expiry exclusively for SaaS billing (SUB-...).
 *
 * @property-read Schema $form
 */
class PlatformPaymentSettingsPage extends Page
{
    /**
     * Livewire form state container; never populated with decrypted server_key values.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * Indicates whether a Client Key is already stored in the database.
     */
    public bool $hasSavedClientKey = false;

    /**
     * Indicates whether an encrypted Server Key is already stored in the database.
     */
    public bool $hasSavedServerKey = false;

    /**
     * Pre-resolved SaaS subscription webhook endpoint URL for copyable read-only display.
     */
    public string $saasWebhookUrl = '';

    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'platform::filament.admin.pages.platform-payment-settings';

    /**
     * The sidebar navigation icon for this page.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    /**
     * The navigation label shown in the Super Admin sidebar.
     */
    protected static ?string $navigationLabel = 'Pengaturan Pembayaran Platform';

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Sistem & Monitoring';

    /**
     * Sort order inside Sistem & Monitoring.
     */
    protected static ?int $navigationSort = 1;

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Pengaturan Pembayaran Platform (Midtrans SaaS)';

    /**
     * Restrict access strictly to Super Admin users inside the /backoffice panel.
     */
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && (bool) $user->is_super_admin;
    }

    /**
     * Return live gateway readiness diagnostics from PlatformPaymentConfigService for the top status banner.
     *
     * @return array{
     *     is_ready: bool,
     *     issues: list<string>,
     *     mode_label: string,
     *     enabled_channels_count: int
     * }
     */
    #[Computed]
    public function readinessDiagnostics(): array
    {
        return app(PlatformPaymentConfigService::class)->getReadinessDiagnostics();
    }

    /**
     * Initialize form state without ever exposing stored plaintext server_key and pre-compute the SaaS webhook URL.
     */
    public function mount(PlatformPaymentConfigService $configService): void
    {
        $config = $configService->getConfig();

        $this->hasSavedClientKey = $config->clientKey !== null && trim($config->clientKey) !== '';
        $this->hasSavedServerKey = $config->hasServerKey;
        $this->saasWebhookUrl = route('platform.webhooks.midtrans');

        $this->form->fill([
            'is_active' => $config->isActive,
            'is_production' => $config->isProduction,
            'merchant_id' => $config->merchantId,
            'client_key' => $config->clientKey,
            'server_key' => null,
            'enabled_channels' => $config->enabledChannels,
            'payment_expiry_minutes' => $config->paymentExpiryMinutes,
        ]);
    }

    /**
     * Bind the default schema state path for the Platform Midtrans settings form.
     */
    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    /**
     * Define the structured Filament 5 form schema across credentials, Direct-to-Channel options, expiry, and webhook URL.
     */
    public function form(Schema $schema): Schema
    {
        $channelOptions = app(PlatformPaymentConfigService::class)->directChannelOptions();

        return $schema
            ->components([
                Section::make('1. Kredensial Midtrans Platform (Khusus Billing SaaS SUB-...)')
                    ->description('Eksklusif untuk pembayaran langganan paket dan modul SaaS. Tidak pernah dicampur dengan BYOG Midtrans milik tenant.')
                    ->columns(2)
                    ->schema([
                        Toggle::make('is_active')
                            ->label('Aktifkan Pembayaran Langganan Midtrans Platform')
                            ->helperText('Jika dimatikan, tombol bayar pada halaman Billing tenant akan dinonaktifkan.')
                            ->live()
                            ->columnSpanFull(),
                        Toggle::make('is_production')
                            ->label('Mode Production (Matikan untuk Sandbox)')
                            ->helperText('Mode Sandbox wajib memakai kunci berawalan SB-Mid-. Mode Production memakai kunci Mid- tanpa prefix SB-.')
                            ->live()
                            ->columnSpanFull(),
                        TextInput::make('merchant_id')
                            ->label('Merchant ID')
                            ->maxLength(100)
                            ->placeholder('Contoh: G123456789 (opsional)')
                            ->nullable(),
                        TextInput::make('client_key')
                            ->label('Client Key')
                            ->maxLength(255)
                            ->placeholder('Contoh: SB-Mid-client-xxxxxxxx')
                            ->required(static fn (Get $get): bool => (bool) $get('is_active'))
                            ->rule(static function (Get $get): Closure {
                                return static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    $trimmed = trim((string) $value);

                                    if ($trimmed === '') {
                                        return;
                                    }

                                    $isProduction = (bool) $get('is_production');

                                    if (! $isProduction && ! str_starts_with($trimmed, 'SB-Mid-')) {
                                        $fail('Mode Sandbox aktif: Client Key harus diawali dengan SB-Mid-.');
                                    }

                                    if ($isProduction && str_starts_with($trimmed, 'SB-Mid-')) {
                                        $fail('Mode Production aktif: Client Key tidak boleh menggunakan prefix Sandbox (SB-Mid-).');
                                    }
                                };
                            })
                            ->helperText('Kunci publik Midtrans untuk memuat pop-up Snap.js di browser.'),
                        TextInput::make('server_key')
                            ->label('Server Key')
                            ->password()
                            ->revealable()
                            ->maxLength(255)
                            ->nullable()
                            ->columnSpanFull()
                            ->placeholder(fn (): string => $this->hasSavedServerKey
                                ? 'Server Key sudah tersimpan terenkripsi. Kosongkan jika tidak ingin menggantinya.'
                                : 'Masukkan Server Key Midtrans Platform (misal: SB-Mid-server-...)')
                            ->helperText(fn (): string => $this->hasSavedServerKey
                                ? 'Server Key sudah tersimpan terenkripsi. Kosongkan field ini jika tidak ingin menggantinya.'
                                : 'Belum ada Server Key tersimpan. Wajib diisi sebelum mengaktifkan pembayaran langganan.')
                            ->rule(function (Get $get): Closure {
                                return function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    $trimmed = trim((string) $value);
                                    $isActive = (bool) $get('is_active');
                                    $isProduction = (bool) $get('is_production');

                                    if ($isActive && $trimmed === '' && ! $this->hasSavedServerKey) {
                                        $fail('Server Key wajib diisi ketika pembayaran Midtrans Platform diaktifkan.');

                                        return;
                                    }

                                    if ($trimmed === '') {
                                        return;
                                    }

                                    if (! $isProduction && ! str_starts_with($trimmed, 'SB-Mid-')) {
                                        $fail('Mode Sandbox aktif: Server Key harus diawali dengan SB-Mid-.');
                                    }

                                    if ($isProduction && str_starts_with($trimmed, 'SB-Mid-')) {
                                        $fail('Mode Production aktif: Server Key tidak boleh menggunakan prefix Sandbox (SB-Mid-).');
                                    }
                                };
                            }),
                    ]),

                Section::make('2. Metode Pembayaran Checkout (Direct-to-Channel) & Kedaluwarsa')
                    ->description('Pilih kanal pembayaran Midtrans Platform yang ditampilkan di halaman Billing tenant dan atur batas waktu transaksi Snap.')
                    ->columns(2)
                    ->schema([
                        CheckboxList::make('enabled_channels')
                            ->label('Metode Pembayaran Aktif (Direct-to-Channel)')
                            ->options($channelOptions)
                            ->columns(2)
                            ->columnSpanFull()
                            ->required(static fn (Get $get): bool => (bool) $get('is_active'))
                            ->minItems(1)
                            ->validationMessages([
                                'required' => 'Minimal 1 metode pembayaran harus diaktifkan.',
                                'min' => 'Minimal 1 metode pembayaran harus diaktifkan.',
                            ]),
                        TextInput::make('payment_expiry_minutes')
                            ->label('Batas Waktu Kedaluwarsa Pembayaran')
                            ->numeric()
                            ->integer()
                            ->minValue(5)
                            ->maxValue(1440)
                            ->default(PlatformPaymentSetting::DEFAULT_EXPIRY_MINUTES)
                            ->suffix('Menit')
                            ->required()
                            ->helperText('Durasi masa berlaku transaksi Snap & countdown di layar tenant (5 hingga 1440 menit).'),
                    ]),

                Section::make('3. Endpoint Webhook Midtrans Platform (Read-Only)')
                    ->description('Salin URL berikut ke Midtrans Dashboard > Settings > Configuration > Payment Notification URL.')
                    ->columns(1)
                    ->schema([
                        Placeholder::make('saas_webhook_info')
                            ->label('Webhook Langganan SaaS (Order ID: SUB-...)')
                            ->content(fn (): string => 'POST '.$this->saasWebhookUrl),
                    ]),
            ]);
    }

    /**
     * Provide header actions for probing Midtrans connectivity and saving settings.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('testConnection')
                ->label('Uji Koneksi Midtrans')
                ->icon(Heroicon::OutlinedSignal)
                ->color('gray')
                ->action(function (): void {
                    $this->runConnectionTest();
                }),
            Action::make('saveSettings')
                ->label('Simpan Pengaturan')
                ->icon(Heroicon::OutlinedCheck)
                ->color('primary')
                ->action(function (): void {
                    $this->save();
                }),
        ];
    }

    /**
     * Validate Server Key connectivity safely without creating any real Midtrans transaction.
     */
    public function runConnectionTest(): void
    {
        $rawState = is_array($this->data) ? $this->data : [];
        $overrideServerKey = isset($rawState['server_key']) && is_string($rawState['server_key']) && trim($rawState['server_key']) !== ''
            ? trim($rawState['server_key'])
            : null;
        $overrideIsProduction = array_key_exists('is_production', $rawState)
            ? (bool) $rawState['is_production']
            : null;

        $result = app(PlatformPaymentConfigService::class)->testConnection(
            overrideServerKey: $overrideServerKey,
            overrideIsProduction: $overrideIsProduction,
        );

        $modeLabel = $result['environment'] === 'production' ? 'Production' : 'Sandbox';

        if ($result['connected']) {
            Notification::make()
                ->title("Koneksi ke Midtrans Platform ({$modeLabel}) berhasil!")
                ->body($result['message'])
                ->success()
                ->send();

            return;
        }

        $body = $result['status_code'] === 401
            ? 'Server Key ditolak oleh Midtrans. Periksa kembali Server Key dan Mode Sandbox/Production.'
            : $result['message'];

        Notification::make()
            ->title("Koneksi Midtrans Platform ({$modeLabel}) Gagal")
            ->body($body)
            ->danger()
            ->send();
    }

    /**
     * Persist validated settings via PlatformPaymentConfigService, preserve encrypted server_key when blank, and refresh readiness diagnostics.
     */
    public function save(): void
    {
        $state = $this->form->getState();
        /** @var User|null $user */
        $user = Auth::user();

        try {
            $saved = app(PlatformPaymentConfigService::class)->updateSettings(
                data: $state,
                userId: $user?->getKey(),
            );

            $this->hasSavedClientKey = is_string($saved->client_key) && trim($saved->client_key) !== '';
            $this->hasSavedServerKey = is_string($saved->server_key) && trim($saved->server_key) !== '';

            /** Record sanitized audit log without ever persisting server_key. */
            app(PlatformAuditLogService::class)->record(
                action: 'payment_settings.updated',
                summary: 'Memperbarui pengaturan pembayaran Midtrans Platform ('.($saved->is_production ? 'Production' : 'Sandbox').')',
                subject: $saved,
                metadata: [
                    'is_active' => (bool) $saved->is_active,
                    'is_production' => (bool) $saved->is_production,
                    'merchant_id' => $saved->merchant_id,
                    'enabled_channels' => $saved->enabled_channels,
                    'payment_expiry_minutes' => (int) $saved->payment_expiry_minutes,
                ],
                actor: $user,
            );

            /** Never retain plaintext server_key inside Livewire component state after saving. */
            $this->data['server_key'] = null;
            $this->data['client_key'] = $saved->client_key;

            unset($this->readinessDiagnostics);

            Notification::make()
                ->title('Pengaturan Midtrans Platform berhasil disimpan.')
                ->success()
                ->send();
        } catch (InvalidArgumentException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();
        }
    }
}
