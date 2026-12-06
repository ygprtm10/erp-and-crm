<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\PurchaseOrderResource\Pages;

use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Modules\Transaction\Filament\Resources\PurchaseOrderResource;
use Modules\Transaction\Models\PurchaseOrder;
use Modules\Transaction\Models\PurchaseOrderItem;
use Modules\Transaction\Services\PurchaseOrderService;

/**
 * Handles editing of an open PurchaseOrder through PurchaseOrderService.
 */
class EditPurchaseOrder extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PurchaseOrderResource::class;

    /**
     * Populate line items and attached tag IDs into the edit form state.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        if ($record instanceof PurchaseOrder) {
            $record->loadMissing(['items', 'tags']);

            $data['tag_ids'] = $record->tags->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            $data['items'] = $record->items->map(static fn (PurchaseOrderItem $item): array => [
                'product_variant_id' => $item->product_variant_id,
                'item_name' => $item->item_name,
                'unit' => $item->unit,
                'quantity' => bcadd((string) $item->quantity, '0', 2),
                'unit_cost' => bcadd((string) $item->unit_cost, '0', 2),
            ])->values()->all();
        }

        return $data;
    }

    /**
     * Delegate PurchaseOrder updates to PurchaseOrderService.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! $record instanceof PurchaseOrder) {
            return $record;
        }

        try {
            return app(PurchaseOrderService::class)->updateOrder(
                po: $record,
                attributes: [
                    'branch_id' => $data['branch_id'] ?? $record->branch_id,
                    'contact_id' => $data['contact_id'] ?? $record->contact_id,
                    'po_date' => $data['po_date'] ?? $record->po_date->toDateString(),
                    'expected_date' => $data['expected_date'] ?? null,
                    'discount_amount' => (string) ($data['discount_amount'] ?? '0.0000'),
                    'tax_amount' => (string) ($data['tax_amount'] ?? '0.0000'),
                    'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                ],
                items: array_values($data['items'] ?? []),
                tagIds: is_array($data['tag_ids'] ?? null) ? $data['tag_ids'] : [],
            );
        } catch (DomainException|InvalidArgumentException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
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
            ...PurchaseOrderResource::getWorkflowActions(),
            DeleteAction::make()->visible(fn (): bool => PurchaseOrderResource::canDelete($this->getRecord())),
        ];
    }
}

