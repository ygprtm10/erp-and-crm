<?php

declare(strict_types=1);

namespace Modules\Web\Filament\Resources\LaundryStageTemplateResource\Pages;

use App\Models\Company;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Modules\Web\Filament\Resources\LaundryStageTemplateResource;
use Modules\Web\Services\LaundryOperationsService;

/**
 * List page for laundry stage templates with a one-click standard template seeder action.
 */
class ListLaundryStageTemplates extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = LaundryStageTemplateResource::class;

    /**
     * Register header actions for loading default stages or creating a custom stage.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('loadDefaultStages')
                ->label('Muat Tahapan Standar')
                ->icon(Heroicon::OutlinedSparkles)
                ->color('gray')
                ->requiresConfirmation()
                ->action(function (): void {
                    $tenant = Filament::getTenant();

                    if (! $tenant instanceof Company) {
                        return;
                    }

                    app(LaundryOperationsService::class)->seedDefaultStages($tenant);

                    Notification::make()
                        ->title('5 tahapan standar laundry berhasil dimuat.')
                        ->success()
                        ->send();
                }),
            CreateAction::make()->label('Tambah Tahap'),
        ];
    }
}

