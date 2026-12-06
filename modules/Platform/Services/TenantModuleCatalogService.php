<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;

/**
 * Prepares pre-formatted module entitlements, bundle catalog, add-on items, and subscription history for tenant UIs.
 */
class TenantModuleCatalogService
{
    /**
     * Build pre-formatted owned modules, available add-ons, active bundles, and subscription history for the company.
     *
     * @return array{
     *     owned: list<array{
     *         module_id: int,
     *         name: string,
     *         slug: string,
     *         status_label: string,
     *         status_color: string,
     *         expires_at_label: string,
     *         formatted_monthly_price: string
     *     }>,
     *     available_addons: list<array{
     *         module_id: int,
     *         name: string,
     *         slug: string,
     *         formatted_monthly_price: string,
     *         required_modules_text: string
     *     }>,
     *     bundles: list<array{
     *         id: int,
     *         slug: string,
     *         name: string,
     *         formatted_monthly_price: string,
     *         formatted_annual_price: string,
     *         module_names_text: string,
     *         module_count: int
     *     }>,
     *     subscriptions: list<array{
     *         id: int,
     *         order_number: string,
     *         item_label: string,
     *         duration_label: string,
     *         formatted_amount: string,
     *         status_label: string,
     *         status_color: string,
     *         is_pending: bool,
     *         payment_mode: string,
     *         payment_channel_label: string,
     *         has_instructions: bool,
     *         payment_url: string|null,
     *         created_at_label: string
     *     }>
     * }
     */
    public function getCatalogForCompany(Company $company): array
    {
        $ownedRecords = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->with('module')
            ->get();

        $ownedModuleIds = $ownedRecords->pluck('module_id')->all();

        $owned = $ownedRecords
            ->filter(static fn (CompanyModule $entitlement): bool => $entitlement->module instanceof SaasModule)
            ->map(function (CompanyModule $entitlement): array {
                $isExpiredByDate = $entitlement->expires_at !== null && $entitlement->expires_at->isPast();
                $effectiveStatus = match (true) {
                    $isExpiredByDate => CompanyModuleStatus::Expired,
                    ! $entitlement->is_active => CompanyModuleStatus::Inactive,
                    $entitlement->is_trial => CompanyModuleStatus::Trial,
                    default => $entitlement->status,
                };

                return [
                    'module_id' => (int) $entitlement->module_id,
                    'name' => $entitlement->module->name,
                    'slug' => $entitlement->module->slug,
                    'status_label' => $this->resolveStatusLabel($effectiveStatus),
                    'status_color' => $this->resolveStatusColor($effectiveStatus),
                    'expires_at_label' => $entitlement->expires_at !== null
                        ? $entitlement->expires_at->format('d M Y')
                        : 'Lifetime',
                    'formatted_monthly_price' => $this->formatRupiah((string) $entitlement->module->monthly_price),
                ];
            })
            ->values()
            ->all();

        $allModules = SaasModule::query()
            ->orderBy('name')
            ->get();

        $moduleNamesBySlug = $allModules->pluck('name', 'slug');
        $moduleNamesById = $allModules->pluck('name', 'id');

        $availableAddons = $allModules
            ->reject(static fn (SaasModule $module): bool => in_array($module->getKey(), $ownedModuleIds, true))
            ->map(function (SaasModule $module) use ($moduleNamesBySlug): array {
                $requiredSlugs = is_array($module->required_modules) ? $module->required_modules : [];
                $requiredNames = array_map(
                    static fn (string $slug): string => (string) ($moduleNamesBySlug->get($slug) ?? $slug),
                    $requiredSlugs,
                );

                return [
                    'module_id' => (int) $module->getKey(),
                    'name' => $module->name,
                    'slug' => $module->slug,
                    'formatted_monthly_price' => $this->formatRupiah((string) $module->monthly_price),
                    'required_modules_text' => $requiredNames !== []
                        ? 'Requires: '.implode(', ', $requiredNames)
                        : 'Standalone add-on',
                ];
            })
            ->values()
            ->all();

        $bundles = SaasBundle::query()
            ->where('is_active', true)
            ->orderBy('monthly_price')
            ->get()
            ->map(function (SaasBundle $bundle) use ($moduleNamesById): array {
                $moduleIds = is_array($bundle->module_ids) ? $bundle->module_ids : [];
                $moduleNames = array_values(array_filter(array_map(
                    static fn (mixed $id): ?string => $moduleNamesById->get((int) $id),
                    $moduleIds,
                )));

                return [
                    'id' => (int) $bundle->getKey(),
                    'slug' => $bundle->slug,
                    'name' => $bundle->name,
                    'formatted_monthly_price' => $this->formatRupiah((string) $bundle->monthly_price),
                    'formatted_annual_price' => $this->formatRupiah((string) $bundle->annual_price),
                    'module_names_text' => $moduleNames !== [] ? implode(', ', $moduleNames) : 'Paket Kustom',
                    'module_count' => count($moduleNames),
                ];
            })
            ->values()
            ->all();

        $subscriptions = SaasSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->with('bundle')
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(function (SaasSubscription $subscription) use ($moduleNamesById): array {
                $itemLabel = $subscription->bundle instanceof SaasBundle
                    ? $subscription->bundle->name
                    : implode(', ', array_values(array_filter(array_map(
                        static fn (mixed $id): string => (string) ($moduleNamesById->get((int) $id) ?? "Modul #{$id}"),
                        is_array($subscription->module_ids) ? $subscription->module_ids : [],
                    ))));

                $months = max(1, (int) $subscription->duration_months);
                $paymentMode = $subscription->payment_mode instanceof MidtransPaymentMode
                    ? $subscription->payment_mode
                    : MidtransPaymentMode::Snap;
                $channelSlug = (string) ($subscription->payment_channel ?? ($paymentMode === MidtransPaymentMode::Snap ? 'snap' : 'qris'));
                $channelEnum = MidtransCoreChannel::tryFrom($channelSlug);
                $channelLabel = $paymentMode === MidtransPaymentMode::Snap
                    ? 'Midtrans Snap'
                    : ($channelEnum?->label() ?? strtoupper($channelSlug));

                $hasInstructions = $subscription->status === SubscriptionStatus::Pending && (
                    filled($subscription->payment_url)
                    || filled($subscription->midtrans_snap_token)
                    || filled($subscription->qris_url)
                    || filled($subscription->qris_string)
                    || filled($subscription->va_number)
                );

                return [
                    'id' => (int) $subscription->getKey(),
                    'order_number' => $subscription->order_number,
                    'item_label' => $itemLabel !== '' ? $itemLabel : 'Langganan SaaS',
                    'duration_label' => "{$months} bln",
                    'formatted_amount' => $this->formatRupiah((string) $subscription->amount),
                    'status_label' => $this->resolveSubscriptionStatusLabel($subscription->status),
                    'status_color' => $this->resolveSubscriptionStatusColor($subscription->status),
                    'is_pending' => $subscription->status === SubscriptionStatus::Pending,
                    'payment_mode' => $paymentMode->value,
                    'payment_channel_label' => $channelLabel,
                    'has_instructions' => $hasInstructions,
                    'payment_url' => $subscription->payment_url,
                    'created_at_label' => $subscription->created_at?->format('d M Y H:i') ?? '-',
                ];
            })
            ->values()
            ->all();

        return [
            'owned' => $owned,
            'available_addons' => $availableAddons,
            'bundles' => $bundles,
            'subscriptions' => $subscriptions,
        ];
    }

