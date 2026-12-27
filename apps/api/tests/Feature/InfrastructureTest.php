<?php

declare(strict_types=1);

it('reports readiness with the standard envelope', function () {
    $this->getJson(api('health'))
        ->assertOk()
        ->assertJsonPath('data.status', 'ok')
        ->assertJsonPath('data.checks.database.ok', true)
        ->assertJsonStructure(['data', 'meta' => ['generated_at', 'timezone']]);
});

it('renders unknown routes as RFC 9457 problem documents with a request id', function () {
    $res = $this->getJson(api('does-not-exist'));

    $res->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'route.not_found')
        ->assertJsonPath('status', 404)
        ->assertJsonStructure(['type', 'title', 'status', 'code', 'detail', 'instance', 'request_id']);
    expect($res->headers->get('X-Request-Id'))->toBe($res->json('request_id'));
});

it('echoes a well-formed inbound X-Request-Id and replaces a malformed one', function () {
    $this->getJson(api('health'), ['X-Request-Id' => 'edge-req-12345678'])->assertHeader('X-Request-Id', 'edge-req-12345678');
    $id = $this->getJson(api('health'), ['X-Request-Id' => "bad id\n"])->headers->get('X-Request-Id');
    expect($id)->toHaveLength(26);
});

it('returns validation errors with field details', function () {
    $this->postJson(api('public/domains/check'), [])
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation.failed')
        ->assertJsonValidationErrors(['query']);
});

it('presents timestamps in the requested timezone while meta.generated_at stays UTC', function () {
    $this->getJson(api('health'), ['X-Timezone' => 'Europe/London'])->assertJsonPath('meta.timezone', 'Europe/London')
        ->assertHeader('X-Display-Timezone', 'Europe/London');
    $this->getJson(api('health'), ['X-Timezone' => 'Mars/Olympus'])->assertJsonPath('meta.timezone', 'Asia/Dhaka');
    expect($this->getJson(api('health'))->json('meta.generated_at'))->toEndWith('Z');
});

it('sends security headers', function () {
    $this->getJson(api('health'))->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY');
});
