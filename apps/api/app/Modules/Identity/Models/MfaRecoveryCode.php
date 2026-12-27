<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Table `mfa_recovery_codes`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $code_hash
 * @property CarbonImmutable|null $used_at
 */
class MfaRecoveryCode extends Model
{
    protected $table = 'mfa_recovery_codes';

    /** @var list<string> */
    protected $fillable = ['owner_type', 'owner_id', 'code_hash', 'used_at'];

    /** @var list<string> */
    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'used_at' => 'immutable_datetime',
        ];
    }

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }
}
