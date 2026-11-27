<?php

declare(strict_types=1);

namespace Modules\Web\Services;

use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Transaction\Enums\KitchenStatus;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderItem;
use Modules\Transaction\Models\OrderLog;

/**
 * Coordinates Kitchen Display System (KDS) queues and atomic order status progression.
 */
class KitchenDisplayService
{
    /**
     * Retrieve active FIFO kitchen orders for the given tenant and optional branch.
     *
     * @return Collection<int, Order>
     */
    public function getActiveKitchenOrders(int $companyId, ?int $branchId = null): Collection
    {
        return Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->when($branchId !== null, static fn (Builder $query) => $query->where('branch_id', $branchId))
            ->whereIn('channel', [OrderChannel::QrOrder->value, OrderChannel::Pos->value])
            ->whereIn('order_status', [OrderStatus::Pending->value, OrderStatus::Cooking->value])
            ->whereHas('items', static function (Builder $query): void {
                $query->withoutGlobalScope('company')
                    ->whereIn('kitchen_status', [
                        KitchenStatus::Queued->value,
                        KitchenStatus::Cooking->value,
                        KitchenStatus::Done->value,
                    ]);
            })
            ->with([
                'items' => static fn ($query) => $query->withoutGlobalScope('company')->orderBy('id'),
                'posTable' => static fn ($query) => $query->withoutGlobalScope('company'),
                'branch' => static fn ($query) => $query->withoutGlobalScope('company'),
                'contact' => static fn ($query) => $query->withoutGlobalScope('company'),
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Advance a single order item's kitchen status and automatically synchronize parent order status.
     */
    public function advanceItemKitchenStatus(OrderItem $item, KitchenStatus $targetStatus): OrderItem
    {
        return DB::transaction(function () use ($item, $targetStatus): OrderItem {
            $lockedItem = OrderItem::query()
                ->withoutGlobalScope('company')
                ->whereKey($item->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedItem instanceof OrderItem) {
                throw new DomainException('Kitchen order item not found.');
            }

            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->whereKey($lockedItem->order_id)
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder instanceof Order) {
                throw new DomainException('Parent order not found for kitchen item.');
            }

            if (in_array($lockedOrder->order_status, [OrderStatus::Cancelled, OrderStatus::Completed], true)) {
                throw new DomainException('Cannot update kitchen status on a cancelled or completed order.');
            }

            $lockedItem->update([
                'kitchen_status' => $targetStatus,
            ]);

            $orderItems = OrderItem::query()
                ->withoutGlobalScope('company')
                ->where('order_id', $lockedOrder->getKey())
                ->get();

            $allDone = $orderItems->isNotEmpty() && $orderItems->every(
                static fn (OrderItem $orderItem): bool => $orderItem->kitchen_status === KitchenStatus::Done,
            );

            if ($allDone) {
                if ($lockedOrder->order_status !== OrderStatus::Served) {
                    $lockedOrder->update([
                        'order_status' => OrderStatus::Served,
                    ]);

                    OrderLog::query()
                        ->withoutGlobalScope('company')
                        ->create([
                            'company_id' => $lockedOrder->company_id,
                            'order_id' => $lockedOrder->getKey(),
                            'event' => 'kds_order_served',
                            'payload' => [
                                'order_number' => $lockedOrder->order_number,
                                'trigger_item_id' => $lockedItem->getKey(),
                            ],
                            'created_by' => null,
                        ]);
                }

                return $lockedItem->refresh()->load('order');
            }

            $hasCookingOrDone = $orderItems->contains(
                static fn (OrderItem $orderItem): bool => in_array(
                    $orderItem->kitchen_status,
                    [KitchenStatus::Cooking, KitchenStatus::Done],
                    true,
                ),
            );

            if ($hasCookingOrDone && $lockedOrder->order_status === OrderStatus::Pending) {
                $lockedOrder->update([
                    'order_status' => OrderStatus::Cooking,
                ]);

                OrderLog::query()
                    ->withoutGlobalScope('company')
                    ->create([
                        'company_id' => $lockedOrder->company_id,
                        'order_id' => $lockedOrder->getKey(),
                        'event' => 'kds_order_cooking',
                        'payload' => [
                            'order_number' => $lockedOrder->order_number,
                            'trigger_item_id' => $lockedItem->getKey(),
                        ],
                        'created_by' => null,
                    ]);
            }

            return $lockedItem->refresh()->load('order');
        });
    }

    /**
     * Atomically mark all line items of an order as done and transition the parent order to served.
     */
    public function markOrderServed(Order $order): Order
    {
        return DB::transaction(function () use ($order): Order {
            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder instanceof Order) {
                throw new DomainException('Order not found.');
            }

            if (in_array($lockedOrder->order_status, [OrderStatus::Cancelled, OrderStatus::Completed], true)) {
                throw new DomainException('Cannot mark a cancelled or completed order as served.');
            }

            OrderItem::query()
                ->withoutGlobalScope('company')
                ->where('order_id', $lockedOrder->getKey())
                ->update([
                    'kitchen_status' => KitchenStatus::Done->value,
                ]);

            $lockedOrder->update([
                'order_status' => OrderStatus::Served,
            ]);

            OrderLog::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedOrder->company_id,
                    'order_id' => $lockedOrder->getKey(),
                    'event' => 'kds_order_served',
                    'payload' => [
                        'order_number' => $lockedOrder->order_number,
                        'marked_all_items' => true,
                    ],
                    'created_by' => null,
                ]);

            return $lockedOrder->refresh()->load('items');
        });
    }
}

