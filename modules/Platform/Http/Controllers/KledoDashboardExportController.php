<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Services\KledoDashboardExportService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Handles RBAC-protected PDF downloads of the filtered Kledo Dashboard executive summary.
 */
class KledoDashboardExportController extends Controller
{
    /**
     * Inject KledoDashboardExportService to render filtered tenant dashboard PDF snapshots.
     */
    public function __construct(
        private readonly KledoDashboardExportService $exportService,
    ) {}

    /**
     * Stream the filtered Dashboard PDF strictly to authenticated tenant users holding ViewFinancialDashboard permission.
     */
    public function exportPdf(Request $request, Company $company): StreamedResponse
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            abort(403);
        }

        if (! $user->is_super_admin && ! $user->canAccessTenant($company)) {
            abort(403);
        }

        if (! $user->hasCompanyPermission($company, CompanyPermission::ViewFinancialDashboard)) {
            abort(403);
        }

        $filters = [
            'period_preset' => $request->query('period_preset'),
            'start_date' => $request->query('start_date'),
            'end_date' => $request->query('end_date'),
            'tag_id' => $request->query('tag_id'),
            'branch_id' => $request->query('branch_id'),
        ];

        return $this->exportService->exportPdf($company, $filters);
    }
}
