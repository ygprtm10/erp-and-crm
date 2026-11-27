<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources;

use App\Concerns\RequiresModule;
use App\Models\Company;
use App\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Hris\Models\Department;
use Modules\Kpi\Enums\KpiEvaluationStatus;
use Modules\Kpi\Filament\Resources\KpiEvaluationResource\Pages\EditKpiEvaluation;
use Modules\Kpi\Filament\Resources\KpiEvaluationResource\Pages\ListKpiEvaluations;
use Modules\Kpi\Filament\Resources\KpiEvaluationResource\Pages\ViewKpiEvaluation;
use Modules\Kpi\Filament\Resources\KpiEvaluationResource\RelationManagers\EvaluationItemsRelationManager;
use Modules\Kpi\Filament\Support\KpiLabels;
use Modules\Kpi\Models\KpiEvaluation;
use Modules\Kpi\Services\KpiEvaluationService;
use UnitEnum;

/**
 * Tenant-scoped Filament resource for reviewing, syncing, approving, and locking employee KPI evaluations.
 */
class KpiEvaluationResource extends Resource
{
    use RequiresModule;

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = KpiEvaluation::class;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Evaluasi Karyawan';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'KPI & Performa';

    /**
     * Sort order inside the KPI & Performa navigation group.
     */
    protected static ?int $navigationSort = 5;

    /**
     * Return the required module slug controlling access to this resource.
     */
    public static function requiredModuleSlug(): string
    {
        return 'kpi';
    }

    /**
     * Enforce evaluation creation strictly via KpiPeriodResource generate action.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Lock editing once an evaluation is locked or already applied to a payroll payslip.
     */
    public static function canEdit(Model $record): bool
    {
        return $record instanceof KpiEvaluation && ! $record->isImmutable();
    }

