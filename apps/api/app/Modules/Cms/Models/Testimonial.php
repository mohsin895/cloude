<?php

declare(strict_types=1);

namespace App\Modules\Cms\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Website\RevalidatesWebsite;
use App\Modules\Companies\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `testimonials`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $quote
 * @property string $author_name
 * @property string|null $author_title
 * @property string|null $company
 * @property string|null $source_url
 * @property string|null $organization_id
 * @property CarbonImmutable|null $consent_recorded_at
 * @property string|null $consent_evidence_path
 * @property bool $published
 * @property int $sort
 */
class Testimonial extends Model
{
    use Auditable, RevalidatesWebsite;

    protected $table = 'testimonials';

    /** @var list<string> */
    protected $fillable = ['quote', 'author_name', 'author_title', 'company', 'source_url', 'organization_id', 'consent_recorded_at', 'consent_evidence_path', 'published', 'sort'];

    protected function casts(): array
    {
        return [
            'consent_recorded_at' => 'immutable_datetime',
            'published' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['testimonials'];
    }
}
