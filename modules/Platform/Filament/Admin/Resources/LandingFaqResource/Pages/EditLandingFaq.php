<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\LandingFaqResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Platform\Filament\Admin\Resources\LandingFaqResource;

/**
 * Edit page for website FAQs.
 */
class EditLandingFaq extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = LandingFaqResource::class;

    /**
     * Provide header actions for EditLandingFaq.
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

