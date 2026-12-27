<?php

declare(strict_types=1);

namespace App\Modules\Customers\Models;

use App\Core\Database\Model;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `customer_notes`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $organization_id
 * @property string $author_id
 * @property string $body
 * @property bool $pinned
 */
class CustomerNote extends Model
{
    protected $table = 'customer_notes';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'author_id', 'body', 'pinned'];

    protected function casts(): array
    {
        return [
            'pinned' => 'boolean',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'author_id');
    }
}
