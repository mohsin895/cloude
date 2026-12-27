<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `support_departments`.
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property string|null $email
 * @property bool $active
 * @property int $sort
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SupportDepartment extends Model
{
    protected $table = 'support_departments';

    /** @var list<string> */
    protected $fillable = ['slug', 'name', 'email', 'active', 'sort'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /** @return HasMany<Ticket, $this> */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'department_id');
    }

    /** @return HasMany<CannedResponse, $this> */
    public function cannedResponses(): HasMany
    {
        return $this->hasMany(CannedResponse::class, 'department_id');
    }
}
