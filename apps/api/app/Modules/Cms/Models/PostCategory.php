<?php

declare(strict_types=1);

namespace App\Modules\Cms\Models;

use App\Core\Database\Model;
use App\Core\Website\RevalidatesWebsite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `post_categories`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $slug
 * @property string $name
 */
class PostCategory extends Model
{
    use RevalidatesWebsite;

    protected $table = 'post_categories';

    /** @var list<string> */
    protected $fillable = ['slug', 'name'];

    protected function casts(): array
    {
        return [

        ];
    }

    /** @return HasMany<Post, $this> */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class, 'post_category_id');
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['posts'];
    }
}
