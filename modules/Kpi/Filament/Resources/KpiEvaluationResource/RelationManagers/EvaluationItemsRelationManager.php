<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources\KpiEvaluationResource\RelationManagers;

use DomainException;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Livewire\Component;
use Modules\Kpi\Enums\KpiMetricType;
use Modules\Kpi\Filament\Support\KpiLabels;
use Modules\Kpi\Models\KpiEvaluation;
use Modules\Kpi\Models\KpiEvaluationItem;
use Modules\Kpi\Services\KpiEvaluationService;

/**
 * Relation manager for viewing and updating KPI evaluation items with automatic score recalculation.
 */
class EvaluationItemsRelationManager extends RelationManager
{
    /**
     * The Eloquent relationship name on the parent KpiEvaluation model.
     */
    protected static string $relationship = 'items';

    /**
     * The title displayed above the evaluation items table.
     */
    protected static ?string $title = 'Rincian Indikator & Realisasi KPI';

    /**
     * Allow editing on both View and Edit pages unless the evaluation is locked or payroll-applied.
     */
    public function isReadOnly(): bool
    {
        return $this->isParentImmutable();
    }

    /**
     * Prevent creating ad-hoc items outside period evaluation generation.
     */
    public function canCreate(): bool
    {
        return false;
    }

    /**
     * Allow updating item weight, target, and manual actuals while the evaluation is mutable.
     */
    public function canEdit(Model $record): bool
    {
        return ! $this->isParentImmutable();
    }

    /**
     * Prevent deleting indicator snapshot items directly.
     */
    public function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the evaluation item edit form schema.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('indicator_name_snapshot')
                    ->label('Nama Indikator')
                    ->disabled(),
                TextInput::make('weight')
                    ->label('Bobot')
                    ->numeric()
                    ->required()
                    ->minValue(0)
                    ->maxValue(100)
                    ->suffix('%')
                    ->disabled($this->isParentImmutable()),
                TextInput::make('target_value')
                    ->label('Target')
                    ->numeric()
                    ->required()
                    ->minValue(0)
                    ->disabled($this->isParentImmutable()),
                TextInput::make('actual_value')
                    ->label('Realisasi (Actual)')
                    ->numeric()
                    ->required()
                    ->minValue(0)
                    ->disabled(static fn (?KpiEvaluationItem $record): bool => ($record?->metric_type_snapshot?->isAutoSynced() ?? false)
                        || ($record?->evaluation?->isImmutable() ?? false))
                    ->helperText(static fn (?KpiEvaluationItem $record): string => ($record?->metric_type_snapshot?->isAutoSynced() ?? false)
                        ? 'Nilai realisasi metrik otomatis ditarik langsung dari modul Transaction / HRIS.'
                        : 'Masukkan nilai realisasi manual lalu simpan untuk menghitung ulang skor & bonus.'),
                Textarea::make('notes')
                    ->label('Catatan Penilai')
                    ->rows(2)
                    ->disabled($this->isParentImmutable())
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Define the evaluation items listing table schema and post-edit recalculation action.
     */
    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('indicator_name_snapshot')
                    ->label('Indikator')
                    ->searchable(),
                TextColumn::make('metric_type_snapshot')
                    ->label('Sumber Metrik')
                    ->badge()
                    ->formatStateUsing(static fn (KpiMetricType $state): string => KpiLabels::metricTypeLabel($state))
                    ->color(static fn (KpiMetricType $state): string => KpiLabels::metricTypeColor($state)),
                TextColumn::make('weight')
                    ->label('Bobot')
                    ->numeric(2)
                    ->suffix('%')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('target_value')
                    ->label('Target')
                    ->numeric(2)
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('actual_value')
                    ->label('Realisasi')
                    ->numeric(2)
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('achievement_percentage')
                    ->label('Pencapaian')
                    ->numeric(2)
                    ->suffix('%')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('weighted_score')
                    ->label('Skor Terbobot')
                    ->numeric(2)
                    ->alignEnd()
                    ->weight('bold')
                    ->extraAttributes(['class' => 'tabular-nums']),
            ])
            ->recordActions([
                EditAction::make()
                    ->using(function (KpiEvaluationItem $record, array $data, Component $livewire): KpiEvaluationItem {
                        /** Preserve auto-synced actual values while allowing manual item updates. */
                        $updatePayload = [
                            'weight' => $data['weight'],
                            'target_value' => $data['target_value'],
                            'notes' => $data['notes'] ?? null,
                        ];

                        if (! $record->metric_type_snapshot->isAutoSynced() && array_key_exists('actual_value', $data)) {
                            $updatePayload['actual_value'] = $data['actual_value'];
                        }

                        try {
                            $record->update($updatePayload);

                            $owner = $this->getOwnerRecord();

                            if ($owner instanceof KpiEvaluation) {
                                app(KpiEvaluationService::class)->syncAndRecalculate($owner);
                                $owner->refresh();
                            }

                            $livewire->dispatch('kpi-evaluation-updated');

                            Notification::make()
                                ->title('Item KPI diperbarui dan skor dihitung ulang.')
                                ->success()
                                ->send();
                        } catch (DomainException|InvalidArgumentException $exception) {
                            Notification::make()
                                ->title($exception->getMessage())
                                ->danger()
                                ->send();
                        }

                        return $record->refresh();
                    }),
            ]);
    }

    /**
     * Determine whether the parent KPI evaluation is locked or payroll-applied.
     */
    private function isParentImmutable(): bool
    {
        $owner = $this->getOwnerRecord();

        return $owner instanceof KpiEvaluation && $owner->isImmutable();
    }
}

