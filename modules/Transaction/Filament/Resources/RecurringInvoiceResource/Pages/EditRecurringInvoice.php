<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\RecurringInvoiceResource\Pages;

use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Modules\Transaction\Filament\Resources\RecurringInvoiceResource;
use Modules\Transaction\Models\RecurringInvoice;
use Modules\Transaction\Models\RecurringInvoiceItem;
use Modules\Transaction\Services\RecurringInvoiceService;

/**
 * Handles editing of a RecurringInvoice schedule through RecurringInvoiceService.
 */
class EditRecurringInvoice extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = RecurringInvoiceResource::class;

    /**
     * Populate schedule items and attached tag IDs into the edit form state.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        if ($record instanceof RecurringInvoice) {
            $record->loadMissing(['items', 'tags']);

            $data['tag_ids'] = $record->tags
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            $data['items'] = $record->items
                ->map(static fn (RecurringInvoiceItem $item): array => [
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
     * Delegate schedule updates, item replacement, and tag sync to RecurringInvoiceService.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! $record instanceof RecurringInvoice) {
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
            return app(RecurringInvoiceService::class)->updateSchedule(
                schedule: $record,
                attributes: [
                    'branch_id' => $data['branch_id'] ?? $record->branch_id,
                    'contact_id' => $data['contact_id'] ?? null,
                    'name' => $data['name'] ?? $record->name,
                    'frequency' => $data['frequency'] ?? $record->frequency,
                    'interval_count' => $data['interval_count'] ?? $record->interval_count,
                    'day_of_month' => $data['day_of_month'] ?? null,
                    'due_days' => $data['due_days'] ?? $record->due_days,
                    'next_run_date' => $data['next_run_date'] ?? $record->next_run_date->toDateString(),
                    'end_date' => $data['end_date'] ?? null,
                    'status' => $data['status'] ?? $record->status,
                    'auto_send_whatsapp' => (bool) ($data['auto_send_whatsapp'] ?? false),
                    'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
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
            ...RecurringInvoiceResource::getWorkflowActions(),
            DeleteAction::make(),
        ];
    }
}

