<?php

declare(strict_types=1);

use App\Core\Support\RateLimits;
use App\Modules\Administration\Models\Setting;
use App\Modules\Affiliates\Models\Affiliate;
use App\Modules\Ai\Models\AiProvider;
use App\Modules\Companies\Models\OrganizationSsoConnection;
use App\Modules\Compute\Models\ComputeOperation;
use App\Modules\Hosting\Models\HostingOperation;
use App\Modules\Hosting\Models\HostingServer;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\WebhookEndpoint;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// ---- response headers ---------------------------------------------------------------------------------------------------------------

it('sends the hardening headers on API responses, errors included', function () {
    foreach (['/api/v1/public/site', '/api/v1/public/categories', '/api/v1/does-not-exist', '/api/v1/staff/orders'] as $url) {
        $r = test()->getJson($url);
        expect($r->headers->get('X-Content-Type-Options'))->toBe('nosniff', $url)
            ->and($r->headers->get('X-Frame-Options'))->not->toBeNull($url)
            ->and($r->headers->get('Referrer-Policy'))->not->toBeNull($url)
            ->and($r->headers->get('Cross-Origin-Opener-Policy'))->toBe('same-origin', $url)
            ->and($r->headers->get('Permissions-Policy'))->not->toBeNull($url)
            ->and($r->headers->get('Content-Security-Policy'))->toContain("default-src 'none'");
        expect($r->headers->get('X-Powered-By'))->toBeNull($url);
    }
});

// ---- public caching -----------------------------------------------------------------------------------------------------------------

it('lets the CDN cache allow-listed public reads, with validators, and answers 304 to a matching ETag', function () {
    $first = test()->getJson('/api/v1/public/site');
    $first->assertOk();
    expect($first->headers->get('Cache-Control'))->toContain('public')->toContain('s-maxage=')
        ->and($first->headers->get('ETag'))->not->toBeNull();
    $etag = $first->headers->get('ETag');
    app('auth')->forgetGuards();
    test()->getJson('/api/v1/public/site', ['If-None-Match' => $etag])->assertStatus(304);
});

it('never marks authenticated or write responses as publicly cacheable', function () {
    $c = ordCustomer();
    $me = test()->getJson('/api/v1/auth/me', $c['h']);
    expect((string) $me->headers->get('Cache-Control'))->not->toContain('public');
    expect((string) test()->postJson('/api/v1/public/site', [])->headers->get('Cache-Control'))->not->toContain('s-maxage');
    expect((string) test()->getJson('/api/v1/public/status')->headers->get('Cache-Control'))->not->toContain('s-maxage=300');
});

// ---- origin lock --------------------------------------------------------------------------------------------------------------------

it('refuses requests that skip the edge once the origin secret is set, but keeps health probes open', function () {
    config(['nelsis.security.origin_secret' => 'edge-secret-for-test']);
    test()->getJson('/api/v1/public/site')->assertForbidden()->assertJsonPath('code', 'security.origin_forbidden');
    test()->getJson('/api/v1/public/site', ['X-Origin-Auth' => 'wrong'])->assertForbidden();
    test()->getJson('/api/v1/health')->assertSuccessful()->assertHeader('X-Content-Type-Options', 'nosniff');
    test()->getJson('/api/v1/public/site', ['X-Origin-Auth' => 'edge-secret-for-test'])->assertOk();
});

it('trusts the client address header only after the edge has proved itself', function () {
    config(['nelsis.security.origin_secret' => 's3cret-edge', 'nelsis.security.client_ip_header' => 'CF-Connecting-IP']);
    $seen = null;
    Route::middleware('api')->get('/api/v1/_probe-ip', function (Request $r) use (&$seen) {
        $seen = $r->ip();

        return response()->json(['ip' => $seen]);
    });
    test()->getJson('/api/v1/_probe-ip', ['X-Origin-Auth' => 's3cret-edge', 'CF-Connecting-IP' => '203.0.113.9'])->assertOk();
    expect($seen)->toBe('203.0.113.9');
    app('auth')->forgetGuards();
    test()->getJson('/api/v1/_probe-ip', ['CF-Connecting-IP' => '198.51.100.1'])->assertForbidden(); // spoofed header without the secret
});

// ---- rate limits --------------------------------------------------------------------------------------------------------------------

it('scales generic limits by the multiplier but never below one, and leaves sign-in limits alone', function () {
    config(['nelsis.security.rate_limit_multiplier' => 1.0]);
    expect(RateLimits::n(100))->toBe(100);
    config(['nelsis.security.rate_limit_multiplier' => 5.0]);
    expect(RateLimits::n(100))->toBe(500);
    config(['nelsis.security.rate_limit_multiplier' => 0.0]);
    expect(RateLimits::n(100))->toBe(10)->and(RateLimits::n(1))->toBeGreaterThanOrEqual(1);
    $src = (string) file_get_contents(app_path('Providers/AppServiceProvider.php'));
    preg_match("/RateLimiter::for\\('auth'.*?\\n\\s{8}\\}\\);/s", $src, $m);
    expect($m[0] ?? '')->not->toContain('RateLimits::n');
});

