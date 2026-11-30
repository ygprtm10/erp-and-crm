<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\OrderResource\RelationManagers;

use App\Models\Company;
use App\Models\User;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderStage;
use Modules\Transaction\Services\OrderStageService;
use Modules\Transaction\Support\OrderUiContext;

/**
 * Displays operational execution stages on ViewOrder (read-only for Laundry, interactive for non-laundry service orders).
 */
class OrderStagesRelationManager extends RelationManager
{
    /**
     * The Eloquent relationship name on the parent Order model.
     */
    protected static string $relationship = 'stages';

    /**
     * The title displayed above the relation table.
     */
    protected static ?string $title = 'Tahapan Pengerjaan';

    /**
     * Restrict the stages relation tab strictly to orders with viewable stage history.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (! $ownerRecord instanceof Order) {
            return false;
        }

        $company = $ownerRecord->company ?? Company::query()->find($ownerRecord->company_id);

        if (! $company instanceof Company) {
            return false;
        }

        return OrderUiContext::canViewWorkStagesHistory($company, $ownerRecord);
    }

    /**
     * Keep Laundry order stage history strictly read-only while allowing service orders to run stage actions.
     */
    public function isReadOnly(): bool
    {
        return ! $this->canMutateParentStages();
    }

    /**
     * Prevent creating stages outside OrderStageService.
     */
    public function canCreate(): bool
    {
        return false;
    }

    /**
     * Prevent editing stage audit entries directly.
     */
    public function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent deleting stage audit entries.
     */
    public function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the order stages table schema with service-only stage mutation actions.
     */
    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('started_at', 'desc')
            ->columns([
                TextColumn::make('stage_name')
                    ->label('Tahapan')
                    ->badge(),
                TextColumn::make('started_at')
                    ->label('Mulai')
                    ->dateTime(),
                TextColumn::make('completed_at')
                    ->label('Selesai')
                    ->dateTime()
                    ->placeholder('Berlangsung'),
                TextColumn::make('notes')
                    ->label('Catatan')
                    ->wrap()
                    ->placeholder('-'),
            ])
            ->headerActions([
                Action::make('startServiceStage')
                    ->label('Tambah Tahapan Jasa')
                    ->icon(Heroicon::OutlinedPlusCircle)
                    ->color('info')
                    ->visible(fn (): bool => $this->canMutateParentStages())
                    ->schema([
                        TextInput::make('stage_name')
                            ->label('Nama Tahapan')
                            ->required()
                            ->maxLength(64)
                            ->placeholder('Misal: Pengerjaan / Uji Coba / Serah Terima'),
                        Textarea::make('notes')
                            ->label('Catatan Tahapan')
                            ->rows(2)
                            ->nullable(),
                    ])
                    ->action(function (array $data, Action $action): void {
                        $ownerRecord = $this->getOwnerRecord();

                        if (! $ownerRecord instanceof Order) {
                            return;
                        }

                        /** @var User|null $user */
                        $user = Auth::user();

                        try {
                            app(OrderStageService::class)->startStage(
                                order: $ownerRecord,
                                stageName: (string) $data['stage_name'],
                                notes: $data['notes'] ?? null,
                                actor: $user,
                            );

                            Notification::make()
                                ->title('Tahapan jasa baru berhasil ditambahkan.')
                                ->success()
                                ->send();
                        } catch (DomainException|InvalidArgumentException $exception) {
                            Notification::make()
                                ->title($exception->getMessage())
                                ->danger()
                                ->send();

                            $action->halt();
                        }
                    }),
            ])
            ->recordActions([
                Action::make('completeServiceStage')
                    ->label('Selesaikan Tahap')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (OrderStage $record): bool => $this->canMutateParentStages() && $record->completed_at === null)
                    ->schema([
                        Textarea::make('notes')
                            ->label('Catatan Penyelesaian')
                            ->rows(2)
                            ->nullable(),
                    ])
                    ->action(function (OrderStage $record, array $data, Action $action): void {
                        /** @var User|null $user */
                        $user = Auth::user();

                        try {
                            app(OrderStageService::class)->completeStage(
                                stage: $record,
                                notes: $data['notes'] ?? null,
                                actor: $user,
                            );

                            Notification::make()
                                ->title('Tahapan jasa berhasil diselesaikan.')
                                ->success()
                                ->send();
                        } catch (DomainException|InvalidArgumentException $exception) {
                            Notification::make()
                                ->title($exception->getMessage())
                                ->danger()
                                ->send();

                            $action->halt();
                        }
                    }),
            ]);
    }

    /**
     * Determine whether the parent order permits interactive stage mutation inside OrderResource.
     */
    private function canMutateParentStages(): bool
    {
        $ownerRecord = $this->getOwnerRecord();

        if (! $ownerRecord instanceof Order || $ownerRecord->order_status === OrderStatus::Cancelled) {
            return false;
        }

        $company = $ownerRecord->company ?? Company::query()->find($ownerRecord->company_id);

        return $company instanceof Company && OrderUiContext::canMutateWorkStagesInOrderResource($company, $ownerRecord);
    }
}
