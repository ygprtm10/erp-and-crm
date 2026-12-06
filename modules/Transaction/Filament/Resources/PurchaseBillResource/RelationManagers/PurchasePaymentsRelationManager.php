<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\PurchaseBillResource\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Transaction\Models\PurchasePayment;

/**
 * Displays Accounts Payable supplier payment history recorded against a PurchaseBill.
 */
class PurchasePaymentsRelationManager extends RelationManager
{
    /**
     * The relationship name defined on PurchaseBill.
     */
    protected static string $relationship = 'payments';

    /**
     * Section title rendered on ViewPurchaseBill.
     */
    protected static ?string $title = 'Riwayat Pembayaran Utang';

    /**
     * Define read-only payment history columns.
     */
    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('payment_date', 'desc')
            ->columns([
                TextColumn::make('payment_number')->label('No. Pembayaran')->badge(),
                TextColumn::make('payment_date')->label('Tanggal Bayar')->date(),
                TextColumn::make('payment_method')
                    ->label('Metode')
                    ->badge()
                    ->formatStateUsing(static fn (string $state): string => PurchasePayment::METHOD_OPTIONS[$state] ?? ucfirst($state)),
                TextColumn::make('paymentAccount.name')->label('Akun Kas / Bank')->placeholder('-'),
                TextColumn::make('reference_number')->label('No. Referensi')->placeholder('-'),
                TextColumn::make('amount')->label('Nominal')->money('IDR'),
                TextColumn::make('notes')->label('Catatan')->placeholder('-'),
            ]);
    }
}

