<?php

declare(strict_types=1);

namespace Modules\Accounting\Filament\Pages;

use App\Concerns\RequiresModule;
use App\Models\Company;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Modules\Accounting\Services\FinancialReportExportService;
use Modules\Accounting\Services\FinancialReportService;
use Modules\Core\Models\Tag;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Displays Trial Balance, Profit & Loss, Balance Sheet, and Cash Flow reports with PDF/Excel exports.
 *
 * @property-read Schema $form
 */
class FinancialReportPage extends Page
{
    use RequiresCompanyPermission;
    use RequiresModule;

    /**
     * Return the CompanyPermission required to view and export Financial Reports.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageAccounting;
    }

    /**
     * Livewire filter state storing start_date and end_date.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * Currently active report tab identifier.
     */
    public string $activeTab = 'trial_balance';

    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'accounting::filament.pages.financial-report';

    /**
     * The sidebar navigation icon for this page.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBarSquare;

    /**
     * The navigation label shown in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Laporan Keuangan';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Akuntansi & Laporan';

    /**
     * Sort order inside the Akuntansi & Laporan navigation group.
     */
    protected static ?int $navigationSort = 3;

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Laporan Keuangan';

    /**
     * Return the required module slug controlling access to this page.
     */
    public static function requiredModuleSlug(): string
    {
        return 'accounting';
    }

    /**
     * Initialize default current-month date range filters.
     */
    public function mount(): void
    {
        $this->form->fill([
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
            'tag_id' => null,
        ]);
    }

    /**
     * Bind the default schema state path for date range filters.
     */
    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    /**
     * Define the date range and Tag/Division filter schema using native Filament components.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Periode & Filter Laporan')
                    ->columns(3)
                    ->schema([
                        DatePicker::make('start_date')
                            ->label('Tanggal Mulai')
                            ->required(),
                        DatePicker::make('end_date')
                            ->label('Tanggal Selesai')
                            ->required(),
                        Select::make('tag_id')
                            ->label('Tag / Divisi (Laba Rugi & Aging)')
                            ->placeholder('Semua Tag / Gabungan')
                            ->nullable()
                            ->searchable()
                            ->preload()
                            ->options(static fn (): array => Tag::query()
                                ->where('is_active', true)
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all()),
                    ])
                    ->footerActions([
                        Action::make('applyPeriod')
                            ->label('Terapkan Filter')
                            ->icon(Heroicon::OutlinedFunnel)
                            ->color('primary')
                            ->submit('report-period-form'),
                    ])
                    ->footerActionsAlignment(Alignment::End),
            ]);
    }

    /**
     * Expose PDF and Excel (.xlsx) export actions in the Filament page header.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportPdf')
                ->label('Ekspor PDF')
                ->icon(Heroicon::OutlinedDocumentArrowDown)
                ->color('gray')
                ->action(function (): ?StreamedResponse {
                    $tenant = Filament::getTenant();

                    if (! $tenant instanceof Company) {
                        return null;
                    }

                    [$startDate, $endDate] = $this->resolveDateRange();

                    return app(FinancialReportExportService::class)->exportPdf(
                        company: $tenant,
                        reportType: $this->activeTab,
                        startDate: Carbon::parse($startDate),
                        endDate: Carbon::parse($endDate),
                        tagId: $this->resolveSelectedTagId(),
                    );
                }),
            Action::make('exportExcel')
                ->label('Ekspor Excel (.xlsx)')
                ->icon(Heroicon::OutlinedTableCells)
                ->color('primary')
                ->action(function (): ?StreamedResponse {
                    $tenant = Filament::getTenant();

                    if (! $tenant instanceof Company) {
                        return null;
                    }

                    [$startDate, $endDate] = $this->resolveDateRange();

                    return app(FinancialReportExportService::class)->exportExcel(
                        company: $tenant,
                        reportType: $this->activeTab,
                        startDate: Carbon::parse($startDate),
                        endDate: Carbon::parse($endDate),
                        tagId: $this->resolveSelectedTagId(),
                    );
                }),
        ];
    }

    /**
     * Validate filter form state and refresh computed financial reports.
     */
    public function applyFilters(): void
    {
        $this->form->getState();

        unset(
            $this->trialBalanceData,
            $this->profitAndLossData,
            $this->balanceSheetData,
            $this->cashFlowData,
            $this->receivablesAgingData,
            $this->payablesAgingData,
        );
    }

    /**
     * Switch the visible report tab among all 6 financial statements.
     */
    public function setActiveTab(string $tab): void
    {
        if (! in_array($tab, [
            'trial_balance',
            'profit_and_loss',
            'balance_sheet',
            'cash_flow',
            'receivables_aging',
            'payables_aging',
        ], true)) {
            return;
        }

        $this->activeTab = $tab;
    }

