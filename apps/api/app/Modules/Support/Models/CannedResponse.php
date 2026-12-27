<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Model;
use App\Modules\Identity\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `canned_responses`.
 *
 * @property string $id
 * @property string|null $department_id
 * @property string $title
 * @property string $body
 * @property string $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class CannedResponse extends Model
{
    protected $table = 'canned_responses';

    /** @var list<string> */
    protected $fillable = ['department_id', 'title', 'body', 'created_by'];

    protected function casts(): array
    {
        return [

        ];
    }

    /** @return BelongsTo<SupportDepartment, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(SupportDepartment::class, 'department_id');
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'created_by');
    }
}
