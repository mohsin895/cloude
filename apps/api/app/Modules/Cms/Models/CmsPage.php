<?php

declare(strict_types=1);

namespace App\Modules\Cms\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Website\RevalidatesWebsite;
use App\Modules\Identity\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `cms_pages`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $slug
 * @property string $title
 * @property string $body_md
 * @property string $status
 * @property string $version
 * @property CarbonImmutable|null $effective_date
 * @property CarbonImmutable|null $published_at
 * @property array<array-key, mixed>|null $seo
 * @property string|null $updated_by
 */
class CmsPage extends Model
{
    use Auditable, RevalidatesWebsite;

    protected $table = 'cms_pages';

    /** @var list<string> */
    protected $fillable = ['slug', 'title', 'body_md', 'status', 'version', 'effective_date', 'published_at', 'seo', 'updated_by'];

    protected function casts(): array
    {
        return [
            'effective_date' => 'immutable_date',
            'published_at' => 'immutable_datetime',
            'seo' => 'array',
        ];
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'updated_by');
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['page:'.$this->slug];
    }
}
