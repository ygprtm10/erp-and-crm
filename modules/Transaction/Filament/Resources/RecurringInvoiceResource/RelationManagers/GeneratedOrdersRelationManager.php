<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\RecurringInvoiceResource\RelationManagers;

use App\Models\Company;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Livewire\PublicOrderPaymentPage;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Support\OrderUiContext;

/**
 * Displays all sales invoices generated from a RecurringInvoice schedule with payment status and public /pay links.
 */
class GeneratedOrdersRelationManager extends RelationManager
{
    /**
     * The relationship name defined on RecurringInvoice.
     */
    protected static string $relationship = 'generatedOrders';

    /**
     * Section heading displayed on the View and Edit recurring invoice pages.
     */
    protected static ?string $title = 'Riwayat Tagihan Terbit';

    /**
     * Define read-only table columns and direct invoice / public payment link actions.
     */
    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('order_number')
                    ->label('No. Tagihan')
                    ->badge()
                    ->searchable(),
                TextColumn::make('billing_period_key')
                    ->label('Periode Siklus')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('due_date')
                    ->label('Jatuh Tempo')
                    ->date()
                    ->placeholder('-'),
                TextColumn::make('payment_status')
                    ->label('Pembayaran')
                    ->badge()
                    ->formatStateUsing(static fn (PaymentStatus $state): string => OrderUiContext::formatPaymentStatusLabel($state))
                    ->color(static fn (PaymentStatus $state): string => match ($state) {
                        PaymentStatus::Unpaid => 'danger',
                        PaymentStatus::Partial => 'warning',
                        PaymentStatus::Paid => 'success',
                        PaymentStatus::Refunded => 'gray',
                    }),
                TextColumn::make('grand_total')
                    ->label('Total Tagihan')
                    ->money('IDR'),
                TextColumn::make('created_at')
                    ->label('Diterbitkan Pada')
                    ->dateTime(),
            ])
            ->recordActions([
                Action::make('openOrder')
                    ->label('Lihat Tagihan')
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->url(static fn (Order $record): string => OrderResource::getUrl('view', ['record' => $record->getKey()])),
                Action::make('openPayLink')
                    ->label('Link /pay')
                    ->icon(Heroicon::OutlinedLink)
                    ->color('gray')
                    ->url(static function (Order $record): string {
                        $slug = $record->company?->slug
                            ?? Company::query()->whereKey($record->company_id)->value('slug')
                            ?? Filament::getTenant()?->slug;

                        return PublicOrderPaymentPage::getUrl([
                            'companySlug' => $slug,
                            'orderNumber' => $record->order_number,
                        ], panel: 'pay');
                    }, shouldOpenInNewTab: true),
            ]);
    }
}

