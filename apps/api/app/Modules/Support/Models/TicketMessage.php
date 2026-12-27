<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Table `ticket_messages`.
 *
 * @property string $id
 * @property string $ticket_id
 * @property string|null $author_type
 * @property string|null $author_id
 * @property string $body
 * @property bool $internal
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class TicketMessage extends Model
{
    protected $table = 'ticket_messages';

    /** @var list<string> */
    protected $fillable = ['ticket_id', 'author_type', 'author_id', 'body', 'internal'];

    protected function casts(): array
    {
        return [
            'internal' => 'boolean',
        ];
    }

    /** @return BelongsTo<Ticket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function author(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return HasMany<TicketAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(TicketAttachment::class, 'ticket_message_id');
    }
}
