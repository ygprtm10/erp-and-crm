<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\HelpArticleResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Platform\Filament\Admin\Resources\HelpArticleResource;

/**
 * Edit page for updating a Help Center article.
 */
class EditHelpArticle extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = HelpArticleResource::class;

    /**
     * Provide header actions for EditHelpArticle.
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

