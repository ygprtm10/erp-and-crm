<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Platform\Enums\SocialProofCountMode;
use Modules\Platform\Models\Concerns\ClearsLandingCmsCache;

/**
 * Singleton CMS settings model controlling branding, hero copy, social proof counters, contacts, and default SEO.
 *
 * @property int $id
 * @property string $brand_name
 * @property string|null $logo_light_path
 * @property string|null $logo_dark_path
 * @property string|null $favicon_path
 * @property string $app_primary_color
 * @property string $backoffice_primary_color
 * @property string $brand_tagline_id
 * @property string $brand_tagline_en
 * @property bool $social_proof_enabled
 * @property SocialProofCountMode $social_proof_count_mode
 * @property int $social_proof_base_count
 * @property string $social_proof_prefix_id
 * @property string $social_proof_suffix_id
 * @property string $social_proof_prefix_en
 * @property string $social_proof_suffix_en
 * @property string $hero_badge_id
 * @property string $hero_badge_en
 * @property string $hero_title_id
 * @property string $hero_title_en
 * @property string $hero_subtitle_id
 * @property string $hero_subtitle_en
 * @property string $metric_1_value
 * @property string $metric_1_label_id
 * @property string $metric_1_label_en
 * @property string $metric_2_value
 * @property string $metric_2_label_id
 * @property string $metric_2_label_en
 * @property string $metric_3_value
 * @property string $metric_3_label_id
 * @property string $metric_3_label_en
 * @property string|null $whatsapp_number
 * @property string|null $support_email
 * @property string|null $office_address
 * @property string|null $instagram_url
 * @property string|null $linkedin_url
 * @property string|null $youtube_url
 * @property string|null $seo_meta_title_id
 * @property string|null $seo_meta_title_en
 * @property string|null $seo_meta_description_id
 * @property string|null $seo_meta_description_en
 */
