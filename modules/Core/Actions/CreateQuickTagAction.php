<?php

declare(strict_types=1);

namespace Modules\Core\Actions;

use App\Models\Company;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Core\Models\Tag;

/**
 * Creates a tenant-scoped Tag/Division inline from transaction, expense, or report forms.
 */
class CreateQuickTagAction
{
    /**
     * Validate input and create a uniquely slugged active tag belonging to the given company.
     *
     * @param  array{name?: mixed, color?: mixed}  $data
     */
    public function execute(Company $company, array $data): Tag
    {
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '') {
            throw new InvalidArgumentException('Nama Tag / Divisi wajib diisi.');
        }

        $color = trim((string) ($data['color'] ?? 'primary'));
        if (! array_key_exists($color, Tag::COLOR_OPTIONS)) {
            $color = 'primary';
        }

        $baseSlug = Str::slug($name);
        if ($baseSlug === '') {
            $baseSlug = 'tag-'.Str::lower(Str::random(6));
        }

        /** Reuse existing active tag when the exact slug already exists for this company. */
        $existing = Tag::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('slug', $baseSlug)
            ->first();

        if ($existing instanceof Tag) {
            if (! $existing->is_active) {
                $existing->update(['is_active' => true]);
            }

            return $existing;
        }

        return Tag::query()
            ->withoutGlobalScope('company')
            ->create([
                'company_id' => $company->getKey(),
                'name' => Str::limit($name, 100, ''),
                'slug' => Str::limit($baseSlug, 120, ''),
                'color' => $color,
                'is_active' => true,
            ]);
    }
}

