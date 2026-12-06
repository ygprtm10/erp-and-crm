<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\RecurringInvoiceResource\Pages;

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
use Modules\Transaction\Enums\RecurringFrequency;
use Modules\Transaction\Enums\RecurringInvoiceStatus;
use Modules\Transaction\Filament\Resources\RecurringInvoiceResource;
use Modules\Transaction\Services\RecurringInvoiceService;

/**
 * Handles creation of a RecurringInvoice schedule through RecurringInvoiceService.
 */
class CreateRecurringInvoice extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = RecurringInvoiceResource::class;

    /**
     * Delegate recurring invoice schedule persistence to RecurringInvoiceService.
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
                ->title('Tenant atau cabang tidak valid.')
                ->danger()
                ->send();

            $this->halt();
        }

        $contact = filled($data['contact_id'] ?? null)
            ? Contact::query()->find((int) $data['contact_id'])
            : null;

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
            return app(RecurringInvoiceService::class)->createSchedule(
                company: $tenant,
                branch: $branch,
                name: (string) ($data['name'] ?? ''),
                frequency: RecurringFrequency::from((string) ($data['frequency'] ?? RecurringFrequency::Monthly->value)),
                nextRunDate: Carbon::parse((string) ($data['next_run_date'] ?? now()->toDateString())),
                items: $items,
                contact: $contact,
                intervalCount: (int) ($data['interval_count'] ?? 1),
                dayOfMonth: filled($data['day_of_month'] ?? null) ? (int) $data['day_of_month'] : null,
                dueDays: (int) ($data['due_days'] ?? 7),
                endDate: filled($data['end_date'] ?? null) ? Carbon::parse((string) $data['end_date']) : null,
                autoSendWhatsapp: (bool) ($data['auto_send_whatsapp'] ?? true),
                notes: filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                createdBy: $user,
                tagIds: is_array($data['tag_ids'] ?? null) ? $data['tag_ids'] : [],
                status: RecurringInvoiceStatus::from((string) ($data['status'] ?? RecurringInvoiceStatus::Active->value)),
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
     * Redirect directly to ViewRecurringInvoice after creation.
     */
    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}

