<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Widgets;

use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Filament\Tenant\Pages\ActiveModulesPage;

/**
 * Displays real-time free trial status and upgrade call-to-action at the top of the tenant Dashboard.
 */
class TrialStatusBannerWidget extends Widget
{
    /**
     * Position this banner above all other dashboard widgets.
     */
    protected static ?int $sort = -20;

    /**
     * Render immediately with the initial dashboard request without lazy placeholder flicker.
     */
    protected static ?bool $isLazyLoaded = false;

    /**
     * Span the full width of the dashboard grid.
     *
     * @var int|string|array<string, int|null>
     */
    protected int|string|array $columnSpan = 'full';

    /**
     * The pure Filament 5 Blade view for this widget.
     *
     * @var view-string
     */
    protected string $view = 'platform::filament.widgets.trial-status-banner';

    /**
     * Restrict banner visibility to active/expired trial companies and roles permitted to view billing or executive finance info.
     */
    public static function canView(): bool
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        if (! $tenant instanceof Company || ! $user instanceof User) {
            return false;
        }

        if (! $tenant->isOnActiveTrial() && ! $tenant->hasExpiredTrial()) {
            return false;
        }

        return $user->hasCompanyPermission($tenant, CompanyPermission::ManageCompanySettings)
            || $user->hasCompanyPermission($tenant, CompanyPermission::ViewFinancialDashboard);
    }

    /**
     * Prepare pre-formatted state, badge colors, copy, and RBAC-gated billing CTA for the Blade view.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        if (! $tenant instanceof Company || ! $user instanceof User) {
            return ['shouldRender' => false];
        }

        $canManageBilling = $user->hasCompanyPermission($tenant, CompanyPermission::ManageCompanySettings);
        $upgradeUrl = $canManageBilling ? ActiveModulesPage::getUrl(['tenant' => $tenant]) : null;
        $isActiveTrial = $tenant->isOnActiveTrial();
        $daysRemaining = $tenant->trialDaysRemaining();

        if ($isActiveTrial && $daysRemaining > 3) {
            return [
                'shouldRender' => true,
                'icon' => 'heroicon-o-sparkles',
                'badgeColor' => 'info',
                'badgeText' => 'Free Trial Aktif',
                'title' => "Masa Free Trial Aktif — Sisa {$daysRemaining} Hari (Akses Penuh Paket Elite)",
                'description' => 'Seluruh fitur Akuntansi, Inventori, dan Kasir POS aktif selama masa percobaan. Upgrade kapan saja tanpa kehilangan data.',
                'canManageBilling' => $canManageBilling,
                'ctaLabel' => 'Lihat Paket & Upgrade',
                'ctaColor' => 'primary',
                'upgradeUrl' => $upgradeUrl,
            ];
        }

        if ($isActiveTrial) {
            return [
                'shouldRender' => true,
                'icon' => 'heroicon-o-clock',
                'badgeColor' => 'warning',
                'badgeText' => 'Trial Segera Berakhir',
                'title' => "Masa Free Trial Segera Berakhir — Sisa {$daysRemaining} Hari",
                'description' => 'Lakukan upgrade paket sebelum masa trial selesai agar akses Akuntansi, Inventori, dan Kasir POS tetap berjalan tanpa jeda.',
                'canManageBilling' => $canManageBilling,
                'ctaLabel' => 'Upgrade Sekarang',
                'ctaColor' => 'warning',
                'upgradeUrl' => $upgradeUrl,
            ];
        }

        return [
            'shouldRender' => true,
            'icon' => 'heroicon-o-exclamation-triangle',
            'badgeColor' => 'danger',
            'badgeText' => 'Trial Berakhir',
            'title' => 'Masa Free Trial Berakhir — Akun Berjalan di Paket Starter',
            'description' => 'Seluruh data tagihan, kontak, produk, dan riwayat pembukuan Anda tetap tersimpan aman. Upgrade paket kapan saja untuk membuka kembali modul berbayar.',
            'canManageBilling' => $canManageBilling,
            'ctaLabel' => 'Upgrade Paket',
            'ctaColor' => 'primary',
            'upgradeUrl' => $upgradeUrl,
        ];
    }
}

