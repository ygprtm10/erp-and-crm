<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Pages;

use App\Concerns\RequiresModule;
use App\Models\Company;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Computed;
use Modules\Kpi\Enums\KpiPeriodStatus;
use Modules\Kpi\Filament\Resources\KpiEvaluationResource;
use Modules\Kpi\Filament\Support\KpiLabels;
use Modules\Kpi\Models\KpiEvaluation;
use Modules\Kpi\Models\KpiPeriod;
use UnitEnum;

/**
 * Displays KPI period summary cards and ranked employee scorecards using native Filament 5 components.
 *
 * @property-read Schema $form
 */
class KpiScorecardDashboardPage extends Page
{
    use RequiresModule;

    /**
     * Livewire filter state storing the selected kpi_period_id.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'kpi::filament.pages.kpi-scorecard-dashboard';

    /**
     * The sidebar navigation icon for this page.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartBar;

    /**
     * The navigation label shown in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Scorecard KPI';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'KPI & Performa';

    /**
     * Sort order inside the KPI & Performa navigation group.
     */
    protected static ?int $navigationSort = 1;

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Scorecard & Peringkat KPI';

    /**
     * Return the required module slug controlling access to this page.
     */
    public static function requiredModuleSlug(): string
    {
        return 'kpi';
    }

    /**
     * Initialize the period filter with the active tenant's current active or latest KPI period.
     */
    public function mount(): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            $this->form->fill(['kpi_period_id' => null]);

