<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Database\Concerns\PresentsTimestamps;
use App\Modules\Identity\Models\UserDevice;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/** Base for authenticatable models (customers and staff): same conventions as Model. */
abstract class AuthModel extends Authenticatable
{
    use HasApiTokens;
    use HasUlids;
    use Notifiable;
    use PresentsTimestamps;

    protected $dateFormat = 'Y-m-d H:i:sP';

    /** @return MorphMany<UserDevice, $this> Browsers and apps this principal signed in from. */
    public function devices(): MorphMany
    {
        return $this->morphMany(UserDevice::class, 'owner');
    }
}
