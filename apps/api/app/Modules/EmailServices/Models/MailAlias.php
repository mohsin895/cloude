<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `mail_aliases`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $mail_domain_id
 * @property string $source
 * @property array<array-key, mixed> $destinations
 */
class MailAlias extends Model
{
    protected $table = 'mail_aliases';

    /** @var list<string> */
    protected $fillable = ['mail_domain_id', 'source', 'destinations'];

    protected function casts(): array
    {
        return [
            'destinations' => 'array',
        ];
    }

    /** @return BelongsTo<MailDomain, $this> */
    public function mailDomain(): BelongsTo
    {
        return $this->belongsTo(MailDomain::class, 'mail_domain_id');
    }
}
