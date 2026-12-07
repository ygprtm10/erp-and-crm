<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\HelpArticleResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Platform\Filament\Admin\Resources\HelpArticleResource;

/**
 * List page for Help Center articles.
 */
class ListHelpArticles extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = HelpArticleResource::class;

    /**
     * Provide header actions for ListHelpArticles.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Tulis Panduan Baru'),
        ];
    }
}

