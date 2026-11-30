<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Pages;

use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransEnvironment;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Services\PlatformPaymentSettingService;
use UnitEnum;

/**
 * Super Admin Backoffice page for configuring Platform Midtrans credentials exclusively for SaaS subscription billing (SUB-...).
 *
 * @property-read Schema $form
 */
class PlatformPaymentSettingsPage extends Page
{
    /**
     * Livewire form state container; never populated with decrypted server_key or client_key values.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * Indicates whether an encrypted Client Key is already stored in the database.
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
    protected static ?string $navigationLabel = 'Midtrans Platform (SaaS)';

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan Platform';

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Pengaturan Midtrans Platform (Billing SaaS)';

    /**
     * Restrict access strictly to Super Admin users inside the /backoffice panel.
     */
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && (bool) $user->is_super_admin;
    }

    /**
     * Initialize form state without exposing stored plaintext API keys and pre-compute the SaaS webhook URL.
     */
    public function mount(PlatformPaymentSettingService $settingService): void
    {
        $settings = $settingService->getSettings();

        $this->hasSavedClientKey = is_string($settings->client_key) && trim($settings->client_key) !== '';
        $this->hasSavedServerKey = is_string($settings->server_key) && trim($settings->server_key) !== '';
        $this->saasWebhookUrl = route('platform.webhooks.midtrans');

        $this->form->fill([
            'is_enabled' => (bool) $settings->is_enabled,
            'environment' => ($settings->environment instanceof MidtransEnvironment
                ? $settings->environment
                : MidtransEnvironment::Sandbox)->value,
            'merchant_id' => $settings->merchant_id,
            'client_key' => null,
            'server_key' => null,
            'payment_display_mode' => ($settings->payment_display_mode instanceof MidtransDisplayMode
                ? $settings->payment_display_mode
                : MidtransDisplayMode::Both)->value,
            'default_payment_mode' => ($settings->default_payment_mode instanceof MidtransPaymentMode
                ? $settings->default_payment_mode
                : MidtransPaymentMode::Snap)->value,
            'enabled_core_channels' => $settings->resolvedEnabledCoreChannels(),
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
     * Define the structured Filament 5 form schema across credentials, SaaS payment modes, and webhook URL.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Kredensial Midtrans Pemilik SaaS')
                    ->description('Eksklusif untuk pembayaran langganan SaaS (bundle & add-on modul dengan prefix SUB-). Tidak digunakan untuk transaksi pelanggan tenant.')
                    ->columns(2)
                    ->schema([
                        Toggle::make('is_enabled')
                            ->label('Aktifkan Midtrans Platform')
                            ->columnSpanFull(),
                        Select::make('environment')
                            ->label('Environment Midtrans')
                            ->required()
                            ->options([
                                MidtransEnvironment::Sandbox->value => 'Sandbox (Uji Coba)',
                                MidtransEnvironment::Production->value => 'Production (Live)',
                            ]),
                        TextInput::make('merchant_id')
                            ->label('Merchant ID')
                            ->maxLength(100)
                            ->placeholder('Contoh: G123456789')
                            ->nullable(),
                        TextInput::make('client_key')
                            ->label('Client Key')
                            ->password()
                            ->revealable()
                            ->maxLength(255)
                            ->nullable()
                            ->placeholder('Biarkan kosong jika tidak ingin mengganti Client Key tersimpan')
                            ->helperText(fn (): string => $this->hasSavedClientKey
                                ? 'Status: Tersimpan terenkripsi di database. Biarkan kosong jika tidak ingin mengganti.'
                                : 'Status: Belum ada Client Key tersimpan.'),
                        TextInput::make('server_key')
                            ->label('Server Key')
                            ->password()
                            ->revealable()
                            ->maxLength(255)
                            ->nullable()
                            ->placeholder('Biarkan kosong jika tidak ingin mengganti Server Key tersimpan')
                            ->helperText(fn (): string => $this->hasSavedServerKey
                                ? 'Status: Tersimpan terenkripsi di database. Biarkan kosong jika tidak ingin mengganti.'
                                : 'Status: Belum ada Server Key tersimpan.'),
                    ]),

                Section::make('Mode Pembayaran Langganan SaaS (Snap & Core API)')
                    ->description('Atur mode integrasi pembayaran langganan SaaS yang ditampilkan kepada tenant dan kanal Core API yang aktif.')
                    ->columns(2)
                    ->schema([
                        Select::make('payment_display_mode')
                            ->label('Mode Pembayaran yang Ditampilkan')
                            ->required()
                            ->options([
                                MidtransDisplayMode::Both->value => 'Keduanya (Snap & Core API)',
                                MidtransDisplayMode::Snap->value => 'Hanya Midtrans Snap',
                                MidtransDisplayMode::CoreApi->value => 'Hanya Midtrans Core API',
                            ]),
                        Select::make('default_payment_mode')
                            ->label('Mode Pembayaran Default')
                            ->required()
                            ->options([
                                MidtransPaymentMode::Snap->value => 'Midtrans Snap',
                                MidtransPaymentMode::CoreApi->value => 'Midtrans Core API',
                            ]),
                        CheckboxList::make('enabled_core_channels')
                            ->label('Kanal Core API Aktif')
                            ->columns(3)
                            ->columnSpanFull()
                            ->options(collect(MidtransCoreChannel::cases())
                                ->mapWithKeys(static fn (MidtransCoreChannel $channel): array => [
                                    $channel->value => $channel->label(),
                                ])
                                ->all()),
                    ]),

                Section::make('Informasi Endpoint Webhook Midtrans SaaS (Read-Only)')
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
        $overrideEnv = isset($rawState['environment']) && is_string($rawState['environment'])
            ? MidtransEnvironment::tryFrom($rawState['environment'])
            : null;

        $result = app(PlatformPaymentSettingService::class)->testConnection(
            overrideServerKey: $overrideServerKey,
            overrideEnv: $overrideEnv,
        );

        $envLabel = strtoupper($result['environment']);

        if ($result['connected']) {
            Notification::make()
                ->title("Terhubung ke Midtrans {$envLabel}")
                ->body($result['message'])
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title("Koneksi Midtrans {$envLabel} Gagal")
            ->body($result['message'])
            ->danger()
            ->send();
    }

    /**
     * Persist validated settings via PlatformPaymentSettingService and keep saved secret fields blank in Livewire state.
     */
    public function save(): void
    {
        $state = $this->form->getState();
        /** @var User|null $user */
        $user = Auth::user();

        try {
            $saved = app(PlatformPaymentSettingService::class)->updateSettings(
                data: $state,
                userId: $user?->getKey(),
            );

            $this->hasSavedClientKey = is_string($saved->client_key) && trim($saved->client_key) !== '';
            $this->hasSavedServerKey = is_string($saved->server_key) && trim($saved->server_key) !== '';

            /** Never retain plaintext server_key or client_key inside Livewire component state after saving. */
            $this->data['client_key'] = null;
            $this->data['server_key'] = null;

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
