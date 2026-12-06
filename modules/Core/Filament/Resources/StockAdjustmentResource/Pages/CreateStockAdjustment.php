<?php

declare(strict_types=1);

namespace Modules\Core\Filament\Resources\StockAdjustmentResource\Pages;

use App\Models\Company;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Core\Filament\Resources\StockAdjustmentResource;
use Modules\Core\Services\StockAdjustmentService;

/**
 * Handles creation of Stock Opname / Adjustment documents strictly via StockAdjustmentService.
 */
class CreateStockAdjustment extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = StockAdjustmentResource::class;

    /**
     * Delegate Stock Adjustment creation, locking, movement logging, and conditional journaling to StockAdjustmentService.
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

        try {
            return app(StockAdjustmentService::class)->createAdjustment($tenant, $actor, $data);
        } catch (DomainException|InvalidArgumentException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();

            $this->halt();
        }
    }
}

