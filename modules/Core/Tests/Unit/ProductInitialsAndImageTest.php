<?php

declare(strict_types=1);

namespace Modules\Core\Tests\Unit;

use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\Product;
use Tests\TestCase;

/**
 * Unit tests verifying Product::getInitials() and Product::getImageUrl() formatting and fallbacks.
 */
class ProductInitialsAndImageTest extends TestCase
{
    /**
     * Ensure multi-word product names extract the uppercase first letters of the first two words.
     */
    public function test_get_initials_extracts_first_letters_of_first_two_words(): void
    {
        /** Arrange products with two or more words. */
        $kopi = new Product(['name' => 'Kopi Arabika 250g']);
        $beras = new Product(['name' => 'Beras Pandan Wangi']);

        /** Assert exact two-letter uppercase initials. */
        $this->assertSame('KA', $kopi->getInitials());
        $this->assertSame('BP', $beras->getInitials());
    }

    /**
     * Ensure single-word product names take the first two uppercase alphanumeric characters.
     */
    public function test_get_initials_extracts_first_two_letters_for_single_word_name(): void
    {
        /** Arrange single-word product names including a one-character edge case. */
        $susu = new Product(['name' => 'Susu']);
        $singleChar = new Product(['name' => 'x']);

        /** Assert uppercase substrings. */
        $this->assertSame('SU', $susu->getInitials());
        $this->assertSame('X', $singleChar->getInitials());
    }

    /**
     * Ensure leading/trailing symbols and repeated spaces are stripped cleanly before extracting initials.
     */
    public function test_get_initials_strips_symbols_and_extra_whitespace(): void
    {
        /** Arrange a product name wrapped in punctuation and multiple spaces. */
        $product = new Product(['name' => '  - Teh  Botol ']);

        /** Assert non-alphanumeric noise does not corrupt the initials. */
        $this->assertSame('TB', $product->getInitials());
    }

    /**
     * Ensure empty or symbol-only names fall back cleanly to PR.
     */
    public function test_get_initials_falls_back_to_pr_when_name_is_empty_or_symbols_only(): void
    {
        /** Arrange empty, whitespace, and punctuation-only product names. */
        $empty = new Product(['name' => '']);
        $spaces = new Product(['name' => '    ']);
        $symbols = new Product(['name' => '--- / ***']);

        /** Assert PR fallback for all invalid names. */
        $this->assertSame('PR', $empty->getInitials());
        $this->assertSame('PR', $spaces->getInitials());
        $this->assertSame('PR', $symbols->getInitials());
    }

    /**
     * Ensure getImageUrl returns null when image_path is blank and returns the public disk URL otherwise.
     */
    public function test_get_image_url_returns_null_when_unset_and_public_disk_url_when_present(): void
    {
        /** Arrange fake public storage disk and product instances with and without image_path. */
        Storage::fake('public');

        $withoutImage = new Product(['name' => 'Kopi', 'image_path' => null]);
        $blankImage = new Product(['name' => 'Kopi', 'image_path' => '   ']);
        $withImage = new Product(['name' => 'Kopi', 'image_path' => 'products/kopi.jpg']);

        /** Assert null fallback and resolved public storage URL. */
        $this->assertNull($withoutImage->getImageUrl());
        $this->assertNull($blankImage->getImageUrl());
        $this->assertSame(Storage::disk('public')->url('products/kopi.jpg'), $withImage->getImageUrl());
    }
}

