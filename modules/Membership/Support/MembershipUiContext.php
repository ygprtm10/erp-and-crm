<?php

declare(strict_types=1);

namespace Modules\Membership\Support;

use App\Models\Company;
use Modules\Platform\Enums\BusinessType;

/**
 * Resolves industry-aware labels, navigation groups, field visibility, and feature gating for the Membership module.
 */
class MembershipUiContext
{
    /**
     * Resolve the normalized BusinessType for the given tenant company with Hybrid fallback.
     */
    public static function resolveBusinessType(?Company $company = null): BusinessType
    {
        if (! $company instanceof Company) {
            return BusinessType::Hybrid;
        }

        $rawType = $company->getAttribute('business_type');

        if ($rawType instanceof BusinessType) {
            return $rawType;
        }

        return BusinessType::tryFrom((string) $rawType) ?? BusinessType::Hybrid;
    }

    /**
     * Determine whether the tenant company operates under the Kost / Hunian industry profile.
     */
    public static function isKost(?Company $company = null): bool
    {
        return self::resolveBusinessType($company) === BusinessType::Kost;
    }

    /**
     * Resolve the sidebar navigation group for all Membership resources and pages.
     */
    public static function navigationGroup(?Company $company = null): string
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Kost => 'Manajemen Kost',
            BusinessType::Gym => 'Membership Gym',
            BusinessType::Bimbel => 'Akademik & Siswa',
            default => 'Membership',
        };
    }

    /**
     * Resolve the sidebar navigation label for MembershipPlanResource.
     */
    public static function packageNavigationLabel(?Company $company = null): string
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Kost => 'Tipe & Tarif Kamar',
            BusinessType::Gym => 'Paket Membership',
            BusinessType::Bimbel => 'Program & Paket Bimbel',
            default => 'Paket Membership',
        };
    }

    /**
     * Resolve the singular model label for MembershipPlanResource.
     */
    public static function packageModelLabel(?Company $company = null): string
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Kost => 'Tipe Kamar',
            BusinessType::Gym => 'Paket Membership',
            BusinessType::Bimbel => 'Program Bimbel',
            default => 'Paket Membership',
        };
    }

    /**
     * Resolve the sidebar navigation label for MemberSubscriptionResource.
     */
    public static function subscriptionNavigationLabel(?Company $company = null): string
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Kost => 'Penghuni & Sewa',
            BusinessType::Gym => 'Member Aktif',
            BusinessType::Bimbel => 'Siswa Terdaftar',
            default => 'Langganan Member',
        };
    }

    /**
     * Resolve the singular model label for MemberSubscriptionResource.
     */
    public static function subscriptionModelLabel(?Company $company = null): string
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Kost => 'Penghuni',
            BusinessType::Gym => 'Member',
            BusinessType::Bimbel => 'Siswa',
            default => 'Langganan Member',
        };
    }

    /**
     * Determine whether frontdesk check-in counter and check-in history features are enabled for this tenant.
     */
    public static function showCheckInFeatures(?Company $company = null): bool
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Kost => false,
            BusinessType::Gym, BusinessType::Bimbel => true,
            default => true,
        };
    }

    /**
     * Resolve the sidebar navigation label and title for MembershipCheckInPage.
     */
    public static function checkInPageNavigationLabel(?Company $company = null): string
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Kost => 'Meja Check-In',
            BusinessType::Gym => 'Meja Check-In Gym',
            BusinessType::Bimbel => 'Absensi Pertemuan',
            default => 'Meja Check-In Member',
        };
    }

    /**
     * Resolve the sidebar navigation label and title for MemberCheckInResource.
     */
    public static function checkInLogNavigationLabel(?Company $company = null): string
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Kost => 'Riwayat Check-In',
            BusinessType::Gym => 'Riwayat Check-In',
            BusinessType::Bimbel => 'Riwayat Absensi',
            default => 'Riwayat Check-In',
        };
    }

    /**
     * Determine whether the unit / room / class column and input field should be visible.
     */
    public static function showUnitField(?Company $company = null): bool
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Gym => false,
            BusinessType::Kost, BusinessType::Bimbel => true,
            default => true,
        };
    }

    /**
     * Resolve the display label for the unit / room / class field and table column.
     */
    public static function unitFieldLabel(?Company $company = null): string
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Kost => 'Nomor Kamar',
            BusinessType::Bimbel => 'Kelas / Program',
            default => 'Unit / Kamar / Kelas',
        };
    }

    /**
     * Resolve the placeholder text for the unit / room / class input field.
     */
    public static function unitFieldPlaceholder(?Company $company = null): string
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Kost => 'Contoh: Kamar A-03',
            BusinessType::Gym => '',
            BusinessType::Bimbel => 'Contoh: Kelas 12 IPA - A',
            default => 'Contoh: Kamar 101 / Kelas A',
        };
    }

    /**
     * Determine whether the remaining quota column should be visible in subscription tables.
     */
    public static function showQuotaColumn(?Company $company = null): bool
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Kost => false,
            BusinessType::Gym, BusinessType::Bimbel => true,
            default => true,
        };
    }

    /**
     * Resolve the display label for the remaining quota / sessions column.
     */
    public static function quotaLabel(?Company $company = null): string
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Bimbel => 'Sisa Pertemuan',
            default => 'Sisa Kuota',
        };
    }

    /**
     * Resolve the primary registration header action label on ListMemberSubscriptions.
     */
    public static function registerActionLabel(?Company $company = null): string
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Kost => 'Tambah Penghuni Baru',
            BusinessType::Gym => 'Daftar Member Baru',
            BusinessType::Bimbel => 'Daftarkan Siswa Baru',
            default => 'Daftar Member Baru',
        };
    }

    /**
     * Resolve the contact name label displayed in subscription tables, infolists, and modals.
     */
    public static function memberContactLabel(?Company $company = null): string
    {
        return match (self::resolveBusinessType($company)) {
            BusinessType::Kost => 'Nama Penghuni',
            BusinessType::Gym => 'Nama Member',
            BusinessType::Bimbel => 'Nama Siswa',
            default => 'Nama Member',
        };
    }
}

