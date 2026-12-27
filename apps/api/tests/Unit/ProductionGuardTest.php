<?php

use App\Core\Support\ProductionGuard;
use Illuminate\Config\Repository;

function prodConfig(array $over = []): Repository
{
    $base = [
        'app' => ['key' => 'base64:abc', 'debug' => false, 'url' => 'https://api.nelsis.example', 'env' => 'production'],
        'nelsis' => [
            'payments' => ['sandbox' => false], 'demo_data' => false,
            'api' => ['site_key' => 'k3Jx9Qm2Lw7Rt5Vz8Yb1Nc4Pd6Sf0Gh'],
            'website' => ['revalidate_secret' => 'r8Tq2Vn5Xc1Zm4Bk7Lj9Hd3Fs6Gp0Wa'],
            'security' => ['origin_secret' => 'edge-secret', 'staff_mfa_required' => true],
        ],
        'database' => ['default' => 'pgsql', 'connections' => ['pgsql' => ['password' => 'x9Kp2mQ7vL4tR8wZ', 'host' => 'db']], 'redis' => ['default' => ['password' => 'redis-pass-123']]],
        'mail' => ['default' => 'smtp'], 'session' => ['secure' => true],
        'filesystems' => ['default' => 's3'], 'hashing' => ['driver' => 'argon2id'],
    ];

    return new Repository(array_replace_recursive($base, $over));
}

it('accepts a clean production configuration', function () {
    expect(ProductionGuard::inspect(prodConfig()))->toBe(['errors' => [], 'warnings' => []]);
});

it('rejects each development leftover', function (string $label, array $over) {
    $r = ProductionGuard::inspect(prodConfig($over));
    expect($r['errors'])->not->toBeEmpty($label);
})->with([
    'debug' => ['debug', ['app' => ['debug' => true]]],
    'sandbox' => ['sandbox', ['nelsis' => ['payments' => ['sandbox' => true]]]],
    'demo data' => ['demo', ['nelsis' => ['demo_data' => true]]],
    'http url' => ['http', ['app' => ['url' => 'http://api.example']]],
    'example revalidate secret' => ['dev-secret', ['nelsis' => ['website' => ['revalidate_secret' => 'dev-secret']]]],
    'placeholder site key' => ['placeholder', ['nelsis' => ['api' => ['site_key' => '__GENERATE__']]]],
    'short site key' => ['short', ['nelsis' => ['api' => ['site_key' => 'abc']]]],
    'default db password' => ['dbpw', ['database' => ['connections' => ['pgsql' => ['password' => 'nelsis']]]]],
    'log mailer' => ['mail', ['mail' => ['default' => 'log']]],
    'insecure cookie' => ['cookie', ['session' => ['secure' => false]]],
    'no app key' => ['key', ['app' => ['key' => '']]],
]);

it('only warns about local disk, empty redis password and a missing origin lock', function () {
    $r = ProductionGuard::inspect(prodConfig([
        'filesystems' => ['default' => 'local'],
        'database' => ['redis' => ['default' => ['password' => null]]],
        'nelsis' => ['security' => ['origin_secret' => null]],
    ]));
    expect($r['errors'])->toBe([])->and($r['warnings'])->toHaveCount(3);
});

it('never prints a secret value', function () {
    $r = ProductionGuard::inspect(prodConfig(['nelsis' => ['website' => ['revalidate_secret' => 'dev-secret']], 'database' => ['connections' => ['pgsql' => ['password' => 'nelsis']]]]));
    expect(json_encode($r))->not->toContain('dev-secret')->and(json_encode($r))->not->toContain('"nelsis"');
});
