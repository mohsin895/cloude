<?php

declare(strict_types=1);

use App\Modules\Cms\Models\Redirect;

it('publishes same-site redirect rules only, so the website cannot become an open redirector', function () {
    Redirect::query()->create(['from_path' => '/old-vps', 'to_path' => '/vps', 'status_code' => 301]);
    Redirect::query()->create(['from_path' => '/promo', 'to_path' => 'https://evil.example/phish', 'status_code' => 302]);
    Redirect::query()->create(['from_path' => '/x', 'to_path' => '//evil.example', 'status_code' => 301]);
    Redirect::query()->create(['from_path' => '//evil.example', 'to_path' => '/vps', 'status_code' => 301]);
    Redirect::query()->create(['from_path' => '/back', 'to_path' => '/\\evil.example', 'status_code' => 301]);

    $rows = test()->getJson('/api/v1/public/redirects')->assertOk()->json('data');

    expect($rows)->toBe([['from' => '/old-vps', 'to' => '/vps', 'status' => 301]]);
});

it('serves the redirect list with public cache headers', function () {
    $r = test()->getJson('/api/v1/public/redirects')->assertOk();
    expect($r->headers->get('Cache-Control'))->toContain('s-maxage=120')->and($r->headers->get('ETag'))->not->toBeNull();
});
