<?php

declare(strict_types=1);

namespace App\Modules\Marketing\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `newsletter_subscriptions`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $email
 * @property string $status
 * @property CarbonImmutable $consent_at
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $unsubscribed_at
 */
class NewsletterSubscription extends Model
{
    protected $table = 'newsletter_subscriptions';

    /** @var list<string> */
    protected $fillable = ['email', 'status', 'consent_at', 'confirmed_at', 'unsubscribed_at'];

    protected function casts(): array
    {
        return [
            'consent_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'unsubscribed_at' => 'immutable_datetime',
        ];
    }
}
