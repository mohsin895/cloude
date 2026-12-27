<?php

declare(strict_types=1);

namespace App\Modules\Cms\Models;

use App\Core\Database\Model;
use App\Core\Website\RevalidatesWebsite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `kb_articles`.
 *
 * @property string $id
 * @property string $kb_category_id
 * @property string $slug
 * @property string $title
 * @property string $summary
 * @property string $body_md
 * @property string $status
 * @property CarbonImmutable|null $published_at
 * @property int $sort
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $kind
 * @property string|null $product_scope
 * @property int $views
 * @property int $helpful_yes
 * @property int $helpful_no
 */
class KbArticle extends Model
{
    use RevalidatesWebsite;

    protected $table = 'kb_articles';

    /** @var list<string> */
    protected $fillable = ['kb_category_id', 'slug', 'title', 'summary', 'body_md', 'status', 'published_at', 'sort', 'kind', 'product_scope'];

    protected function casts(): array
    {
        return [
            'published_at' => 'immutable_datetime',
            'sort' => 'integer',
        ];
    }

    /** @return BelongsTo<KbCategory, $this> */
    public function kbCategory(): BelongsTo
    {
        return $this->belongsTo(KbCategory::class, 'kb_category_id');
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['kb', 'kb:'.$this->slug];
    }
}
