<?php

declare(strict_types=1);

namespace App\Modules\Security\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Provisioning\Models\Service;
use App\Modules\Support\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `abuse_reports`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $service_id
 * @property string $reporter_email
 * @property string $category
 * @property string $description
 * @property array<array-key, mixed>|null $evidence
 * @property string $status
 * @property string|null $handled_by
 * @property string|null $ticket_id
 * @property CarbonImmutable|null $resolved_at
 */
class AbuseReport extends Model
{
    use Auditable;

    protected $table = 'abuse_reports';

    /** @var list<string> */
    protected $fillable = ['service_id', 'reporter_email', 'category', 'description', 'evidence', 'status', 'handled_by', 'ticket_id', 'resolved_at'];

    protected function casts(): array
    {
        return [
            'evidence' => 'array',
            'resolved_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'handled_by');
    }

    /** @return BelongsTo<Ticket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }
}
