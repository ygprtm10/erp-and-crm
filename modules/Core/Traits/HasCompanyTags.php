<?php

declare(strict_types=1);

namespace Modules\Core\Traits;

use Illuminate\Database\Eloquent\Relations\MorphToMany;
use InvalidArgumentException;
use Modules\Core\Events\ModelTagsSynced;
use Modules\Core\Models\Tag;

/**
 * Adds tenant-isolated polymorphic Tag/Division relationships and cross-tenant sync validation to operational models.
 */
trait HasCompanyTags
{
    /**
     * Define the polymorphic many-to-many relationship to tenant-scoped Tag records.
     */
    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable', 'taggables', 'taggable_id', 'tag_id')
            ->withPivot('company_id');
    }

    /**
     * Synchronize tags onto this model while strictly enforcing that every tag belongs to the same company.
     *
     * @param  array<int, int|string>  $tagIds
     */
    public function syncCompanyTags(array $tagIds, bool $dispatchEvent = true): void
    {
        $companyId = (int) $this->company_id;

        if ($companyId <= 0) {
            throw new InvalidArgumentException('Cannot synchronize tags onto a model without a valid company_id.');
        }

        $normalizedIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $tagIds),
            static fn (int $id): bool => $id > 0,
        )));

        if ($normalizedIds !== []) {
            $validCount = Tag::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->whereIn('id', $normalizedIds)
                ->count();

            /** Reject any tag ID belonging to another tenant or missing from the database. */
            if ($validCount !== count($normalizedIds)) {
                throw new InvalidArgumentException('All tags must exist and belong to the same company.');
            }
        }

        $pivotPayload = [];
        foreach ($normalizedIds as $tagId) {
            $pivotPayload[$tagId] = ['company_id' => $companyId];
        }

        $this->tags()->sync($pivotPayload);
        $this->unsetRelation('tags');

        if ($dispatchEvent) {
            ModelTagsSynced::dispatch($this, $normalizedIds);
        }
    }
}

