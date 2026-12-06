<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Widgets;

use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Filament\Resources\ProductResource;
use Modules\Core\Models\Product;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Filament\Tenant\Pages\CompanySettingsPage;
use Modules\Platform\Filament\Tenant\Resources\TenantBankAccountResource;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Models\Order;

/**
 * Interactive Owner onboarding checklist dynamically evaluating 4 setup milestones from live tenant data.
 */
class OnboardingChecklistWidget extends Widget
{
    /**
     * Position directly beneath TrialStatusBannerWidget and above financial KPI widgets.
     */
    protected static ?int $sort = -10;

    /**
     * Render immediately without lazy loading delay.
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
    protected string $view = 'platform::filament.widgets.onboarding-checklist';

    /**
     * Tracks immediate dismissal within the active Livewire component lifecycle.
     */
    public bool $isDismissed = false;

    /**
     * Display only to Owners (ManageCompanySettings) while onboarding is undismissed and not yet 100% complete.
     */
    public static function canView(): bool
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        if (! $tenant instanceof Company || ! $user instanceof User) {
            return false;
        }

        if (! $user->hasCompanyPermission($tenant, CompanyPermission::ManageCompanySettings)) {
            return false;
        }

        $settings = static::resolveCompanySettings($tenant);

        if ($settings?->onboarding_dismissed_at !== null) {
            return false;
        }

        $steps = static::evaluateSteps($tenant, $settings);
        $completedCount = count(array_filter($steps, static fn (array $step): bool => $step['completed']));

