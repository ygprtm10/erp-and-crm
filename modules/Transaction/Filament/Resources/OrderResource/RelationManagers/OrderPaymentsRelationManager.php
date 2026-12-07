<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\OrderResource\RelationManagers;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Services\PaymentGatewayResolver;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Modules\Transaction\Enums\PaymentGatewayMode;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource;
use Modules\Transaction\Models\Payment;
use RuntimeException;

/**
 * Read-only relation manager displaying settled and pending payments along with dual-mode Midtrans instructions.
 */
class OrderPaymentsRelationManager extends RelationManager
{
    /**
     * The Eloquent relationship name on the parent Order model.
     */
    protected static string $relationship = 'payments';

    /**
     * The title displayed above the relation table.
     */
    protected static ?string $title = 'Riwayat Pembayaran';

    /**
     * Prevent creating payments directly outside OrderPaymentService.
     */
    public function canCreate(): bool
    {
        return false;
    }

    /**
     * Prevent editing immutable payment settlement rows.
     */
    public function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent deleting payment settlement rows.
     */
    public function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the read-only order payments table schema with payment instruction modal action.
     */
    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('paid_at')
                    ->label('Waktu Bayar')
                    ->dateTime()
                    ->placeholder('-'),
                TextColumn::make('payment_method')
                    ->label('Metode')
                    ->badge()
                    ->formatStateUsing(static function (PaymentMethod $state, Payment $record): string {
                        if ($record->payment_channel !== null && $record->payment_channel !== '') {
                            $channel = MidtransCoreChannel::tryFrom($record->payment_channel);

                            return $channel?->label() ?? strtoupper($record->payment_channel);
                        }

                        return strtoupper($state->value);
                    }),
                TextColumn::make('gateway_mode')
                    ->label('Mode Gateway')
                    ->badge()
                    ->formatStateUsing(static fn (PaymentGatewayMode $state): string => $state->value),
                TextColumn::make('amount')
                    ->label('Nominal')
                    ->money('IDR'),
                TextColumn::make('net_amount')
                    ->label('Netto')
                    ->money('IDR'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (PaymentTransactionStatus $state): string => match ($state) {
                        PaymentTransactionStatus::WaitingVerification => 'Waiting Verification',
                        default => ucfirst($state->value),
                    })
                    ->color(static fn (PaymentTransactionStatus $state): string => match ($state) {
                        PaymentTransactionStatus::Paid => 'success',
                        PaymentTransactionStatus::Pending, PaymentTransactionStatus::WaitingVerification => 'warning',
                        PaymentTransactionStatus::Failed, PaymentTransactionStatus::Rejected => 'danger',
                        PaymentTransactionStatus::Refunded => 'gray',
                    }),
                TextColumn::make('gateway_reference')
                    ->label('Referensi / VA')
                    ->formatStateUsing(static fn (?string $state, Payment $record): string => $record->va_number
                        ? strtoupper((string) ($record->va_bank ?? 'VA')).': '.$record->va_number
                        : ($state ?? '-'))
                    ->placeholder('-'),
                ImageColumn::make('proof_image_path')
                    ->label('Bukti Bayar')
                    ->disk('public')
                    ->checkFileExistence(false)
                    ->imageHeight(40),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('viewPaymentInstruction')
                        ->label('Instruksi Bayar')
                        ->icon(Heroicon::OutlinedQrCode)
                        ->color('primary')
                        ->visible(static fn (Payment $record): bool => $record->status === PaymentTransactionStatus::Pending
                            && (filled($record->payment_url) || filled($record->snap_token) || filled($record->qris_string) || filled($record->va_number)))
                        ->modalHeading(static fn (Payment $record): string => 'Instruksi Pembayaran • '.($record->gateway_reference ?? 'Midtrans'))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Tutup')
                        ->modalContent(fn (Payment $record): View => view('transaction::filament.partials.payment-instruction-modal', [
                            'instruction' => $this->buildInstructionPayload($record),
                        ])),
                    PaymentVerificationResource::makeViewProofAction(),
                    PaymentVerificationResource::makeApprovePaymentAction(),
                    PaymentVerificationResource::makeRejectPaymentAction(),
                ])
                    ->label('Aksi')
                    ->tooltip('Aksi')
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->color('gray')
                    ->dropdownPlacement('bottom-end'),
            ]);
    }

    /**
     * Prepare pre-formatted payment instruction data with public client_key only (never server_key).
     *
     * @return array{
     *     formatted_amount: string,
     *     gateway_reference: string,
     *     payment_mode: string,
     *     payment_channel: string,
     *     channel_label: string,
     *     snap_token: string,
     *     snap_js_url: string,
     *     snap_client_key: string,
     *     payment_url: string,
     *     qris_string: string,
     *     qris_url: string,
     *     va_bank: string,
     *     va_number: string,
     *     expires_at_label: string
     * }
     */
    private function buildInstructionPayload(Payment $record): array
    {
        $settingService = app(PlatformPaymentSettingService::class);
        $snapJsUrl = $settingService->resolveSnapJsUrl(false);
        $clientKey = '';

        if ($record->order !== null && $record->order->company !== null) {
            try {
                $credentials = app(PaymentGatewayResolver::class)->resolveForCompany($record->order->company);
                $snapJsUrl = $settingService->resolveSnapJsUrl($credentials->isProduction);
                $clientKey = $credentials->clientKey;
            } catch (RuntimeException|\DomainException) {
                $clientKey = '';
            }
        }

        $paymentMode = $record->payment_mode instanceof MidtransPaymentMode
            ? $record->payment_mode->value
            : ($record->snap_token ? MidtransPaymentMode::Snap->value : MidtransPaymentMode::CoreApi->value);
        $channelSlug = (string) ($record->payment_channel ?? ($paymentMode === 'snap' ? 'snap' : $record->payment_method->value));
        $channelLabel = MidtransCoreChannel::tryFrom($channelSlug)?->label()
            ?? ($paymentMode === 'snap' ? 'Midtrans Snap' : strtoupper($channelSlug));

        return [
            'formatted_amount' => 'Rp '.number_format((float) $record->amount, 0, ',', '.'),
            'gateway_reference' => (string) ($record->gateway_reference ?? '-'),
            'payment_mode' => $paymentMode,
            'payment_channel' => $channelSlug,
            'channel_label' => $channelLabel,
            'snap_token' => (string) ($record->snap_token ?? ''),
            'snap_js_url' => $snapJsUrl,
            'snap_client_key' => $clientKey,
            'payment_url' => (string) ($record->payment_url ?? ''),
            'qris_string' => (string) ($record->qris_string ?? ''),
            'qris_url' => (string) ($record->qris_url ?? $record->payment_url ?? ''),
            'va_bank' => strtoupper((string) ($record->va_bank ?? '')),
            'va_number' => (string) ($record->va_number ?? ''),
            'expires_at_label' => $record->expires_at?->format('d M Y H:i') ?? '-',
        ];
    }
}
