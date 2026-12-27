<?php

declare(strict_types=1);

namespace App\Modules\Customers\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `kyc_submissions`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $organization_id
 * @property string $submitted_by
 * @property string $document_type
 * @property string $document_path
 * @property string $status
 * @property string|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 * @property string|null $rejection_reason
 */
class KycSubmission extends Model
{
    use Auditable;

    protected $table = 'kyc_submissions';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'submitted_by', 'document_type', 'document_path', 'status', 'reviewed_by', 'reviewed_at', 'rejection_reason'];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<User, $this> */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'reviewed_by');
    }
}
