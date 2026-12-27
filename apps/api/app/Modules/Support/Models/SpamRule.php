<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `support_spam_rules`.
 *
 * @property string $id
 * @property string $kind
 * @property string $pattern
 * @property int $weight
 * @property bool $active
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SpamRule extends Model
{
    protected $table = 'support_spam_rules';

    /** @var list<string> */
    protected $fillable = ['kind', 'pattern', 'weight', 'active'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'weight' => 'integer',
        ];
    }
}
