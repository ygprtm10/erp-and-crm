<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\OrderResource\Pages;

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
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Support\OrderUiContext;

/**
 * Handles creation of a new invoice or transaction order via OrderCreationService without requiring a POS shift.
 */
class CreateOrder extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = OrderResource::class;

    /**
     * Delegate order creation to OrderCreationService with tenant isolation, snapshots, and audit logging.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $tenant = Filament::getTenant();
        /** @var User|null $user */
        $user = Auth::user();
        $branch = Branch::query()->find((int) ($data['branch_id'] ?? 0));

        if (! $tenant instanceof Company || ! $branch instanceof Branch) {
            Notification::make()
                ->title('Tenant atau cabang transaksi tidak valid.')
                ->danger()
                ->send();

            $this->halt();
        }

        $contact = filled($data['contact_id'] ?? null)
            ? Contact::query()->find((int) $data['contact_id'])
            : null;

        $requestedChannel = OrderChannel::tryFrom((string) ($data['channel'] ?? OrderChannel::Invoice->value))
            ?? OrderChannel::Invoice;

        /** Guard against selecting POS or inactive channels when the module is disabled for the tenant. */
        $allowedChannels = OrderUiContext::getAllowedChannels($tenant);
        $channel = array_key_exists($requestedChannel->value, $allowedChannels)
            ? $requestedChannel
            : OrderChannel::Invoice;

        $items = [];

        foreach (array_values($data['items'] ?? []) as $row) {
            if (! is_array($row) || empty($row['product_variant_id'])) {
                continue;
            }

            $items[] = [
                'product_variant_id' => (int) $row['product_variant_id'],
                'qty' => (string) ($row['qty'] ?? '1.00'),
                'notes' => isset($row['notes']) && trim((string) $row['notes']) !== ''
                    ? trim((string) $row['notes'])
                    : null,
            ];
        }

        $dueDate = filled($data['due_date'] ?? null)
            ? Carbon::parse((string) $data['due_date'])
            : null;

        try {
            return app(OrderCreationService::class)->createOrder(
                company: $tenant,
                branch: $branch,
                channel: $channel,
                items: $items,
                contact: $contact,
                createdBy: $user,
                notes: isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                dueDate: $dueDate,
                voucherCode: isset($data['voucher_code']) && trim((string) $data['voucher_code']) !== ''
                    ? trim((string) $data['voucher_code'])
                    : null,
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
     * Redirect directly to ViewOrder after creating an order so payment actions are immediately available.
     */
    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}

