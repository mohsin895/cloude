<?php

declare(strict_types=1);

namespace App\Modules\Administration\Models;

use App\Core\Database\Model;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `data_export_requests`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $user_id
 * @property string $status
 * @property string|null $path
 * @property CarbonImmutable|null $expires_at
 */
class DataExportRequest extends Model
{
    protected $table = 'data_export_requests';

    /** @var list<string> */
    protected $fillable = ['user_id', 'status', 'path', 'expires_at'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
