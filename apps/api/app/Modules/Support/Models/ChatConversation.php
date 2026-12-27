<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `chat_conversations`.
 *
 * @property string $id
 * @property string|null $user_id
 * @property string|null $organization_id
 * @property string $visitor_name
 * @property string|null $visitor_email
 * @property bool $identity_verified
 * @property string $visitor_token_hash
 * @property string $department_id
 * @property string|null $topic
 * @property string $status
 * @property string|null $assigned_to
 * @property string|null $ticket_id
 * @property string|null $ip
 * @property string|null $user_agent
 * @property CarbonImmutable|null $assigned_at
 * @property CarbonImmutable|null $first_agent_reply_at
 * @property CarbonImmutable|null $last_message_at
 * @property CarbonImmutable|null $customer_seen_at
 * @property CarbonImmutable|null $agent_seen_at
 * @property CarbonImmutable|null $ended_at
 * @property string|null $ended_by
 * @property string|null $end_reason
 * @property int|null $rating
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ChatConversation extends Model
{
    protected $table = 'chat_conversations';

    /** @var list<string> */
    protected $fillable = ['user_id', 'organization_id', 'visitor_name', 'visitor_email', 'identity_verified', 'visitor_token_hash', 'department_id', 'topic', 'status', 'assigned_to', 'ticket_id', 'ip', 'user_agent', 'assigned_at', 'first_agent_reply_at', 'last_message_at', 'customer_seen_at', 'agent_seen_at', 'ended_at', 'ended_by', 'end_reason', 'rating'];

    protected function casts(): array
    {
        return [
            'identity_verified' => 'boolean',
            'assigned_at' => 'immutable_datetime',
            'first_agent_reply_at' => 'immutable_datetime',
            'last_message_at' => 'immutable_datetime',
            'customer_seen_at' => 'immutable_datetime',
            'agent_seen_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'rating' => 'integer',
        ];
    }
}
