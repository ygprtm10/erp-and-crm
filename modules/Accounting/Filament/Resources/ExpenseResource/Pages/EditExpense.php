<?php

declare(strict_types=1);

namespace Modules\Accounting\Filament\Resources\ExpenseResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Accounting\Filament\Resources\ExpenseResource;
use Modules\Accounting\Models\Expense;

/**
 * Handles editing of an unpaid operational expense record including Tag / Division synchronization.
 */
class EditExpense extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = ExpenseResource::class;

    /**
     * Captured tag IDs to synchronize after saving the expense record.
     *
     * @var array<int, int|string>
     */
    private array $pendingTagIds = [];

    /**
     * Populate attached tag IDs into the edit form state.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        if ($record instanceof Expense) {
            $data['tag_ids'] = $record->tags()
                ->withoutGlobalScope('company')
                ->pluck('tags.id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();
        }

        return $data;
    }

    /**
     * Extract tag_ids before updating the expense attributes.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->pendingTagIds = is_array($data['tag_ids'] ?? null) ? $data['tag_ids'] : [];
        unset($data['tag_ids']);

        return $data;
    }

    /**
     * Synchronize updated company tags onto the expense and any linked journals.
     */
    protected function afterSave(): void
    {
        $record = $this->getRecord();

        if ($record instanceof Expense) {
            $record->syncCompanyTags($this->pendingTagIds);
        }
    }

    /**
     * Define header actions shown on the edit page.
     *
     * @return array<int, DeleteAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->visible(fn (): bool => ExpenseResource::canDelete($this->getRecord())),
        ];
    }
}
