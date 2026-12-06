<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources\MemberSubscriptionResource\RelationManagers;

use App\Models\Company;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Modules\Membership\Enums\CheckInMethod;
use Modules\Membership\Filament\Support\MembershipLabels;
use Modules\Membership\Support\MembershipUiContext;

/**
 * Read-only audit trail of facility check-ins recorded under a member subscription.
 */
class CheckInsRelationManager extends RelationManager
{
    /**
     * The Eloquent relationship name on the parent MemberSubscription model.
     */
    protected static string $relationship = 'checkIns';

    /**
     * The fallback title displayed above the check-in history table.
     */
    protected static ?string $title = 'Riwayat Check-In Kunjungan';

    /**
     * Hide the check-in history relation manager for industry profiles that disable check-ins.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $tenant = Filament::getTenant();
        $company = $tenant instanceof Company ? $tenant : null;

        if (! MembershipUiContext::showCheckInFeatures($company)) {
            return false;
        }

        return parent::canViewForRecord($ownerRecord, $pageClass);
    }

    /**
     * Resolve the context-aware relation manager heading for the active tenant.
     */
    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        $tenant = Filament::getTenant();
        $company = $tenant instanceof Company ? $tenant : null;

        return MembershipUiContext::checkInLogNavigationLabel($company);
    }

    /**
     * Enforce strict read-only audit trail semantics.
     */
    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * Prevent creating check-ins directly inside the audit relation manager.
     */
    public function canCreate(): bool
    {
        return false;
    }

    /**
     * Prevent editing check-in audit rows.
     */
    public function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent deleting check-in audit rows.
     */
    public function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the read-only check-ins audit table columns.
     */
    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('checked_in_at', 'desc')
            ->columns([
                TextColumn::make('checked_in_at')
                    ->label('Waktu Masuk')
                    ->dateTime('d M Y H:i:s')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('checked_out_at')
                    ->label('Waktu Keluar')
                    ->dateTime('d M Y H:i:s')
                    ->placeholder('Masih di Lokasi')
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('branch.name')
                    ->label('Cabang')
                    ->placeholder('-'),
                TextColumn::make('method')
                    ->label('Metode')
                    ->badge()
                    ->formatStateUsing(static fn (CheckInMethod $state): string => MembershipLabels::checkInMethodLabel($state))
                    ->color(static fn (CheckInMethod $state): string => MembershipLabels::checkInMethodColor($state)),
                TextColumn::make('visits_deducted')
                    ->label('Kuota Dipotong')
                    ->numeric()
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('checkedInBy.name')
                    ->label('Petugas')
                    ->placeholder('Sistem'),
                TextColumn::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->limit(40),
            ]);
    }
}

