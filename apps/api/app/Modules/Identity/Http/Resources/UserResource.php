<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Resources;

use App\Core\Support\Time\TimePresenter;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
final class UserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'email_verified' => $this->email_verified_at !== null,
            'phone' => $this->phone,
            'country_code' => $this->country_code,
            'locale' => $this->locale,
            'timezone' => $this->timezone,
            'mfa_enabled' => $this->hasMfaEnabled(),
            'created_at' => $this->created_at ? app(TimePresenter::class)->iso($this->created_at) : null,
            'organizations' => $this->whenLoaded('organizations', fn () => $this->organizations->map(fn ($o) => [
                'id' => $o->id, 'name' => $o->name, 'slug' => $o->slug, 'default_currency' => $o->default_currency,
                'role_id' => data_get($o, 'pivot.role_id'),
            ])->values()),
        ];
    }
}
