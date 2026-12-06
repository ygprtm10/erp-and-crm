<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\SalesQuoteResource\Pages;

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
use Modules\Transaction\Filament\Resources\SalesQuoteResource;
use Modules\Transaction\Services\SalesQuoteService;

/**
 * Handles creation of a SalesQuote through SalesQuoteService using bcmath precision.
 */
class CreateSalesQuote extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SalesQuoteResource::class;

    /**
     * Delegate sales quotation persistence to SalesQuoteService without impacting inventory or journals.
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
            return app(SalesQuoteService::class)->createQuote(
                company: $tenant,
                branch: $branch,
                items: $items,
                contact: $contact,
                quoteDate: filled($data['quote_date'] ?? null) ? Carbon::parse((string) $data['quote_date']) : now(),
                validUntil: filled($data['valid_until'] ?? null) ? Carbon::parse((string) $data['valid_until']) : null,
                discountAmount: (string) ($data['discount_amount'] ?? '0.0000'),
                taxAmount: (string) ($data['tax_amount'] ?? '0.0000'),
                notes: filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                terms: filled($data['terms'] ?? null) ? trim((string) $data['terms']) : null,
                createdBy: $user,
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
     * Redirect to ViewSalesQuote immediately after creation.
     */
    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}

