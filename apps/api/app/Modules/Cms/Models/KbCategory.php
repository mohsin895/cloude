<?php

declare(strict_types=1);

namespace App\Modules\Cms\Models;

use App\Core\Database\Model;
use App\Core\Website\RevalidatesWebsite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `kb_categories`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $slug
 * @property string $name
 * @property string $description
 * @property int $sort
 */
class KbCategory extends Model
{
    use RevalidatesWebsite;

    protected $table = 'kb_categories';

    /** @var list<string> */
    protected $fillable = ['slug', 'name', 'description', 'sort'];

    protected function casts(): array
    {
        return [
            'sort' => 'integer',
        ];
    }

    /** @return HasMany<KbArticle, $this> */
    public function articles(): HasMany
    {
        return $this->hasMany(KbArticle::class, 'kb_category_id');
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['kb'];
    }
}
