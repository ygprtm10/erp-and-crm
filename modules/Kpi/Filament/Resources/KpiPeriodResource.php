<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources;

use App\Concerns\RequiresModule;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use InvalidArgumentException;
use Modules\Kpi\Enums\KpiPeriodStatus;
use Modules\Kpi\Enums\KpiPeriodType;
use Modules\Kpi\Filament\Resources\KpiPeriodResource\Pages\CreateKpiPeriod;
use Modules\Kpi\Filament\Resources\KpiPeriodResource\Pages\EditKpiPeriod;
use Modules\Kpi\Filament\Resources\KpiPeriodResource\Pages\ListKpiPeriods;
use Modules\Kpi\Filament\Support\KpiLabels;
use Modules\Kpi\Models\KpiPeriod;
use Modules\Kpi\Services\KpiEvaluationService;
use UnitEnum;

/**
 * Tenant-scoped Filament resource for managing KPI evaluation cycles and generating employee evaluations.
 */
class KpiPeriodResource extends Resource
{
    use RequiresModule;

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = KpiPeriod::class;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Periode Penilaian';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'KPI & Performa';

    /**
     * Sort order inside the KPI & Performa navigation group.
     */
    protected static ?int $navigationSort = 4;

    /**
     * Return the required module slug controlling access to this resource.
     */
    public static function requiredModuleSlug(): string
    {
        return 'kpi';
    }

    /**
     * Define the KPI period create/edit form schema.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Konfigurasi Periode Penilaian KPI')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Nama Periode')
                            ->required()
                            ->maxLength(150)
                            ->placeholder('Evaluasi KPI November 2026'),
                        Select::make('period_type')
                            ->label('Tipe Periode')
                            ->required()
                            ->default(KpiPeriodType::Monthly->value)
                            ->options(KpiLabels::periodTypeOptions()),
                        DatePicker::make('start_date')
                            ->label('Tanggal Mulai')
                            ->required()
                            ->default(now()->startOfMonth()),
                        DatePicker::make('end_date')
                            ->label('Tanggal Selesai')
                            ->required()
                            ->default(now()->endOfMonth())
                            ->afterOrEqual('start_date'),
                        Select::make('payroll_period_month')
                            ->label('Target Bulan Payroll (Opsional)')
                            ->nullable()
                            ->options(KpiLabels::monthOptions())
                            ->helperText('Jika diisi bersama tahun payroll, bonus KPI yang disetujui otomatis ditarik saat generate payroll bulan tersebut.'),
                        TextInput::make('payroll_period_year')
                            ->label('Target Tahun Payroll (Opsional)')
                            ->numeric()
                            ->nullable()
                            ->minValue(2000)
                            ->maxValue(2100)
                            ->default((int) now()->year),
                        Select::make('status')
                            ->label('Status Periode')
                            ->required()
                            ->default(KpiPeriodStatus::Draft->value)
                            ->options(KpiLabels::periodStatusOptions()),
                        Textarea::make('notes')
                            ->label('Catatan Periode')
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Define the KPI periods listing table schema, filters, and lifecycle actions.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('start_date', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->label('Nama Periode')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('period_type')
                    ->label('Tipe')
                    ->badge()
                    ->formatStateUsing(static fn (KpiPeriodType $state): string => KpiLabels::periodTypeLabel($state))
                    ->color('info'),
                TextColumn::make('start_date')
                    ->label('Mulai')
                    ->date('d M Y')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('end_date')
                    ->label('Selesai')
                    ->date('d M Y')
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('payroll_target')
                    ->label('Target Payroll')
                    ->state(static fn (KpiPeriod $record): string => ($record->payroll_period_month !== null && $record->payroll_period_year !== null)
                        ? sprintf('%02d/%04d', $record->payroll_period_month, $record->payroll_period_year)
                        : '-')
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('evaluations_count')
                    ->label('Evaluasi')
                    ->counts('evaluations')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (KpiPeriodStatus $state): string => KpiLabels::periodStatusLabel($state))
                    ->color(static fn (KpiPeriodStatus $state): string => KpiLabels::periodStatusColor($state)),
            ])
            ->filters([
                SelectFilter::make('period_type')
                    ->label('Tipe Periode')
                    ->options(KpiLabels::periodTypeOptions()),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(KpiLabels::periodStatusOptions()),
            ])
            ->recordActions([
                ...static::getWorkflowActions(),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    /**
     * Build shared workflow actions for generating evaluations and transitioning period status.
     *
     * @return array<int, Action>
     */
    public static function getWorkflowActions(): array
    {
        return [
            Action::make('generateEvaluations')
                ->label('Generate Evaluasi Karyawan')
                ->icon(Heroicon::OutlinedUsers)
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading('Generate Evaluasi Karyawan')
                ->modalDescription('Membuat atau menyinkronkan draft evaluasi KPI untuk seluruh karyawan aktif sesuai indikator yang berlaku.')
                ->visible(static fn (KpiPeriod $record): bool => $record->status !== KpiPeriodStatus::Closed)
                ->action(static function (KpiPeriod $record): void {
                    try {
                        $evaluations = app(KpiEvaluationService::class)->generatePeriodEvaluations($record);

                        Notification::make()
                            ->title(sprintf('%d evaluasi karyawan berhasil dibuat/disinkronkan.', $evaluations->count()))
                            ->success()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('activatePeriod')
                ->label('Aktifkan Periode')
                ->icon(Heroicon::OutlinedPlay)
                ->color('success')
                ->requiresConfirmation()
                ->visible(static fn (KpiPeriod $record): bool => $record->status === KpiPeriodStatus::Draft)
                ->action(static function (KpiPeriod $record): void {
                    $record->update(['status' => KpiPeriodStatus::Active]);

                    Notification::make()
                        ->title('Periode KPI berhasil diaktifkan.')
                        ->success()
                        ->send();
                }),

            Action::make('closePeriod')
                ->label('Tutup Periode')
                ->icon(Heroicon::OutlinedLockClosed)
                ->color('gray')
                ->requiresConfirmation()
                ->visible(static fn (KpiPeriod $record): bool => $record->status === KpiPeriodStatus::Active)
                ->action(static function (KpiPeriod $record): void {
                    $record->update(['status' => KpiPeriodStatus::Closed]);

                    Notification::make()
                        ->title('Periode KPI berhasil ditutup.')
                        ->success()
                        ->send();
                }),
        ];
    }

    /**
     * Register the pages belonging to this resource.
     *
     * @return array<string, \Filament\Resources\Pages\PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListKpiPeriods::route('/'),
            'create' => CreateKpiPeriod::route('/create'),
            'edit' => EditKpiPeriod::route('/{record}/edit'),
        ];
    }
}

