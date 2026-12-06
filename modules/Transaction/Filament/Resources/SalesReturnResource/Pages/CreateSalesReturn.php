<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\SalesReturnResource\Pages;

use App\Models\Company;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Transaction\Enums\ReturnSettlementMethod;
use Modules\Transaction\Filament\Resources\SalesReturnResource;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Services\SalesReturnService;

/**
 * Handles creation of Sales Returns via SalesReturnService with optional ?order_id prefill support.
 */
class CreateSalesReturn extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SalesReturnResource::class;

    /**
     * Pre-populate originating Order and returnable line items when navigated from OrderResource quick action.
     */
    protected function fillForm(): void
    {
        parent::fillForm();

        $orderId = (int) request()->query('order_id', '0');
        if ($orderId <= 0) {
            return;
        }

        $order = Order::query()->with('items')->find($orderId);
        if (! $order instanceof Order) {
            return;
        }

        $remaining = app(SalesReturnService::class)->getRemainingReturnableQuantities($order);
        $items = [];
        foreach ($order->items as $item) {
            $left = $remaining[(int) $item->getKey()] ?? '0.0000';
            if (bccomp($left, '0.0000', 4) > 0) {
                $items[] = [
                    'order_item_id' => (int) $item->getKey(),
                    'quantity' => bcadd($left, '0', 2),
                ];
            }
        }

        $this->form->fill([
            'order_id' => $order->getKey(),
            'return_date' => now()->toDateString(),
            'settlement_method' => ReturnSettlementMethod::CreditBalance->value,
            'items' => $items,
        ]);
    }

    /**
     * Delegate Sales Return validation, stock restoration, AR adjustment, and journaling to SalesReturnService.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $tenant = Filament::getTenant();
        /** @var User|null $actor */
        $actor = Auth::user();

        if (! $tenant instanceof Company) {
            Notification::make()->title('Tenant aktif tidak ditemukan.')->danger()->send();
            $this->halt();
        }

        $order = Order::query()->find((int) ($data['order_id'] ?? 0));
        if (! $order instanceof Order) {
            Notification::make()->title('Tagihan penjualan asal tidak ditemukan.')->danger()->send();
            $this->halt();
        }

        if (isset($data['tag_ids']) && is_array($data['tag_ids']) && $data['tag_ids'] === []) {
            unset($data['tag_ids']);
        }

        try {
            return app(SalesReturnService::class)->createReturn($tenant, $order, $actor, $data);
        } catch (DomainException|InvalidArgumentException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
            $this->halt();
        }
    }
}

