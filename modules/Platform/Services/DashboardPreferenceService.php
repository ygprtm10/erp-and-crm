<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Platform\Enums\CompanyPermission;

/**
 * Manages per-user, per-company Kledo Dashboard widget visibility preferences stored in company_user.dashboard_preferences.
 */
class DashboardPreferenceService
{
    public const WIDGET_EXECUTIVE_KPI = 'executive_kpi';

    public const WIDGET_RECEIVABLE_PAYABLE = 'receivable_payable';

    public const WIDGET_CASH_FLOW_CHART = 'cash_flow_chart';

    public const WIDGET_PROFIT_LOSS_CHART = 'profit_loss_chart';

    public const WIDGET_CASH_BANK_BALANCES = 'cash_bank_balances';

    public const WIDGET_DIVISION_BREAKDOWN = 'division_breakdown';

    public const WIDGET_WATCHLIST_ACCOUNTS = 'watchlist_accounts';

    public const WIDGET_OPERATIONAL_ALERTS = 'operational_alerts';

    /**
     * In-memory per-request cache of hidden widget keys keyed by "{companyId}:{userId}".
     *
     * @var array<string, list<string>>
     */
    private array $hiddenWidgetsCache = [];

    /**
     * Return ordered dashboard widget definitions including Indonesian display labels and optional required modules.
     *
     * @return array<string, array{label: string, description: string, module: string|null}>
     */
    public function definitions(): array
    {
        return [
            self::WIDGET_EXECUTIVE_KPI => [
                'label' => 'Ringkasan KPI Utama',
                'description' => '4 kartu ringkas Total Kas & Bank, Penjualan, Biaya & Pembelian, dan Estimasi Laba Bersih.',
                'module' => null,
            ],
            self::WIDGET_RECEIVABLE_PAYABLE => [
                'label' => 'Tagihan Diterima & Dibayar (AR / AP)',
                'description' => 'Kartu Piutang Penjualan dan Utang Pembelian beserta status belum jatuh tempo, jatuh tempo, dan lunas.',
                'module' => null,
            ],
            self::WIDGET_CASH_FLOW_CHART => [
                'label' => 'Grafik Arus Kas',
                'description' => 'Perbandingan Kas Masuk dan Kas Keluar per periode.',
                'module' => null,
            ],
            self::WIDGET_PROFIT_LOSS_CHART => [
                'label' => 'Grafik Laba Rugi',
                'description' => 'Tren Penjualan dibandingkan Biaya & Pembelian per periode.',
                'module' => null,
            ],
            self::WIDGET_CASH_BANK_BALANCES => [
                'label' => 'Saldo Rekening Kas & Bank',
                'description' => 'Daftar saldo berjalan seluruh rekening Kas & Bank aktif (modul Akuntansi).',
                'module' => 'accounting',
            ],
            self::WIDGET_DIVISION_BREAKDOWN => [
                'label' => 'Komposisi Penjualan / Biaya',
                'description' => 'Grafik donat kontribusi penjualan per Tag / Divisi atau rincian biaya terbesar.',
                'module' => null,
            ],
            self::WIDGET_WATCHLIST_ACCOUNTS => [
                'label' => 'Akun Pantauan (Watchlist Account)',
                'description' => 'Ringkasan saldo akun kunci periode terpilih dan tahun berjalan (YTD).',
                'module' => 'accounting',
            ],
            self::WIDGET_OPERATIONAL_ALERTS => [
                'label' => 'Tagihan Jatuh Tempo & Stok Menipis',
                'description' => 'Daftar tagihan jatuh tempo terdekat serta peringatan stok menipis (jika modul Inventori aktif).',
                'module' => null,
            ],
        ];
    }

    /**
     * Return checkbox options for widgets eligible for the given user and company under RBAC and module gating.
     *
     * @return array<string, string>
     */
    public function getAvailableWidgetOptions(User $user, Company $company): array
    {
        if (! $user->hasCompanyPermission($company, CompanyPermission::ViewFinancialDashboard)) {
            return [];
        }

        $options = [];
        foreach ($this->definitions() as $key => $meta) {
            if ($meta['module'] !== null && ! $company->hasActiveModule($meta['module'])) {
                continue;
            }

            $options[$key] = $meta['label'];
        }

        return $options;
    }

