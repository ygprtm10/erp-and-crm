<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\LandingFaqResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Platform\Filament\Admin\Resources\LandingFaqResource;

/**
 * Create page for website FAQs.
 */
class CreateLandingFaq extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = LandingFaqResource::class;
}

