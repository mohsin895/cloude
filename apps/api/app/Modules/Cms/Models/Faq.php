<?php

declare(strict_types=1);

namespace App\Modules\Cms\Models;

use App\Core\Database\Model;
use App\Core\Website\RevalidatesWebsite;
use Carbon\CarbonImmutable;

/**
 * Table `faqs`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $scope
 * @property string $question
 * @property string $answer_md
 * @property int $sort
 * @property bool $published
 */
class Faq extends Model
{
    use RevalidatesWebsite;

    protected $table = 'faqs';

    /** @var list<string> */
    protected $fillable = ['scope', 'question', 'answer_md', 'sort', 'published'];

    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'published' => 'boolean',
        ];
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['faqs'];
    }
}
