<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\BlogPostResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Platform\Filament\Admin\Resources\BlogPostResource;

/**
 * Edit page for updating a bilingual SEO blog article.
 */
class EditBlogPost extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = BlogPostResource::class;

    /**
     * Provide header actions for EditBlogPost.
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

