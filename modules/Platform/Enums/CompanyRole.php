<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Defines fixed per-tenant staff roles with localized labels, badge colors, descriptions, and granted permissions.
 */
enum CompanyRole: string
{
    case Owner = 'owner';
    case FinanceAdmin = 'finance_admin';
    case WarehouseStaff = 'warehouse_staff';
    case Cashier = 'cashier';

    /**
     * Return the Indonesian display label for this company role.
     */
    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Pemilik Usaha',
            self::FinanceAdmin => 'Admin Keuangan',
            self::WarehouseStaff => 'Staf Gudang',
            self::Cashier => 'Kasir',
        };
    }

    /**
     * Return a concise description of access boundaries for staff assignment forms.
     */
    public function description(): string
    {
        return match ($this) {
            self::Owner => 'Akses penuh ke seluruh fitur operasional, laporan keuangan, pengaturan perusahaan, langganan modul, dan manajemen staf.',
            self::FinanceAdmin => 'Mengelola dashboard keuangan, penjualan & tagihan berulang, pembelian & pembayaran utang, biaya, kas & bank, akuntansi, laporan keuangan, dan tag.',
            self::WarehouseStaff => 'Mengelola stok & inventori, katalog produk/cabang, pesanan pembelian & penerimaan tagihan pembelian (tanpa pelunasan utang), dan kontak.',
            self::Cashier => 'Mengoperasikan Kasir POS, shift kasir, tagihan penjualan dasar, verifikasi pembayaran, dan daftar kontak tanpa akses laporan keuangan.',
        };
    }

    /**
     * Return the semantic Filament badge color for this company role.
     */
    public function color(): string
    {
        return match ($this) {
            self::Owner => 'primary',
            self::FinanceAdmin => 'success',
            self::WarehouseStaff => 'warning',
            self::Cashier => 'info',
        };
    }

    /**
     * Return all CompanyPermission cases granted to this role.
     *
     * @return list<CompanyPermission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner => CompanyPermission::cases(),
            self::FinanceAdmin => [
                CompanyPermission::ViewFinancialDashboard,
                CompanyPermission::ViewPosShifts,
                CompanyPermission::ManageSalesBasic,
                CompanyPermission::ManageSalesAdvanced,
                CompanyPermission::ManagePurchasing,
                CompanyPermission::RecordPurchasePayments,
                CompanyPermission::ManageExpenses,
                CompanyPermission::ManageCashBank,
                CompanyPermission::ManageAccounting,
                CompanyPermission::ManageCatalog,
                CompanyPermission::ManageContacts,
                CompanyPermission::ManageTags,
            ],
            self::WarehouseStaff => [
                CompanyPermission::ManagePurchasing,
                CompanyPermission::ManageCatalog,
                CompanyPermission::ManageInventory,
                CompanyPermission::ManageContacts,
            ],
            self::Cashier => [
                CompanyPermission::AccessPos,
                CompanyPermission::ViewPosShifts,
                CompanyPermission::ManageSalesBasic,
                CompanyPermission::ManageContacts,
            ],
        };
    }

    /**
     * Determine whether this role grants the specified CompanyPermission.
     */
    public function hasPermission(CompanyPermission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /**
     * Return role options formatted for Filament Select components.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $role) {
            $options[$role->value] = $role->label();
        }

        return $options;
    }

    /**
     * Return role descriptions formatted for Filament Radio or helper UI components.
     *
     * @return array<string, string>
     */
    public static function descriptions(): array
    {
        $descriptions = [];
        foreach (self::cases() as $role) {
            $descriptions[$role->value] = $role->description();
        }

        return $descriptions;
    }
}