    /**
     * Map module entitlement status to a concise UI label.
     */
    private function resolveStatusLabel(CompanyModuleStatus $status): string
    {
        return match ($status) {
            CompanyModuleStatus::Active => 'Active',
            CompanyModuleStatus::Trial => 'Trial',
            CompanyModuleStatus::Expired => 'Expired',
            CompanyModuleStatus::Inactive => 'Inactive',
        };
    }

    /**
     * Map module entitlement status to a Filament semantic badge color.
     */
    private function resolveStatusColor(CompanyModuleStatus $status): string
    {
        return match ($status) {
            CompanyModuleStatus::Active => 'success',
            CompanyModuleStatus::Trial => 'info',
            CompanyModuleStatus::Expired => 'danger',
            CompanyModuleStatus::Inactive => 'gray',
        };
    }

    /**
     * Map SaaS subscription status to a concise display label.
     */
    private function resolveSubscriptionStatusLabel(SubscriptionStatus $status): string
    {
        return match ($status) {
            SubscriptionStatus::Pending => 'Pending',
            SubscriptionStatus::Paid => 'Paid',
            SubscriptionStatus::Failed => 'Failed',
            SubscriptionStatus::Expired => 'Expired',
        };
    }

    /**
     * Map SaaS subscription status to a Filament semantic badge color.
     */
    private function resolveSubscriptionStatusColor(SubscriptionStatus $status): string
    {
        return match ($status) {
            SubscriptionStatus::Pending => 'warning',
            SubscriptionStatus::Paid => 'success',
            SubscriptionStatus::Failed, SubscriptionStatus::Expired => 'danger',
        };
    }

    /**
     * Format a decimal string as an IDR currency display label.
     */
    private function formatRupiah(string $amount): string
    {
        return 'Rp '.number_format((float) $amount, 0, ',', '.');
    }
}