    /**
     * Return pre-formatted Trial Balance rows and balance indicator metadata for Blade rendering.
     *
     * @return array{
     *     rows: list<array{code: string, name: string, debit: string, credit: string, ending: string}>,
     *     total_debit: string,
     *     total_credit: string,
     *     badge_label: string,
     *     badge_color: string
     * }
     */
    #[Computed]
    public function trialBalanceData(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'rows' => [],
                'total_debit' => $this->formatRupiah('0.0000'),
                'total_credit' => $this->formatRupiah('0.0000'),
                'badge_label' => 'Seimbang / Balanced',
                'badge_color' => 'success',
            ];
        }

        [$startDate, $endDate] = $this->resolveDateRange();
        $report = app(FinancialReportService::class)->getTrialBalance($tenant, $startDate, $endDate);

        $rows = array_map(fn (array $row): array => [
            'code' => $row['code'],
            'name' => $row['name'],
            'debit' => $this->formatRupiah($row['total_debit']),
            'credit' => $this->formatRupiah($row['total_credit']),
            'ending' => $this->formatRupiah($row['ending_balance']),
        ], $report->rows);

        return [
            'rows' => $rows,
            'total_debit' => $this->formatRupiah($report->totalDebit),
            'total_credit' => $this->formatRupiah($report->totalCredit),
            'badge_label' => $report->isBalanced ? 'Seimbang / Balanced' : 'Tidak Seimbang',
            'badge_color' => $report->isBalanced ? 'success' : 'danger',
        ];
    }

    /**
     * Return pre-formatted Profit & Loss sections, active Tag filter metadata, and net profit summary for Blade rendering.
     *
     * @return array{
     *     revenues: list<array{code: string, name: string, amount: string}>,
     *     expenses: list<array{code: string, name: string, amount: string}>,
     *     total_revenue: string,
     *     total_expense: string,
     *     net_profit: string,
     *     net_color: string,
     *     active_tag_label: string,
     *     active_tag_color: string
     * }
     */
    #[Computed]
    public function profitAndLossData(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'revenues' => [],
                'expenses' => [],
                'total_revenue' => $this->formatRupiah('0.0000'),
                'total_expense' => $this->formatRupiah('0.0000'),
                'net_profit' => $this->formatRupiah('0.0000'),
                'net_color' => 'success',
                'active_tag_label' => 'Semua Tag / Gabungan',
                'active_tag_color' => 'gray',
            ];
        }

        [$startDate, $endDate] = $this->resolveDateRange();
        $selectedTagId = $this->resolveSelectedTagId();
        $selectedTag = $selectedTagId !== null
            ? Tag::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $tenant->getKey())
                ->find($selectedTagId)
            : null;

        $report = app(FinancialReportService::class)->getProfitAndLoss(
            company: $tenant,
            startDate: $startDate,
            endDate: $endDate,
            tagId: $selectedTag?->getKey(),
        );

        $revenues = array_map(fn (array $row): array => [
            'code' => $row['code'],
            'name' => $row['name'],
            'amount' => $this->formatRupiah($row['amount']),
        ], $report->revenues);

        $expenses = array_map(fn (array $row): array => [
            'code' => $row['code'],
            'name' => $row['name'],
            'amount' => $this->formatRupiah($row['amount']),
        ], $report->expenses);

        $isProfit = bccomp($report->netProfit, '0.0000', 4) >= 0;

        return [
            'revenues' => $revenues,
            'expenses' => $expenses,
            'total_revenue' => $this->formatRupiah($report->totalRevenue),
            'total_expense' => $this->formatRupiah($report->totalExpense),
            'net_profit' => $this->formatRupiah($report->netProfit),
            'net_color' => $isProfit ? 'success' : 'danger',
            'active_tag_label' => $selectedTag instanceof Tag ? 'Divisi: '.$selectedTag->name : 'Semua Tag / Gabungan',
            'active_tag_color' => $selectedTag instanceof Tag ? ($selectedTag->color ?: 'primary') : 'gray',
        ];
    }

    /**
     * Return pre-formatted Balance Sheet (Neraca) sections as of end_date for Blade rendering.
     *
     * @return array{
     *     as_of_label: string,
     *     assets: list<array{code: string, name: string, amount: string}>,
     *     liabilities: list<array{code: string, name: string, amount: string}>,
     *     equity: list<array{code: string, name: string, amount: string}>,
     *     total_assets: string,
     *     total_liabilities: string,
     *     total_equity: string,
     *     total_liabilities_and_equity: string,
     *     badge_label: string,
     *     badge_color: string
     * }
     */
    #[Computed]
    public function balanceSheetData(): array
    {
        $tenant = Filament::getTenant();
        [, $endDate] = $this->resolveDateRange();
        $asOfCarbon = Carbon::parse($endDate);

        if (! $tenant instanceof Company) {
            return [
                'as_of_label' => $asOfCarbon->format('d M Y'),
                'assets' => [],
                'liabilities' => [],
                'equity' => [],
                'total_assets' => $this->formatRupiah('0.0000'),
                'total_liabilities' => $this->formatRupiah('0.0000'),
                'total_equity' => $this->formatRupiah('0.0000'),
                'total_liabilities_and_equity' => $this->formatRupiah('0.0000'),
                'badge_label' => 'Seimbang / Balanced',
                'badge_color' => 'success',
            ];
        }

        $report = app(FinancialReportService::class)->getBalanceSheet((int) $tenant->getKey(), $asOfCarbon);

        $formatRows = fn (array $rows): array => array_map(fn (array $row): array => [
            'code' => $row['code'],
            'name' => $row['name'],
            'amount' => $this->formatRupiah($row['amount']),
        ], $rows);

        return [
            'as_of_label' => $asOfCarbon->format('d M Y'),
            'assets' => $formatRows($report['assets']),
            'liabilities' => $formatRows($report['liabilities']),
            'equity' => $formatRows($report['equity']),
            'total_assets' => $this->formatRupiah($report['total_assets']),
            'total_liabilities' => $this->formatRupiah($report['total_liabilities']),
            'total_equity' => $this->formatRupiah($report['total_equity']),
            'total_liabilities_and_equity' => $this->formatRupiah($report['total_liabilities_and_equity']),
            'badge_label' => $report['is_balanced'] ? 'Seimbang / Balanced' : 'Tidak Seimbang',
            'badge_color' => $report['is_balanced'] ? 'success' : 'danger',
        ];
    }

    /**
     * Return pre-formatted Cash Flow Statement (Arus Kas) sections and reconciliation summary for Blade rendering.
     *
     * @return array{
     *     operating_items: list<array{code: string, name: string, amount: string}>,
     *     investing_items: list<array{code: string, name: string, amount: string}>,
     *     financing_items: list<array{code: string, name: string, amount: string}>,
     *     operating_net: string,
     *     investing_net: string,
     *     financing_net: string,
     *     opening_cash: string,
     *     net_change: string,
     *     closing_cash: string,
     *     net_change_color: string,
     *     badge_label: string,
     *     badge_color: string
     * }
     */
    #[Computed]
    public function cashFlowData(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'operating_items' => [],
                'investing_items' => [],
                'financing_items' => [],
                'operating_net' => $this->formatRupiah('0.0000'),
                'investing_net' => $this->formatRupiah('0.0000'),
                'financing_net' => $this->formatRupiah('0.0000'),
                'opening_cash' => $this->formatRupiah('0.0000'),
                'net_change' => $this->formatRupiah('0.0000'),
                'closing_cash' => $this->formatRupiah('0.0000'),
                'net_change_color' => 'success',
                'badge_label' => 'Terekonsiliasi',
                'badge_color' => 'success',
            ];
        }

        [$startDate, $endDate] = $this->resolveDateRange();
        $report = app(FinancialReportService::class)->getCashFlowStatement(
            companyId: (int) $tenant->getKey(),
            startDate: Carbon::parse($startDate),
            endDate: Carbon::parse($endDate),
        );

        $formatItems = fn (array $items): array => array_map(fn (array $row): array => [
            'code' => $row['code'],
            'name' => $row['name'],
            'amount' => $this->formatRupiah($row['amount']),
        ], $items);

        $isPositiveChange = bccomp($report['net_cash_change'], '0.0000', 4) >= 0;

        return [
            'operating_items' => $formatItems($report['operating']['items']),
            'investing_items' => $formatItems($report['investing']['items']),
            'financing_items' => $formatItems($report['financing']['items']),
            'operating_net' => $this->formatRupiah($report['operating']['net_total']),
            'investing_net' => $this->formatRupiah($report['investing']['net_total']),
            'financing_net' => $this->formatRupiah($report['financing']['net_total']),
            'opening_cash' => $this->formatRupiah($report['opening_cash_balance']),
            'net_change' => $this->formatRupiah($report['net_cash_change']),
            'closing_cash' => $this->formatRupiah($report['closing_cash_balance']),
            'net_change_color' => $isPositiveChange ? 'success' : 'danger',
            'badge_label' => $report['is_reconciled'] ? 'Terekonsiliasi' : 'Selisih Rekonsiliasi',
            'badge_color' => $report['is_reconciled'] ? 'success' : 'danger',
        ];
    }

    /**
     * Return pre-formatted 5-bucket Accounts Receivable Aging (Umur Piutang) data for Blade rendering.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function receivablesAgingData(): array
    {
        return $this->formatAgingData(isReceivables: true);
    }

    /**
     * Return pre-formatted 5-bucket Accounts Payable Aging (Umur Utang) data for Blade rendering.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function payablesAgingData(): array
    {
        return $this->formatAgingData(isReceivables: false);
    }

    /**
     * Build formatted AR or AP aging view payload using end_date and optional Tag / Division filter.
     *
     * @return array<string, mixed>
     */
    private function formatAgingData(bool $isReceivables): array
    {
        $tenant = Filament::getTenant();
        [, $endDate] = $this->resolveDateRange();
        $asOfCarbon = Carbon::parse($endDate);
        $selectedTagId = $this->resolveSelectedTagId();

        $selectedTag = $tenant instanceof Company && $selectedTagId !== null
            ? Tag::query()->withoutGlobalScope('company')->where('company_id', $tenant->getKey())->find($selectedTagId)
            : null;

        if (! $tenant instanceof Company) {
            return [
                'as_of_label' => $asOfCarbon->format('d M Y'),
                'active_tag_label' => 'Semua Tag / Gabungan',
                'active_tag_color' => 'gray',
                'rows' => [],
                'totals' => [
                    'current' => $this->formatRupiah('0.0000'),
                    'days_1_30' => $this->formatRupiah('0.0000'),
                    'days_31_60' => $this->formatRupiah('0.0000'),
                    'days_61_90' => $this->formatRupiah('0.0000'),
                    'days_over_90' => $this->formatRupiah('0.0000'),
                    'total' => $this->formatRupiah('0.0000'),
                ],
            ];
        }

        $service = app(FinancialReportService::class);
        $report = $isReceivables
            ? $service->getReceivablesAging($tenant, $asOfCarbon, $selectedTag?->getKey())
            : $service->getPayablesAging($tenant, $asOfCarbon, $selectedTag?->getKey());

        $rows = array_map(fn (array $row): array => [
            'contact_name' => $row['contact_name'],
            'current' => $this->formatRupiah($row['current']),
            'days_1_30' => $this->formatRupiah($row['days_1_30']),
            'days_31_60' => $this->formatRupiah($row['days_31_60']),
            'days_61_90' => $this->formatRupiah($row['days_61_90']),
            'days_over_90' => $this->formatRupiah($row['days_over_90']),
            'total' => $this->formatRupiah($row['total']),
        ], $report['rows']);

        return [
            'as_of_label' => $asOfCarbon->format('d M Y'),
            'active_tag_label' => $selectedTag instanceof Tag ? 'Divisi: '.$selectedTag->name : 'Semua Tag / Gabungan',
            'active_tag_color' => $selectedTag instanceof Tag ? ($selectedTag->color ?: 'primary') : 'gray',
            'rows' => $rows,
            'totals' => [
                'current' => $this->formatRupiah($report['totals']['current']),
                'days_1_30' => $this->formatRupiah($report['totals']['days_1_30']),
                'days_31_60' => $this->formatRupiah($report['totals']['days_31_60']),
                'days_61_90' => $this->formatRupiah($report['totals']['days_61_90']),
                'days_over_90' => $this->formatRupiah($report['totals']['days_over_90']),
                'total' => $this->formatRupiah($report['totals']['total']),
            ],
        ];
    }

    /**
     * Resolve active filter dates with current-month fallbacks.
     *
     * @return array{0: string, 1: string}
     */
    private function resolveDateRange(): array
    {
        $start = (string) ($this->data['start_date'] ?? now()->startOfMonth()->toDateString());
        $end = (string) ($this->data['end_date'] ?? now()->endOfMonth()->toDateString());

        return [$start, $end];
    }

    /**
     * Resolve optional Tag / Division filter ID from the live form state.
     */
    private function resolveSelectedTagId(): ?int
    {
        $raw = $this->data['tag_id'] ?? null;

        if ($raw === null || $raw === '') {
            return null;
        }

        $tagId = (int) $raw;

        return $tagId > 0 ? $tagId : null;
    }

    /**
     * Format a bcmath decimal string as an Indonesian Rupiah display string.
     */
    private function formatRupiah(string $amount): string
    {
        $isNegative = str_starts_with($amount, '-');
        $absolute = $isNegative ? substr($amount, 1) : $amount;
        $formatted = 'Rp '.number_format((float) $absolute, 2, ',', '.');

        return $isNegative ? '-'.$formatted : $formatted;
    }
}
