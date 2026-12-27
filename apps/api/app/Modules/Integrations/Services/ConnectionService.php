<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\IntegrationProvider;
use Illuminate\Support\Str;

/**
 * Creating and changing connections. Credentials are validated against the provider's declared fields, stored encrypted, and never
 * returned. A production connection can only be switched on after a successful test made with the credentials it has now.
 */
final class ConnectionService
{
    public function __construct(private readonly IntegrationLogger $logger) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $credentials
     */
    public function create(IntegrationProvider $p, array $data, array $credentials, StaffUser $staff): IntegrationConnection
    {
        $this->assertManageable($p);
        $c = IntegrationConnection::query()->create([
            'provider_id' => $p->id, 'label' => $data['label'], 'environment' => $data['environment'] ?? 'sandbox', 'api_version' => $this->version($p, $data['api_version'] ?? null),
            'base_url' => $this->baseUrl($data['base_url'] ?? null), 'credentials' => $this->credentials($p, $credentials, null), 'enabled' => false, 'status' => 'untested',
            'credentials_updated_at' => now(), 'webhook_token' => Str::random(40), 'webhook_secret' => 'whsec_'.Str::random(40), 'created_by' => $staff->id,
        ]);
        $this->logger->write($c, 'system', 'connection.created', 'info', 'Connection created (disabled until tested).', ['environment' => $c->environment]);

        return $c;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>|null  $credentials  only the fields being replaced; empty values keep the stored secret
     */
    public function update(IntegrationConnection $c, array $data, ?array $credentials, StaffUser $staff): IntegrationConnection
    {
        $c->loadMissing('provider');
        $p = $c->provider;
        $changed = false;
        if (array_key_exists('label', $data)) {
            $c->label = $data['label'];
        }
        if (array_key_exists('environment', $data) && $data['environment'] !== $c->environment) {
            $c->environment = $data['environment'];
            $changed = true;
        }
        if (array_key_exists('api_version', $data)) {
            $c->api_version = $this->version($p, $data['api_version']);
            $changed = true;
        }
        if (array_key_exists('base_url', $data)) {
            $c->base_url = $this->baseUrl($data['base_url']);
            $changed = true;
        }
        if ($credentials !== null && array_filter($credentials, fn ($v) => $v !== null && $v !== '') !== []) {
            $c->credentials = $this->credentials($p, $credentials, $c->credentials ?? []);
            $c->credentials_updated_at = now();
            $changed = true;
        }
        if ($changed) {
            // What was tested is no longer what is configured: the result is void and a production connection is switched off.
            $c->forceFill(['last_test_ok' => null, 'last_tested_at' => null, 'status' => 'untested', 'consecutive_failures' => 0, 'capabilities_detected' => null]);
            if ($c->environment === 'production' && $c->enabled) {
                $c->enabled = false;
                $this->logger->write($c, 'system', 'connection.disabled', 'warning', 'Switched off because its configuration changed; test it again to enable.');
            }
        }
        $c->save();
        $this->logger->write($c, 'system', 'connection.updated', 'info', 'Connection updated.', ['credentials_changed' => $credentials !== null && $changed, 'by' => $staff->id]);

        return $c;
    }

    public function setEnabled(IntegrationConnection $c, bool $enabled): IntegrationConnection
    {
        $c->loadMissing('provider');
        if ($enabled) {
            if (! $c->provider->enabled) {
                throw ApiException::make('integration.provider_disabled', 'This provider is switched off in the directory.', 409);
            }
            if (empty($c->credentials) && ! empty($c->provider->auth['fields'])) {
                throw ApiException::make('integration.credentials_missing', 'Add the credentials first.', 422);
            }
            // Sandbox first; production only after a successful test with exactly this configuration.
            if ($c->environment === 'production' && ($c->last_test_ok !== true || $c->last_tested_at === null || $c->credentials_updated_at === null || $c->last_tested_at->lt($c->credentials_updated_at))) {
                throw ApiException::make('integration.test_required', 'A production connection can only be enabled after a successful connection test with its current credentials.', 409);
            }
        }
        $c->forceFill(['enabled' => $enabled])->save();
        $this->logger->write($c, 'system', $enabled ? 'connection.enabled' : 'connection.disabled', 'info', $enabled ? 'Enabled.' : 'Disabled.');

        return $c;
    }

    private function assertManageable(IntegrationProvider $p): void
    {
        if (($p->linked['module'] ?? null) !== null) {
            throw ApiException::make('integration.managed_elsewhere', 'This provider’s credentials are managed in its own module: '.($p->linked['note'] ?? 'open it from the directory.'), 409);
        }
        if (! $p->enabled) {
            throw ApiException::make('integration.provider_disabled', 'This provider is switched off in the directory.', 409);
        }
    }

    private function version(IntegrationProvider $p, ?string $v): ?string
    {
        if ($v === null || $v === '') {
            return $p->default_version;
        }
        $known = collect($p->versions)->firstWhere('version', $v);
        if ($known === null) {
            throw ApiException::make('integration.version_unknown', "{$v} is not a known version of {$p->name}.", 422);
        }
        if (($known['status'] ?? '') === 'retired') {
            throw ApiException::make('integration.version_retired', "{$v} has been retired by the provider.", 422);
        }

        return $v;
    }

    private function baseUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        UrlGuard::check(str_replace('{version}', 'v1', $url));

        return rtrim($url, '/');
    }

    /**
     * @param  array<string, string>  $given
     * @param  array<string, string>|null  $existing
     * @return array<string, string>
     */
    private function credentials(IntegrationProvider $p, array $given, ?array $existing): array
    {
        $out = $existing ?? [];
        $allowed = array_column($p->auth['fields'] ?? [], 'key');
        foreach ($given as $key => $value) {
            if (! in_array($key, $allowed, true)) {
                throw ApiException::make('integration.credential_unknown', "“{$key}” is not a credential field of {$p->name}.", 422);
            }
            if ($value !== null && $value !== '') {
                $out[$key] = trim((string) $value);
            }
        }
        foreach ($p->auth['fields'] ?? [] as $f) {
            if (($f['required'] ?? true) && $existing === null && trim((string) ($out[$f['key']] ?? '')) === '') {
                throw ApiException::make('integration.credential_required', $f['label'].' is required.', 422);
            }
        }

        return $out;
    }
}
