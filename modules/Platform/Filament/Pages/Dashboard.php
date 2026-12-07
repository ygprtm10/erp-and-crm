<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Pages;

use App\Models\Company;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Modules\Accounting\Filament\Resources\ExpenseResource;
use Modules\Accounting\Services\KledoDashboardMetricsService;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Tag;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Filament\Widgets\OnboardingChecklistWidget;
use Modules\Platform\Filament\Widgets\TrialStatusBannerWidget;
use Modules\Platform\Services\DashboardPreferenceService;
use Modules\Transaction\Filament\Pages\PosCashierPage;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Filament\Resources\PurchaseBillResource;
use Modules\Transaction\Filament\Resources\SalesQuoteResource;

/**
 * Custom Kledo-style multi-tenant Dashboard page with interactive period/division/branch filters, widget customization, and PDF export.
 */
class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    /**
     * Keep navigation label strictly aligned with the existing sidebar hierarchy.
     */
    protected static ?string $navigationLabel = 'Dashboard';

    /**
     * Display the localized Kledo-style Dashboard page title.
     */
    protected static ?string $title = 'Dashboard';

    /**
     * Persist active dashboard filters in session per tenant.
     */
    protected bool $persistsFiltersInSession = true;

    /**
     * Configure a balanced 2-column desktop layout for Kledo Dashboard widgets.
     *
     * @return int|array<string, int|null>
     */
    public function getColumns(): int|array
    {
        return [
            'default' => 1,
            'lg' => 2,
        ];
    }

    /**
     * Render Trial Banner & Onboarding Checklist at the very top, followed by the Filter Bar and Kledo Dashboard widget grid.
     */
    public function content(Schema $schema): Schema
    {
        $topWidgetComponents = $this->getWidgetsSchemaComponents($this->getTopBannerWidgets());

        return $schema
            ->components([
                ...($topWidgetComponents !== [] ? [
                    Grid::make(1)->schema($topWidgetComponents),
                ] : []),
                ...($this->canViewFinancialDashboard() ? [$this->getFiltersFormContentComponent()] : []),
                Grid::make($this->getColumns())
                    ->schema(fn (): array => $this->getWidgetsSchemaComponents($this->getBodyWidgets())),
            ]);
    }

    /**
     * Build the compact single-row interactive Filter Bar for Period, Custom Date Range, Tag/Division, and Branch/Warehouse.
     */
    public function filtersForm(Schema $schema): Schema
    {
        if (! $this->canViewFinancialDashboard()) {
            return $schema->components([]);
        }

        return $schema
            ->columns(1)
            ->components([
                Section::make('Filter Beranda')
                    ->description('Saring ringkasan KPI, grafik arus kas, laba rugi, piutang/utang, dan akun pantauan secara real-time.')
                    ->icon(Heroicon::OutlinedFunnel)
                    ->compact()
                    ->columnSpanFull()
                    ->headerActions([
                        Action::make('resetFilters')
                            ->label('Reset Filter')
                            ->icon(Heroicon::OutlinedArrowPath)
                            ->color('gray')
                            ->size('sm')
                            ->action(fn () => $this->resetDashboardFilters()),
                    ])
                    ->schema([
                        Grid::make([
                            'default' => 1,
                            'md' => 2,
                            'xl' => 4,
                        ])
                            ->schema([
                                Select::make('period_preset')
                                    ->label('Periode')
                                    ->options(KledoDashboardMetricsService::periodPresetOptions())
                                    ->default(KledoDashboardMetricsService::PRESET_THIS_MONTH)
                                    ->selectablePlaceholder(false)
                                    ->native(false)
                                    ->live()
                                    ->afterStateUpdated(function (?string $state, Set $set): void {
                                        $tenant = Filament::getTenant();
                                        if (! $tenant instanceof Company || $state === null || $state === KledoDashboardMetricsService::PRESET_CUSTOM) {
                                            return;
                                        }

                                        $resolved = app(KledoDashboardMetricsService::class)->resolveFilters($tenant, [
                                            'period_preset' => $state,
                                        ]);

                                        $set('start_date', $resolved['start_date']->toDateString());
                                        $set('end_date', $resolved['end_date']->toDateString());
                                    }),

                                Select::make('tag_id')
                                    ->label('Tag / Divisi')
                                    ->placeholder('Semua Divisi')
                                    ->options(fn (): array => $this->getTenantTagOptions())
                                    ->searchable()
                                    ->native(false)
                                    ->live(),

                                Select::make('branch_id')
                                    ->label('Cabang / Gudang')
                                    ->placeholder('Semua Cabang')
                                    ->options(fn (): array => $this->getTenantBranchOptions())
                                    ->searchable()
                                    ->native(false)
                                    ->live(),

                                Grid::make(2)
                                    ->visible(fn (Get $get): bool => ($get('period_preset') ?? KledoDashboardMetricsService::PRESET_THIS_MONTH) === KledoDashboardMetricsService::PRESET_CUSTOM)
                                    ->schema([
                                        DatePicker::make('start_date')
                                            ->label('Dari')
                                            ->native(false)
                                            ->displayFormat('d M Y')
                                            ->default(now()->startOfMonth()->toDateString())
                                            ->live(),

                                        DatePicker::make('end_date')
                                            ->label('Sampai')
                                            ->native(false)
                                            ->displayFormat('d M Y')
                                            ->default(now()->endOfMonth()->toDateString())
                                            ->live(),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    /**
     * Reset all dashboard filters cleanly back to the default current-month, all-divisions, all-branches scope.
     */
    public function resetDashboardFilters(): void
    {
        $this->filters = [
            'period_preset' => KledoDashboardMetricsService::PRESET_THIS_MONTH,
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
            'tag_id' => null,
            'branch_id' => null,
        ];

        $this->getFiltersForm()->fill($this->filters);
        $this->updatedFilters();
    }

    /**
     * Build professional Kledo-style top-right header actions: Quick New Transaction menu, Customize Layout, and Print PDF.
     *
     * @return array<int, Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        if (! $tenant instanceof Company || ! $user instanceof User) {
            return [];
        }

        $actions = [];
        $quickTransactions = $this->buildQuickTransactionActions($tenant, $user);

        if ($quickTransactions !== []) {
            $actions[] = ActionGroup::make($quickTransactions)
                ->label('Transaksi Baru')
                ->icon(Heroicon::OutlinedPlus)
                ->color('primary')
                ->button()
                ->dropdownPlacement('bottom-end');
        }

        if ($this->canViewFinancialDashboard()) {
            $actions[] = Action::make('customizeDashboard')
                ->label('Atur Tampilan')
                ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                ->color('gray')
                ->modalHeading('Atur Tampilan Beranda')
                ->modalDescription('Pilih widget yang ingin ditampilkan pada Dashboard perusahaan ini. Pengaturan tersimpan khusus untuk akun Anda.')
                ->modalSubmitActionLabel('Simpan Tampilan')
                ->fillForm(fn (): array => [
                    'visible_widgets' => app(DashboardPreferenceService::class)->getVisibleWidgetKeys($user, $tenant),
                ])
                ->form([
                    CheckboxList::make('visible_widgets')
                        ->label('Widget Beranda yang Ditampilkan')
                        ->options(fn (): array => app(DashboardPreferenceService::class)->getAvailableWidgetOptions($user, $tenant))
                        ->descriptions(fn (): array => app(DashboardPreferenceService::class)->getAvailableWidgetDescriptions($user, $tenant))
                        ->bulkToggleable()
                        ->columns(1),
                ])
                ->action(function (array $data) use ($user, $tenant): void {
                    /** @var array<int, string> $visibleWidgets */
                    $visibleWidgets = is_array($data['visible_widgets'] ?? null)
                        ? array_values(array_filter($data['visible_widgets'], 'is_string'))
                        : [];

                    app(DashboardPreferenceService::class)->saveVisibleWidgetKeys($user, $tenant, $visibleWidgets);

                    Notification::make()
                        ->title('Tampilan Beranda diperbarui')
                        ->body('Preferensi widget berhasil disimpan untuk perusahaan ini.')
                        ->success()
                        ->send();
                });

            $actions[] = Action::make('printDashboardPdf')
                ->label('Cetak Beranda (PDF)')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->url(fn (): string => $this->getExportPdfUrl())
                ->openUrlInNewTab();
        }

        return $actions;
    }

    /**
     * Build the RBAC- and module-gated "+ Transaksi Baru" quick-action links.
     *
     * @return list<Action>
     */
    private function buildQuickTransactionActions(Company $tenant, User $user): array
    {
        $items = [];

        if ($user->hasCompanyPermission($tenant, CompanyPermission::ManageSalesBasic)) {
            $items[] = Action::make('quickCreateOrder')
                ->label('Buat Tagihan Penjualan')
                ->icon(Heroicon::OutlinedDocumentText)
                ->url(OrderResource::getUrl('create', ['tenant' => $tenant], panel: 'app'));
        }

        if ($user->hasCompanyPermission($tenant, CompanyPermission::ManageSalesAdvanced)) {
            $items[] = Action::make('quickCreateQuote')
                ->label('Buat Penawaran')
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->url(SalesQuoteResource::getUrl('create', ['tenant' => $tenant], panel: 'app'));
        }

        if ($user->hasCompanyPermission($tenant, CompanyPermission::ManageExpenses)) {
            $items[] = Action::make('quickCreateExpense')
                ->label('Catat Biaya')
                ->icon(Heroicon::OutlinedReceiptPercent)
                ->url(ExpenseResource::getUrl('create', ['tenant' => $tenant], panel: 'app'));
        }

        if ($user->hasCompanyPermission($tenant, CompanyPermission::ManagePurchasing)) {
            $items[] = Action::make('quickCreatePurchaseBill')
                ->label('Buat Tagihan Pembelian')
                ->icon(Heroicon::OutlinedShoppingBag)
                ->url(PurchaseBillResource::getUrl('create', ['tenant' => $tenant], panel: 'app'));
        }

        if ($user->hasCompanyPermission($tenant, CompanyPermission::AccessPos) && $tenant->hasActiveModule('pos')) {
            $items[] = Action::make('quickOpenPos')
                ->label('Buka Kasir POS')
                ->icon(Heroicon::OutlinedComputerDesktop)
                ->url(PosCashierPage::getUrl(panel: 'pos', tenant: $tenant));
        }

        return $items;
    }

    /**
     * Build the PDF summary download URL reflecting the currently active dashboard filters.
     */
    private function getExportPdfUrl(): string
    {
        $tenant = Filament::getTenant();
        if (! $tenant instanceof Company) {
            return '#';
        }

        $query = array_filter([
            'period_preset' => $this->filters['period_preset'] ?? KledoDashboardMetricsService::PRESET_THIS_MONTH,
            'start_date' => $this->filters['start_date'] ?? null,
            'end_date' => $this->filters['end_date'] ?? null,
            'tag_id' => $this->filters['tag_id'] ?? null,
            'branch_id' => $this->filters['branch_id'] ?? null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        return route('platform.app.dashboard.export-pdf', array_merge(['company' => $tenant->slug], $query));
    }

    /**
     * Return active tenant Tag / Division options strictly isolated to the current company.
     *
     * @return array<int, string>
     */
    private function getTenantTagOptions(): array
    {
        $tenant = Filament::getTenant();
        if (! $tenant instanceof Company) {
            return [];
        }

        return Tag::query()
            ->withoutGlobalScopes()
            ->where('company_id', $tenant->getKey())
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->mapWithKeys(static fn (mixed $name, mixed $id): array => [(int) $id => (string) $name])
            ->all();
    }

    /**
     * Return active tenant Branch / Warehouse options strictly isolated to the current company.
     *
     * @return array<int, string>
     */
    private function getTenantBranchOptions(): array
    {
        $tenant = Filament::getTenant();
        if (! $tenant instanceof Company) {
            return [];
        }

        return Branch::query()
            ->withoutGlobalScopes()
            ->where('company_id', $tenant->getKey())
            ->orderByDesc('is_main')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->mapWithKeys(static fn (mixed $name, mixed $id): array => [(int) $id => (string) $name])
            ->all();
    }

    /**
     * Determine whether the authenticated user holds ViewFinancialDashboard permission in the active company.
     */
    private function canViewFinancialDashboard(): bool
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        return $tenant instanceof Company
            && $user instanceof User
            && $user->hasCompanyPermission($tenant, CompanyPermission::ViewFinancialDashboard);
    }

    /**
     * Return top-pinned Trial and Onboarding widgets kept strictly above the Filter Bar.
     *
     * @return list<class-string>
     */
    private function getTopBannerWidgets(): array
    {
        return [
            TrialStatusBannerWidget::class,
            OnboardingChecklistWidget::class,
        ];
    }

    /**
     * Return all remaining panel widgets positioned beneath the Filter Bar.
     *
     * @return array<int, class-string|\Filament\Widgets\WidgetConfiguration>
     */
    private function getBodyWidgets(): array
    {
        $topClasses = $this->getTopBannerWidgets();

        return array_values(array_filter(
            $this->getWidgets(),
            static function (mixed $widget) use ($topClasses): bool {
                $class = is_string($widget) ? $widget : $widget->widget;

                return ! in_array($class, $topClasses, true);
            },
        ));
    }
}
