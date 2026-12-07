<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\BlogPostResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Platform\Filament\Admin\Resources\BlogPostResource;

/**
 * List page for SEO blog articles.
 */
class ListBlogPosts extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = BlogPostResource::class;

    /**
     * Provide header actions for ListBlogPosts.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Tulis Artikel Baru'),
        ];
    }
}

