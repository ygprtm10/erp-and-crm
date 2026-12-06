<?php

declare(strict_types=1);

namespace Modules\Accounting\Filament\Resources\JournalResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;
use Modules\Accounting\Enums\JournalStatus;
use Modules\Accounting\Filament\Resources\JournalResource;
use Modules\Accounting\Models\Journal;

/**
 * Handles creation of a balanced draft journal with optional Tag / Division assignment.
 */
class CreateJournal extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = JournalResource::class;

    /**
     * Captured tag IDs to synchronize after the draft journal is created.
     *
     * @var array<int, int|string>
     */
    private array $pendingTagIds = [];

    /**
     * Force draft status, record the creator user ID, and extract tag_ids before saving.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->pendingTagIds = is_array($data['tag_ids'] ?? null) ? $data['tag_ids'] : [];
        unset($data['tag_ids']);

        $data['status'] = JournalStatus::Draft->value;
        $data['created_by'] = Auth::id();

        return $data;
    }

    /**
     * Synchronize validated company tags onto the newly created draft journal.
     */
    protected function afterCreate(): void
    {
        $record = $this->getRecord();

        if ($record instanceof Journal) {
            $record->syncCompanyTags($this->pendingTagIds, dispatchEvent: false);
        }
    }
}
