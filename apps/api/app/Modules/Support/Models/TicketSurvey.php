<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `ticket_surveys`.
 *
 * @property string $id
 * @property string $ticket_id
 * @property string $token_hash
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $submitted_at
 * @property int|null $rating
 * @property string|null $comment
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class TicketSurvey extends Model
{
    protected $table = 'ticket_surveys';

    /** @var list<string> */
    protected $fillable = ['ticket_id', 'token_hash', 'requested_at', 'expires_at', 'submitted_at', 'rating', 'comment'];

    protected function casts(): array
    {
        return [
            'requested_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'rating' => 'integer',
        ];
    }
}