            return;
        }

        $defaultPeriod = KpiPeriod::query()
            ->where('company_id', $tenant->getKey())
            ->where('status', KpiPeriodStatus::Active->value)
            ->orderByDesc('start_date')
            ->first()
            ?? KpiPeriod::query()
                ->where('company_id', $tenant->getKey())
                ->orderByDesc('start_date')
                ->first();

        $this->form->fill([
            'kpi_period_id' => $defaultPeriod?->getKey(),
        ]);
    }

    /**
     * Bind the default schema state path for the period filter form.
     */
    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    /**
     * Define the KPI period selector schema using native Filament form components.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Filter Periode Evaluasi KPI')
                    ->columns(1)
                    ->schema([
                        Select::make('kpi_period_id')
                            ->label('Periode Penilaian')
                            ->placeholder('Pilih Periode KPI...')
                            ->searchable()
                            ->live()
                            ->afterStateUpdated(function (): void {
                                $this->refreshScorecard();
                            })
                            ->options(static function (): array {
                                $tenant = Filament::getTenant();

                                if (! $tenant instanceof Company) {
                                    return [];
                                }

                                return KpiPeriod::query()
                                    ->where('company_id', $tenant->getKey())
                                    ->orderByDesc('start_date')
                                    ->get()
                                    ->mapWithKeys(static fn (KpiPeriod $period): array => [
                                        $period->getKey() => sprintf(
                                            '%s (%s)',
                                            $period->name,
                                            KpiLabels::periodStatusLabel($period->status),
                                        ),
                                    ])
                                    ->all();
                            }),
                    ])
                    ->footerActions([
                        Action::make('applyPeriodFilter')
                            ->label('Terapkan Periode')
                            ->icon(Heroicon::OutlinedFunnel)
                            ->color('primary')
                            ->submit('kpi-period-filter-form'),
                    ])
                    ->footerActionsAlignment(Alignment::End),
            ]);
    }

    /**
     * Clear computed scorecard properties when the selected KPI period changes.
     */
    public function refreshScorecard(): void
    {
        unset($this->scorecardData);
    }

    /**
     * Compute pre-formatted KPI summary cards and employee ranking rows for Blade rendering.
     *
     * @return array{
     *     period_name: string,
     *     period_range: string,
     *     period_status_label: string,
     *     period_status_color: string,
     *     has_period: bool,
     *     total_evaluated: int,
     *     average_score: string,
     *     grade_ab_count: int,
     *     formatted_total_bonus: string,
     *     rows: list<array{
     *         rank: int,
     *         employee_code: string,
     *         employee_name: string,
     *         department_name: string,
     *         total_weight: string,
     *         final_score: string,
     *         grade: string,
     *         grade_color: string,
     *         formatted_bonus: string,
     *         status_label: string,
     *         status_color: string,
     *         payroll_label: string,
     *         payroll_color: string,
     *         detail_url: string
     *     }>
     * }
     */
    #[Computed]
    public function scorecardData(): array
    {
        $tenant = Filament::getTenant();
        $periodId = isset($this->data['kpi_period_id']) && $this->data['kpi_period_id'] !== null && $this->data['kpi_period_id'] !== ''
            ? (int) $this->data['kpi_period_id']
            : null;

        if (! $tenant instanceof Company || $periodId === null) {
            return $this->emptyScorecardState();
        }

        $period = KpiPeriod::query()
            ->where('company_id', $tenant->getKey())
            ->find($periodId);

        if (! $period instanceof KpiPeriod) {
            return $this->emptyScorecardState();
        }

        $evaluations = KpiEvaluation::query()
            ->with([
                'employee.department' => static fn ($query) => $query->withoutGlobalScope('company'),
            ])
            ->where('company_id', $tenant->getKey())
            ->where('kpi_period_id', $period->getKey())
            ->orderByDesc('final_score')
            ->orderBy('id')
            ->get();

        $totalEvaluated = $evaluations->count();
        $sumScores = '0.00';
        $sumBonus = '0.0000';
        $gradeAbCount = 0;
        $rows = [];

        foreach ($evaluations->values() as $index => $evaluation) {
            /** @var KpiEvaluation $evaluation */
            $sumScores = bcadd($sumScores, (string) $evaluation->final_score, 2);
            $sumBonus = bcadd($sumBonus, (string) $evaluation->bonus_amount, 4);

            $grade = $evaluation->grade ?? '-';

            if (in_array(strtoupper($grade), ['A', 'B'], true)) {
                $gradeAbCount++;
            }

            $isPaid = $evaluation->bonus_applied_to_payslip_id !== null;

            $rows[] = [
                'rank' => $index + 1,
                'employee_code' => $evaluation->employee?->employee_code ?? '-',
                'employee_name' => $evaluation->employee?->full_name ?? '-',
                'department_name' => $evaluation->employee?->department?->name ?? '-',
                'total_weight' => bcadd((string) $evaluation->total_weight, '0', 2).'%',
                'final_score' => bcadd((string) $evaluation->final_score, '0', 2),
                'grade' => $grade,
                'grade_color' => KpiLabels::gradeColor($evaluation->grade),
                'formatted_bonus' => KpiLabels::formatRupiah((string) $evaluation->bonus_amount),
                'status_label' => KpiLabels::evaluationStatusLabel($evaluation->status),
                'status_color' => KpiLabels::evaluationStatusColor($evaluation->status),
                'payroll_label' => $isPaid ? 'Terbayar' : 'Belum Dibayar',
                'payroll_color' => $isPaid ? 'success' : 'gray',
                'detail_url' => KpiEvaluationResource::getUrl('view', [
                    'tenant' => $tenant,
                    'record' => $evaluation,
                ]),
            ];
        }

        $averageScore = $totalEvaluated > 0
            ? bcdiv($sumScores, (string) $totalEvaluated, 2)
            : '0.00';

        return [
            'period_name' => $period->name,
            'period_range' => sprintf('%s — %s', $period->start_date->format('d M Y'), $period->end_date->format('d M Y')),
            'period_status_label' => KpiLabels::periodStatusLabel($period->status),
            'period_status_color' => KpiLabels::periodStatusColor($period->status),
            'has_period' => true,
            'total_evaluated' => $totalEvaluated,
            'average_score' => $averageScore,
            'grade_ab_count' => $gradeAbCount,
            'formatted_total_bonus' => KpiLabels::formatRupiah($sumBonus),
            'rows' => $rows,
        ];
    }

    /**
     * Return a zeroed scorecard payload when no KPI period is selected or available.
     *
     * @return array{
     *     period_name: string,
     *     period_range: string,
     *     period_status_label: string,
     *     period_status_color: string,
     *     has_period: bool,
     *     total_evaluated: int,
     *     average_score: string,
     *     grade_ab_count: int,
     *     formatted_total_bonus: string,
     *     rows: list<never>
     * }
     */
    private function emptyScorecardState(): array
    {
        return [
            'period_name' => 'Belum Ada Periode Dipilih',
            'period_range' => '-',
            'period_status_label' => 'Tidak Tersedia',
            'period_status_color' => 'gray',
            'has_period' => false,
            'total_evaluated' => 0,
            'average_score' => '0.00',
            'grade_ab_count' => 0,
            'formatted_total_bonus' => KpiLabels::formatRupiah('0.0000'),
            'rows' => [],
        ];
    }
}

