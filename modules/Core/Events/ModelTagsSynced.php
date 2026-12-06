<?php

declare(strict_types=1);

namespace Modules\Core\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Domain event dispatched after company-validated tags are synchronized onto a taggable transaction model.
 */
class ModelTagsSynced
{
    use Dispatchable;
    use SerializesModels;

    /**
     * Construct the event payload containing the tagged model and validated tag IDs.
     *
     * @param  list<int>  $tagIds
     */
    public function __construct(
        public readonly Model $model,
        public readonly array $tagIds,
    ) {}
}

