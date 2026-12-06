<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\SalesQuoteResource\Pages;

use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Modules\Transaction\Filament\Resources\SalesQuoteResource;
use Modules\Transaction\Models\SalesQuote;
use Modules\Transaction\Models\SalesQuoteItem;
use Modules\Transaction\Services\SalesQuoteService;

/**
 * Handles editing of an unconverted SalesQuote via SalesQuoteService with bcmath recalculation.
 */
class EditSalesQuote extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SalesQuoteResource::class;

    /**
     * Populate line items and attached tag IDs into the edit form state.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        if ($record instanceof SalesQuote) {
            $record->loadMissing(['items', 'tags']);

            $data['tag_ids'] = $record->tags
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            $data['items'] = $record->items
                ->map(static fn (SalesQuoteItem $item): array => [
                    'product_variant_id' => (int) $item->product_variant_id,
                    'quantity' => bcadd((string) $item->quantity, '0', 2),
                    'unit_price' => bcadd((string) $item->unit_price, '0', 2),
                ])
                ->values()
                ->all();
        }

        return $data;
    }

    /**
     * Delegate quotation updates to SalesQuoteService to recalculate totals and sync items/tags atomically.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! $record instanceof SalesQuote) {
            return $record;
        }

        $items = [];
        foreach (array_values($data['items'] ?? []) as $row) {
            if (! is_array($row) || empty($row['product_variant_id'])) {
                continue;
            }

            $items[] = [
                'product_variant_id' => (int) $row['product_variant_id'],
                'quantity' => (string) ($row['quantity'] ?? '1.00'),
                'unit_price' => isset($row['unit_price']) ? (string) $row['unit_price'] : null,
            ];
        }

        try {
            return app(SalesQuoteService::class)->updateQuote(
                quote: $record,
                attributes: [
                    'branch_id' => $data['branch_id'] ?? $record->branch_id,
                    'contact_id' => $data['contact_id'] ?? null,
                    'quote_date' => $data['quote_date'] ?? $record->quote_date->toDateString(),
                    'valid_until' => $data['valid_until'] ?? null,
                    'discount_amount' => (string) ($data['discount_amount'] ?? '0.0000'),
                    'tax_amount' => (string) ($data['tax_amount'] ?? '0.0000'),
                    'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                    'terms' => filled($data['terms'] ?? null) ? trim((string) $data['terms']) : null,
                ],
                items: $items,
                tagIds: is_array($data['tag_ids'] ?? null) ? $data['tag_ids'] : [],
            );
        } catch (DomainException|InvalidArgumentException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();

            $this->halt();
        }
    }

    /**
     * Expose workflow and delete actions in the edit page header.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            ...SalesQuoteResource::getWorkflowActions(),
            DeleteAction::make()
                ->visible(fn (): bool => SalesQuoteResource::canDelete($this->getRecord())),
        ];
    }
}

