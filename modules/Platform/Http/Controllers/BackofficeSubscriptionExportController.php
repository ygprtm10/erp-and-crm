<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\SaasSubscriptionExportService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Super Admin HTTP controller streaming OpenSpout .xlsx SaaS revenue reports and Dompdf SUB-... receipts strictly for is_super_admin users.
 */
class BackofficeSubscriptionExportController
{
    /**
     * Inject SaasSubscriptionExportService for Excel and PDF generation.
     */
    public function __construct(
        private readonly SaasSubscriptionExportService $exportService,
    ) {}

    /**
     * Stream an Excel (.xlsx) SaaS revenue report respecting optional status, bundle, promo, and date-range query filters.
     */
    public function exportExcel(Request $request): StreamedResponse
    {
        $this->authorizeSuperAdmin();

        $query = SaasSubscription::query()->withoutGlobalScope('company');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }

        if ($request->filled('bundle_id')) {
            $query->where('bundle_id', (int) $request->query('bundle_id'));
        }

        if ($request->query('has_promo') === '1') {
            $query->whereNotNull('promo_code_id');
        } elseif ($request->query('has_promo') === '0') {
            $query->whereNull('promo_code_id');
        }

        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', (string) $request->query('from'));
        }

        if ($request->filled('until')) {
            $query->whereDate('created_at', '<=', (string) $request->query('until'));
        }

        return $this->exportService->exportRevenueExcel($query);
    }

    /**
     * Stream a Dompdf receipt PDF for a specific SUB-... subscription invoice.
     */
    public function downloadReceiptPdf(int $subscriptionId): StreamedResponse
    {
        $this->authorizeSuperAdmin();

        $subscription = SaasSubscription::query()
            ->withoutGlobalScope('company')
            ->findOrFail($subscriptionId);

        return $this->exportService->downloadReceiptPdf($subscription);
    }

    /**
     * Enforce strict Super Admin authorization before streaming any Backoffice financial export.
     */
    private function authorizeSuperAdmin(): void
    {
        $user = Auth::user();

        if (! $user instanceof User || ! (bool) $user->is_super_admin) {
            abort(403, 'Akses ditolak. Hanya Super Admin yang dapat mengunduh laporan Backoffice.');
        }
    }
}
