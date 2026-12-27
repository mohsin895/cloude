<?php

declare(strict_types=1);

use App\Modules\Security\Models\LoginAttempt;

it('adopts the visitor IP and user agent only from the website (valid site key)', function () {
    $user = $this->customer(['email' => 'ctx@example.com']);

    $this->postJson(api('auth/login'), ['email' => 'ctx@example.com', 'password' => 'Correct-Horse-9'],
        ['X-Client-IP' => '203.0.113.7', 'X-Client-User-Agent' => 'Forged/1.0'])->assertOk();
    $this->postJson(api('auth/login'), ['email' => 'ctx@example.com', 'password' => 'Correct-Horse-9'],
        ['X-Site-Key' => 'test-site-key', 'X-Client-IP' => '203.0.113.8', 'X-Client-User-Agent' => 'Mozilla/5.0 (iPhone) Version/18.0 Safari/605.1'])->assertOk();

    [$direct, $viaSite] = LoginAttempt::query()->orderBy('attempted_at')->orderBy('id')->get()->all();
    expect($direct->ip)->toBe('127.0.0.1')->and($direct->user_agent)->not->toBe('Forged/1.0')
        ->and($viaSite->ip)->toBe('203.0.113.8')->and($viaSite->user_agent)->toContain('iPhone');
});

it('offers SSO discovery that answers honestly while no SSO adapter exists', function () {
    $this->postJson(api('auth/sso/discover'), ['email' => 'someone@bigcorp.com'])
        ->assertOk()->assertJsonPath('data.sso', false)->assertJsonPath('data.methods', ['password']);
});
