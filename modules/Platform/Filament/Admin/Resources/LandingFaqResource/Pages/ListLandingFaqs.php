<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\LandingFaqResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Platform\Filament\Admin\Resources\LandingFaqResource;

/**
 * List page for website FAQs.
 */
class ListLandingFaqs extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = LandingFaqResource::class;

    /**
     * Provide header actions for ListLandingFaqs.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Tambah FAQ'),
        ];
    }
}

