<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `mailboxes`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $mail_domain_id
 * @property string $local_part
 * @property int $quota_mb
 * @property string $status
 */
class Mailbox extends Model
{
    protected $table = 'mailboxes';

    /** @var list<string> */
    protected $fillable = ['mail_domain_id', 'local_part', 'quota_mb', 'status'];

    protected function casts(): array
    {
        return [
            'quota_mb' => 'integer',
        ];
    }

    /** @return BelongsTo<MailDomain, $this> */
    public function mailDomain(): BelongsTo
    {
        return $this->belongsTo(MailDomain::class, 'mail_domain_id');
    }
}
