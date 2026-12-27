<?php

declare(strict_types=1);

namespace App\Modules\Administration\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `announcements`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $title
 * @property string $body_md
 * @property string $level
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property bool $published
 */
class Announcement extends Model
{
    protected $table = 'announcements';

    /** @var list<string> */
    protected $fillable = ['title', 'body_md', 'level', 'starts_at', 'ends_at', 'published'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'published' => 'boolean',
        ];
    }
}
