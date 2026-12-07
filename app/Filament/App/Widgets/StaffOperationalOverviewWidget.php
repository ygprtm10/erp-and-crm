<?php

declare(strict_types=1);

namespace App\Filament\App\Widgets;

use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;
use Modules\Accounting\Services\KledoDashboardMetricsService;
use Modules\Core\Filament\Resources\ContactResource;
use Modules\Core\Filament\Resources\InventoryStockResource;
use Modules\Core\Filament\Resources\ProductResource;
use Modules\Core\Filament\Resources\StockAdjustmentResource;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Enums\CompanyRole;
use Modules\Transaction\Filament\Pages\PosCashierPage;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource;
use Modules\Transaction\Filament\Resources\PosShiftResource;
use Modules\Transaction\Filament\Resources\PurchaseBillResource;
use Modules\Transaction\Filament\Resources\PurchaseOrderResource;

/**
 * Role-tailored operational overview widget for non-financial staff (Cashier & WarehouseStaff) without exposing sensitive company financial data.
 */
class StaffOperationalOverviewWidget extends Widget
{
    protected static ?int $sort = 1;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 'full';

    /**
     * Pure Zero-PHP Filament 5 Blade view for staff operational dashboard cards.
     *
     * @var view-string
     */
    protected string $view = 'filament.app.widgets.staff-operational-overview-widget';

    /**
     * Display strictly to authenticated tenant staff who do not hold ViewFinancialDashboard permission.
     */
    public static function canView(): bool
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        return $tenant instanceof Company
            && $user instanceof User
            && ! $user->hasCompanyPermission($tenant, CompanyPermission::ViewFinancialDashboard);
    }

    /**
     * Prepare role-safe operational summaries (Cashier shift/sales or Warehouse stock/PO counts) and shortcuts for Zero-PHP Blade rendering.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        if (! $tenant instanceof Company || ! $user instanceof User) {
            return [
                'userName' => '',
                'companyName' => '',
                'roleLabel' => '',
                'roleColor' => 'gray',
                'roleDescription' => '',
                'isCashier' => false,
                'isWarehouse' => false,
                'posUrl' => null,
                'cashierMetrics' => null,
                'warehouseMetrics' => null,
                'shortcuts' => [],
            ];
        }

        $role = $user->roleForCompany($tenant) ?? CompanyRole::Cashier;
        $summary = app(KledoDashboardMetricsService::class)->getStaffOperationalSummary($tenant, $user);
        $isCashier = $role === CompanyRole::Cashier;
        $isWarehouse = $role === CompanyRole::WarehouseStaff;
        $posUrl = ($user->hasCompanyPermission($tenant, CompanyPermission::AccessPos) && $tenant->hasActiveModule('pos'))
            ? PosCashierPage::getUrl(panel: 'pos', tenant: $tenant)
            : null;

        $shortcuts = [];

        if ($posUrl !== null) {
            $shortcuts[] = [
                'label' => 'Buka Kasir POS',
                'url' => $posUrl,
                'color' => 'primary',
                'icon' => 'heroicon-o-computer-desktop',
            ];
        }

        if ($user->hasCompanyPermission($tenant, CompanyPermission::ManageSalesBasic)) {
            $shortcuts[] = [
                'label' => 'Tagihan Penjualan',
                'url' => OrderResource::getUrl('index', ['tenant' => $tenant]),
                'color' => 'gray',
                'icon' => 'heroicon-o-document-text',
            ];
            $shortcuts[] = [
                'label' => 'Verifikasi Pembayaran',
                'url' => PaymentVerificationResource::getUrl('index', ['tenant' => $tenant]),
                'color' => 'gray',
                'icon' => 'heroicon-o-shield-check',
            ];
        }

        if ($user->hasCompanyPermission($tenant, CompanyPermission::ViewPosShifts) && $tenant->hasActiveModule('pos')) {
            $shortcuts[] = [
                'label' => 'Shift Kasir',
                'url' => PosShiftResource::getUrl('index', ['tenant' => $tenant]),
                'color' => 'gray',
                'icon' => 'heroicon-o-clock',
            ];
        }

        if ($user->hasCompanyPermission($tenant, CompanyPermission::ManageInventory) && $tenant->hasActiveModule('inventory')) {
            $shortcuts[] = [
                'label' => 'Stok & Inventori',
                'url' => InventoryStockResource::getUrl('index', ['tenant' => $tenant]),
                'color' => 'primary',
                'icon' => 'heroicon-o-archive-box',
            ];
            $shortcuts[] = [
                'label' => 'Penyesuaian Stok',
                'url' => StockAdjustmentResource::getUrl('create', ['tenant' => $tenant]),
                'color' => 'gray',
                'icon' => 'heroicon-o-adjustments-vertical',
            ];
        }

        if ($user->hasCompanyPermission($tenant, CompanyPermission::ManagePurchasing)) {
            $shortcuts[] = [
                'label' => 'Pesanan Pembelian',
                'url' => PurchaseOrderResource::getUrl('index', ['tenant' => $tenant]),
                'color' => 'gray',
                'icon' => 'heroicon-o-clipboard-document-list',
            ];
            $shortcuts[] = [
                'label' => 'Tagihan Pembelian',
                'url' => PurchaseBillResource::getUrl('index', ['tenant' => $tenant]),
                'color' => 'gray',
                'icon' => 'heroicon-o-document-check',
            ];
        }

        if ($user->hasCompanyPermission($tenant, CompanyPermission::ManageCatalog)) {
            $shortcuts[] = [
                'label' => 'Produk & Jasa',
                'url' => ProductResource::getUrl('index', ['tenant' => $tenant]),
                'color' => 'gray',
                'icon' => 'heroicon-o-shopping-bag',
            ];
        }

        if ($user->hasCompanyPermission($tenant, CompanyPermission::ManageContacts)) {
            $shortcuts[] = [
                'label' => 'Kontak',
                'url' => ContactResource::getUrl('index', ['tenant' => $tenant]),
                'color' => 'gray',
                'icon' => 'heroicon-o-users',
            ];
        }

        return [
            'userName' => $user->name,
            'companyName' => $tenant->name,
            'roleLabel' => $role->label(),
            'roleColor' => $role->color(),
            'roleDescription' => $role->description(),
            'isCashier' => $isCashier,
            'isWarehouse' => $isWarehouse,
            'posUrl' => $posUrl,
            'cashierMetrics' => $isCashier ? $summary['cashier_metrics'] : null,
            'warehouseMetrics' => $isWarehouse ? $summary['warehouse_metrics'] : null,
            'shortcuts' => $shortcuts,
        ];
    }
}
