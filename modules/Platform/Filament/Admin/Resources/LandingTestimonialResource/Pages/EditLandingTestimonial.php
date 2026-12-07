<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\LandingTestimonialResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Platform\Filament\Admin\Resources\LandingTestimonialResource;

/**
 * Edit page for customer testimonials.
 */
class EditLandingTestimonial extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = LandingTestimonialResource::class;

    /**
     * Provide header actions for EditLandingTestimonial.
     *
     * @return array<int, DeleteAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}

