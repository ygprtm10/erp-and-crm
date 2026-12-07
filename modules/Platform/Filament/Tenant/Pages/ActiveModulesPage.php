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
use Illuminate\Support\Facades\Auth;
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
use Modules\Platform\Services\PlatformPaymentConfigService;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Modules\Platform\Services\SaasPromoCodeService;
use Modules\Platform\Services\SaasSubscriptionCheckoutService;
use Modules\Platform\Services\TenantModuleCatalogService;
use RuntimeException;
use UnitEnum;

/**
 * Kledo-style Tenant Billing & Subscription page featuring a 3-tab catalog (Mode A) and interactive Direct-to-Channel Midtrans Platform checkout (Mode B).
 */
class ActiveModulesPage extends Page
{
    use RequiresCompanyPermission;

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
    protected static ?string $title = 'Billing & Paket Langganan';

    /**
     * Controls whether Mode A ('catalog') or Mode B ('checkout') is rendered.
     */
    public string $viewMode = 'catalog';

    /**
     * Active tab inside Mode A ('plans', 'addons', or 'history').
     */
    public string $activeTab = 'plans';

    /**
     * Selected billing cycle toggle on the Mode A plan catalog ('monthly' or 'yearly').
     */
    public string $catalogBillingCycle = 'monthly';

    /**
     * Active step inside Mode B ('configure' for Step 1 preview/method picker, 'payment' for Step 2 state-locked invoice).
     */
    public string $checkoutStep = 'configure';

    /**
     * Target checkout item type ('bundle' or 'module') for Mode B preview and submission.
     */
    public ?string $checkoutItemType = null;

    /**
     * Target bundle or module primary key for Mode B preview and submission.
     */
    public ?int $checkoutItemId = null;

    /**
     * Selected billing cycle inside Mode B Step 1 ('monthly' or 'yearly').
     */
    public string $checkoutBillingCycle = 'monthly';

    /**
     * Selected Direct-to-Channel Midtrans Platform channel slug (e.g. 'qris', 'bca_va', 'gopay').
     */
    public string $selectedPaymentChannel = 'qris';

    /**
     * Inline validation or gateway error banner shown inside Mode B.
     */
    public ?string $checkoutErrorMessage = null;

    /**
     * Raw promo code input typed by the tenant owner in Mode B Step 1.
     */
    public string $promoCodeInput = '';

    /**
     * Validated uppercase promo code currently applied to Mode B Step 1 checkout preview.
     */
    public ?string $appliedPromoCode = null;

    /**
     * Inline error message shown beneath the promo code input when validation fails.
     */
    public ?string $promoFeedbackError = null;

    /**
     * Inline success confirmation message shown beneath the promo code input when applied.
     */
    public ?string $promoFeedbackSuccess = null;

    /**
     * Holds pre-formatted summary and payment instructions for the active checkout invoice (client_key only, never server_key).
     *
     * @var array{
     *     subscription_id: int,
     *     order_number: string,
     *     item_name: string,
     *     duration_label: string,
     *     cycle_label: string,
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
     *     expires_at_label: string,
     *     expires_at_iso: string|null,
     *     is_expired: bool,
     *     paid_at_label: string|null
     * }|null
     */
    public ?array $latestCheckout = null;

