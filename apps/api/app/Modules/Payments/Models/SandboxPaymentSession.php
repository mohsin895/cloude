<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\Model;
use App\Core\Support\Money\MoneyCast;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `sandbox_payment_sessions`: the development sandbox gateway's own records, standing in for a
 * payment provider. Only used where the sandbox is enabled (never in production).
 *
 * @property string $token
 * @property string $payment_id
 * @property string $currency
 * @property Money $amount
 * @property string $status
 * @property string|null $txn_id
 * @property string $return_url
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SandboxPaymentSession extends Model
{
    protected $table = 'sandbox_payment_sessions';

    protected $primaryKey = 'token';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = ['token', 'payment_id', 'currency', 'amount', 'status', 'txn_id', 'return_url'];

    protected function casts(): array
    {
        return ['amount' => MoneyCast::class.':currency'];
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }
}
