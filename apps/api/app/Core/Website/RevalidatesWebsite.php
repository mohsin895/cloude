<?php

declare(strict_types=1);

namespace App\Core\Website;

/**
 * For models shown on the public website. After a committed save or delete, queues a revalidation of
 * the tags returned by websiteCacheTags(). Tag names match apps/web/lib/api/endpoints.ts.
 */
trait RevalidatesWebsite
{
    /** @return list<string> */
    abstract public function websiteCacheTags(): array;

    public static function bootRevalidatesWebsite(): void
    {
        $dispatch = static function ($model): void {
            $tags = array_values(array_unique($model->websiteCacheTags()));
            if ($tags !== []) {
                RevalidateWebsite::dispatch($tags)->afterCommit();
            }
        };
        static::saved($dispatch);
        static::deleted($dispatch);
    }
}
