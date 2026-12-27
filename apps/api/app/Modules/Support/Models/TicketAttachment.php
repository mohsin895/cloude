<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `ticket_attachments`.
 *
 * @property string $id
 * @property string|null $ticket_message_id
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property string $mime
 * @property int $size
 * @property string $scan_result
 * @property CarbonImmutable|null $scanned_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $chat_message_id
 * @property string|null $sha256
 * @property string|null $detected_mime
 * @property string|null $uploader_type
 * @property string|null $uploader_id
 * @property string|null $scanner
 * @property string|null $scan_note
 */
class TicketAttachment extends Model
{
    protected $table = 'ticket_attachments';

    /** @var list<string> */
    protected $fillable = ['ticket_message_id', 'disk', 'path', 'original_name', 'mime', 'size', 'scan_result', 'scanned_at', 'chat_message_id', 'sha256', 'detected_mime', 'uploader_type', 'uploader_id', 'scanner', 'scan_note'];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'scanned_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<TicketMessage, $this> */
    public function ticketMessage(): BelongsTo
    {
        return $this->belongsTo(TicketMessage::class, 'ticket_message_id');
    }
}
