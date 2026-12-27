<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Modules\Companies\Services\OrganizationAccess;
use App\Modules\Management\Services\SettingsRegistry;

/** What the developer portal documents. Generated from the live route table and settings so it cannot drift from the API. */
final class DeveloperCatalog
{
    /** @return array<string, mixed> */
    public static function all(): array
    {
        $base = rtrim((string) config('app.url'), '/').'/api/v1';

        return [
            'base_url' => $base, 'sandbox_base_url' => $base.'/sandbox', 'version' => (string) config('nelsis.integrations.event_api_version'),
            'authentication' => [
                'api_key' => 'Send “Authorization: Bearer <key>”. Create keys under Developer → API keys. Keys are shown once, stored only as a hash, and carry only the scopes you choose.',
                'oauth' => 'Authorization code flow with PKCE (S256). Exchange the code at POST '.$base.'/oauth/token. Access tokens last '.config('nelsis.integrations.oauth.access_ttl_seconds').' seconds; refresh tokens rotate on every use.',
                'sandbox' => 'Sandbox keys start with “'.config('nelsis.integrations.sandbox_prefix').'” and work only on '.$base.'/sandbox/…, returning labelled sample data. Live keys never work in the sandbox and sandbox keys never touch real data.',
            ],
            'scopes' => collect(OrganizationAccess::PERMISSIONS)->except(OAuthService::FORBIDDEN)->map(fn ($d, $k) => ['scope' => $k, 'description' => $d])->values()->all(),
            'rate_limits' => ['default_per_minute' => SettingsRegistry::int('integrations', 'api_default_rate_limit'), 'max_per_minute' => SettingsRegistry::int('integrations', 'api_max_rate_limit'),
                'headers' => ['X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset', 'Retry-After (on 429)']],
            'errors' => 'Errors are RFC 9457 problem documents: { type, title, status, code, detail }. Branch on “code”, not on the text.',
            'endpoints' => self::endpoints(),
            'webhooks' => [
                'signature' => 'Nelsis-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256 of "<t>.<raw body>" with your endpoint secret>. Reject timestamps older than 5 minutes.',
                'headers' => ['Nelsis-Event', 'Nelsis-Delivery', 'Nelsis-Signature', 'User-Agent: '.config('nelsis.integrations.webhook_user_agent')],
                'retries' => 'Non-2xx responses and timeouts are retried after 1 min, 5 min, 30 min, 2 h, 6 h, then every 24 h, up to '.SettingsRegistry::int('integrations', 'webhook_max_attempts').' attempts. HTTP 410 disables the endpoint. After '.SettingsRegistry::int('integrations', 'webhook_disable_after').' consecutive failed deliveries the endpoint is disabled.',
                'events' => collect(WebhookEvents::all())->map(fn ($d, $t) => ['type' => $t, 'description' => $d])->values()->all(),
            ],
            'examples' => self::examples($base),
        ];
    }

    /** @return list<array{method:string, path:string, name:string}> */
    private static function endpoints(): array
    {
        $out = [];
        foreach (app('router')->getRoutes()->getRoutes() as $r) {
            $uri = $r->uri();
            if (! str_starts_with($uri, 'api/v1/organizations/{organization}/') || ! str_contains((string) $r->getName(), '.portal.')) {
                continue;
            }
            $path = substr($uri, strlen('api/v1'));
            if (preg_match('#/(pdf)$#', $path) || str_contains($path, 'billing/settings')) {
                continue;
            }
            foreach (array_diff($r->methods(), ['HEAD']) as $m) {
                $out[] = ['method' => $m, 'path' => $path, 'name' => (string) $r->getName()];
            }
        }
        usort($out, fn ($a, $b) => [$a['path'], $a['method']] <=> [$b['path'], $b['method']]);

        return $out;
    }

    /** @return list<array{id:string, title:string, language:string, code:string}> */
    private static function examples(string $base): array
    {
        return [
            ['id' => 'curl-list', 'title' => 'List services', 'language' => 'bash', 'code' => "curl -H \"Authorization: Bearer \$NELSIS_API_KEY\" \\\n  {$base}/organizations/\$ORG_ID/services"],
            ['id' => 'js-list', 'title' => 'List invoices (Node.js)', 'language' => 'javascript', 'code' => "const res = await fetch(`{$base}/organizations/\${orgId}/billing/invoices`, {\n  headers: { Authorization: `Bearer \${process.env.NELSIS_API_KEY}` },\n});\nif (res.status === 429) throw new Error(`Retry in \${res.headers.get('Retry-After')}s`);\nconst { data } = await res.json();"],
            ['id' => 'php-list', 'title' => 'List domains (PHP)', 'language' => 'php', 'code' => "\$response = Http::withToken(env('NELSIS_API_KEY'))\n    ->get('{$base}/organizations/'.\$orgId.'/domains')\n    ->throw();\n\$domains = \$response->json('data');"],
            ['id' => 'py-list', 'title' => 'List servers (Python)', 'language' => 'python', 'code' => "import os, requests\nr = requests.get(\n    f\"{$base}/organizations/{org_id}/servers\",\n    headers={\"Authorization\": f\"Bearer {os.environ['NELSIS_API_KEY']}\"},\n    timeout=10,\n)\nr.raise_for_status()\nservers = r.json()[\"data\"]"],
            ['id' => 'oauth-token', 'title' => 'Exchange an OAuth code', 'language' => 'bash', 'code' => "curl -X POST {$base}/oauth/token \\\n  -d grant_type=authorization_code \\\n  -d client_id=\$CLIENT_ID \\\n  -d code=\$CODE \\\n  -d redirect_uri=\$REDIRECT_URI \\\n  -d code_verifier=\$CODE_VERIFIER"],
            ['id' => 'webhook-verify-js', 'title' => 'Verify a webhook (Node.js)', 'language' => 'javascript', 'code' => "import crypto from 'node:crypto';\n\nexport function verify(rawBody, header, secret) {\n  const parts = Object.fromEntries(header.split(',').map((p) => p.split('=')));\n  if (Math.abs(Date.now() / 1000 - Number(parts.t)) > 300) return false;\n  const expected = crypto.createHmac('sha256', secret).update(`\${parts.t}.\${rawBody}`).digest('hex');\n  return crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(parts.v1));\n}"],
            ['id' => 'webhook-verify-php', 'title' => 'Verify a webhook (PHP)', 'language' => 'php', 'code' => "function verify(string \$raw, string \$header, string \$secret): bool {\n    parse_str(str_replace(',', '&', \$header), \$p);\n    if (abs(time() - (int) (\$p['t'] ?? 0)) > 300) return false;\n    return hash_equals(hash_hmac('sha256', \$p['t'].'.'.\$raw, \$secret), \$p['v1'] ?? '');\n}"],
            ['id' => 'webhook-verify-py', 'title' => 'Verify a webhook (Python)', 'language' => 'python', 'code' => "import hmac, hashlib, time\n\ndef verify(raw: bytes, header: str, secret: str) -> bool:\n    p = dict(x.split('=', 1) for x in header.split(','))\n    if abs(time.time() - int(p['t'])) > 300:\n        return False\n    expected = hmac.new(secret.encode(), p['t'].encode() + b'.' + raw, hashlib.sha256).hexdigest()\n    return hmac.compare_digest(expected, p['v1'])"],
        ];
    }
}