    /**
     * Return the CompanyPermission required to view and manage tenant subscriptions and active modules.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageCompanySettings;
    }

    /**
     * Return pre-formatted Kledo-style Indonesian billing overview for Mode A (hero card, plans, add-ons, and invoice history).
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function billingOverview(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'hero' => [
                    'plan_title' => 'Paket Starter',
                    'status_label' => 'Aktif',
                    'status_color' => 'gray',
                    'expiry_summary' => '-',
                    'active_module_pills' => [],
                    'recommended_upgrade_bundle_id' => null,
                    'pending_count' => 0,
                    'latest_pending_id' => null,
                    'latest_pending_order_number' => null,
                ],
                'max_yearly_savings_percent' => 0,
                'plans' => [],
                'addon_modules' => [],
                'invoices' => [],
            ];
        }

        return app(TenantModuleCatalogService::class)->getBillingOverviewForCompany($tenant);
    }

    /**
     * Return the live bcmath checkout preview for the currently selected item and billing cycle in Mode B Step 1.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function checkoutPreview(): ?array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || $this->checkoutItemType === null || $this->checkoutItemId === null) {
            return null;
        }

        try {
            return app(SaasSubscriptionCheckoutService::class)->previewCheckout(
                company: $tenant,
                itemType: $this->checkoutItemType,
                itemId: $this->checkoutItemId,
                billingCycle: $this->checkoutBillingCycle,
                promoCode: $this->appliedPromoCode,
            );
        } catch (DomainException|InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Return pre-computed monthly and yearly preview cards for the Mode B Step 1 billing cycle selector.
     *
     * @return array{monthly: array<string, mixed>|null, yearly: array<string, mixed>|null}
     */
    #[Computed]
    public function cycleComparisonPreviews(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || $this->checkoutItemType === null || $this->checkoutItemId === null) {
            return ['monthly' => null, 'yearly' => null];
        }

        $service = app(SaasSubscriptionCheckoutService::class);

