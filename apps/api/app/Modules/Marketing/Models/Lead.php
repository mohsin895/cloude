<?php

declare(strict_types=1);

namespace App\Modules\Marketing\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Support\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `leads`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $reference
 * @property string $name
 * @property string $email
 * @property string|null $company
 * @property string $topic
 * @property string $message
 * @property string $status
 * @property string|null $source_ip
 * @property string|null $user_agent
 * @property array<array-key, mixed>|null $utm
 * @property string|null $assigned_to
 * @property string|null $ticket_id
 */
class Lead extends Model
{
    use Auditable;

    protected $table = 'leads';

    /** @var list<string> */
    protected $fillable = ['reference', 'name', 'email', 'company', 'topic', 'message', 'status', 'source_ip', 'user_agent', 'utm', 'assigned_to', 'ticket_id'];

    protected function casts(): array
    {
        return [
            'utm' => 'array',
        ];
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'assigned_to');
    }

    /** @return BelongsTo<Ticket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }
}
