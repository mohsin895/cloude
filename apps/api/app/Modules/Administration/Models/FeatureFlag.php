<?php

declare(strict_types=1);

namespace App\Modules\Administration\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `feature_flags`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $key
 * @property bool $enabled
 * @property array<array-key, mixed>|null $rules
 * @property string|null $description
 */
class FeatureFlag extends Model
{
    use Auditable;

    protected $table = 'feature_flags';

    /** @var list<string> */
    protected $fillable = ['key', 'enabled', 'rules', 'description'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'rules' => 'array',
        ];
    }
}
