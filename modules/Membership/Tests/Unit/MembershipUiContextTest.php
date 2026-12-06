<?php

declare(strict_types=1);

namespace Modules\Membership\Tests\Unit;

use App\Models\Company;
use Modules\Membership\Support\MembershipUiContext;
use Modules\Platform\Enums\BusinessType;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests verifying every industry mapping and null/fallback behavior in MembershipUiContext and BusinessType.
 */
class MembershipUiContextTest extends TestCase
{
    /**
     * Ensure the Kost profile maps all labels, hides check-ins and quota columns, and shows room number fields.
     */
    public function test_resolves_complete_kost_profile_mappings(): void
    {
        $kost = new Company(['business_type' => BusinessType::Kost]);

        $this->assertSame(BusinessType::Kost, MembershipUiContext::resolveBusinessType($kost));
        $this->assertTrue(MembershipUiContext::isKost($kost));
        $this->assertSame('Manajemen Kost', MembershipUiContext::navigationGroup($kost));
        $this->assertSame('Tipe & Tarif Kamar', MembershipUiContext::packageNavigationLabel($kost));
        $this->assertSame('Tipe Kamar', MembershipUiContext::packageModelLabel($kost));
        $this->assertSame('Penghuni & Sewa', MembershipUiContext::subscriptionNavigationLabel($kost));
        $this->assertSame('Penghuni', MembershipUiContext::subscriptionModelLabel($kost));
        $this->assertFalse(MembershipUiContext::showCheckInFeatures($kost));
        $this->assertSame('Meja Check-In', MembershipUiContext::checkInPageNavigationLabel($kost));
        $this->assertSame('Riwayat Check-In', MembershipUiContext::checkInLogNavigationLabel($kost));
        $this->assertTrue(MembershipUiContext::showUnitField($kost));
        $this->assertSame('Nomor Kamar', MembershipUiContext::unitFieldLabel($kost));
        $this->assertSame('Contoh: Kamar A-03', MembershipUiContext::unitFieldPlaceholder($kost));
        $this->assertFalse(MembershipUiContext::showQuotaColumn($kost));
        $this->assertSame('Sisa Kuota', MembershipUiContext::quotaLabel($kost));
        $this->assertSame('Tambah Penghuni Baru', MembershipUiContext::registerActionLabel($kost));
        $this->assertSame('Nama Penghuni', MembershipUiContext::memberContactLabel($kost));
    }

    /**
     * Ensure the Gym profile enables check-ins and quota columns while hiding the unit/room/class field.
     */
    public function test_resolves_complete_gym_profile_mappings(): void
    {
        $gym = new Company(['business_type' => BusinessType::Gym]);

        $this->assertSame(BusinessType::Gym, MembershipUiContext::resolveBusinessType($gym));
        $this->assertFalse(MembershipUiContext::isKost($gym));
        $this->assertSame('Membership Gym', MembershipUiContext::navigationGroup($gym));
        $this->assertSame('Paket Membership', MembershipUiContext::packageNavigationLabel($gym));
        $this->assertSame('Paket Membership', MembershipUiContext::packageModelLabel($gym));
        $this->assertSame('Member Aktif', MembershipUiContext::subscriptionNavigationLabel($gym));
        $this->assertSame('Member', MembershipUiContext::subscriptionModelLabel($gym));
        $this->assertTrue(MembershipUiContext::showCheckInFeatures($gym));
        $this->assertSame('Meja Check-In Gym', MembershipUiContext::checkInPageNavigationLabel($gym));
        $this->assertSame('Riwayat Check-In', MembershipUiContext::checkInLogNavigationLabel($gym));
        $this->assertFalse(MembershipUiContext::showUnitField($gym));
        $this->assertSame('Unit / Kamar / Kelas', MembershipUiContext::unitFieldLabel($gym));
        $this->assertSame('', MembershipUiContext::unitFieldPlaceholder($gym));
        $this->assertTrue(MembershipUiContext::showQuotaColumn($gym));
        $this->assertSame('Sisa Kuota', MembershipUiContext::quotaLabel($gym));
        $this->assertSame('Daftar Member Baru', MembershipUiContext::registerActionLabel($gym));
        $this->assertSame('Nama Member', MembershipUiContext::memberContactLabel($gym));
    }

