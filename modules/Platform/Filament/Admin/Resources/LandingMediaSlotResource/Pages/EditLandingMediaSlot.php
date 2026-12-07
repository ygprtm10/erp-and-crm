<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\LandingMediaSlotResource\Pages;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Modules\Platform\Filament\Admin\Resources\LandingMediaSlotResource;
use Modules\Platform\Models\LandingMediaSlot;

/**
 * Edit page for uploading or resetting a public website media slot.
 */
class EditLandingMediaSlot extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = LandingMediaSlotResource::class;

    /**
     * Provide a header action to reset the slot back to placeholder mode.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('resetToPlaceholder')
                ->label('Reset ke Placeholder')
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('warning')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->record instanceof LandingMediaSlot && $this->record->hasUploadedImage())
                ->action(function (): void {
                    if ($this->record instanceof LandingMediaSlot) {
                        $this->record->resetToPlaceholder();
                        $this->fillForm();

                        Notification::make()
                            ->title('Slot berhasil dikembalikan ke mode Placeholder.')
                            ->success()
                            ->send();
                    }
                }),
        ];
    }
}

