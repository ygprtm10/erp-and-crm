<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\BlogPostResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Platform\Filament\Admin\Resources\BlogPostResource;

/**
 * Create page for writing a new bilingual SEO blog article.
 */
class CreateBlogPost extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = BlogPostResource::class;
}

