<?php

declare(strict_types=1);

namespace App\Modules\Ai\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `ai_providers`. Credentials are encrypted at rest and are never returned by any API or log.
 *
 * @property string $id
 * @property string $slug
 * @property string $label
 * @property string $kind
 * @property string|null $base_url
 * @property array<string, mixed>|null $credentials
 * @property bool $enabled
 * @property CarbonImmutable|null $tested_at
 * @property bool|null $test_ok
 * @property string|null $test_note
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class AiProvider extends Model
{
    protected $table = 'ai_providers';

    /** @var list<string> */
    protected $fillable = ['slug', 'label', 'kind', 'base_url', 'credentials', 'enabled', 'tested_at', 'test_ok', 'test_note'];

    /** @var list<string> */
    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'enabled' => 'boolean', 'test_ok' => 'boolean', 'tested_at' => 'immutable_datetime'];
    }
}
