<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Tenant\Pages;

use App\Models\Company;
use App\Models\User;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Membership\Services\MembershipBillingService;
use Modules\Platform\Actions\UpdateCompanySettingsAction;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Enums\WhatsAppLogStatus;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Services\FonnteWhatsAppService;
use UnitEnum;

/**
 * Allows the active tenant to configure general preferences, Fonnte token, and BYOG Midtrans / manual payment mode.
 *
 * @property-read Schema $form
 */
class CompanySettingsPage extends Page
{
    /**
     * Livewire form state container for company settings.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * Latest read-only dry-run simulation summary rendered below the settings form.
     *
     * @var array<string, mixed>|null
     */
    public ?array $simulationResult = null;

    /**
     * Reference date (YYYY-MM-DD) used for the active dry-run simulation preview.
     */
    public ?string $simulationReferenceDate = null;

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
    protected static ?string $navigationLabel = 'Company Settings';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    /**
     * Sort order inside the Settings navigation group.
     */
    protected static ?int $navigationSort = 1;

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Company Settings';

    /**
     * Populate the settings form with the active tenant's current configuration.
     */
    public function mount(): void
    {
        $settings = $this->resolveCurrentTenantSettings();

        $this->form->fill([
            'currency' => $settings->currency,
            'tax_rate' => $settings->tax_rate,
            'timezone' => $settings->timezone,
            'invoice_prefix' => $settings->invoice_prefix,
            'fonnte_token' => $settings->fonnte_token,
            'payment_gateway_mode' => $settings->payment_gateway_mode->value,
            'midtrans_is_production' => $settings->midtrans_is_production,
            'midtrans_merchant_id' => $settings->midtrans_merchant_id,
            'midtrans_server_key' => $settings->midtrans_server_key,
            'midtrans_client_key' => $settings->midtrans_client_key,
            'midtrans_enabled_core_channels' => $settings->resolvedEnabledCoreChannels(),
            'midtrans_expiry_minutes' => $settings->resolvedMidtransExpiryMinutes(),
            'enable_pph21' => $settings->enable_pph21,
            'enable_bpjs_kesehatan' => $settings->enable_bpjs_kesehatan,
            'enable_bpjs_ketenagakerjaan' => $settings->enable_bpjs_ketenagakerjaan,
            'bpjs_jkk_rate' => $settings->bpjs_jkk_rate ?? '0.0024',
            'membership_auto_billing_enabled' => (bool) $settings->membership_auto_billing_enabled,
            'membership_renewal_days_before' => $settings->resolvedMembershipRenewalDaysBefore(),
            'membership_auto_billing_time' => $settings->resolvedMembershipAutoBillingTime(),
            'membership_auto_billing_send_whatsapp' => (bool) $settings->membership_auto_billing_send_whatsapp,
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
                Section::make('General Preferences')
                    ->columns(2)
                    ->schema([
                        Select::make('currency')
                            ->label('Default Currency')
                            ->required()
                            ->options([
                                'IDR' => 'IDR - Indonesian Rupiah',
                                'USD' => 'USD - US Dollar',
                                'SGD' => 'SGD - Singapore Dollar',
                            ]),
                        TextInput::make('tax_rate')
                            ->label('Default Tax Rate (%)')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue(100)
                            ->step('0.01'),
                        Select::make('timezone')
                            ->label('Timezone')
                            ->required()
                            ->options([
                                'Asia/Jakarta' => 'Asia/Jakarta (WIB)',
                                'Asia/Makassar' => 'Asia/Makassar (WITA)',
                                'Asia/Jayapura' => 'Asia/Jayapura (WIT)',
                                'UTC' => 'UTC',
                            ]),
                        TextInput::make('invoice_prefix')
                            ->label('Invoice Prefix')
                            ->required()
                            ->maxLength(20),
                    ]),

                Section::make('WhatsApp Integration (Fonnte)')
                    ->schema([
                        TextInput::make('fonnte_token')
                            ->label('Fonnte API Token')
                            ->password()
                            ->revealable()
                            ->nullable()
                            ->helperText('Stored encrypted at rest for automated WhatsApp notifications.'),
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
                            ->visible(static fn (Get $get): bool => static::isOwnMidtransSelected($get))
                            ->columnSpanFull(),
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
                            ->helperText('Stored encrypted at rest and used to verify tenant webhook signatures.'),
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

                Section::make('Pengaturan Default Payroll (PPh 21 & BPJS)')
                    ->description('Atur sakelar default pajak dan BPJS untuk proses Generate Payroll.')
                    ->columns(2)
                    ->visible(static fn (): bool => static::hasActiveHrisModule())
                    ->schema([
                        Toggle::make('enable_pph21')
                            ->label('Aktifkan PPh 21 Default (TER)'),
                        Toggle::make('enable_bpjs_kesehatan')
                            ->label('Aktifkan BPJS Kesehatan Default'),
                        Toggle::make('enable_bpjs_ketenagakerjaan')
                            ->label('Aktifkan BPJS Ketenagakerjaan Default'),
                        TextInput::make('bpjs_jkk_rate')
                            ->label('Tarif Risiko JKK BPJS TK')
                            ->numeric()
                            ->required(static fn (): bool => static::hasActiveHrisModule())
                            ->minValue(0)
                            ->maxValue(1)
                            ->step('0.0001')
                            ->helperText('Contoh: 0.0024 untuk tingkat risiko sangat rendah (0.24%).'),
                    ]),

                Section::make('Tagihan Perpanjangan Otomatis (Membership)')
                    ->key('membership_auto_billing_section')
                    ->description('Atur jadwal harian penerbitan otomatis tagihan perpanjangan dan tautan bayar WhatsApp sebelum masa aktif member berakhir.')
                    ->columns(2)
                    ->visible(static fn (): bool => static::hasActiveMembershipModule())
                    ->schema([
                        Toggle::make('membership_auto_billing_enabled')
                            ->label('Aktifkan Penagihan Otomatis Harian')
                            ->default(true),
                        Toggle::make('membership_auto_billing_send_whatsapp')
                            ->label('Kirim Link Tagihan Otomatis via WhatsApp Fonnte')
                            ->default(true)
                            ->helperText('Jika aktif, eksekusi otomatis harian ikut mengirim tautan pembayaran /pay/... ke WhatsApp member.'),
                        TextInput::make('membership_renewal_days_before')
                            ->label('Terbitkan Tagihan H-N Hari Sebelum Jatuh Tempo')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(30)
                            ->default(7)
                            ->suffix('Hari sebelum berakhir')
                            ->required(static fn (): bool => static::hasActiveMembershipModule())
                            ->helperText('Rentang 1–30 hari. Contoh: Jika diisi 7, tagihan terbit otomatis pada H-7 sebelum masa berlaku habis.'),
                        TimePicker::make('membership_auto_billing_time')
                            ->label('Jam Eksekusi Otomatis')
                            ->seconds(false)
                            ->format('H:i')
                            ->displayFormat('H:i')
                            ->default('07:00')
                            ->required(static fn (): bool => static::hasActiveMembershipModule())
                            ->helperText(static fn (): string => 'Mengikuti zona waktu usaha: '.static::resolveActiveTenantTimezone()),
                        Placeholder::make('membership_auto_billing_last_run_display')
                            ->label('Eksekusi Otomatis Terakhir')
                            ->content(static fn (): string => static::formatLastAutoBillingRunAt()),
                        Placeholder::make('membership_auto_billing_next_run_display')
                            ->label('Jadwal Otomatis Berikutnya')
                            ->content(static fn (): string => static::formatNextAutoBillingRunAt()),
                    ])
                    ->footerActions([
                        Action::make('simulateAutoBilling')
                            ->label('Simulasi Tagihan (Dry Run)')
                            ->icon(Heroicon::OutlinedBeaker)
                            ->color('gray')
                            ->visible(static fn (): bool => static::hasActiveMembershipModule())
                            ->modalHeading('Simulasi Tagihan Perpanjangan (Dry Run)')
                            ->modalDescription('Evaluasi member yang masuk kriteria H-N hari atau sisa kuota <= 1 tanpa membuat tagihan atau mengirim WhatsApp.')
                            ->modalSubmitActionLabel('Jalankan Simulasi')
                            ->schema([
                                DatePicker::make('reference_date')
                                    ->label('Tanggal Simulasi')
                                    ->default(static fn (): string => static::resolveDefaultSimulationDate())
                                    ->required()
                                    ->helperText('Majukan tanggal untuk menguji siapa saja yang masuk rentang H-N hari tanpa membuat tagihan sungguhan.'),
                            ])
                            ->action(function (array $data, Action $action): void {
                                $tenant = Filament::getTenant();

                                if (! $tenant instanceof Company || ! $tenant->hasActiveModule('membership')) {
                                    $action->halt();

                                    return;
                                }

                                $dateString = trim((string) ($data['reference_date'] ?? ''));
                                $referenceAt = static::parseReferenceDateInTenantTimezone($tenant, $dateString);
                                $this->simulationReferenceDate = $referenceAt->toDateString();
                                $this->simulationResult = app(MembershipBillingService::class)
                                    ->simulateDueRenewalsForCompany($tenant, $referenceAt);

                                Notification::make()
                                    ->title('Simulasi auto-billing selesai.')
                                    ->body(sprintf(
                                        'Akan ditagih: %d | Sudah tertagih: %d | Belum jatuh tempo: %d',
                                        $this->simulationResult['eligible_count'],
                                        $this->simulationResult['skipped_already_billed_count'],
                                        $this->simulationResult['skipped_not_due_count'],
                                    ))
                                    ->info()
                                    ->send();
                            }),
                        Action::make('runAutoBillingNow')
                            ->label('Jalankan Uji Auto-Billing Sekarang')
                            ->icon(Heroicon::OutlinedBolt)
                            ->color('primary')
                            ->outlined()
                            ->visible(static fn (): bool => static::hasActiveMembershipModule())
                            ->requiresConfirmation()
                            ->modalHeading('Jalankan Uji Auto-Billing Sekarang')
                            ->modalDescription('Menerbitkan tagihan perpanjangan nyata secara idempotent (tanpa duplikasi) untuk tanggal simulasi pilihan tanpa mengunci jadwal cron harian.')
                            ->modalSubmitActionLabel('Jalankan Uji Sekarang')
                            ->schema([
                                DatePicker::make('reference_date')
                                    ->label('Tanggal Simulasi')
                                    ->default(static fn (): string => static::resolveDefaultSimulationDate())
                                    ->required()
                                    ->helperText('Pilih tanggal referensi untuk menguji penerbitan tagihan nyata.'),
                                Toggle::make('send_whatsapp')
                                    ->label('Kirim Link Tagihan via WhatsApp Fonnte')
                                    ->default(false)
                                    ->helperText('Dinonaktifkan secara default pada mode uji coba agar tidak mengirim pesan WhatsApp ke member saat testing.'),
                            ])
                            ->action(function (array $data, Action $action): void {
                                $tenant = Filament::getTenant();

                                if (! $tenant instanceof Company || ! $tenant->hasActiveModule('membership')) {
                                    $action->halt();

                                    return;
                                }

                                $dateString = trim((string) ($data['reference_date'] ?? ''));
                                $referenceAt = static::parseReferenceDateInTenantTimezone($tenant, $dateString);
                                $sendWhatsapp = (bool) ($data['send_whatsapp'] ?? false);

                                /** @var User|null $actor */
                                $actor = Auth::user();

                                $summary = app(MembershipBillingService::class)->generateDueRenewalsForCompany(
                                    company: $tenant,
                                    actor: $actor,
                                    sendWhatsapp: $sendWhatsapp,
                                    referenceDate: $referenceAt,
                                    markAsScheduledRun: false,
                                );

                                /** Refresh the open simulation panel so newly billed members immediately reflect as skipped. */
                                if ($this->simulationResult !== null) {
                                    $refreshDate = $this->simulationReferenceDate ?? $referenceAt->toDateString();
                                    $refreshAt = static::parseReferenceDateInTenantTimezone($tenant, $refreshDate);
                                    $this->simulationResult = app(MembershipBillingService::class)
                                        ->simulateDueRenewalsForCompany($tenant, $refreshAt);
                                }

                                Notification::make()
                                    ->title('Uji auto-billing berhasil dijalankan.')
                                    ->body(sprintf(
                                        'Tagihan dibuat: %d | Dilewati: %d | WhatsApp diproses: %d',
                                        $summary['created_count'],
                                        $summary['skipped_count'],
                                        $summary['whatsapp_sent_count'],
                                    ))
                                    ->success()
                                    ->send();
                            }),
                    ])
                    ->footerActionsAlignment(Alignment::Start),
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

        try {
            app(UpdateCompanySettingsAction::class)->execute($tenant, $state);

            Notification::make()
                ->title('Company settings saved successfully.')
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
     * Dismiss the dry-run auto-billing simulation results panel.
     */
    public function clearSimulationResult(): void
    {
        $this->simulationResult = null;
        $this->simulationReferenceDate = null;
    }

    /**
     * Determine whether the active tenant has an active subscription for the HRIS module.
     */
    private static function hasActiveHrisModule(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company && $tenant->hasActiveModule('hris');
    }

    /**
     * Determine whether the active tenant has an active subscription for the Membership module.
     */
    private static function hasActiveMembershipModule(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company && $tenant->hasActiveModule('membership');
    }

    /**
     * Resolve the active tenant's timezone string for UI helper labels.
     */
    private static function resolveActiveTenantTimezone(): string
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return 'Asia/Jakarta';
        }

        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->first();

        return $settings instanceof CompanySetting ? $settings->resolvedTimezone() : 'Asia/Jakarta';
    }

    /**
     * Resolve today's calendar date string in the active tenant's timezone for DatePicker defaults.
     */
    private static function resolveDefaultSimulationDate(): string
    {
        return CarbonImmutable::now(static::resolveActiveTenantTimezone())->toDateString();
    }

    /**
     * Parse a YYYY-MM-DD simulation date string at end-of-day in the tenant's local timezone.
     */
    private static function parseReferenceDateInTenantTimezone(Company $tenant, string $dateString): CarbonImmutable
    {
        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->first();

        $timezone = $settings instanceof CompanySetting ? $settings->resolvedTimezone() : 'Asia/Jakarta';
        $parsed = $dateString !== ''
            ? CarbonImmutable::createFromFormat('!Y-m-d', $dateString, $timezone)
            : false;

        if ($parsed instanceof CarbonImmutable) {
            return $parsed->endOfDay();
        }

        return CarbonImmutable::now($timezone);
    }

    /**
     * Format the last scheduled auto-billing execution timestamp in the tenant timezone.
     */
    private static function formatLastAutoBillingRunAt(): string
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return 'Belum pernah';
        }

        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->first();

        if (! $settings?->membership_auto_billing_last_run_at) {
            return 'Belum pernah';
        }

        $timezone = $settings->resolvedTimezone();

        return CarbonImmutable::instance($settings->membership_auto_billing_last_run_at)
            ->setTimezone($timezone)
            ->format('d M Y, H:i')." ({$timezone})";
    }

    /**
     * Format the next scheduled auto-billing execution timestamp in the tenant timezone.
     */
    private static function formatNextAutoBillingRunAt(): string
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return '-';
        }

        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->first();

        $timezone = $settings instanceof CompanySetting ? $settings->resolvedTimezone() : 'Asia/Jakarta';
        $nextRunAt = app(MembershipBillingService::class)->getNextScheduledRunAt($tenant);

        if (! $nextRunAt instanceof CarbonImmutable) {
            return 'Nonaktif';
        }

        return $nextRunAt->format('d M Y, H:i')." ({$timezone})";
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
