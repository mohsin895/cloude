<?php

declare(strict_types=1);

namespace App\Modules\Domains\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `domain_contacts`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $domain_id
 * @property string $role
 * @property string $name
 * @property string|null $organization
 * @property string $email
 * @property string $phone
 * @property string $line1
 * @property string $city
 * @property string|null $region
 * @property string|null $postal_code
 * @property string $country_code
 */
class DomainContact extends Model
{
    protected $table = 'domain_contacts';

    /** @var list<string> */
    protected $fillable = ['domain_id', 'role', 'name', 'organization', 'email', 'phone', 'line1', 'city', 'region', 'postal_code', 'country_code'];

    protected function casts(): array
    {
        return [

        ];
    }

    /** @return BelongsTo<Domain, $this> */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class, 'domain_id');
    }
}
