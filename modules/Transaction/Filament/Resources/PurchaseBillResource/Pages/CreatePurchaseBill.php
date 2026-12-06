<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\PurchaseBillResource\Pages;

use App\Models\Company;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Transaction\Filament\Resources\PurchaseBillResource;
use Modules\Transaction\Services\PurchaseBillService;

/**
 * Handles creation of a PurchaseBill via PurchaseBillService with conditional stock-in and AP journal posting.
 */
class CreatePurchaseBill extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PurchaseBillResource::class;

    /**
     * Delegate PurchaseBill creation to PurchaseBillService.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $tenant = Filament::getTenant();
        /** @var User|null $user */
        $user = Auth::user();

        if (! $tenant instanceof Company) {
            Notification::make()->title('Tenant aktif tidak ditemukan.')->danger()->send();
            $this->halt();
        }

        try {
            return app(PurchaseBillService::class)->createBill($tenant, $user, $data);
        } catch (DomainException|InvalidArgumentException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
            $this->halt();
        }
    }

    /**
     * Redirect directly to ViewPurchaseBill after creation so payment recording is immediately available.
     */
    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}