class LandingSiteSetting extends Model
{
    use ClearsLandingCmsCache;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'brand_name',
        'logo_light_path',
        'logo_dark_path',
        'favicon_path',
        'app_primary_color',
        'backoffice_primary_color',
        'brand_tagline_id',
        'brand_tagline_en',
        'social_proof_enabled',
        'social_proof_count_mode',
        'social_proof_base_count',
        'social_proof_prefix_id',
        'social_proof_suffix_id',
        'social_proof_prefix_en',
        'social_proof_suffix_en',
        'hero_badge_id',
        'hero_badge_en',
        'hero_title_id',
        'hero_title_en',
        'hero_subtitle_id',
        'hero_subtitle_en',
        'metric_1_value',
        'metric_1_label_id',
        'metric_1_label_en',
        'metric_2_value',
        'metric_2_label_id',
        'metric_2_label_en',
        'metric_3_value',
        'metric_3_label_id',
        'metric_3_label_en',
        'whatsapp_number',
        'support_email',
        'office_address',
        'instagram_url',
        'linkedin_url',
        'youtube_url',
        'seo_meta_title_id',
        'seo_meta_title_en',
        'seo_meta_description_id',
        'seo_meta_description_en',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'social_proof_enabled' => 'boolean',
            'social_proof_count_mode' => SocialProofCountMode::class,
            'social_proof_base_count' => 'integer',
        ];
    }

    /**
     * Return default field values for initializing or falling back when no row exists yet.
     *
     * @return array<string, mixed>
     */
    public static function defaultAttributes(): array
    {
        return [
            'brand_name' => 'NusaERP',
            'logo_light_path' => null,
            'logo_dark_path' => null,
            'favicon_path' => null,
            'app_primary_color' => '#2563EB',
            'backoffice_primary_color' => '#D97706',
            'brand_tagline_id' => 'Software Akuntansi, Penagihan, Stok & Kasir POS untuk UMKM Indonesia',
            'brand_tagline_en' => 'Accounting, Invoicing, Inventory & POS Software for Modern SMEs',
            'social_proof_enabled' => true,
            'social_proof_count_mode' => SocialProofCountMode::Manual->value,
            'social_proof_base_count' => 1500,
            'social_proof_prefix_id' => 'Digunakan',
            'social_proof_suffix_id' => 'Perusahaan & UMKM di Indonesia',
            'social_proof_prefix_en' => 'Trusted by',
            'social_proof_suffix_en' => 'Businesses & SMEs Across Indonesia',
            'hero_badge_id' => 'Gratis 14 Hari • Tanpa Kartu Kredit • Auto COA',
            'hero_badge_en' => '14-Day Free Trial • No Credit Card • Auto COA',
            'hero_title_id' => 'Software Akuntansi, Kasir POS, & Operasional Bisnis Terpadu untuk UMKM',
            'hero_title_en' => 'All-in-One Accounting, POS, & Business Operations Platform for SMEs',
            'hero_subtitle_id' => 'Kelola penagihan penjualan, portal bayar publik /pay dengan Midtrans BYOG & transfer manual, kasir POS, stok multi-gudang, pembelian, hingga laporan Laba Rugi per divisi secara real-time.',
            'hero_subtitle_en' => 'Manage sales invoicing, public /pay checkout with BYOG Midtrans & manual bank transfers, dedicated POS cashier, multi-warehouse inventory, purchasing, and real-time divisional Profit & Loss reports.',
            'metric_1_value' => '14 Hari',
            'metric_1_label_id' => 'Free Trial Tanpa Kartu Kredit',
            'metric_1_label_en' => 'Free Trial Without Credit Card',
            'metric_2_value' => '100%',
            'metric_2_label_id' => 'Dana Langsung ke Rekening Anda (BYOG)',
            'metric_2_label_en' => 'Direct-to-Merchant Settlement (BYOG)',
            'metric_3_value' => 'Real-Time',
            'metric_3_label_id' => 'Laporan Laba Rugi & Multi-Divisi',
            'metric_3_label_en' => 'Real-Time Profit & Loss by Division',
            'whatsapp_number' => '6281234567890',
            'support_email' => 'support@nusaerp.id',
            'office_address' => 'Jl. Sudirman Kav. 45, Jakarta Selatan 12190, Indonesia',
            'instagram_url' => 'https://instagram.com/nusaerp',
            'linkedin_url' => 'https://linkedin.com/company/nusaerp',
            'youtube_url' => 'https://youtube.com/@nusaerp',
            'seo_meta_title_id' => 'NusaERP — Software Akuntansi, Penagihan, Stok & Kasir POS UMKM Indonesia',
            'seo_meta_title_en' => 'NusaERP — Accounting, Invoicing, Inventory & POS Software for SMEs',
            'seo_meta_description_id' => 'Platform akuntansi cloud, penagihan online /pay BYOG Zero Fund Holding, kasir POS, pembelian, stok opname, dan laporan keuangan real-time untuk bisnis & UMKM Indonesia.',
            'seo_meta_description_en' => 'Cloud accounting, Zero Fund Holding /pay invoicing, POS cashier, purchasing, stock opname, and real-time divisional financial reporting for growing SMEs.',
        ];
    }

    /**
     * Resolve or create the singleton site settings row.
     */
    public static function current(): self
    {
        $existing = static::query()->first();

        if ($existing instanceof self) {
            return $existing;
        }

        return static::query()->create(self::defaultAttributes());
    }

    /**
     * Build a normalized WhatsApp wa.me URL from the configured phone number.
     */
    public function whatsappUrl(?string $prefilledMessage = null): ?string
    {
        if (! is_string($this->whatsapp_number) || trim($this->whatsapp_number) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $this->whatsapp_number);

        if (! is_string($digits) || $digits === '') {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        $url = 'https://wa.me/'.$digits;

        if (is_string($prefilledMessage) && trim($prefilledMessage) !== '') {
            $url .= '?text='.rawurlencode($prefilledMessage);
        }

        return $url;
    }
}

