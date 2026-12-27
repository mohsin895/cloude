<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `tickets`.
 *
 * @property string $id
 * @property string $number
 * @property string|null $organization_id
 * @property string|null $opened_by
 * @property string $department_id
 * @property string|null $service_id
 * @property string $subject
 * @property string $status
 * @property string $priority
 * @property string $channel
 * @property string|null $assigned_to
 * @property string|null $sla_policy_id
 * @property CarbonImmutable|null $first_response_due_at
 * @property CarbonImmutable|null $resolution_due_at
 * @property CarbonImmutable|null $first_responded_at
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $category_id
 * @property string|null $requester_name
 * @property string|null $requester_email
 * @property int $escalation_level
 * @property CarbonImmutable|null $escalated_at
 * @property CarbonImmutable|null $first_response_breached_at
 * @property CarbonImmutable|null $resolution_breached_at
 * @property CarbonImmutable|null $sla_paused_at
 * @property int $spam_score
 * @property bool $is_spam
 * @property CarbonImmutable|null $last_customer_message_at
 * @property CarbonImmutable|null $last_staff_message_at
 */
class Ticket extends Model
{
    use Auditable;

    protected $table = 'tickets';

    /** @var list<string> */
    protected $fillable = ['number', 'organization_id', 'opened_by', 'department_id', 'service_id', 'subject', 'status', 'priority', 'channel', 'assigned_to', 'sla_policy_id', 'first_response_due_at', 'resolution_due_at', 'first_responded_at', 'resolved_at', 'closed_at', 'category_id', 'requester_name', 'requester_email', 'escalation_level', 'escalated_at', 'first_response_breached_at', 'resolution_breached_at', 'sla_paused_at', 'spam_score', 'is_spam', 'last_customer_message_at', 'last_staff_message_at'];

    protected function casts(): array
    {
        return [
            'first_response_due_at' => 'immutable_datetime',
            'resolution_due_at' => 'immutable_datetime',
            'first_responded_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'escalated_at' => 'immutable_datetime',
            'first_response_breached_at' => 'immutable_datetime',
            'resolution_breached_at' => 'immutable_datetime',
            'sla_paused_at' => 'immutable_datetime',
            'last_customer_message_at' => 'immutable_datetime',
            'last_staff_message_at' => 'immutable_datetime',
            'is_spam' => 'boolean',
            'escalation_level' => 'integer',
            'spam_score' => 'integer',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<User, $this> */
    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    /** @return BelongsTo<SupportDepartment, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(SupportDepartment::class, 'department_id');
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'assigned_to');
    }

    /** @return BelongsTo<SlaPolicy, $this> */
    public function slaPolicy(): BelongsTo
    {
        return $this->belongsTo(SlaPolicy::class, 'sla_policy_id');
    }

    /** @return HasMany<TicketMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class, 'ticket_id');
    }
}
