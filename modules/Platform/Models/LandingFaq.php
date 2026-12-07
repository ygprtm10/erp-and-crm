<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Platform\Enums\FaqPlacement;
use Modules\Platform\Models\Concerns\ClearsLandingCmsCache;

/**
 * Bilingual FAQ record targeting the landing page, pricing page, or both.
 *
 * @property int $id
 * @property FaqPlacement $placement
 * @property string $question_id
 * @property string $question_en
 * @property string $answer_id
 * @property string $answer_en
 * @property bool $is_active
 * @property int $sort_order
 */
class LandingFaq extends Model
{
    use ClearsLandingCmsCache;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'placement',
        'question_id',
        'question_en',
        'answer_id',
        'answer_en',
        'is_active',
        'sort_order',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'placement' => FaqPlacement::class,
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}

