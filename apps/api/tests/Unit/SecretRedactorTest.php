<?php

declare(strict_types=1);

use App\Modules\Integrations\Services\SecretRedactor;

it('masks secret-looking keys at any depth and leaves harmless data alone', function () {
    $out = SecretRedactor::array(['name' => 'ok', 'api_key' => 'abc', 'nested' => ['password' => 'p', 'Authorization' => 'Bearer zzz', 'client_secret' => 's', 'count' => 3], 'card_number' => '4111 1111 1111 1111']);
    expect($out['name'])->toBe('ok')->and($out['api_key'])->not->toBe('abc')->and($out['nested']['password'])->not->toBe('p')->and($out['nested']['Authorization'])->not->toContain('zzz')
        ->and($out['nested']['client_secret'])->not->toBe('s')->and($out['nested']['count'])->toBe(3)->and($out['card_number'])->not->toContain('4111');
});

it('scrubs card-like numbers, bearer headers, token prefixes, secret query params and known values from free text', function () {
    $t = SecretRedactor::text('card 4111111111111111 failed; Authorization: Bearer abc.def.ghi; url https://x.test/p?api_key=SHHH&ok=1 key sk_live_abcdefghijklmnop whsec_ZZZZZZZZZZZZZZZZZZ ncl_api_QQQQQQQQQQQQQQ mine=hunter2-secret', ['hunter2-secret']);
    foreach (['4111111111111111', 'abc.def.ghi', 'SHHH', 'sk_live_abcdefghijklmnop', 'whsec_ZZZZ', 'ncl_api_QQQQ', 'hunter2-secret'] as $leak) {
        expect($t)->not->toContain($leak);
    }
    expect($t)->toContain('ok=1');
    // Short or ordinary numbers are not mistaken for cards.
    expect(SecretRedactor::text('took 1234 ms, 2027-01-02, order 12345678'))->toBe('took 1234 ms, 2027-01-02, order 12345678');
});
