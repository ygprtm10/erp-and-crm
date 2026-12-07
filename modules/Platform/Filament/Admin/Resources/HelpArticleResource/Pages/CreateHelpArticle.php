<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\HelpArticleResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Platform\Filament\Admin\Resources\HelpArticleResource;

/**
 * Create page for authoring a Help Center article.
 */
class CreateHelpArticle extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = HelpArticleResource::class;
}

