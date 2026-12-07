<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\BlogCategoryResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Platform\Filament\Admin\Resources\BlogCategoryResource;

/**
 * Create page for blog categories.
 */
class CreateBlogCategory extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = BlogCategoryResource::class;
}

