<?php

declare(strict_types=1);

namespace App\Modules\Affiliates\Models;

use App\Core\Database\Concerns\AppendOnly;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `referral_clicks`.
 *
 * @property string $id
 * @property string $affiliate_id
 * @property string|null $landing_path
 * @property string $ip_hash
 * @property string|null $user_agent
 * @property CarbonImmutable $clicked_at
 */
class ReferralClick extends Model
{
    use AppendOnly;

    protected $table = 'referral_clicks';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['affiliate_id', 'landing_path', 'ip_hash', 'user_agent', 'clicked_at'];

    protected function casts(): array
    {
        return [
            'clicked_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Affiliate, $this> */
    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class, 'affiliate_id');
    }
}
