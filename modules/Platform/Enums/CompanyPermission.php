<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Centralized tenant-scoped RBAC permissions governing Filament resources, pages, actions, POS, and dashboard widgets.
 */
enum CompanyPermission: string
{
    case ViewFinancialDashboard = 'view_financial_dashboard';
    case AccessPos = 'access_pos';
    case ViewPosShifts = 'view_pos_shifts';
    case ManageSalesBasic = 'manage_sales_basic';
    case ManageSalesAdvanced = 'manage_sales_advanced';
    case ManagePurchasing = 'manage_purchasing';
    case RecordPurchasePayments = 'record_purchase_payments';
    case ManageExpenses = 'manage_expenses';
    case ManageCashBank = 'manage_cash_bank';
    case ManageAccounting = 'manage_accounting';
    case ManageCatalog = 'manage_catalog';
    case ManageInventory = 'manage_inventory';
    case ManageContacts = 'manage_contacts';
    case ManageTags = 'manage_tags';
    case ManageCompanySettings = 'manage_company_settings';
    case ManageStaff = 'manage_staff';
}

