<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\PurchaseReturnResource\Pages;

use App\Models\Company;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Transaction\Enums\ReturnSettlementMethod;
use Modules\Transaction\Filament\Resources\PurchaseReturnResource;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Services\PurchaseReturnService;

/**
 * Handles creation of Purchase Returns via PurchaseReturnService with optional ?purchase_bill_id prefill support.
 */
class CreatePurchaseReturn extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PurchaseReturnResource::class;

    /**
     * Pre-populate originating PurchaseBill and returnable line items when navigated from PurchaseBillResource quick action.
     */
    protected function fillForm(): void
    {
        parent::fillForm();

        $billId = (int) request()->query('purchase_bill_id', '0');
        if ($billId <= 0) {
            return;
        }

        $bill = PurchaseBill::query()->with('items')->find($billId);
        if (! $bill instanceof PurchaseBill) {
            return;
        }

        $remaining = app(PurchaseReturnService::class)->getRemainingReturnableQuantities($bill);
        $items = [];
        foreach ($bill->items as $item) {
            $left = $remaining[(int) $item->getKey()] ?? '0.0000';
            if (bccomp($left, '0.0000', 4) > 0) {
                $items[] = [
                    'purchase_bill_item_id' => (int) $item->getKey(),
                    'quantity' => bcadd($left, '0', 2),
                ];
            }
        }

        $this->form->fill([
            'purchase_bill_id' => $bill->getKey(),
            'return_date' => now()->toDateString(),
            'settlement_method' => ReturnSettlementMethod::CreditBalance->value,
            'items' => $items,
        ]);
    }

    /**
     * Delegate Purchase Return validation, RBAC enforcement, stock deduction, AP reduction, and journaling to PurchaseReturnService.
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

        $bill = PurchaseBill::query()->find((int) ($data['purchase_bill_id'] ?? 0));
        if (! $bill instanceof PurchaseBill) {
            Notification::make()->title('Tagihan pembelian asal tidak ditemukan.')->danger()->send();
            $this->halt();
        }

        if (isset($data['tag_ids']) && is_array($data['tag_ids']) && $data['tag_ids'] === []) {
            unset($data['tag_ids']);
        }

        try {
            return app(PurchaseReturnService::class)->createReturn($tenant, $bill, $actor, $data);
        } catch (AuthorizationException|DomainException|InvalidArgumentException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
            $this->halt();
        }
    }
}

