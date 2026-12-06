<?php

declare(strict_types=1);

namespace Modules\Accounting\Filament\Resources\ExpenseResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Accounting\Enums\ExpenseStatus;
use Modules\Accounting\Filament\Resources\ExpenseResource;
use Modules\Accounting\Models\Expense;

/**
 * Handles creation of an unpaid operational expense with tenant-validated Tag / Division assignment.
 */
class CreateExpense extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = ExpenseResource::class;

    /**
     * Captured tag IDs to synchronize after the expense record is created.
     *
     * @var array<int, int|string>
     */
    private array $pendingTagIds = [];

    /**
     * Force initial expense status to unpaid and extract tag_ids before persistence.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->pendingTagIds = is_array($data['tag_ids'] ?? null) ? $data['tag_ids'] : [];
        unset($data['tag_ids']);

        $data['status'] = ExpenseStatus::Unpaid->value;

        return $data;
    }

    /**
     * Synchronize validated company tags onto the newly created expense.
     */
    protected function afterCreate(): void
    {
        $record = $this->getRecord();

        if ($record instanceof Expense) {
            $record->syncCompanyTags($this->pendingTagIds);
        }
    }
}