// ---- encryption ---------------------------------------------------------------------------------------------------------------------

/** Every secret-looking column must be classified. A new one fails this test until someone decides how it is protected. */
it('classifies every secret-looking database column as encrypted, hashed, or public by design', function () {
    $encrypted = [ // table.column => model that must cast it as encrypted
        'ai_providers.credentials' => AiProvider::class,
        'hosting_servers.credentials' => HostingServer::class,
        'hosting_servers.webhook_secret' => HostingServer::class,
        'compute_operations.secrets' => ComputeOperation::class,
        'hosting_operations.secrets' => HostingOperation::class,
        'integration_connections.credentials' => IntegrationConnection::class,
        'integration_connections.webhook_secret' => IntegrationConnection::class,
        'organization_sso_connections.oidc_client_secret' => OrganizationSsoConnection::class,
        'provider_accounts.credentials' => ProviderAccount::class,
        'push_devices.token' => PushDevice::class,
        'settings.secret_value' => Setting::class,
        'staff_users.mfa_secret' => StaffUser::class,
        'users.mfa_secret' => User::class,
        'webhook_endpoints.secret' => WebhookEndpoint::class,
        'payment_gateways.config' => PaymentGateway::class,
        'affiliates.payout_details' => Affiliate::class,
    ];
    foreach ($encrypted as $col => $model) {
        [, $c] = explode('.', $col);
        $cast = (new $model)->getCasts()[$c] ?? '';
        expect($cast)->toStartWith('encrypted', "{$col} must use an encrypted cast");
    }
    $other = [ // reviewed: hashes (one-way), public identifiers, flags and counters
        'hash' => '/(_hash|hash)$/',
        'flag/metric' => '/^(ai_limits\.max_tokens|ai_messages\.tokens_(in|out)|ai_models\.(context|max_output)_tokens|ai_usage\.tokens_(in|out)|api_request_logs\.token_id|oauth_refresh_tokens\.access_token_id|mailboxes\.(force_password_change|password_changed_at)|payment_gateways\.supports_tokenization|integration_connections\.credentials_updated_at|servers\.root_password_delivered_at|settings\.is_secret|(staff_users|users)\.(has_password|password_changed_at)|personal_access_tokens\.tokenable_(id|type))/',
        // public by design: DNS TXT proof values, inbound-webhook path ids (the request itself is signature-checked), sandbox-only sessions
        'public' => '/^(mail_domains\.verification_token|organization_domains\.verification_token|integration_connections\.webhook_token|sandbox_payment_sessions\.token)$/',
        // framework tables that store a hash or one-way value: Sanctum hashes the token (sha256), the password broker hashes reset tokens, passwords are bcrypt/argon
        'framework' => '/^(personal_access_tokens\.token|password_reset_tokens\.token|staff_password_reset_tokens\.token|(staff_users|users)\.(password|remember_token))$/',
    ];
    $cols = DB::select("select table_name||'.'||column_name as c from information_schema.columns where table_schema='public' and column_name ~ '(secret|token|credential|password|api_key|private_key|passphrase|signing)'");
    $unclassified = [];
    foreach ($cols as $row) {
        $c = $row->c;
        if (isset($encrypted[$c])) {
            continue;
        }
        $ok = false;
        foreach ($other as $re) {
            if (preg_match($re, $c)) {
                $ok = true;
            }
        }
        if (! $ok) {
            $unclassified[] = $c;
        }
    }
    expect($unclassified)->toBe([]);
});

it('stores MFA secrets as ciphertext and cannot read them back with a different application key', function () {
    $staff = test()->staff('support');
    $plain = (string) $staff->mfa_secret;
    $raw = (string) DB::table('staff_users')->where('id', $staff->id)->value('mfa_secret');
    expect($raw)->not->toBe($plain)->and($raw)->not->toContain($plain);
    $right = new Encrypter(base64_decode(substr((string) config('app.key'), 7)), config('app.cipher'));
    expect($right->decrypt($raw, false))->toBe($plain);
    $wrong = new Encrypter(random_bytes(32), config('app.cipher'));
    expect(fn () => $wrong->decrypt($raw, false))->toThrow(DecryptException::class);
});

it('never exposes secret columns through the model array/JSON form', function () {
    foreach ([StaffUser::class, User::class] as $model) {
        $hidden = (new $model)->getHidden();
        expect($hidden)->toContain('password')->toContain('mfa_secret');
    }
});
