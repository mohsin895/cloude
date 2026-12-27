<?php

namespace App\Core\Support;

use Illuminate\Contracts\Config\Repository;

/**
 * Finds development leftovers in a production configuration: example secrets, default passwords, plain-HTTP URLs,
 * mailers that write to a log. `errors` stop the application from serving traffic; `warnings` are reported by
 * `nelsis:preflight` and do not block (things that are legitimate in some deployments, such as no WAF in front).
 *
 * It looks at configuration only. It never prints a secret value.
 */
final class ProductionGuard
{
    /** Values that appear in the repository's examples, tests, documentation or are common defaults. */
    private const KNOWN_WEAK = ['', 'nelsis', 'password', 'secret', 'dev-secret', 'changeme', 'change-me', 'e2e-site-key', 'test', 'root', 'admin', 'null'];

    /** @return array{errors: list<string>, warnings: list<string>} */
    public static function inspect(Repository $c): array
    {
        $e = [];
        $w = [];
        $weak = static fn (mixed $v): bool => ! is_string($v) || in_array(strtolower(trim($v)), self::KNOWN_WEAK, true) || str_contains((string) $v, '__');

        if (! $c->get('app.key')) {
            $e[] = 'APP_KEY is empty. It encrypts MFA secrets and provider credentials.';
        }
        if ($c->get('app.debug')) {
            $e[] = 'APP_DEBUG must be false.';
        }
        if ($c->get('nelsis.payments.sandbox')) {
            $e[] = 'PAYMENTS_SANDBOX must be false.';
        }
        if ($c->get('nelsis.demo_data')) {
            $e[] = 'NELSIS_DEMO_DATA must be false: demo content must not be shown as real offers.';
        }
        if (! str_starts_with((string) $c->get('app.url'), 'https://')) {
            $e[] = 'APP_URL must be an https:// address.';
        }
        if ($weak($c->get('nelsis.api.site_key')) || strlen((string) $c->get('nelsis.api.site_key')) < 24) {
            $e[] = 'NELSIS_SITE_KEY is missing, an example value, or shorter than 24 characters.';
        }
        if ($weak($c->get('nelsis.website.revalidate_secret')) || strlen((string) $c->get('nelsis.website.revalidate_secret')) < 24) {
            $e[] = 'WEBSITE_REVALIDATE_SECRET is missing, an example value, or shorter than 24 characters.';
        }
        $conn = (string) $c->get('database.default');
        if ($conn === 'pgsql' || $conn === 'mysql' || $conn === 'mariadb') {
            if ($weak($c->get("database.connections.$conn.password"))) {
                $e[] = 'The database password is empty or a known default.';
            }
        }
        if (in_array($c->get('mail.default'), ['log', 'array'], true)) {
            $e[] = 'MAIL_MAILER writes mail to a log ('.$c->get('mail.default').'): customers would never receive invoices or password resets.';
        }
        if ($c->get('session.secure') !== true) {
            $e[] = 'SESSION_SECURE_COOKIE must be true.';
        }
        if (in_array($c->get('filesystems.default'), ['local', 'public'], true)) {
            $w[] = 'FILESYSTEM_DISK is a local disk: uploads (tickets, KYC, invoice PDFs) will not survive replacing the host.';
        }
        if (! $c->get('database.redis.default.password')) {
            $w[] = 'REDIS_PASSWORD is empty.';
        }
        if (! $c->get('nelsis.security.origin_secret')) {
            $w[] = 'ORIGIN_AUTH_SECRET is not set: the origin is not locked to a WAF/CDN edge (fine if there is none).';
        }
        if ($c->get('hashing.driver') !== 'argon2id') {
            $w[] = 'HASH_DRIVER is not argon2id.';
        }
        if (! $c->get('nelsis.security.staff_mfa_required', true)) {
            $w[] = 'STAFF_MFA_REQUIRED is false in the configuration (the application enforces it in production regardless).';
        }

        return ['errors' => $e, 'warnings' => $w];
    }
}
