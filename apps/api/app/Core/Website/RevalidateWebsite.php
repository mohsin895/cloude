<?php

declare(strict_types=1);

namespace App\Core\Website;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Tells the Next.js website to drop cached pages for the given cache tags (on-demand ISR):
 *   POST {WEBSITE_URL}/api/revalidate  {"tags": [...]}  x-revalidate-secret: {WEBSITE_REVALIDATE_SECRET}
 * Skipped (and logged) when the website URL or secret is not configured. Pages also expire on their own
 * revalidate interval, so a failed call delays an update; it never loses data.
 */
final class RevalidateWebsite implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 30; // one HTTP call to the web app

    public int $uniqueFor = 10;

    /** @param list<string> $tags */
    public function __construct(public readonly array $tags)
    {
        $this->onQueue('webhooks');
    }

    public function uniqueId(): string
    {
        return implode(',', $this->tags);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30, 120, 600];
    }

    public function handle(): void
    {
        $url = (string) config('nelsis.website.url');
        $secret = (string) config('nelsis.website.revalidate_secret');
        if ($url === '' || $secret === '') {
            Log::info('website_revalidate_skipped', ['reason' => 'not_configured', 'tags' => $this->tags]);

            return;
        }

        Http::timeout(5)->acceptJson()
            ->withHeaders(['x-revalidate-secret' => $secret])
            ->post(rtrim($url, '/').'/api/revalidate', ['tags' => array_slice($this->tags, 0, 50)])
            ->throw();
    }
}
