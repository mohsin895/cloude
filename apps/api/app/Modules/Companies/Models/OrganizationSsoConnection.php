<?php

declare(strict_types=1);

namespace App\Modules\Companies\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-organisation single sign-on configuration (architecture only in Phase 04: no protocol adapter is
 * implemented, so a connection cannot leave the "draft" state through the application).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $protocol
 * @property string $status
 * @property string $display_name
 * @property bool $enforced
 * @property bool $jit_provisioning
 */
class OrganizationSsoConnection extends Model
{
    use Auditable;

    protected $table = 'organization_sso_connections';

    protected $fillable = ['organization_id', 'protocol', 'status', 'display_name', 'oidc_issuer', 'oidc_client_id', 'oidc_client_secret',
        'saml_entity_id', 'saml_sso_url', 'saml_x509_certificate', 'enforced', 'jit_provisioning', 'default_role_id'];

    protected $hidden = ['oidc_client_secret'];

    protected function casts(): array
    {
        return ['oidc_client_secret' => 'encrypted', 'enforced' => 'boolean', 'jit_provisioning' => 'boolean'];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
