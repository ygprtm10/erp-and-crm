<?php

declare(strict_types=1);

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Modules\Accounting\Services\FinancialReportExportService;
use Modules\Core\Models\Tag;
use Modules\Platform\Enums\CompanyPermission;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Handles RBAC- and module-protected HTTP downloads of Accounting financial reports in PDF and Excel (.xlsx) formats.
 */
class FinancialReportExportController extends Controller
{
    /**
     * Supported report type identifiers matching FinancialReportPage tabs.
     *
     * @var list<string>
     */
    private const ALLOWED_REPORTS = [
        'trial_balance',
        'profit_and_loss',
        'profit_loss',
        'balance_sheet',
        'cash_flow',
        'receivables_aging',
        'payables_aging',
    ];

    /**
     * Inject FinancialReportExportService to render consistent bcmath statements.
     */
    public function __construct(
        private readonly FinancialReportExportService $exportService,
    ) {}

    /**
     * Stream a PDF export for the requested financial statement while enforcing tenant, module, and RBAC guards.
     */
    public function exportPdf(Request $request, Company $company): StreamedResponse
    {
        $this->authorizeAccountingExport($company);

        [$reportType, $startDate, $endDate, $tagId] = $this->resolveExportParameters($request, $company);

        return $this->exportService->exportPdf(
            company: $company,
            reportType: $reportType,
            startDate: $startDate,
            endDate: $endDate,
            tagId: $tagId,
        );
    }

    /**
     * Stream an Excel (.xlsx) export for the requested financial statement while enforcing tenant, module, and RBAC guards.
     */
    public function exportExcel(Request $request, Company $company): StreamedResponse
    {
        $this->authorizeAccountingExport($company);

        [$reportType, $startDate, $endDate, $tagId] = $this->resolveExportParameters($request, $company);

        return $this->exportService->exportExcel(
            company: $company,
            reportType: $reportType,
            startDate: $startDate,
            endDate: $endDate,
            tagId: $tagId,
        );
    }

    /**
     * Enforce tenant membership, active accounting module subscription, and ManageAccounting permission.
     */
    private function authorizeAccountingExport(Company $company): void
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            abort(403);
        }

        if (! $user->is_super_admin && ! $user->canAccessTenant($company)) {
            abort(403);
        }

        if (! $company->hasActiveModule('accounting')) {
            abort(403);
        }

        if (! $user->hasCompanyPermission($company, CompanyPermission::ManageAccounting)) {
            abort(403);
        }
    }

    /**
     * Validate and normalize report type, date window (or as_of_date cutoff), and tenant-scoped Tag filter.
     *
     * @return array{0: string, 1: Carbon, 2: Carbon, 3: int|null}
     */
    private function resolveExportParameters(Request $request, Company $company): array
    {
        $reportType = trim((string) $request->query('report', 'profit_and_loss'));
        if (! in_array($reportType, self::ALLOWED_REPORTS, true)) {
            abort(422, 'Unsupported financial report type.');
        }

        $startRaw = $request->query('start_date');
        $endRaw = $request->query('as_of_date') ?? $request->query('end_date');

        $startDate = is_string($startRaw) && trim($startRaw) !== ''
            ? Carbon::parse($startRaw)
            : now()->startOfMonth();

        $endDate = is_string($endRaw) && trim($endRaw) !== ''
            ? Carbon::parse($endRaw)
            : now()->endOfMonth();

        $tagId = null;
        $rawTagId = $request->query('tag_id');
        if (is_numeric($rawTagId) && (int) $rawTagId > 0) {
            $candidateId = (int) $rawTagId;
            $belongsToCompany = Tag::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->whereKey($candidateId)
                ->exists();

            if ($belongsToCompany) {
                $tagId = $candidateId;
            }
        }

        return [$reportType, $startDate, $endDate, $tagId];
    }
}

