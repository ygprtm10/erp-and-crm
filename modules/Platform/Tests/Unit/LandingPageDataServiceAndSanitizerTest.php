<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Unit;

use Modules\Platform\Models\LandingSiteSetting;
use Modules\Platform\Services\LandingPageDataService;
use Modules\Platform\Support\RichTextSanitizer;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests verifying bcmath pricing calculations, Rupiah formatting, WhatsApp URL normalization, and HTML sanitization.
 */
class LandingPageDataServiceAndSanitizerTest extends TestCase
{
    /**
     * Ensure annual 35% discount pricing is computed strictly via bcmath without floating-point drift.
     */
    public function test_calculates_annual_35_percent_discount_with_bcmath_precision(): void
    {
        $service = new LandingPageDataService();

        $proPricing = $service->calculateAnnualDiscountPricing('199000.0000');

        $this->assertSame('199000.0000', $proPricing['monthly_price']);
        $this->assertSame('129350.0000', $proPricing['annual_monthly_price']);
        $this->assertSame('1552200.0000', $proPricing['annual_total_price']);
        $this->assertSame('835800.0000', $proPricing['annual_savings']);

        /** Verify zero edge case remains strictly zero. */
        $zeroPricing = $service->calculateAnnualDiscountPricing('0');
        $this->assertSame('0.0000', $zeroPricing['annual_monthly_price']);
        $this->assertSame('0.0000', $zeroPricing['annual_total_price']);
    }

    /**
     * Ensure Rupiah currency formatting produces locale-accurate thousand separators without float casting.
     */
    public function test_formats_rupiah_strings_cleanly_for_id_and_en_locales(): void
    {
        $service = new LandingPageDataService();

        $this->assertSame('Rp 199.000', $service->formatRupiah('199000.0000', 'id'));
        $this->assertSame('Rp 199,000', $service->formatRupiah('199000.0000', 'en'));
        $this->assertSame('Rp 0', $service->formatRupiah('0.0000', 'id'));
        $this->assertSame('Rp 1.552.200', $service->formatRupiah('1552200.0000', 'id'));
    }

    /**
     * Ensure RichTextSanitizer removes scripts, event handlers, and unsafe URLs while keeping safe editorial markup.
     */
    public function test_rich_text_sanitizer_blocks_xss_and_preserves_safe_formatting(): void
    {
        $dirtyHtml = '<h2>Judul Aman</h2>'
            .'<p onclick="alert(1)">Isi <strong>penting</strong> dengan '
            .'<a href="javascript:alert(2)" target="_blank">tautan berbahaya</a> dan '
            .'<a href="https://example.com" target="_blank">tautan aman</a>.</p>'
            .'<script>window.evil = true;</script>'
            .'<img src="https://example.com/a.png" onerror="alert(3)" alt="Gambar" />';

        $clean = RichTextSanitizer::sanitize($dirtyHtml);

        $this->assertStringContainsString('<h2>Judul Aman</h2>', $clean);
        $this->assertStringContainsString('<strong>penting</strong>', $clean);
        $this->assertStringContainsString('https://example.com', $clean);
        $this->assertStringContainsString('noopener noreferrer', $clean);
        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
    }

    /**
     * Ensure WhatsApp URL normalization converts local Indonesian 08 numbers to 62 format cleanly.
     */
    public function test_landing_site_setting_normalizes_whatsapp_numbers_into_wa_me_links(): void
    {
        $setting = new LandingSiteSetting(['whatsapp_number' => '0812-3456-7890']);

        $this->assertSame('https://wa.me/6281234567890', $setting->whatsappUrl());
        $this->assertSame(
            'https://wa.me/6281234567890?text=Halo%20Tim',
            $setting->whatsappUrl('Halo Tim'),
        );

        $emptySetting = new LandingSiteSetting(['whatsapp_number' => null]);
        $this->assertNull($emptySetting->whatsappUrl());
    }
}

