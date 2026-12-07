<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\LandingTestimonialResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Platform\Filament\Admin\Resources\LandingTestimonialResource;

/**
 * Create page for customer testimonials.
 */
class CreateLandingTestimonial extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = LandingTestimonialResource::class;
}

