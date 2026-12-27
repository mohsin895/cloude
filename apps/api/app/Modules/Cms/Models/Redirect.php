<?php

declare(strict_types=1);

namespace App\Modules\Cms\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `redirects`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $from_path
 * @property string $to_path
 * @property int $status_code
 * @property int $hits
 */
class Redirect extends Model
{
    use Auditable;

    /** @var list<string> */
    protected array $auditExclude = ['hits'];

    protected $table = 'redirects';

    /** @var list<string> */
    protected $fillable = ['from_path', 'to_path', 'status_code', 'hits'];

    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'hits' => 'integer',
        ];
    }
}
