<?php

declare(strict_types=1);

namespace Modules\Accounting\Listeners;

use Modules\Accounting\Models\Journal;
use Modules\Core\Events\ModelTagsSynced;

/**
 * Synchronizes tag updates from source transactions (Order, Expense) onto their linked posted or draft journals.
 */
class SyncRelatedJournalTagsListener
{
    /**
     * Propagate updated tag IDs to any Accounting journals referencing the updated source model.
     */
    public function handle(ModelTagsSynced $event): void
    {
        $source = $event->model;

        if ($source instanceof Journal) {
            return;
        }

        $companyId = (int) ($source->getAttribute('company_id') ?? 0);
        $sourceId = (int) $source->getKey();

        if ($companyId <= 0 || $sourceId <= 0) {
            return;
        }

        $journals = Journal::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('reference_type', $source::class)
            ->where('reference_id', $sourceId)
            ->get();

        foreach ($journals as $journal) {
            /** Sync tags without re-dispatching ModelTagsSynced to avoid recursive loops. */
            $journal->syncCompanyTags($event->tagIds, dispatchEvent: false);
        }
    }
}