        return $completedCount < count($steps);
    }

    /**
     * Persist onboarding dismissal on company_settings so the checklist no longer appears for this company.
     */
    public function dismissOnboarding(): void
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        if (! $tenant instanceof Company || ! $user instanceof User) {
            return;
        }

        if (! $user->hasCompanyPermission($tenant, CompanyPermission::ManageCompanySettings)) {
            return;
        }

        CompanySetting::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $tenant->getKey()],
                ['onboarding_dismissed_at' => now()],
            );

        $this->isDismissed = true;

        Notification::make()
            ->title('Panduan awal disembunyikan.')
            ->body('Anda tetap dapat mengakses seluruh pengaturan kapan saja melalui menu samping.')
            ->success()
            ->send();
    }

    /**
     * Prepare live milestone progress and action URLs for the zero-PHP Blade view.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company || $this->isDismissed) {
            return [
                'shouldRender' => false,
                'steps' => [],
                'completedCount' => 0,
                'totalSteps' => 4,
                'progressPercent' => 0,
                'progressWidthStyle' => 'width: 0%',
                'progressLabel' => '0 dari 4 langkah selesai',
            ];
        }

        $settings = static::resolveCompanySettings($tenant);

        if ($settings?->onboarding_dismissed_at !== null) {
            return [
                'shouldRender' => false,
                'steps' => [],
                'completedCount' => 0,
                'totalSteps' => 4,
                'progressPercent' => 0,
                'progressWidthStyle' => 'width: 0%',
                'progressLabel' => '0 dari 4 langkah selesai',
            ];
        }

        $steps = static::evaluateSteps($tenant, $settings);
        $totalSteps = count($steps);
        $completedCount = count(array_filter($steps, static fn (array $step): bool => $step['completed']));

        if ($completedCount >= $totalSteps) {
            return [
                'shouldRender' => false,
                'steps' => [],
                'completedCount' => $completedCount,
                'totalSteps' => $totalSteps,
                'progressPercent' => 100,
                'progressWidthStyle' => 'width: 100%',
                'progressLabel' => "{$completedCount} dari {$totalSteps} langkah selesai",
            ];
        }

        $progressPercent = (int) round(($completedCount / max(1, $totalSteps)) * 100);

        return [
            'shouldRender' => true,
            'steps' => $steps,
            'completedCount' => $completedCount,
            'totalSteps' => $totalSteps,
            'progressPercent' => $progressPercent,
            'progressWidthStyle' => "width: {$progressPercent}%",
            'progressLabel' => "{$completedCount} dari {$totalSteps} langkah selesai",
        ];
    }

    /**
     * Evaluate all 4 onboarding milestones directly against live tenant database records.
     *
     * @return list<array{
     *     key: string,
     *     title: string,
     *     description: string,
     *     completed: bool,
     *     status_label: string,
     *     status_color: string,
     *     icon: string,
     *     action_label: string,
     *     url: string
     * }>
     */
    public static function evaluateSteps(Company $tenant, ?CompanySetting $settings = null): array
    {
        $resolvedSettings = $settings ?? static::resolveCompanySettings($tenant);
        $companyId = (int) $tenant->getKey();

        $profileCompleted = filled($resolvedSettings?->address) || filled($resolvedSettings?->phone);

        $hasActiveManualMethod = CompanyBankAccount::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->exists();

        $hasConfiguredOwnMidtrans = $resolvedSettings?->payment_gateway_mode === PaymentGatewayMode::OwnMidtrans
            && filled($resolvedSettings->midtrans_server_key)
            && filled($resolvedSettings->midtrans_client_key);

        $paymentCompleted = $hasActiveManualMethod || $hasConfiguredOwnMidtrans;

        $productCompleted = Product::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->exists();

        $orderCompleted = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->exists();

        return [
            [
                'key' => 'profile',
                'title' => 'Lengkapi Profil Perusahaan',
                'description' => 'Isi nomor WhatsApp/telepon atau alamat usaha pada pengaturan perusahaan.',
                'completed' => $profileCompleted,
                'status_label' => $profileCompleted ? 'Selesai' : 'Belum',
                'status_color' => $profileCompleted ? 'success' : 'gray',
                'icon' => $profileCompleted ? 'heroicon-s-check-circle' : 'heroicon-o-building-office-2',
                'action_label' => $profileCompleted ? 'Lihat Pengaturan' : 'Lengkapi Profil',
                'url' => CompanySettingsPage::getUrl(['tenant' => $tenant]),
            ],
            [
                'key' => 'payment',
                'title' => 'Siapkan Metode Pembayaran Pelanggan',
                'description' => 'Tambahkan Rekening Bank / QRIS Statis aktif atau konfigurasikan Midtrans BYOG Anda.',
                'completed' => $paymentCompleted,
                'status_label' => $paymentCompleted ? 'Selesai' : 'Belum',
                'status_color' => $paymentCompleted ? 'success' : 'gray',
                'icon' => $paymentCompleted ? 'heroicon-s-check-circle' : 'heroicon-o-building-library',
                'action_label' => $paymentCompleted ? 'Kelola Pembayaran' : 'Atur Pembayaran',
                'url' => TenantBankAccountResource::getUrl('index', ['tenant' => $tenant]),
            ],
            [
                'key' => 'product',
                'title' => 'Tambah Produk atau Jasa Pertama',
                'description' => 'Daftarkan minimal 1 produk dagang atau layanan jasa pada katalog usaha Anda.',
                'completed' => $productCompleted,
                'status_label' => $productCompleted ? 'Selesai' : 'Belum',
                'status_color' => $productCompleted ? 'success' : 'gray',
                'icon' => $productCompleted ? 'heroicon-s-check-circle' : 'heroicon-o-cube',
                'action_label' => $productCompleted ? 'Lihat Produk' : 'Tambah Produk',
                'url' => ProductResource::getUrl('index', ['tenant' => $tenant]),
            ],
            [
                'key' => 'order',
                'title' => 'Buat Tagihan Penjualan Pertama',
                'description' => 'Buat invoice atau transaksi penjualan pertama untuk menguji alur penagihan Anda.',
                'completed' => $orderCompleted,
                'status_label' => $orderCompleted ? 'Selesai' : 'Belum',
                'status_color' => $orderCompleted ? 'success' : 'gray',
                'icon' => $orderCompleted ? 'heroicon-s-check-circle' : 'heroicon-o-document-text',
                'action_label' => $orderCompleted ? 'Lihat Penjualan' : 'Buat Tagihan',
                'url' => OrderResource::getUrl('index', ['tenant' => $tenant]),
            ],
        ];
    }

    /**
     * Load the tenant's CompanySetting row bypassing the global scope cleanly.
     */
    private static function resolveCompanySettings(Company $tenant): ?CompanySetting
    {
        return CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->first();
    }
}

