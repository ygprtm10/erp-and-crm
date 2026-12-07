<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\SaasPromoCodeResource\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Platform\Models\SaasPromoCodeRedemption;
use Modules\Platform\Services\SaasCatalogPricingService;

/**
 * Displays every company and SUB-... invoice that redeemed a given SaaS promo code.
 */
class RedemptionsRelationManager extends RelationManager
{
    /**
     * The Eloquent relationship name on SaasPromoCode.
     */
    protected static string $relationship = 'redemptions';

    /**
     * The heading displayed above the redemptions table.
     */
    protected static ?string $title = 'Riwayat Penggunaan Kode Promo';

    /**
     * Configure the read-only redemptions listing table.
     */
    public function table(Table $table): Table
    {
        $pricingService = app(SaasCatalogPricingService::class);

        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query
                ->with(['company', 'user', 'subscription'])
                ->latest('redeemed_at'))
            ->columns([
                TextColumn::make('company.name')
                    ->label('Perusahaan')
                    ->searchable(),
                TextColumn::make('user.name')
                    ->label('Pengguna')
                    ->placeholder('-'),
                TextColumn::make('subscription.order_number')
                    ->label('No. Tagihan')
                    ->fontFamily('mono')
                    ->placeholder('-'),
                TextColumn::make('discount_amount')
                    ->label('Nominal Potongan')
                    ->alignEnd()
                    ->extraCellAttributes(['class' => 'tabular-nums font-semibold'])
                    ->state(static fn (SaasPromoCodeRedemption $record): string => $pricingService->formatRupiah((string) $record->discount_amount)),
                TextColumn::make('redeemed_at')
                    ->label('Waktu Digunakan')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
            ]);
    }
}
