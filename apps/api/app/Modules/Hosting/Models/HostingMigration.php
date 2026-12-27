<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `hosting_migrations`.
 *
 * @property string $id
 * @property string $hosting_account_id
 * @property string $from_server_id
 * @property string $to_server_id
 * @property string|null $target_account_id
 * @property string $status
 * @property list<array{key: string, label: string, status: string, at: ?string, note: ?string}> $steps
 * @property string $requested_by
 * @property string|null $notes
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class HostingMigration extends Model
{
    protected $table = 'hosting_migrations';

    /** @var list<string> */
    protected $fillable = ['hosting_account_id', 'from_server_id', 'to_server_id', 'target_account_id', 'status', 'steps', 'requested_by', 'notes', 'completed_at'];

    protected function casts(): array
    {
        return ['steps' => 'array', 'completed_at' => 'immutable_datetime'];
    }
}
