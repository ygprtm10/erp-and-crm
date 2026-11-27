<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources\MemberSubscriptionResource\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only audit trail of freeze and unfreeze logs recorded under a member subscription.
 */
class FreezeLogsRelationManager extends RelationManager
{
    /**
     * The Eloquent relationship name on the parent MemberSubscription model.
     */
    protected static string $relationship = 'freezeLogs';

    /**
     * The title displayed above the freeze log table.
     */
    protected static ?string $title = 'Riwayat Freeze / Cuti Keanggotaan';

    /**
     * Enforce strict read-only audit trail semantics.
     */
    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * Prevent creating freeze log rows directly.
     */
    public function canCreate(): bool
    {
        return false;
    }

    /**
     * Prevent editing freeze log rows.
     */
    public function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent deleting freeze log rows.
     */
    public function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the read-only freeze audit log table columns.
     */
    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('frozen_at', 'desc')
            ->columns([
                TextColumn::make('frozen_at')
                    ->label('Mulai Freeze')
                    ->dateTime('d M Y H:i')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('planned_unfreeze_at')
                    ->label('Rencana Selesai')
                    ->dateTime('d M Y H:i')
                    ->placeholder('-')
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('unfrozen_at')
                    ->label('Aktif Kembali')
                    ->dateTime('d M Y H:i')
                    ->placeholder('Sedang Freeze')
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('days_extended')
                    ->label('Perpanjangan')
                    ->suffix(' hari')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('reason')
                    ->label('Alasan')
                    ->wrap(),
                TextColumn::make('creator.name')
                    ->label('Diproses Oleh')
                    ->placeholder('Sistem'),
            ]);
    }
}

