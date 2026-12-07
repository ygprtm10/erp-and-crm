<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\LandingTestimonialResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Platform\Filament\Admin\Resources\LandingTestimonialResource;

/**
 * List page for customer testimonials.
 */
class ListLandingTestimonials extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = LandingTestimonialResource::class;

    /**
     * Provide header actions for ListLandingTestimonials.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Tambah Testimoni'),
        ];
    }
}

