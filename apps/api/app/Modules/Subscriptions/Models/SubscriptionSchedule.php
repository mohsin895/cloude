<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `subscription_schedules`.
 *
 * @property string $id
 * @property string $subscription_id
 * @property string $action
 * @property array<string, mixed>|null $payload
 * @property CarbonImmutable $effective_at
 * @property string $status
 * @property CarbonImmutable|null $applied_at
 * @property string|null $result
 * @property string|null $requested_by_type
 * @property string|null $requested_by_id
 */
class SubscriptionSchedule extends Model
{
    protected $table = 'subscription_schedules';

    /** @var list<string> */
    protected $fillable = ['subscription_id', 'action', 'payload', 'effective_at', 'status', 'applied_at', 'result', 'requested_by_type', 'requested_by_id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'effective_at' => 'immutable_datetime', 'applied_at' => 'immutable_datetime'];
    }
}
