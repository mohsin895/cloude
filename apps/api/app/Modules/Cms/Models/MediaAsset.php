<?php

declare(strict_types=1);

namespace App\Modules\Cms\Models;

use App\Core\Database\Model;
use App\Modules\Identity\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `media_assets`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $disk
 * @property string $path
 * @property string $mime
 * @property int $size
 * @property string|null $alt_text
 * @property string|null $uploaded_by
 */
class MediaAsset extends Model
{
    protected $table = 'media_assets';

    /** @var list<string> */
    protected $fillable = ['disk', 'path', 'mime', 'size', 'alt_text', 'uploaded_by'];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
        ];
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'uploaded_by');
    }
}