    /**
     * Ensure the Bimbel profile uses academic terminology across navigation, attendance, class, and session quota labels.
     */
    public function test_resolves_complete_bimbel_profile_mappings(): void
    {
        $bimbel = new Company(['business_type' => BusinessType::Bimbel]);

        $this->assertSame(BusinessType::Bimbel, MembershipUiContext::resolveBusinessType($bimbel));
        $this->assertFalse(MembershipUiContext::isKost($bimbel));
        $this->assertSame('Akademik & Siswa', MembershipUiContext::navigationGroup($bimbel));
        $this->assertSame('Program & Paket Bimbel', MembershipUiContext::packageNavigationLabel($bimbel));
        $this->assertSame('Program Bimbel', MembershipUiContext::packageModelLabel($bimbel));
        $this->assertSame('Siswa Terdaftar', MembershipUiContext::subscriptionNavigationLabel($bimbel));
        $this->assertSame('Siswa', MembershipUiContext::subscriptionModelLabel($bimbel));
        $this->assertTrue(MembershipUiContext::showCheckInFeatures($bimbel));
        $this->assertSame('Absensi Pertemuan', MembershipUiContext::checkInPageNavigationLabel($bimbel));
        $this->assertSame('Riwayat Absensi', MembershipUiContext::checkInLogNavigationLabel($bimbel));
        $this->assertTrue(MembershipUiContext::showUnitField($bimbel));
        $this->assertSame('Kelas / Program', MembershipUiContext::unitFieldLabel($bimbel));
        $this->assertSame('Contoh: Kelas 12 IPA - A', MembershipUiContext::unitFieldPlaceholder($bimbel));
        $this->assertTrue(MembershipUiContext::showQuotaColumn($bimbel));
        $this->assertSame('Sisa Pertemuan', MembershipUiContext::quotaLabel($bimbel));
        $this->assertSame('Daftarkan Siswa Baru', MembershipUiContext::registerActionLabel($bimbel));
        $this->assertSame('Nama Siswa', MembershipUiContext::memberContactLabel($bimbel));
    }

    /**
     * Ensure Hybrid, non-specialized profiles, and null tenant context safely resolve to the neutral default profile.
     */
    public function test_resolves_neutral_defaults_for_hybrid_other_profiles_and_null_tenant(): void
    {
        $candidates = [
            null,
            new Company(['business_type' => BusinessType::Hybrid]),
            new Company(['business_type' => BusinessType::Retail]),
            new Company(['business_type' => BusinessType::Fnb]),
            new Company(['business_type' => BusinessType::Laundry]),
            new Company(['business_type' => BusinessType::Service]),
            new Company(['business_type' => BusinessType::Office]),
        ];

        foreach ($candidates as $candidate) {
            $this->assertFalse(MembershipUiContext::isKost($candidate));
            $this->assertSame('Membership', MembershipUiContext::navigationGroup($candidate));
            $this->assertSame('Paket Membership', MembershipUiContext::packageNavigationLabel($candidate));
            $this->assertSame('Paket Membership', MembershipUiContext::packageModelLabel($candidate));
            $this->assertSame('Langganan Member', MembershipUiContext::subscriptionNavigationLabel($candidate));
            $this->assertSame('Langganan Member', MembershipUiContext::subscriptionModelLabel($candidate));
            $this->assertTrue(MembershipUiContext::showCheckInFeatures($candidate));
            $this->assertSame('Meja Check-In Member', MembershipUiContext::checkInPageNavigationLabel($candidate));
            $this->assertSame('Riwayat Check-In', MembershipUiContext::checkInLogNavigationLabel($candidate));
            $this->assertTrue(MembershipUiContext::showUnitField($candidate));
            $this->assertSame('Unit / Kamar / Kelas', MembershipUiContext::unitFieldLabel($candidate));
            $this->assertSame('Contoh: Kamar 101 / Kelas A', MembershipUiContext::unitFieldPlaceholder($candidate));
            $this->assertTrue(MembershipUiContext::showQuotaColumn($candidate));
            $this->assertSame('Sisa Kuota', MembershipUiContext::quotaLabel($candidate));
            $this->assertSame('Daftar Member Baru', MembershipUiContext::registerActionLabel($candidate));
            $this->assertSame('Nama Member', MembershipUiContext::memberContactLabel($candidate));
        }

        $this->assertSame(BusinessType::Hybrid, MembershipUiContext::resolveBusinessType(null));
    }

    /**
     * Ensure BusinessType enum exposes all nine industry cases with Indonesian labels and semantic badge colors.
     */
    public function test_business_type_enum_exposes_all_cases_labels_colors_and_options(): void
    {
        $expectedValues = ['retail', 'fnb', 'laundry', 'kost', 'gym', 'bimbel', 'service', 'office', 'hybrid'];

        $this->assertSame($expectedValues, BusinessType::values());
        $this->assertCount(9, BusinessType::options());

        foreach (BusinessType::cases() as $case) {
            $this->assertNotSame('', $case->label());
            $this->assertNotSame('', $case->color());
            $this->assertSame($case->label(), BusinessType::options()[$case->value]);
        }

        $this->assertSame('Kost / Hunian', BusinessType::Kost->label());
        $this->assertSame('Gym / Fitness', BusinessType::Gym->label());
        $this->assertSame('Bimbel / Kursus', BusinessType::Bimbel->label());
        $this->assertSame('Hybrid / Multi-Usaha', BusinessType::Hybrid->label());
    }
}

