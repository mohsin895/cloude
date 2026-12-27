<?php

declare(strict_types=1);

namespace App\Modules\Security\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Modules\Identity\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `ip_blocks`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $cidr
 * @property string $reason
 * @property CarbonImmutable|null $expires_at
 * @property string|null $created_by
 * @property bool $automatic
 */
class IpBlock extends Model
{
    use Auditable;

    protected $table = 'ip_blocks';

    /** @var list<string> */
    protected $fillable = ['cidr', 'reason', 'expires_at', 'created_by', 'automatic'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'automatic' => 'boolean',
        ];
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'created_by');
    }
}
