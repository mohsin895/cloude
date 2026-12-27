<?php

declare(strict_types=1);

namespace App\Modules\Cms\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Website\RevalidatesWebsite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `posts`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $post_category_id
 * @property string $slug
 * @property string $title
 * @property string $excerpt
 * @property string $body_md
 * @property string $author_name
 * @property string $status
 * @property CarbonImmutable|null $published_at
 * @property int $reading_minutes
 * @property array<array-key, mixed>|null $seo
 */
class Post extends Model
{
    use Auditable, RevalidatesWebsite;

    protected $table = 'posts';

    /** @var list<string> */
    protected $fillable = ['post_category_id', 'slug', 'title', 'excerpt', 'body_md', 'author_name', 'status', 'published_at', 'reading_minutes', 'seo'];

    protected function casts(): array
    {
        return [
            'published_at' => 'immutable_datetime',
            'reading_minutes' => 'integer',
            'seo' => 'array',
        ];
    }

    /** @return BelongsTo<PostCategory, $this> */
    public function postCategory(): BelongsTo
    {
        return $this->belongsTo(PostCategory::class, 'post_category_id');
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['posts', 'post:'.$this->slug];
    }
}
