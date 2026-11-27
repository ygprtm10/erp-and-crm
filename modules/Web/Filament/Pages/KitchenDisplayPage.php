<?php

declare(strict_types=1);

namespace Modules\Web\Filament\Pages;

use App\Concerns\RequiresModule;
use App\Models\Company;
use BackedEnum;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Computed;
use Modules\Transaction\Enums\KitchenStatus;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderItem;
use Modules\Web\Filament\Support\WebLabels;
use Modules\Web\Services\KitchenDisplayService;
use UnitEnum;

/**
 * Real-time Kitchen Display System (KDS) board polling active QR and POS kitchen tickets.
 */
class KitchenDisplayPage extends Page
{
    use RequiresModule;

    /**
     * The Blade view rendered by this Filament page.
     */
    protected string $view = 'web::filament.pages.kitchen-display';

    /**
     * Expand the KDS board across the full viewport width for multi-ticket kitchen monitoring.
     */
    protected Width|string|null $maxContentWidth = Width::Full;

    /**
     * The sidebar navigation icon for this page.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFire;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Layar Dapur (KDS)';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Transaksi & POS';

    /**
     * Sort order inside the Transaksi & POS navigation group.
     */
    protected static ?int $navigationSort = 4;

    /**
     * The page title displayed in the header.
     */
    protected static ?string $title = 'Layar Dapur (KDS)';

    /**
     * Return the required module slug controlling access to this page.
     */
    public static function requiredModuleSlug(): string
    {
        return 'qr_order';
    }

    /**
     * Compute active ticket and item status counts for the KDS summary bar.
     *
     * @return array{active_orders: int, queued_items: int, cooking_items: int, done_items: int}
     */
    #[Computed]
    public function kitchenMetrics(): array
    {
        $orders = $this->kitchenOrders;
        $queuedItems = 0;
        $cookingItems = 0;
        $doneItems = 0;

        foreach ($orders as $order) {
            foreach ($order['items'] as $item) {
                if ($item['is_queued']) {
                    $queuedItems++;
                } elseif ($item['is_cooking']) {
                    $cookingItems++;
                } elseif ($item['is_done']) {
                    $doneItems++;
                }
            }
        }

        return [
            'active_orders' => count($orders),
            'queued_items' => $queuedItems,
            'cooking_items' => $cookingItems,
            'done_items' => $doneItems,
        ];
    }

    /**
     * Load and format FIFO active kitchen orders for the active tenant.
     *
     * @return list<array{
     *     id: int,
     *     order_number: string,
     *     table_label: string,
     *     channel_label: string,
     *     branch_name: string,
     *     waiting_label: string,
     *     created_time: string,
     *     notes: string|null,
     *     status_label: string,
     *     status_color: string,
     *     items: list<array{
     *         id: int,
     *         name: string,
     *         qty: string,
     *         unit: string,
     *         notes: string|null,
     *         status_label: string,
     *         status_color: string,
     *         is_queued: bool,
     *         is_cooking: bool,
     *         is_done: bool
     *     }>
     * }>
     */
    #[Computed]
    public function kitchenOrders(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        return app(KitchenDisplayService::class)
            ->getActiveKitchenOrders((int) $tenant->getKey())
            ->map(static function (Order $order): array {
                $tableLabel = $order->posTable !== null
                    ? 'Meja '.$order->posTable->table_number
                    : 'Takeaway / Kasir';

                $channelLabel = $order->channel === OrderChannel::QrOrder ? 'QR Order' : 'POS';

                $items = $order->items
                    ->map(static fn (OrderItem $item): array => [
                        'id' => (int) $item->getKey(),
                        'name' => $item->item_name_snapshot,
                        'qty' => rtrim(rtrim((string) $item->qty, '0'), '.'),
                        'unit' => $item->unit_snapshot,
                        'notes' => $item->notes,
                        'status_label' => WebLabels::kitchenStatusLabel($item->kitchen_status),
                        'status_color' => WebLabels::kitchenStatusColor($item->kitchen_status),
                        'is_queued' => $item->kitchen_status === KitchenStatus::Queued,
                        'is_cooking' => $item->kitchen_status === KitchenStatus::Cooking,
                        'is_done' => $item->kitchen_status === KitchenStatus::Done,
                    ])
                    ->values()
                    ->all();

                return [
                    'id' => (int) $order->getKey(),
                    'order_number' => $order->order_number,
                    'table_label' => $tableLabel,
                    'channel_label' => $channelLabel,
                    'branch_name' => $order->branch?->name ?? '-',
                    'waiting_label' => $order->created_at?->diffForHumans() ?? '-',
                    'created_time' => $order->created_at?->format('H:i') ?? '-',
                    'notes' => $order->notes,
                    'status_label' => WebLabels::orderStatusLabel($order->order_status),
                    'status_color' => WebLabels::orderStatusColor($order->order_status),
                    'items' => $items,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Advance a kitchen line item to cooking or done while preserving strict tenant ownership.
     */
    public function advanceItemStatus(int $itemId, string $targetStatus): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return;
        }

        $item = OrderItem::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->find($itemId);

        if (! $item instanceof OrderItem) {
            Notification::make()
                ->title('Item pesanan dapur tidak ditemukan.')
                ->danger()
                ->send();

            return;
        }

        $statusEnum = KitchenStatus::tryFrom($targetStatus);

        if (! $statusEnum instanceof KitchenStatus) {
            return;
        }

        try {
            $updated = app(KitchenDisplayService::class)->advanceItemKitchenStatus($item, $statusEnum);
            unset($this->kitchenOrders, $this->kitchenMetrics);

            Notification::make()
                ->title("{$updated->item_name_snapshot} -> ".WebLabels::kitchenStatusLabel($statusEnum))
                ->success()
                ->send();
        } catch (DomainException $exception) {
            Notification::make()
                ->title('Gagal memperbarui status dapur')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Mark an entire kitchen ticket as done and served.
     */
    public function markOrderServed(int $orderId): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return;
        }

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenant->getKey())
            ->find($orderId);

        if (! $order instanceof Order) {
            Notification::make()
                ->title('Pesanan dapur tidak ditemukan.')
                ->danger()
                ->send();

            return;
        }

        try {
            $served = app(KitchenDisplayService::class)->markOrderServed($order);
            unset($this->kitchenOrders, $this->kitchenMetrics);

            Notification::make()
                ->title("Pesanan {$served->order_number} ditandai siap disajikan.")
                ->success()
                ->send();
        } catch (DomainException $exception) {
            Notification::make()
                ->title('Gagal menyelesaikan pesanan')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        }
    }
}