        try {
            return [
                'monthly' => $service->previewCheckout($tenant, $this->checkoutItemType, $this->checkoutItemId, 'monthly'),
                'yearly' => $service->previewCheckout($tenant, $this->checkoutItemType, $this->checkoutItemId, 'yearly'),
            ];
        } catch (DomainException|InvalidArgumentException) {
            return ['monthly' => null, 'yearly' => null];
        }
    }

    /**
     * Return grouped Direct-to-Channel Midtrans Platform payment options filtered strictly by Backoffice enabled_channels.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function paymentChannelGroups(): array
    {
        return app(SaasSubscriptionCheckoutService::class)->getDirectPaymentChannelGroups(onlyEnabled: true);
    }

    /**
     * Return sanitized Platform Midtrans readiness diagnostics from PlatformPaymentConfigService (never exposes server_key).
     *
     * @return array{
     *     is_ready: bool,
     *     issues: list<string>,
     *     mode_label: string,
     *     enabled_channels_count: int
     * }
     */
    #[Computed]
    public function platformReadiness(): array
    {
        return app(PlatformPaymentConfigService::class)->getReadinessDiagnostics();
    }

    /**
     * Determine whether Platform Midtrans credentials and enabled channels are ready for checkout.
     */
    #[Computed]
    public function isPlatformMidtransReady(): bool
    {
        return (bool) ($this->platformReadiness['is_ready'] ?? false);
    }

    /**
     * Determine whether the primary checkout CTA in Mode B Step 1 is ready to be submitted.
     */
    #[Computed]
    public function canSubmitCheckout(): bool
    {
        $preview = $this->checkoutPreview;

        if (! $this->isPlatformMidtransReady || $preview === null) {
            return false;
        }

        if (bccomp((string) ($preview['total_raw'] ?? '0.0000'), '0.0000', 4) <= 0) {
            return false;
        }

        return trim($this->selectedPaymentChannel) !== ''
            && app(PlatformPaymentConfigService::class)->isChannelEnabled($this->selectedPaymentChannel);
    }

    /**
     * Return pre-formatted module entitlements owned by the current tenant (preserved for API/test compatibility).
     *
     * @return list<array<string, mixed>>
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
     * Return pre-formatted add-on modules not yet subscribed by the current tenant (preserved for API/test compatibility).
     *
     * @return list<array<string, mixed>>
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
     * Return active SaaS industry bundles available for subscription or renewal (preserved for API/test compatibility).
     *
     * @return list<array<string, mixed>>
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
     * @return list<array<string, mixed>>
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
     * Switch the active tab in Mode A ('plans', 'addons', or 'history').
     */
    public function selectTab(string $tab): void
    {
        if (! in_array($tab, ['plans', 'addons', 'history'], true)) {
            return;
        }

        $this->activeTab = $tab;
    }

    /**
     * Toggle the Mode A plan catalog pricing display between monthly and yearly billing cycles.
     */
    public function setCatalogBillingCycle(string $cycle): void
    {
        if (! in_array($cycle, ['monthly', 'yearly'], true)) {
            return;
        }

        $this->catalogBillingCycle = $cycle;
    }

    /**
     * Trigger quick upgrade or renewal from the hero card CTA button.
     */
    public function quickUpgradeOrRenew(): void
    {
        $recommendedId = $this->billingOverview['hero']['recommended_upgrade_bundle_id'] ?? null;

        if (is_int($recommendedId) && $recommendedId > 0) {
            $this->startBundleCheckout($recommendedId);

            return;
        }

        $this->activeTab = 'plans';
    }

    /**
     * Open the latest pending subscription invoice directly in Mode B Step 2 from the hero card notice.
     */
    public function resumeLatestPendingSubscription(): void
    {
        $pendingId = $this->billingOverview['hero']['latest_pending_id'] ?? null;

        if (is_int($pendingId) && $pendingId > 0) {
            $this->showSubscriptionPayment($pendingId);
        }
    }

    /**
     * Enter Mode B Step 1 Checkout Preview for the chosen SaaS bundle.
     */
    public function startBundleCheckout(int $bundleId): void
    {
        $bundle = SaasBundle::query()->where('is_active', true)->find($bundleId);

        if (! $bundle instanceof SaasBundle) {
            Notification::make()
                ->title('Paket langganan tidak ditemukan.')
                ->danger()
                ->send();

            return;
        }

        $this->checkoutErrorMessage = null;
        $this->resetPromoCodeState();
        $this->latestCheckout = null;
        $this->checkoutItemType = 'bundle';
        $this->checkoutItemId = (int) $bundle->getKey();
        $this->checkoutBillingCycle = $this->catalogBillingCycle;
        $this->selectedPaymentChannel = $this->resolveDefaultEnabledPaymentChannel();
        $this->checkoutStep = 'configure';
        $this->viewMode = 'checkout';

        unset($this->checkoutPreview, $this->cycleComparisonPreviews, $this->paymentChannelGroups, $this->platformReadiness, $this->isPlatformMidtransReady, $this->canSubmitCheckout);
    }

    /**
     * Enter Mode B Step 1 Checkout Preview for an individual SaaS add-on module.
     */
    public function startModuleCheckout(int $moduleId): void
    {
        $module = SaasModule::query()->find($moduleId);

        if (! $module instanceof SaasModule) {
            Notification::make()
                ->title('Modul add-on tidak ditemukan.')
                ->danger()
                ->send();

            return;
        }

        $this->checkoutErrorMessage = null;
        $this->resetPromoCodeState();
        $this->latestCheckout = null;
        $this->checkoutItemType = 'module';
        $this->checkoutItemId = (int) $module->getKey();
        $this->checkoutBillingCycle = $this->catalogBillingCycle;
        $this->selectedPaymentChannel = $this->resolveDefaultEnabledPaymentChannel();
        $this->checkoutStep = 'configure';
        $this->viewMode = 'checkout';

        unset($this->checkoutPreview, $this->cycleComparisonPreviews, $this->paymentChannelGroups, $this->platformReadiness, $this->isPlatformMidtransReady, $this->canSubmitCheckout);
    }

    /**
     * Change the selected billing cycle inside Mode B Step 1 (blocked while Step 2 state lock is active).
     */
    public function setCheckoutBillingCycle(string $cycle): void
    {
        if ($this->checkoutStep !== 'configure' || ! in_array($cycle, ['monthly', 'yearly'], true)) {
            return;
        }

        $this->checkoutBillingCycle = $cycle;
        $this->checkoutErrorMessage = null;

        /** Re-validate any currently applied promo code against the newly selected billing cycle. */
        if ($this->appliedPromoCode !== null) {
            $this->revalidateAppliedPromoCode();
        }

        unset($this->checkoutPreview, $this->canSubmitCheckout);
    }

    /**
     * Validate and apply a subscription promo code to Mode B Step 1 checkout summary in real time.
     */
    public function applyPromoCode(): void
    {
        if ($this->checkoutStep !== 'configure') {
            return;
        }

        $tenant = Filament::getTenant();
        if (! $tenant instanceof Company || $this->checkoutItemType === null || $this->checkoutItemId === null) {
            return;
        }

        $basePreview = app(SaasSubscriptionCheckoutService::class)->previewCheckout(
            company: $tenant,
            itemType: $this->checkoutItemType,
            itemId: $this->checkoutItemId,
            billingCycle: $this->checkoutBillingCycle,
            promoCode: null,
        );

        $evaluation = app(SaasPromoCodeService::class)->validateAndCalculate(
            company: $tenant,
            rawCode: $this->promoCodeInput,
            itemType: $this->checkoutItemType,
            itemId: $this->checkoutItemId,
            billingCycle: $this->checkoutBillingCycle,
            effectiveBaseAmount: (string) $basePreview['effective_base_raw'],
        );

        if (! $evaluation['valid']) {
            $this->appliedPromoCode = null;
            $this->promoFeedbackSuccess = null;
            $this->promoFeedbackError = $evaluation['error'];
            unset($this->checkoutPreview, $this->canSubmitCheckout);

            return;
        }

        $this->promoCodeInput = $evaluation['code'];
        $this->appliedPromoCode = $evaluation['code'];
        $this->promoFeedbackError = null;
        $this->promoFeedbackSuccess = "Kode {$evaluation['code']} diterapkan! Hemat {$evaluation['discount_formatted']}.";

        unset($this->checkoutPreview, $this->canSubmitCheckout);
    }

    /**
     * Remove the currently applied promo code from Mode B Step 1 checkout preview.
     */
    public function removePromoCode(): void
    {
        if ($this->checkoutStep !== 'configure') {
            return;
        }

        $this->resetPromoCodeState();
        unset($this->checkoutPreview, $this->canSubmitCheckout);
    }

    /**
     * Select a Direct-to-Channel Midtrans Platform payment channel in Mode B Step 1 (blocked during state lock).
     */
    public function selectPaymentChannel(string $channel): void
    {
        if ($this->checkoutStep !== 'configure') {
            return;
        }

        $normalized = strtolower(trim($channel));

        if ($normalized === 'echannel') {
            $normalized = MidtransCoreChannel::MandiriVa->value;
        }

        if (! MidtransCoreChannel::tryFrom($normalized) instanceof MidtransCoreChannel) {
            return;
        }

        if (! app(PlatformPaymentConfigService::class)->isChannelEnabled($normalized)) {
            $this->checkoutErrorMessage = 'Metode pembayaran yang dipilih sedang tidak diaktifkan oleh pengelola platform.';

            return;
        }

        $this->selectedPaymentChannel = $normalized;
        $this->checkoutErrorMessage = null;

        unset($this->canSubmitCheckout);
    }

    /**
     * Create the SUB-... Midtrans Platform Snap invoice and lock the checkout view into Step 2.
     */
    public function submitCheckout(): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || $this->checkoutItemType === null || $this->checkoutItemId === null) {
            return;
        }

        if ($this->checkoutStep !== 'configure') {
            return;
        }

        if (! $this->isPlatformMidtransReady) {
            $firstIssue = $this->platformReadiness['issues'][0] ?? null;
            $this->checkoutErrorMessage = is_string($firstIssue) && $firstIssue !== ''
                ? $firstIssue
                : 'Pembayaran otomatis Midtrans Platform belum dikonfigurasi oleh administrator di Backoffice.';

            return;
        }

        if (trim($this->selectedPaymentChannel) === '') {
            $this->checkoutErrorMessage = 'Silakan pilih metode pembayaran terlebih dahulu.';

            return;
        }

        $this->checkoutErrorMessage = null;

        try {
            $preview = $this->checkoutPreview;
            $itemName = (string) ($preview['item_name'] ?? 'Langganan SaaS');

            $subscription = app(SaasSubscriptionCheckoutService::class)->createDirectSnapCheckout(
                company: $tenant,
                itemType: $this->checkoutItemType,
                itemId: $this->checkoutItemId,
                billingCycle: $this->checkoutBillingCycle,
                paymentChannel: $this->selectedPaymentChannel,
                promoCode: $this->appliedPromoCode,
                userId: Auth::id() !== null ? (int) Auth::id() : null,
            );

            $this->storeLatestCheckoutSummary($subscription, $itemName);
        } catch (DomainException|InvalidArgumentException|RuntimeException $exception) {
            $this->checkoutErrorMessage = $exception->getMessage();

            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Cancel the currently locked pending subscription invoice via Midtrans Platform Cancel API and return to Step 1.
     */
    public function cancelActiveCheckout(): void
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
            $this->backToCatalog();

            return;
        }

        try {
            $cancelled = app(SaasSubscriptionCheckoutService::class)->cancelPendingSubscriptionPayment(
                subscription: $subscription,
                reason: 'Dibatalkan oleh pemilik usaha untuk ganti metode pembayaran',
            );

            $this->hydrateItemContextFromSubscription($cancelled);
            $this->latestCheckout = null;
            $this->checkoutErrorMessage = null;
            $this->resetBillingCaches();

            if ($this->checkoutItemType !== null && $this->checkoutItemId !== null) {
                $this->checkoutStep = 'configure';
                $this->viewMode = 'checkout';
            } else {
                $this->viewMode = 'catalog';
                $this->activeTab = 'plans';
            }

            Notification::make()
                ->title("Tagihan {$cancelled->order_number} berhasil dibatalkan.")
                ->body('Silakan pilih metode pembayaran lain untuk melanjutkan.')
                ->warning()
                ->send();
        } catch (DomainException $exception) {
            $this->checkoutErrorMessage = $exception->getMessage();

            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Return from Mode B Checkout to the Mode A Billing & Subscription catalog.
     */
    public function backToCatalog(): void
    {
        $this->viewMode = 'catalog';
        $this->checkoutStep = 'configure';
        $this->checkoutErrorMessage = null;
        $this->resetPromoCodeState();
        $this->latestCheckout = null;
        $this->resetBillingCaches();
    }

    /**
     * Return from an expired/cancelled/failed Step 2 invoice back to Step 1 to select a fresh payment method.
     */
    public function retryCheckoutWithNewMethod(): void
    {
        $this->latestCheckout = null;
        $this->checkoutErrorMessage = null;

        if ($this->checkoutItemType !== null && $this->checkoutItemId !== null) {
            $this->checkoutStep = 'configure';
            $this->viewMode = 'checkout';
            unset($this->checkoutPreview, $this->cycleComparisonPreviews, $this->canSubmitCheckout);

            return;
        }

        $this->viewMode = 'catalog';
        $this->activeTab = 'plans';
    }

    /**
     * Define the modal action allowing a tenant to subscribe or renew an industry bundle (preserved for compatibility).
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

                    $this->checkoutItemType = 'bundle';
                    $this->checkoutItemId = (int) $bundle->getKey();
                    $this->checkoutBillingCycle = $months === 12 ? 'yearly' : 'monthly';
                    $this->storeLatestCheckoutSummary($subscription, "Paket {$bundle->name}");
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
     * Define the modal action allowing a tenant to subscribe or renew an individual add-on module (preserved for compatibility).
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

                    $this->checkoutItemType = 'module';
                    $this->checkoutItemId = (int) $module->getKey();
                    $this->checkoutBillingCycle = $months === 12 ? 'yearly' : 'monthly';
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
     * Load payment instructions for an existing subscription invoice owned by the active tenant into Mode B Step 2.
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

        $this->hydrateItemContextFromSubscription($subscription);
        $itemName = $this->resolveSubscriptionItemName($subscription);

        $this->checkoutErrorMessage = null;
        $this->populateCheckoutSummary($subscription, $itemName);
        $this->checkoutStep = 'payment';
        $this->viewMode = 'checkout';
    }

    /**
     * Perform Active Sync for a specific pending subscription row directly from the Billing History tab.
     */
    public function syncHistorySubscription(int $subscriptionId): void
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

        $this->performActiveSync($subscription, updateActiveCheckoutBanner: false);
    }

    /**
     * Refresh the payment status of the currently displayed subscription checkout invoice via Midtrans Platform Status API.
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

        $this->performActiveSync($subscription, updateActiveCheckoutBanner: true);
    }

    /**
     * Dismiss the active payment view and return to the Mode A catalog.
     */
    public function dismissLatestCheckout(): void
    {
        $this->backToCatalog();
    }

    /**
     * Execute Active Sync against Midtrans Platform Status API, refresh caches, and send user feedback.
     */
    private function performActiveSync(SaasSubscription $subscription, bool $updateActiveCheckoutBanner): void
    {
        if ($subscription->status === SubscriptionStatus::Pending) {
            try {
                $subscription = app(SaasSubscriptionCheckoutService::class)->syncSubscriptionPaymentStatus($subscription);
            } catch (DomainException $exception) {
                $this->checkoutErrorMessage = $exception->getMessage();

                Notification::make()
                    ->title($exception->getMessage())
                    ->danger()
                    ->send();

                return;
            }
        }

        $subscription->loadMissing('bundle');

        if ($updateActiveCheckoutBanner) {
            $itemName = $this->latestCheckout['item_name'] ?? $this->resolveSubscriptionItemName($subscription);
            $this->populateCheckoutSummary($subscription, (string) $itemName);
        }

        $this->resetBillingCaches();

        if ($subscription->status === SubscriptionStatus::Paid) {
            Notification::make()
                ->title("Pembayaran {$subscription->order_number} berhasil diverifikasi dan modul langsung aktif.")
                ->success()
                ->send();

            return;
        }

        if (in_array($subscription->status, [SubscriptionStatus::Failed, SubscriptionStatus::Expired, SubscriptionStatus::Cancelled], true)) {
            Notification::make()
                ->title("Tagihan {$subscription->order_number} kedaluwarsa atau dibatalkan.")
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
     * Store the created subscription invoice summary, lock Mode B into Step 2, dispatch Snap launcher, and notify the user.
     */
    private function storeLatestCheckoutSummary(SaasSubscription $subscription, string $itemName): void
    {
        $this->populateCheckoutSummary($subscription, $itemName);
        $this->checkoutStep = 'payment';
        $this->viewMode = 'checkout';
        $this->resetBillingCaches();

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
            ->body('Selesaikan pembayaran melalui Midtrans sebelum batas waktu berakhir.')
            ->success()
            ->send();
    }

    /**
     * Populate the latestCheckout state with pre-formatted instruction fields and public client_key only (never server_key).
     */
    private function populateCheckoutSummary(SaasSubscription $subscription, string $itemName): void
    {
        $platformConfig = app(PlatformPaymentConfigService::class)->getConfig();
        $paymentMode = $subscription->payment_mode instanceof MidtransPaymentMode
            ? $subscription->payment_mode
            : MidtransPaymentMode::Snap;
        $channelSlug = (string) ($subscription->payment_channel ?? ($paymentMode === MidtransPaymentMode::Snap ? 'snap' : 'qris'));
        $channelEnum = MidtransCoreChannel::tryFrom($channelSlug);
        $channelLabel = $channelEnum instanceof MidtransCoreChannel
            ? $channelEnum->label()
            : ($paymentMode === MidtransPaymentMode::Snap ? 'Midtrans Snap' : strtoupper($channelSlug));

        $statusLabel = match ($subscription->status) {
            SubscriptionStatus::Pending => 'Menunggu Pembayaran',
            SubscriptionStatus::Paid => 'Lunas',
            SubscriptionStatus::Failed => 'Gagal',
            SubscriptionStatus::Expired => 'Kedaluwarsa',
            SubscriptionStatus::Cancelled => 'Dibatalkan',
        };

        $statusColor = match ($subscription->status) {
            SubscriptionStatus::Pending => 'warning',
            SubscriptionStatus::Paid => 'success',
            SubscriptionStatus::Cancelled => 'gray',
            SubscriptionStatus::Failed, SubscriptionStatus::Expired => 'danger',
        };

        $tenant = Filament::getTenant();
        $resolver = app(PaymentGatewayResolver::class);
        $timezone = $tenant instanceof Company ? $resolver->resolveTenantTimezone($tenant) : 'Asia/Jakarta';
        $formattedExpiresAt = $tenant instanceof Company
            ? $resolver->formatDateTimeForCompany($tenant, $subscription->payment_expires_at)
            : ($subscription->payment_expires_at?->copy()->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d M Y, H:i T') ?? '-');

        $months = max(1, (int) $subscription->duration_months);
        $cycleLabel = match (true) {
            $subscription->billing_cycle === 'yearly' || $months === 12 => 'Tahunan (12 Bulan)',
            $subscription->billing_cycle === 'monthly' || $months === 1 => 'Bulanan (1 Bulan)',
            default => "{$months} Bulan",
        };

        $formattedAmount = app(SaasSubscriptionCheckoutService::class)->formatRupiah((string) $subscription->amount);

        $this->latestCheckout = [
            'subscription_id' => (int) $subscription->getKey(),
            'order_number' => $subscription->order_number,
            'item_name' => $itemName,
            'duration_label' => "{$months} Bulan",
            'cycle_label' => $cycleLabel,
            'formatted_amount' => $formattedAmount,
            'status_value' => $subscription->status->value,
            'status_label' => $statusLabel,
            'status_color' => $statusColor,
            'payment_mode' => $paymentMode->value,
            'payment_channel' => $channelSlug,
            'payment_channel_label' => $channelLabel,
            'snap_token' => (string) ($subscription->midtrans_snap_token ?? ''),
            'snap_js_url' => $platformConfig->snapJsUrl,
            'snap_client_key' => (string) ($platformConfig->clientKey ?? ''),
            'payment_url' => (string) ($subscription->payment_url ?? ''),
            'qris_string' => (string) ($subscription->qris_string ?? ''),
            'qris_url' => (string) ($subscription->qris_url ?? ''),
            'va_bank' => strtoupper((string) ($subscription->va_bank ?? '')),
            'va_number' => (string) ($subscription->va_number ?? ''),
            'expires_at_label' => $formattedExpiresAt,
            'expires_at_iso' => $subscription->payment_expires_at?->copy()->timezone($timezone)->toIso8601String(),
            'is_expired' => $subscription->payment_expires_at !== null && $subscription->payment_expires_at->isPast(),
            'paid_at_label' => $subscription->paid_at?->copy()->timezone($timezone)->locale('id')->translatedFormat('d M Y, H:i'),
        ];
    }

    /**
     * Hydrate checkout item context from an existing subscription so cancelling returns directly to Step 1 for that item.
     */
    private function hydrateItemContextFromSubscription(SaasSubscription $subscription): void
    {
        if ($subscription->bundle_id !== null) {
            $this->checkoutItemType = 'bundle';
            $this->checkoutItemId = (int) $subscription->bundle_id;
        } elseif (is_array($subscription->module_ids) && isset($subscription->module_ids[0])) {
            $this->checkoutItemType = 'module';
            $this->checkoutItemId = (int) $subscription->module_ids[0];
        }

        $this->checkoutBillingCycle = ($subscription->billing_cycle === 'yearly' || (int) $subscription->duration_months === 12)
            ? 'yearly'
            : 'monthly';

        $channelSlug = (string) ($subscription->payment_channel ?? '');
        if (MidtransCoreChannel::tryFrom($channelSlug) instanceof MidtransCoreChannel) {
            $this->selectedPaymentChannel = $channelSlug;
        }
    }

    /**
     * Resolve a human-readable Indonesian item name for an existing subscription invoice.
     */
    private function resolveSubscriptionItemName(SaasSubscription $subscription): string
    {
        if ($subscription->bundle instanceof SaasBundle) {
            return "Paket {$subscription->bundle->name}";
        }

        $moduleIds = is_array($subscription->module_ids) ? $subscription->module_ids : [];

        if ($moduleIds !== []) {
            $names = SaasModule::query()
                ->whereIn('id', $moduleIds)
                ->pluck('name')
                ->all();

            if ($names !== []) {
                return implode(', ', $names);
            }
        }

        return 'Langganan Modul SaaS';
    }

    /**
     * Resolve the first enabled Direct-to-Channel slug from PlatformPaymentConfigService for Mode B defaults.
     */
    private function resolveDefaultEnabledPaymentChannel(): string
    {
        $configService = app(PlatformPaymentConfigService::class);

        if ($this->selectedPaymentChannel !== '' && $configService->isChannelEnabled($this->selectedPaymentChannel)) {
            return $this->selectedPaymentChannel;
        }

        foreach ($this->paymentChannelGroups as $group) {
            if (isset($group['channels'][0]['value'])) {
                return (string) $group['channels'][0]['value'];
            }
        }

        return '';
    }

    /**
     * Reset all computed Livewire property caches after subscription or entitlement mutations.
     */
    private function resetBillingCaches(): void
    {
        unset(
            $this->billingOverview,
            $this->checkoutPreview,
            $this->cycleComparisonPreviews,
            $this->paymentChannelGroups,
            $this->platformReadiness,
            $this->isPlatformMidtransReady,
            $this->canSubmitCheckout,
            $this->ownedModules,
            $this->availableAddOns,
            $this->availableBundles,
            $this->subscriptionHistory,
        );
    }

    /**
     * Reset promo code input and feedback messages cleanly.
     */
    private function resetPromoCodeState(): void
    {
        $this->promoCodeInput = '';
        $this->appliedPromoCode = null;
        $this->promoFeedbackError = null;
        $this->promoFeedbackSuccess = null;
    }

    /**
     * Re-validate the applied promo code whenever the user switches billing cycle in Mode B Step 1.
     */
    private function revalidateAppliedPromoCode(): void
    {
        $tenant = Filament::getTenant();
        if (! $tenant instanceof Company || $this->checkoutItemType === null || $this->checkoutItemId === null || $this->appliedPromoCode === null) {
            return;
        }

        $basePreview = app(SaasSubscriptionCheckoutService::class)->previewCheckout(
            company: $tenant,
            itemType: $this->checkoutItemType,
            itemId: $this->checkoutItemId,
            billingCycle: $this->checkoutBillingCycle,
            promoCode: null,
        );

        $evaluation = app(SaasPromoCodeService::class)->validateAndCalculate(
            company: $tenant,
            rawCode: $this->appliedPromoCode,
            itemType: $this->checkoutItemType,
            itemId: $this->checkoutItemId,
            billingCycle: $this->checkoutBillingCycle,
            effectiveBaseAmount: (string) $basePreview['effective_base_raw'],
        );

        if (! $evaluation['valid']) {
            $this->appliedPromoCode = null;
            $this->promoFeedbackSuccess = null;
            $this->promoFeedbackError = $evaluation['error'];

            return;
        }

        $this->promoFeedbackError = null;
        $this->promoFeedbackSuccess = "Kode {$evaluation['code']} diterapkan! Hemat {$evaluation['discount_formatted']}.";
    }

    /**
     * Return standard subscription duration options for compatibility checkout modals.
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
