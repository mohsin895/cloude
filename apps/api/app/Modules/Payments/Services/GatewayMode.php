<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Payments\Models\PaymentGateway;
use Illuminate\Support\Facades\DB;

/**
 * Switching a provider from its sandbox to live. Every gate has to pass, and staff type the gateway's code to
 * confirm: this environment is allowed to take real payments; every required live credential is entered (and,
 * where the provider's keys say which mode they belong to, are live keys); a payment made in the sandbox has
 * been confirmed by the provider itself end to end; and a health check with the live credentials succeeds.
 * Nothing here ever turns on its own: live mode is only ever the result of this call.
 */
final class GatewayMode
{
    public function __construct(private readonly GatewayRegistry $gateways, private readonly AuditLogger $audit) {}

    public static function liveAllowedHere(): bool
    {
        return app()->environment((array) config('nelsis.payments.live_environments', ['production']));
    }

    /** @return list<string> required credentials with no value in the given mode */
    public function missingCredentials(PaymentGateway $g, string $mode): array
    {
        $provider = $this->gateways->provider($g);
        $have = $g->credentials($mode);
        $missing = [];
        foreach ($provider ? $provider::credentialFields() : [] as $key => $field) {
            if ($field['required'] && trim((string) ($have[$key] ?? '')) === '') {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    public function goLive(PaymentGateway $g, StaffUser $staff, string $confirm): PaymentGateway
    {
        if (! $this->gateways->provider($g)) {
            throw ApiException::make('payments.not_provider', 'Only online payment providers have a live mode.', 422);
        }
        if (! $g->test_mode) {
            throw ApiException::make('payments.already_live', 'This method is already in live mode.', 409);
        }
        if (! self::liveAllowedHere()) {
            throw ApiException::make('payments.live_blocked_environment', 'This environment ('.app()->environment().') is not allowed to take live payments. Switch to live from the production system.', 422);
        }
        if ($confirm !== $g->code) {
            throw ApiException::make('payments.confirm_mismatch', 'Type the payment method’s code ('.$g->code.') to confirm going live.', 422);
        }
        $missing = $this->missingCredentials($g, 'live');
        if ($missing !== []) {
            throw ApiException::make('payments.live_credentials_missing', 'Enter the live credentials first: '.implode(', ', $missing).'.', 422);
        }
        if (! $g->integration_verified_at) {
            throw ApiException::make('payments.not_integration_tested', 'Complete a payment in the sandbox first. Live mode unlocks once the provider has confirmed a sandbox payment to us.', 422);
        }
        $probe = $g->replicate();
        $probe->id = $g->id;
        $probe->test_mode = false;
        if (! $this->gateways->driver($probe)->ready($probe)) {
            throw ApiException::make('payments.live_credentials_invalid', 'The live credentials are not usable in live mode (for example a test key was entered as the live key).', 422);
        }
        $result = $this->gateways->provider($probe)?->health($probe) ?? ['ok' => false, 'detail' => 'No provider.'];
        if (! $result['ok']) {
            throw ApiException::make('payments.live_health_failed', 'The provider did not accept the live credentials: '.$result['detail'], 422);
        }

        DB::transaction(function () use ($g, $staff) {
            $g->forceFill(['test_mode' => false, 'live_enabled_at' => now(), 'health_status' => 'ok', 'health_failures' => 0, 'health_checked_at' => now()])->save();
            $this->audit->record('payment_gateway.went_live', $g, null, ['by' => $staff->id]);
        });

        return $g->refresh();
    }
}
