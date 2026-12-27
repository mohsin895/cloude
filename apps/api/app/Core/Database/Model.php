<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Database\Concerns\PresentsTimestamps;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model as EloquentModel;

/**
 * Base model: ULID primary keys, timestamptz storage in UTC, timestamps serialised in the request's
 * display timezone (ISO 8601 with offset).
 */
abstract class Model extends EloquentModel
{
    use HasUlids;
    use PresentsTimestamps;

    protected $dateFormat = 'Y-m-d H:i:sP';
}
