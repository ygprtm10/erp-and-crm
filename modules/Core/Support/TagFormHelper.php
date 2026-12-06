<?php

declare(strict_types=1);

namespace Modules\Core\Support;

use App\Models\Company;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Actions\CreateQuickTagAction;
use Modules\Core\Models\Tag;

/**
 * Provides reusable native Filament 5 Tag / Division select fields, table columns, and filters scoped to the active tenant.
 */
final class TagFormHelper
{
    /**
     * Build a tenant-scoped multi-select Tag / Division input with inline "+ Tambah Tag" modal creation.
     */
    public static function makeTagSelect(string $fieldName = 'tag_ids', string $label = 'Tag / Divisi'): Select
    {
        return Select::make($fieldName)
            ->label($label)
            ->multiple()
            ->preload()
            ->searchable()
            ->placeholder('Pilih Tag / Divisi (opsional)')
            ->options(static fn (): array => Tag::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->pluck('name', 'id')
                ->all())
            ->createOptionModalHeading('Tambah Tag / Divisi Baru')
            ->createOptionAction(static fn (Action $action): Action => $action
                ->label('+ Tambah Tag')
                ->tooltip('Tambah Tag / Divisi Baru')
                ->modalSubmitActionLabel('Simpan Tag'))
            ->createOptionForm([
                TextInput::make('name')
                    ->label('Nama Tag / Divisi')
                    ->required()
                    ->maxLength(100)
                    ->placeholder('Contoh: Warung, Sewa Kamar, Laundry'),
                Select::make('color')
                    ->label('Warna Badge')
                    ->required()
                    ->default('primary')
                    ->options(Tag::COLOR_OPTIONS),
            ])
            ->createOptionUsing(static function (array $data): int {
                $tenant = Filament::getTenant();

                if (! $tenant instanceof Company) {
                    throw new DomainException('Tenant aktif tidak ditemukan untuk membuat tag baru.');
                }

                $tag = app(CreateQuickTagAction::class)->execute($tenant, $data);

                return (int) $tag->getKey();
            });
    }

    /**
     * Build a native Filament badge table column rendering all tags attached to a record.
     */
    public static function makeTagsColumn(): TextColumn
    {
        return TextColumn::make('tags.name')
            ->label('Tag / Divisi')
            ->badge()
            ->separator(',')
            ->placeholder('-')
            ->toggleable();
    }

    /**
     * Build a tenant-scoped table filter matching records tagged with the selected Tag / Division.
     */
    public static function makeTagFilter(): SelectFilter
    {
        return SelectFilter::make('tag_id')
            ->label('Tag / Divisi')
            ->searchable()
            ->preload()
            ->options(static fn (): array => Tag::query()
                ->orderBy('name')
                ->pluck('name', 'id')
                ->all())
            ->query(static function (Builder $query, array $data): Builder {
                $tagId = (int) ($data['value'] ?? 0);

                if ($tagId <= 0) {
                    return $query;
                }

                return $query->whereHas('tags', static function (Builder $tagQuery) use ($tagId): void {
                    $tagQuery->where('tags.id', $tagId);
                });
            });
    }
}

