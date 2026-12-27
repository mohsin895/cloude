<?php

declare(strict_types=1);

namespace App\Modules\Administration\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Website\RevalidatesWebsite;
use App\Modules\Identity\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `settings`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $group
 * @property string $key
 * @property array<array-key, mixed>|null $value
 * @property string|null $secret_value
 * @property bool $is_secret
 * @property string|null $updated_by
 */
class Setting extends Model
{
    use Auditable, RevalidatesWebsite;

    protected $table = 'settings';

    /** @var list<string> */
    protected $fillable = ['group', 'key', 'value', 'secret_value', 'is_secret', 'updated_by'];

    /** @var list<string> */
    protected $hidden = ['secret_value'];

    protected function casts(): array
    {
        return [
            'value' => 'array',
            'secret_value' => 'encrypted',
            'is_secret' => 'boolean',
        ];
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'updated_by');
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return $this->group === 'site' ? ['site'] : [];
    }
}