    /**
     * Return descriptions for eligible widgets to render informative CheckboxList helper labels.
     *
     * @return array<string, string>
     */
    public function getAvailableWidgetDescriptions(User $user, Company $company): array
    {
        if (! $user->hasCompanyPermission($company, CompanyPermission::ViewFinancialDashboard)) {
            return [];
        }

        $descriptions = [];
        foreach ($this->definitions() as $key => $meta) {
            if ($meta['module'] !== null && ! $company->hasActiveModule($meta['module'])) {
                continue;
            }

            $descriptions[$key] = $meta['description'];
        }

        return $descriptions;
    }

    /**
     * Return all hidden widget keys saved for the given user inside the given company.
     *
     * @return list<string>
     */
    public function getHiddenWidgetKeys(User $user, Company $company): array
    {
        $cacheKey = $this->cacheKey((int) $company->getKey(), (int) $user->getKey());

        if (array_key_exists($cacheKey, $this->hiddenWidgetsCache)) {
            return $this->hiddenWidgetsCache[$cacheKey];
        }

        $raw = DB::table('company_user')
            ->where('company_id', $company->getKey())
            ->where('user_id', $user->getKey())
            ->value('dashboard_preferences');

        $decoded = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
        $hidden = [];

        if (is_array($decoded) && isset($decoded['hidden_widgets']) && is_array($decoded['hidden_widgets'])) {
            $validKeys = array_keys($this->definitions());
            foreach ($decoded['hidden_widgets'] as $candidate) {
                if (is_string($candidate) && in_array($candidate, $validKeys, true)) {
                    $hidden[] = $candidate;
                }
            }
        }

        return $this->hiddenWidgetsCache[$cacheKey] = array_values(array_unique($hidden));
    }

    /**
     * Return the list of currently visible widget keys for the given user and company.
     *
     * @return list<string>
     */
    public function getVisibleWidgetKeys(User $user, Company $company): array
    {
        $availableKeys = array_keys($this->getAvailableWidgetOptions($user, $company));
        $hiddenKeys = $this->getHiddenWidgetKeys($user, $company);

        return array_values(array_diff($availableKeys, $hiddenKeys));
    }

    /**
     * Determine whether a specific dashboard widget should be rendered for the user in the active company.
     */
    public function isWidgetVisible(User $user, Company $company, string $widgetKey): bool
    {
        if (! $user->hasCompanyPermission($company, CompanyPermission::ViewFinancialDashboard)) {
            return false;
        }

        $definitions = $this->definitions();
        if (! array_key_exists($widgetKey, $definitions)) {
            return false;
        }

        $requiredModule = $definitions[$widgetKey]['module'];
        if ($requiredModule !== null && ! $company->hasActiveModule($requiredModule)) {
            return false;
        }

        return ! in_array($widgetKey, $this->getHiddenWidgetKeys($user, $company), true);
    }

    /**
     * Persist the user's selected visible widget keys on company_user.dashboard_preferences for the active company.
     *
     * @param  array<int, string>  $visibleKeys
     */
    public function saveVisibleWidgetKeys(User $user, Company $company, array $visibleKeys): void
    {
        $availableKeys = array_keys($this->getAvailableWidgetOptions($user, $company));
        $normalizedVisible = array_values(array_intersect($availableKeys, $visibleKeys));
        $hiddenKeys = array_values(array_diff($availableKeys, $normalizedVisible));

        /** Preserve hidden state of any module-gated widget not currently active so re-enabling a module keeps prior preference. */
        $existingHidden = $this->getHiddenWidgetKeys($user, $company);
        $unavailableHidden = array_values(array_diff($existingHidden, $availableKeys));
        $finalHidden = array_values(array_unique(array_merge($hiddenKeys, $unavailableHidden)));

        $payload = $finalHidden === []
            ? null
            : json_encode(['hidden_widgets' => $finalHidden], JSON_THROW_ON_ERROR);

        DB::table('company_user')
            ->where('company_id', $company->getKey())
            ->where('user_id', $user->getKey())
            ->update([
                'dashboard_preferences' => $payload,
                'updated_at' => now(),
            ]);

        $cacheKey = $this->cacheKey((int) $company->getKey(), (int) $user->getKey());
        $this->hiddenWidgetsCache[$cacheKey] = $finalHidden;
    }

    /**
     * Clear in-memory cached preferences for one user/company pair or across all entries.
     */
    public function clearCache(?int $companyId = null, ?int $userId = null): void
    {
        if ($companyId === null || $userId === null) {
            $this->hiddenWidgetsCache = [];

            return;
        }

        unset($this->hiddenWidgetsCache["{$companyId}:{$userId}"]);
    }

    /**
     * Build a deterministic per-company, per-user cache key.
     */
    private function cacheKey(int $companyId, int $userId): string
    {
        return "{$companyId}:{$userId}";
    }
}
