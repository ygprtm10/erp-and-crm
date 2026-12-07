<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use Illuminate\Support\Facades\Storage;

/**
 * Resolves tenant company logos safely for Filament avatars, public /pay pages, DomPDF documents, and thermal POS receipts.
 */
class CompanyLogoService
{
    /**
     * Strictly allowed raster image MIME types for safe HTML/DomPDF embedding (SVG excluded to prevent XSS).
     *
     * @var list<string>
     */
    private const ALLOWED_PDF_MIMES = [
        'image/png',
        'image/jpeg',
    ];

    /**
     * Return the public URL of the tenant company's logo when the physical file exists on disk 'public', or null otherwise.
     */
    public function getPublicUrl(Company $company): ?string
    {
        $path = $this->normalizePath($company->logo_path);

        if ($path === null || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }

    /**
     * Read the tenant company's logo from local public storage and return a safe Base64 Data URI for DomPDF/POS rendering.
     */
    public function getPdfDataUri(Company $company): ?string
    {
        $path = $this->normalizePath($company->logo_path);

        if ($path === null || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        $binary = Storage::disk('public')->get($path);

        if (! is_string($binary) || $binary === '') {
            return null;
        }

        $mime = $this->detectSafeRasterMime($binary);

        if ($mime === null) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($binary);
    }

    /**
     * Persist a new company logo path on the companies table and safely delete any replaced or cleared prior logo file.
     */
    public function updateCompanyLogo(Company $company, ?string $newLogoPath): void
    {
        $previousPath = $this->normalizePath($company->logo_path);
        $nextPath = $this->normalizePath($newLogoPath);

        if ($previousPath === $nextPath) {
            return;
        }

        $company->forceFill(['logo_path' => $nextPath])->save();

        if ($previousPath !== null) {
            $expectedPrefix = "company-logos/{$company->getKey()}/";

            if (str_starts_with($previousPath, $expectedPrefix) && Storage::disk('public')->exists($previousPath)) {
                Storage::disk('public')->delete($previousPath);
            }
        }
    }

    /**
     * Normalize and validate a relative logo storage path, rejecting directory traversal attempts.
     */
    private function normalizePath(?string $path): ?string
    {
        if (! is_string($path)) {
            return null;
        }

        $trimmed = ltrim(trim($path), '/');

        if ($trimmed === '' || str_contains($trimmed, '..')) {
            return null;
        }

        return $trimmed;
    }

    /**
     * Detect and validate the actual binary image MIME type strictly against allowed PNG/JPEG types.
     */
    private function detectSafeRasterMime(string $binary): ?string
    {
        $info = @getimagesizefromstring($binary);
        $mime = is_array($info) && isset($info['mime']) ? strtolower((string) $info['mime']) : null;

        if ($mime !== null && in_array($mime, self::ALLOWED_PDF_MIMES, true)) {
            return $mime;
        }

        return null;
    }
}
