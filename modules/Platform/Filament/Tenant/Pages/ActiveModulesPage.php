<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Tenant\Pages;

use App\Models\Company;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\PaymentGatewayResolver;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Modules\Platform\Services\SaasMidtransWebhookService;
use Modules\Platform\Services\SaasSubscriptionCheckoutService;
use Modules\Platform\Services\TenantModuleCatalogService;
use RuntimeException;
use UnitEnum;

/**
 * Displays active/trial/expired module entitlements, dual-mode bundle/add-on checkout actions, and subscription history.
 */
class ActiveModulesPage extends Page
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to view and manage tenant subscriptions and active modules.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageCompanySettings;
    }
    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'platform::filament.tenant.pages.active-modules';

    /**
     * The sidebar navigation icon for this page.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    /**
     * The navigation label shown in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Paket & Modul Aktif';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Langganan & Pengaturan';

    /**
     * Sort order inside the Langganan & Pengaturan navigation group.
     */
    protected static ?int $navigationSort = 1;

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Paket & Modul Aktif';

    /**
     * Holds pre-formatted summary and dual-mode payment instructions for the active checkout invoice.
     *
     * @var array{
     *     subscription_id: int,
     *     order_number: string,
     *     item_name: string,
     *     duration_label: string,
     *     formatted_amount: string,
     *     status_value: string,
     *     status_label: string,
     *     status_color: string,
     *     payment_mode: string,
     *     payment_channel: string,
     *     payment_channel_label: string,
     *     snap_token: string,
     *     snap_js_url: string,
     *     snap_client_key: string,
     *     payment_url: string,
     *     qris_string: string,
     *     qris_url: string,
     *     va_bank: string,
     *     va_number: string,
     *     expires_at_label: string
     * }|null
     */
    public ?array $latestCheckout = null;

    /**
     * Return pre-formatted module entitlements owned by the current tenant.
     *
     * @return list<array{
     *     module_id: int,
     *     name: string,
     *     slug: string,
     *     status_label: string,
     *     status_color: string,
     *     expires_at_label: string,
     *     formatted_monthly_price: string
     * }>
     */
    #[Computed]
    public function ownedModules(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        return app(TenantModuleCatalogService::class)->getCatalogForCompany($tenant)['owned'];
    }

    /**
     * Return pre-formatted add-on modules not yet subscribed by the current tenant.
     *
     * @return list<array{
     *     module_id: int,
     *     name: string,
     *     slug: string,
     *     formatted_monthly_price: string,
     *     required_modules_text: string
     * }>
     */
    #[Computed]
    public function availableAddOns(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        return app(TenantModuleCatalogService::class)->getCatalogForCompany($tenant)['available_addons'];
    }

    /**
     * Return active SaaS industry bundles available for subscription or renewal.
     *
     * @return list<array{
     *     id: int,
     *     slug: string,
     *     name: string,
     *     formatted_monthly_price: string,
     *     formatted_annual_price: string,
     *     module_names_text: string,
     *     module_count: int
     * }>
     */
    #[Computed]
    public function availableBundles(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        return app(TenantModuleCatalogService::class)->getCatalogForCompany($tenant)['bundles'];
    }

    /**
     * Return pre-formatted subscription invoice history scoped strictly to the active tenant.
     *
     * @return list<array{
     *     id: int,
     *     order_number: string,
     *     item_label: string,
     *     duration_label: string,
     *     formatted_amount: string,
     *     status_label: string,
     *     status_color: string,
     *     is_pending: bool,
     *     payment_mode: string,
     *     payment_channel_label: string,
     *     has_instructions: bool,
     *     payment_url: string|null,
     *     created_at_label: string
     * }>
     */
    #[Computed]
    public function subscriptionHistory(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        return app(TenantModuleCatalogService::class)->getCatalogForCompany($tenant)['subscriptions'];
    }

    /**
     * Define the modal action allowing a tenant to subscribe or renew an industry bundle via Snap or Core API.
     */
    public function checkoutBundleAction(): Action
    {
        return Action::make('checkoutBundle')
            ->label('Berlangganan / Perpanjang')
            ->icon(Heroicon::OutlinedShoppingCart)
            ->color('primary')
            ->modalHeading(function (array $arguments): string {
                $bundle = SaasBundle::query()->find((int) ($arguments['bundleId'] ?? 0));

                return $bundle instanceof SaasBundle
                    ? "Checkout Paket: {$bundle->name}"
                    : 'Checkout Paket Bundle';
            })
            ->modalDescription('Pilih durasi langganan dan mode pembayaran Midtrans Platform.')
            ->modalSubmitActionLabel('Buat Tagihan Midtrans')
            ->schema($this->checkoutModalSchema())
            ->action(function (array $data, array $arguments, Action $action): void {
                $tenant = Filament::getTenant();

                if (! $tenant instanceof Company) {
                    $action->halt();

                    return;
                }

                $bundle = SaasBundle::query()->find((int) ($arguments['bundleId'] ?? 0));

                if (! $bundle instanceof SaasBundle) {
                    Notification::make()
                        ->title('Paket bundle tidak ditemukan.')
                        ->danger()
                        ->send();

                    $action->halt();

                    return;
                }

                $months = (int) ($data['duration_months'] ?? 1);
                [$paymentMode, $coreChannel] = $this->resolveSelectedPaymentInput($data);

                try {
                    $subscription = app(SaasSubscriptionCheckoutService::class)->checkoutBundle(
                        company: $tenant,
                        bundle: $bundle,
                        durationMonths: $months,
                        paymentMode: $paymentMode,
                        coreChannel: $coreChannel,
                    );

                    $this->storeLatestCheckoutSummary($subscription, $bundle->name);
                } catch (DomainException|InvalidArgumentException|RuntimeException $exception) {
                    Notification::make()
                        ->title($exception->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    /**
     * Define the modal action allowing a tenant to subscribe or renew an individual add-on module via Snap or Core API.
     */
    public function checkoutModuleAction(): Action
    {
        return Action::make('checkoutModule')
            ->label('Berlangganan / Perpanjang')
            ->icon(Heroicon::OutlinedCreditCard)
            ->color('primary')
            ->modalHeading(function (array $arguments): string {
                $module = SaasModule::query()->find((int) ($arguments['moduleId'] ?? 0));

                return $module instanceof SaasModule
                    ? "Checkout Modul: {$module->name}"
                    : 'Checkout Modul Add-On';
            })
            ->modalDescription('Modul prasyarat yang belum aktif akan ikut dihitung otomatis.')
            ->modalSubmitActionLabel('Buat Tagihan Midtrans')
            ->schema($this->checkoutModalSchema())
            ->action(function (array $data, array $arguments, Action $action): void {
                $tenant = Filament::getTenant();

                if (! $tenant instanceof Company) {
                    $action->halt();

                    return;
                }

                $module = SaasModule::query()->find((int) ($arguments['moduleId'] ?? 0));

                if (! $module instanceof SaasModule) {
                    Notification::make()
                        ->title('Modul SaaS tidak ditemukan.')
                        ->danger()
                        ->send();

                    $action->halt();

                    return;
                }

                $months = (int) ($data['duration_months'] ?? 1);
                [$paymentMode, $coreChannel] = $this->resolveSelectedPaymentInput($data);

                try {
                    $subscription = app(SaasSubscriptionCheckoutService::class)->checkoutModule(
                        company: $tenant,
                        module: $module,
                        durationMonths: $months,
                        paymentMode: $paymentMode,
                        coreChannel: $coreChannel,
                    );

                    $this->storeLatestCheckoutSummary($subscription, $module->name);
                } catch (DomainException|InvalidArgumentException|RuntimeException $exception) {
                    Notification::make()
                        ->title($exception->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    /**
     * Load payment instructions for an existing pending subscription invoice owned by the active tenant.
     */
    public function showSubscriptionPayment(int $subscriptionId): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return;
        }

        $subscription = SaasSubscription::query()
            ->withoutGlobalScope('company')
            ->with('bundle')
            ->where('company_id', $tenant->getKey())
            ->find($subscriptionId);

        if (! $subscription instanceof SaasSubscription) {
            Notification::make()
                ->title('Tagihan langganan tidak ditemukan.')
                ->danger()
                ->send();

            return;
        }

        $itemName = $subscription->bundle instanceof SaasBundle
            ? $subscription->bundle->name
            : 'Langganan Modul SaaS';

        $this->populateCheckoutSummary($subscription, $itemName);
    }

    /**
     * Refresh the payment status of the currently displayed subscription checkout banner.
     */
    public function refreshLatestCheckoutStatus(): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || $this->latestCheckout === null) {
            return;
        }

        $subscription = SaasSubscription::query()
            ->withoutGlobalScope('company')
            ->with('bundle')
            ->where('company_id', $tenant->getKey())
            ->find((int) $this->latestCheckout['subscription_id']);

        if (! $subscription instanceof SaasSubscription) {
            $this->latestCheckout = null;

            return;
        }

        if ($subscription->status === SubscriptionStatus::Pending) {
            try {
                $subscription = app(SaasMidtransWebhookService::class)->syncSubscriptionStatusFromMidtrans($subscription);
            } catch (DomainException $exception) {
                Notification::make()
                    ->title($exception->getMessage())
                    ->danger()
                    ->send();

                return;
            }
        }

        $subscription->loadMissing('bundle');
        $this->populateCheckoutSummary($subscription, $this->latestCheckout['item_name']);
        unset($this->ownedModules, $this->availableAddOns, $this->subscriptionHistory);

        if ($subscription->status === SubscriptionStatus::Paid) {
            Notification::make()
                ->title("Pembayaran {$subscription->order_number} sudah lunas dan modul aktif.")
                ->success()
                ->send();

            return;
        }

        if (in_array($subscription->status, [SubscriptionStatus::Failed, SubscriptionStatus::Expired], true)) {
            Notification::make()
                ->title("Tagihan {$subscription->order_number} kedaluwarsa atau dibatalkan di Midtrans.")
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title("Tagihan {$subscription->order_number} masih menunggu pembayaran di Midtrans.")
            ->info()
            ->send();
    }

    /**
     * Dismiss the active payment instruction banner.
     */
    public function dismissLatestCheckout(): void
    {
        $this->latestCheckout = null;
    }

    /**
     * Build the dynamic Filament modal form schema respecting Backoffice Midtrans display mode and Core channels.
     *
     * @return array<int, Select>
     */
    private function checkoutModalSchema(): array
    {
        $modeOptions = $this->allowedPaymentModeOptions();
        $defaultMode = $this->resolveDefaultPaymentMode($modeOptions);
        $coreChannelOptions = $this->allowedCoreChannelOptions();
        $defaultCoreChannel = array_key_first($coreChannelOptions);

        return [
            Select::make('duration_months')
                ->label('Durasi Langganan')
                ->options($this->durationOptions())
                ->default('1')
                ->required(),
            Select::make('payment_mode')
                ->label('Mode Pembayaran')
                ->options($modeOptions)
                ->default($defaultMode)
                ->live()
                ->required(),
            Select::make('snap_channel')
                ->label('Channel Pembayaran Langsung (Snap)')
                ->options(['all' => 'Semua Metode di Midtrans Snap'] + $coreChannelOptions)
                ->default('all')
                ->visible(static fn (Get $get): bool => ($get('payment_mode') ?? $defaultMode) === MidtransPaymentMode::Snap->value)
                ->required(static fn (Get $get): bool => ($get('payment_mode') ?? $defaultMode) === MidtransPaymentMode::Snap->value),
            Select::make('core_channel')
                ->label('Kanal Core API (QRIS / Virtual Account)')
                ->options($coreChannelOptions)
                ->default($defaultCoreChannel)
                ->visible(static fn (Get $get): bool => ($get('payment_mode') ?? $defaultMode) === MidtransPaymentMode::CoreApi->value)
                ->required(static fn (Get $get): bool => ($get('payment_mode') ?? $defaultMode) === MidtransPaymentMode::CoreApi->value),
        ];
    }

    /**
     * Resolve allowed payment mode options from PlatformPaymentSettingService.
     *
     * @return array<string, string>
     */
    private function allowedPaymentModeOptions(): array
    {
        $activeConfig = app(PlatformPaymentSettingService::class)->resolveActiveConfig();
        $displayMode = MidtransDisplayMode::tryFrom((string) ($activeConfig['payment_display_mode'] ?? 'both'))
            ?? MidtransDisplayMode::Both;

        $options = [];

        if ($displayMode->allowsSnap()) {
            $options[MidtransPaymentMode::Snap->value] = 'Midtrans Snap (Pop-up / Halaman Bayar)';
        }

        if ($displayMode->allowsCoreApi()) {
            $options[MidtransPaymentMode::CoreApi->value] = 'Midtrans Core API (QRIS / Virtual Account)';
        }

        if ($options === []) {
            $options[MidtransPaymentMode::Snap->value] = 'Midtrans Snap (Pop-up / Halaman Bayar)';
        }

        return $options;
    }

    /**
     * Resolve the default payment mode constrained to currently allowed options.
     *
     * @param  array<string, string>  $modeOptions
     */
    private function resolveDefaultPaymentMode(array $modeOptions): string
    {
        $activeConfig = app(PlatformPaymentSettingService::class)->resolveActiveConfig();
        $configuredDefault = (string) ($activeConfig['default_payment_mode'] ?? MidtransPaymentMode::Snap->value);

        if (array_key_exists($configuredDefault, $modeOptions)) {
            return $configuredDefault;
        }

        return (string) (array_key_first($modeOptions) ?? MidtransPaymentMode::Snap->value);
    }

    /**
     * Resolve enabled Midtrans Core API channels from PlatformPaymentSettingService.
     *
     * @return array<string, string>
     */
    private function allowedCoreChannelOptions(): array
    {
        $activeConfig = app(PlatformPaymentSettingService::class)->resolveActiveConfig();
        $enabledSlugs = is_array($activeConfig['enabled_core_channels'] ?? null)
            ? $activeConfig['enabled_core_channels']
            : MidtransCoreChannel::values();

        $options = [];

        foreach (MidtransCoreChannel::cases() as $channel) {
            if (in_array($channel->value, $enabledSlugs, true)) {
                $options[$channel->value] = $channel->label();
            }
        }

        return $options;
    }

    /**
     * Convert modal form state into typed MidtransPaymentMode and optional MidtransCoreChannel enums.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: MidtransPaymentMode, 1: MidtransCoreChannel|null}
     */
    private function resolveSelectedPaymentInput(array $data): array
    {
        $modeOptions = $this->allowedPaymentModeOptions();
        $defaultMode = $this->resolveDefaultPaymentMode($modeOptions);

        $paymentMode = MidtransPaymentMode::tryFrom((string) ($data['payment_mode'] ?? $defaultMode))
            ?? MidtransPaymentMode::Snap;

        if ($paymentMode === MidtransPaymentMode::Snap) {
            $rawSnapChannel = (string) ($data['snap_channel'] ?? 'all');
            $snapChannel = ($rawSnapChannel !== '' && $rawSnapChannel !== 'all')
                ? MidtransCoreChannel::tryFrom($rawSnapChannel)
                : null;

            return [$paymentMode, $snapChannel];
        }

        $channelOptions = $this->allowedCoreChannelOptions();
        $fallbackChannel = (string) (array_key_first($channelOptions) ?? MidtransCoreChannel::Qris->value);
        $coreChannel = MidtransCoreChannel::tryFrom((string) ($data['core_channel'] ?? $fallbackChannel));

        return [$paymentMode, $coreChannel];
    }

    /**
     * Store the created subscription invoice summary, dispatch Snap launcher when applicable, and notify the user.
     */
    private function storeLatestCheckoutSummary(SaasSubscription $subscription, string $itemName): void
    {
        $this->populateCheckoutSummary($subscription, $itemName);
        unset($this->subscriptionHistory);

        if (
            $this->latestCheckout !== null
            && $this->latestCheckout['payment_mode'] === MidtransPaymentMode::Snap->value
            && $this->latestCheckout['snap_token'] !== ''
        ) {
            $this->dispatch(
                'open-midtrans-snap',
                snapToken: $this->latestCheckout['snap_token'],
                snapJsUrl: $this->latestCheckout['snap_js_url'],
                clientKey: $this->latestCheckout['snap_client_key'],
                paymentUrl: $this->latestCheckout['payment_url'],
            );
        }

        Notification::make()
            ->title("Tagihan {$subscription->order_number} berhasil dibuat.")
            ->body('Selesaikan pembayaran sesuai instruksi yang ditampilkan.')
            ->success()
            ->send();
    }

    /**
     * Populate the latestCheckout state with pre-formatted instruction fields and public client_key only.
     */
    private function populateCheckoutSummary(SaasSubscription $subscription, string $itemName): void
    {
        $activeConfig = app(PlatformPaymentSettingService::class)->resolveActiveConfig();
        $paymentMode = $subscription->payment_mode instanceof MidtransPaymentMode
            ? $subscription->payment_mode
            : MidtransPaymentMode::Snap;
        $channelSlug = (string) ($subscription->payment_channel ?? ($paymentMode === MidtransPaymentMode::Snap ? 'snap' : 'qris'));
        $channelEnum = MidtransCoreChannel::tryFrom($channelSlug);
        $channelLabel = $paymentMode === MidtransPaymentMode::Snap
            ? ($channelEnum instanceof MidtransCoreChannel ? 'Midtrans Snap • '.$channelEnum->label() : 'Midtrans Snap')
            : ($channelEnum?->label() ?? strtoupper($channelSlug));

        $statusLabel = match ($subscription->status) {
            SubscriptionStatus::Pending => 'Menunggu Pembayaran',
            SubscriptionStatus::Paid => 'Lunas (Paid)',
            SubscriptionStatus::Failed => 'Gagal',
            SubscriptionStatus::Expired => 'Kedaluwarsa',
        };

        $statusColor = match ($subscription->status) {
            SubscriptionStatus::Pending => 'warning',
            SubscriptionStatus::Paid => 'success',
            SubscriptionStatus::Failed, SubscriptionStatus::Expired => 'danger',
        };

        $tenant = Filament::getTenant();
        $formattedExpiresAt = $tenant instanceof Company
            ? app(PaymentGatewayResolver::class)->formatDateTimeForCompany($tenant, $subscription->payment_expires_at)
            : ($subscription->payment_expires_at?->copy()->timezone('Asia/Jakarta')->translatedFormat('d M Y, H:i T') ?? '-');

        $this->latestCheckout = [
            'subscription_id' => (int) $subscription->getKey(),
            'order_number' => $subscription->order_number,
            'item_name' => $itemName,
            'duration_label' => "{$subscription->duration_months} Bulan",
            'formatted_amount' => 'Rp '.number_format((float) $subscription->amount, 0, ',', '.'),
            'status_value' => $subscription->status->value,
            'status_label' => $statusLabel,
            'status_color' => $statusColor,
            'payment_mode' => $paymentMode->value,
            'payment_channel' => $channelSlug,
            'payment_channel_label' => $channelLabel,
            'snap_token' => (string) ($subscription->midtrans_snap_token ?? ''),
            'snap_js_url' => (string) ($activeConfig['snap_js_url'] ?? ''),
            'snap_client_key' => (string) ($activeConfig['client_key'] ?? ''),
            'payment_url' => (string) ($subscription->payment_url ?? ''),
            'qris_string' => (string) ($subscription->qris_string ?? ''),
            'qris_url' => (string) ($subscription->qris_url ?? ''),
            'va_bank' => strtoupper((string) ($subscription->va_bank ?? '')),
            'va_number' => (string) ($subscription->va_number ?? ''),
            'expires_at_label' => $formattedExpiresAt,
        ];
    }

    /**
     * Return standard subscription duration options for checkout modals.
     *
     * @return array<string, string>
     */
    private function durationOptions(): array
    {
        return [
            '1' => '1 Bulan',
            '3' => '3 Bulan',
            '6' => '6 Bulan',
            '12' => '12 Bulan',
        ];
    }
}
