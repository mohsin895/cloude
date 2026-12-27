<?php

declare(strict_types=1);

namespace App\Modules\Management\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `approval_requests`.
 *
 * @property string $id
 * @property string $action
 * @property string $status
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string|null $organization_id
 * @property string $summary
 * @property array<string, mixed> $payload
 * @property string|null $amount
 * @property string|null $currency
 * @property string $requested_by
 * @property string|null $decided_by
 * @property string|null $decision_note
 * @property CarbonImmutable|null $decided_at
 * @property CarbonImmutable|null $executed_at
 * @property array<string, mixed>|null $result
 * @property string|null $error
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ApprovalRequest extends Model
{
    use Auditable;

    protected $table = 'approval_requests';

    /** @var list<string> */
    protected $fillable = ['action', 'status', 'subject_type', 'subject_id', 'organization_id', 'summary', 'payload', 'amount', 'currency', 'requested_by', 'decided_by', 'decision_note', 'decided_at', 'executed_at', 'result', 'error', 'expires_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'result' => 'array', 'decided_at' => 'immutable_datetime', 'executed_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime'];
    }
}