    /**
     * Prevent direct deletion of employee evaluation headers.
     */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the edit form schema for evaluator assignment and notes (locked when immutable).
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Ringkasan Evaluasi Karyawan')
                    ->columns(3)
                    ->schema([
                        Select::make('kpi_period_id')
                            ->label('Periode KPI')
                            ->relationship('period', 'name')
                            ->disabled(),
                        Select::make('employee_id')
                            ->label('Karyawan')
                            ->relationship('employee', 'full_name')
                            ->disabled(),
                        Select::make('status')
                            ->label('Status')
                            ->options(KpiLabels::evaluationStatusOptions())
                            ->disabled(),
                        TextInput::make('total_weight')
                            ->label('Total Bobot')
                            ->suffix('%')
                            ->disabled(),
                        TextInput::make('final_score')
                            ->label('Skor Akhir')
                            ->disabled(),
                        TextInput::make('grade')
                            ->label('Grade')
                            ->disabled(),
                        TextInput::make('bonus_amount')
                            ->label('Estimasi Bonus KPI')
                            ->prefix('Rp')
                            ->disabled(),
                        Select::make('evaluator_user_id')
                            ->label('Penilai (Evaluator)')
                            ->searchable()
                            ->nullable()
                            ->disabled(static fn (?KpiEvaluation $record): bool => $record?->isImmutable() ?? false)
                            ->options(static function (): array {
                                $tenant = Filament::getTenant();

                                if (! $tenant instanceof Company) {
                                    return [];
                                }

                                return $tenant->users()
                                    ->orderBy('name')
                                    ->pluck('users.name', 'users.id')
                                    ->all();
                            }),
                        Textarea::make('notes')
                            ->label('Catatan Penilaian')
                            ->rows(3)
                            ->disabled(static fn (?KpiEvaluation $record): bool => $record?->isImmutable() ?? false)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Define the read-only detail infolist schema for viewing an evaluation.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Evaluasi Karyawan')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('employee.employee_code')
                            ->label('NIP')
                            ->badge(),
                        TextEntry::make('employee.full_name')
                            ->label('Nama Karyawan'),
                        TextEntry::make('employee.department.name')
                            ->label('Departemen')
                            ->placeholder('-'),
                        TextEntry::make('period.name')
                            ->label('Periode Penilaian'),
                        TextEntry::make('status')
                            ->label('Status Evaluasi')
                            ->badge()
                            ->formatStateUsing(static fn (KpiEvaluationStatus $state): string => KpiLabels::evaluationStatusLabel($state))
                            ->color(static fn (KpiEvaluationStatus $state): string => KpiLabels::evaluationStatusColor($state)),
                        TextEntry::make('payroll_payment_status')
                            ->label('Pembayaran Bonus di Payroll')
                            ->badge()
                            ->state(static fn (KpiEvaluation $record): string => $record->bonus_applied_to_payslip_id !== null ? 'Sudah Terbayar' : 'Belum Dibayar')
                            ->color(static fn (KpiEvaluation $record): string => $record->bonus_applied_to_payslip_id !== null ? 'success' : 'gray'),
                        TextEntry::make('approver.name')
                            ->label('Disetujui Oleh')
                            ->placeholder('-'),
                        TextEntry::make('approved_at')
                            ->label('Waktu Persetujuan')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('notes')
                            ->label('Catatan')
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ]),
                Section::make('Hasil Skor & Bonus KPI')
                    ->columns(4)
                    ->schema([
                        TextEntry::make('total_weight')
                            ->label('Total Bobot')
                            ->suffix('%')
                            ->extraAttributes(['class' => 'tabular-nums']),
                        TextEntry::make('final_score')
                            ->label('Skor Akhir')
                            ->weight('bold')
                            ->extraAttributes(['class' => 'tabular-nums']),
                        TextEntry::make('grade')
                            ->label('Grade')
                            ->badge()
                            ->color(static fn (?string $state): string => KpiLabels::gradeColor($state))
                            ->placeholder('-'),
                        TextEntry::make('bonus_amount')
                            ->label('Nominal Bonus KPI')
                            ->money('IDR')
                            ->weight('bold')
                            ->extraAttributes(['class' => 'tabular-nums']),
                    ]),
            ]);
    }

    /**
     * Define the KPI evaluations listing table schema, filters, and workflow actions.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('final_score', 'desc')
            ->columns([
                TextColumn::make('employee.employee_code')
                    ->label('NIP')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('employee.full_name')
                    ->label('Karyawan')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('employee.department.name')
                    ->label('Departemen')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('period.name')
                    ->label('Periode')
                    ->sortable(),
                TextColumn::make('total_weight')
                    ->label('Bobot')
                    ->numeric(2)
                    ->suffix('%')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('final_score')
                    ->label('Skor Akhir')
                    ->numeric(2)
                    ->alignEnd()
                    ->weight('bold')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('grade')
                    ->label('Grade')
                    ->badge()
                    ->color(static fn (?string $state): string => KpiLabels::gradeColor($state))
                    ->placeholder('-'),
                TextColumn::make('bonus_amount')
                    ->label('Bonus KPI')
                    ->money('IDR')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('payslip_status')
                    ->label('Payslip')
                    ->badge()
                    ->state(static fn (KpiEvaluation $record): string => $record->bonus_applied_to_payslip_id !== null ? 'Terbayar' : 'Belum')
                    ->color(static fn (KpiEvaluation $record): string => $record->bonus_applied_to_payslip_id !== null ? 'success' : 'gray'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (KpiEvaluationStatus $state): string => KpiLabels::evaluationStatusLabel($state))
                    ->color(static fn (KpiEvaluationStatus $state): string => KpiLabels::evaluationStatusColor($state)),
            ])
            ->filters([
                SelectFilter::make('kpi_period_id')
                    ->label('Periode KPI')
                    ->relationship('period', 'name'),
                SelectFilter::make('department_id')
                    ->label('Departemen')
                    ->options(static function (): array {
                        $tenant = Filament::getTenant();

                        if (! $tenant instanceof Company) {
                            return [];
                        }

                        return Department::query()
                            ->where('company_id', $tenant->getKey())
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all();
                    })
                    ->query(static function (Builder $query, array $data): Builder {
                        if (empty($data['value'])) {
                            return $query;
                        }

                        return $query->whereHas(
                            'employee',
                            static fn (Builder $employeeQuery): Builder => $employeeQuery->where('department_id', (int) $data['value']),
                        );
                    }),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(KpiLabels::evaluationStatusOptions()),
                SelectFilter::make('grade')
                    ->label('Grade')
                    ->options([
                        'A' => 'Grade A',
                        'B' => 'Grade B',
                        'C' => 'Grade C',
                        'D' => 'Grade D',
                    ]),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                ...static::getWorkflowActions(),
            ]);
    }

    /**
     * Build shared sync, submit, approve, and lock actions for table rows and detail pages.
     *
     * @return array<int, Action>
     */
    public static function getWorkflowActions(): array
    {
        return [
            Action::make('syncMetrics')
                ->label('Sinkronkan Data Otomatis')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('info')
                ->visible(static fn (KpiEvaluation $record): bool => ! $record->isImmutable())
                ->action(static function (KpiEvaluation $record): void {
                    try {
                        app(KpiEvaluationService::class)->syncAndRecalculate($record);

                        Notification::make()
                            ->title('Data metrik otomatis & skor KPI berhasil disinkronkan.')
                            ->success()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('submitEvaluation')
                ->label('Ajukan Penilaian')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('warning')
                ->requiresConfirmation()
                ->visible(static fn (KpiEvaluation $record): bool => $record->status === KpiEvaluationStatus::Draft && ! $record->isImmutable())
                ->action(static function (KpiEvaluation $record): void {
                    try {
                        app(KpiEvaluationService::class)->submitEvaluation($record);

                        Notification::make()
                            ->title('Evaluasi KPI berhasil diajukan untuk persetujuan.')
                            ->success()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('approveEvaluation')
                ->label('Setujui Penilaian')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('success')
                ->requiresConfirmation()
                ->visible(static fn (KpiEvaluation $record): bool => in_array($record->status, [KpiEvaluationStatus::Draft, KpiEvaluationStatus::Submitted], true) && ! $record->isImmutable())
                ->action(static function (KpiEvaluation $record): void {
                    /** @var User|null $approver */
                    $approver = Auth::user();

                    if (! $approver instanceof User) {
                        return;
                    }

                    try {
                        app(KpiEvaluationService::class)->approveEvaluation($record, $approver);

                        Notification::make()
                            ->title('Evaluasi KPI berhasil disetujui.')
                            ->success()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()
                            ->title('Persetujuan KPI ditolak')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('lockEvaluation')
                ->label('Kunci Penilaian')
                ->icon(Heroicon::OutlinedLockClosed)
                ->color('gray')
                ->requiresConfirmation()
                ->visible(static fn (KpiEvaluation $record): bool => $record->status === KpiEvaluationStatus::Approved && ! $record->isImmutable())
                ->action(static function (KpiEvaluation $record): void {
                    try {
                        app(KpiEvaluationService::class)->lockEvaluation($record);

                        Notification::make()
                            ->title('Evaluasi KPI berhasil dikunci.')
                            ->success()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }

    /**
     * Register the evaluation items relation manager displayed on View/Edit pages.
     *
     * @return array<int, class-string>
     */
    public static function getRelations(): array
    {
        return [
            EvaluationItemsRelationManager::class,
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
            'index' => ListKpiEvaluations::route('/'),
            'view' => ViewKpiEvaluation::route('/{record}'),
            'edit' => EditKpiEvaluation::route('/{record}/edit'),
        ];
    }
}

