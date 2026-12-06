<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\PurchaseOrderResource\Pages;

use App\Models\Company;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Transaction\Filament\Resources\PurchaseOrderResource;
use Modules\Transaction\Services\PurchaseOrderService;

/**
 * Handles creation of a non-posting PurchaseOrder via PurchaseOrderService.
 */
class CreatePurchaseOrder extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PurchaseOrderResource::class;

    /**
     * Delegate PurchaseOrder creation to PurchaseOrderService using bcmath precision.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $tenant = Filament::getTenant();
        /** @var User|null $user */
        $user = Auth::user();
        $branch = Branch::query()->find((int) ($data['branch_id'] ?? 0));
        $supplier = Contact::query()->find((int) ($data['contact_id'] ?? 0));

        if (! $tenant instanceof Company || ! $branch instanceof Branch || ! $supplier instanceof Contact) {
            Notification::make()->title('Tenant, cabang, atau supplier tidak valid.')->danger()->send();
            $this->halt();
        }

        try {
            return app(PurchaseOrderService::class)->createOrder(
                company: $tenant,
                branch: $branch,
                supplier: $supplier,
                items: array_values($data['items'] ?? []),
                poDate: filled($data['po_date'] ?? null) ? Carbon::parse((string) $data['po_date']) : now(),
                expectedDate: filled($data['expected_date'] ?? null) ? Carbon::parse((string) $data['expected_date']) : null,
                discountAmount: (string) ($data['discount_amount'] ?? '0.0000'),
                taxAmount: (string) ($data['tax_amount'] ?? '0.0000'),
                notes: filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                createdBy: $user,
                tagIds: is_array($data['tag_ids'] ?? null) ? $data['tag_ids'] : [],
            );
        } catch (DomainException|InvalidArgumentException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
            $this->halt();
        }
    }

    /**
     * Redirect to ViewPurchaseOrder immediately after creation.
     */
    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}

