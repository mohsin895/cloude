<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Table `staff_presence`.
 *
 * @property string $staff_user_id
 * @property string $status
 * @property int $max_chats
 * @property CarbonImmutable|null $last_seen_at
 */
class StaffPresence extends Model
{
    protected $table = 'staff_presence';

    protected $primaryKey = 'staff_user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    public function newUniqueId(): string
    {
        return strtolower((string) Str::ulid());
    }

    public function uniqueIds(): array
    {
        return [];
    }

    /** @var list<string> */
    protected $fillable = ['staff_user_id', 'status', 'max_chats', 'last_seen_at'];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'immutable_datetime',
            'max_chats' => 'integer',
        ];
    }
}
