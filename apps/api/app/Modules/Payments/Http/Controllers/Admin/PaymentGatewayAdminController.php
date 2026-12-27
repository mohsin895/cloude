<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Payments\Gateways\RefundsViaProvider;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Services\GatewayHealth;
use App\Modules\Payments\Services\GatewayMode;
use App\Modules\Payments\Services\GatewayRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Payment method settings (system.settings). Credentials are write-only, kept per mode (sandbox and live are
 * separate sets) and encrypted: only whether each is set is ever returned. A method cannot be enabled until it is
 * configured, currencies can only be narrowed from what the provider supports, and live mode is reached only
 * through goLive() after a verified sandbox payment — never through an ordinary update.
 */
final class PaymentGatewayAdminController
{
    public function __construct(private readonly GatewayRegistry $gateways, private readonly GatewayHealth $health, private readonly GatewayMode $modes, private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        return ApiResponse::ok(PaymentGateway::query()->whereIn('driver', array_keys(GatewayRegistry::drivers()))->orderBy('sort')->get()->map(fn (PaymentGateway $g) => $this->row($g))->values());
    }

    public function update(Request $request, string $gateway): JsonResponse
    {
        $g = $this->find($gateway);
        $provider = $this->gateways->provider($g);
        $fields = $provider ? array_keys($provider::credentialFields()) : [];
        $limit = $this->gateways->providerCurrencies($g);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'], 'description' => ['sometimes', 'nullable', 'string', 'max:300'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:3000'], 'enabled' => ['sometimes', 'boolean'], 'test_mode' => ['sometimes', 'boolean'],
            'currencies' => ['sometimes', 'array', 'min:1'], 'currencies.*' => ['string', 'size:3', Rule::in($limit ?? (array) config('nelsis.money.enabled_currencies'))],
            'payment_window_hours' => ['sometimes', 'integer', 'min:1', 'max:720'], 'sort' => ['sometimes', 'nullable', 'integer'],
            'credentials' => ['sometimes', 'array'], 'credentials.sandbox' => ['sometimes', 'array'], 'credentials.live' => ['sometimes', 'array'],
            'credentials.*' => ['nullable'], 'credentials.*.*' => ['nullable', 'string', 'max:500'],
        ], ['currencies.*.in' => 'This provider can only settle: '.implode(', ', $limit ?? (array) config('nelsis.money.enabled_currencies')).'.']);

        // Credentials: write-only, per mode, only the keys this provider uses; an empty value keeps what is stored.
        $nested = $g->nestedConfig();
        $sandboxChanged = false;
        foreach (['sandbox', 'live'] as $mode) {
            foreach ((array) ($data['credentials'][$mode] ?? []) as $key => $value) {
                if (! in_array($key, $fields, true)) {
                    throw ApiException::make('payments.unknown_credential', "“{$key}” is not a credential of this payment method.", 422);
                }
                if (is_string($value) && trim($value) !== '') {
                    $nested[$mode][$key] = trim($value);
                    $sandboxChanged = $sandboxChanged || $mode === 'sandbox';
                }
            }
        }
        // A legacy flat credentials object (single set for the active mode) is still accepted.
        foreach ((array) ($data['credentials'] ?? []) as $key => $value) {
            if (! in_array($key, ['sandbox', 'live'], true) && is_string($value) && trim($value) !== '' && in_array($key, $fields, true)) {
                $nested[$g->mode()][$key] = trim($value);
            }
        }
        unset($data['credentials']);

        if ($provider && array_key_exists('test_mode', $data) && $data['test_mode'] === false && $g->test_mode) {
            throw ApiException::make('payments.use_go_live', 'Live mode is switched on with “Go live”, after a successful sandbox payment.', 422);
        }
        $g->fill(array_merge($data, ['config' => $nested ?: null, 'sort' => $data['sort'] ?? $g->sort]));
        if ($sandboxChanged && $g->test_mode) {
            $g->integration_verified_at = null; // new sandbox credentials have to prove themselves again
        }
        if ($provider && $g->enabled && ! $g->test_mode && ! $g->live_enabled_at) {
            throw ApiException::make('payments.use_go_live', 'This method is set to live mode without going through “Go live”. Switch it back to the sandbox first.', 422);
        }
        if ($g->enabled && ! $this->gateways->driver($g)->ready($g)) {
            throw ApiException::make('payments.not_configured', match ($g->driver) {
                'bank_transfer' => 'Enter the bank transfer instructions before enabling this method.',
                'sandbox' => 'The sandbox can only be enabled in development.',
                'stripe' => 'Enter a Stripe secret key that matches the mode ('.$g->mode().') before enabling this method.',
                default => $provider ? 'Enter the '.$g->mode().' credentials before enabling this method.' : 'This method is not configured.',
            }, 422);
        }
        if ($provider && $g->enabled && $g->test_mode === false && ! GatewayMode::liveAllowedHere()) {
            throw ApiException::make('payments.live_blocked_environment', 'This environment is not allowed to take live payments.', 422);
        }
        $g->save();
        $this->audit->record('payment_gateway.updated', $g, null, array_diff_key($data, ['instructions' => true]) + ['credentials_changed' => $nested !== (array) $g->getOriginal('config')]);

        return ApiResponse::ok($this->row($g));
    }

    /** Run the provider's health check now. */
    public function checkHealth(string $gateway): JsonResponse
    {
        $g = $this->find($gateway);
        if (! $this->gateways->provider($g)) {
            throw ApiException::make('payments.not_provider', 'Only online payment providers have a health check.', 422);
        }
        $this->health->check($g);

        return ApiResponse::ok($this->row($g->refresh()));
    }

    public function goLive(Request $request, string $gateway): JsonResponse
    {
        $data = $request->validate(['confirm' => ['required', 'string', 'max:40']]);
        /** @var StaffUser $staff */
        $staff = $request->user();

        return ApiResponse::ok($this->row($this->modes->goLive($this->find($gateway), $staff, $data['confirm'])));
    }

    private function find(string $code): PaymentGateway
    {
        return PaymentGateway::query()->where('code', $code)->whereIn('driver', array_keys(GatewayRegistry::drivers()))->first()
            ?? throw ApiException::make('payments.unknown_gateway', 'Unknown payment method.', 404);
    }

    /** @return array<string, mixed> */
    private function row(PaymentGateway $g): array
    {
        $provider = $this->gateways->provider($g);
        $driver = $this->gateways->driver($g);
        $fields = $provider ? $provider::credentialFields() : [];
        $mode = fn (string $m) => collect($fields)->map(fn ($f, $k) => ['label' => $f['label'], 'required' => $f['required'], 'set' => trim((string) ($g->credentials($m)[$k] ?? '')) !== ''])->all();

        return [
            'code' => $g->code, 'name' => $g->name, 'driver' => $g->driver, 'description' => $g->description, 'instructions' => $g->instructions,
            'enabled' => $g->enabled, 'test_mode' => $g->test_mode, 'mode' => $g->mode(), 'currencies' => $g->currencies, 'payment_window_hours' => $g->payment_window_hours, 'sort' => $g->sort,
            'ready' => $driver->ready($g),
            // Kept for the older single-set console: which credentials of the active mode are set.
            'credentials' => collect($fields)->map(fn ($f, $k) => trim((string) ($g->credentials()[$k] ?? '')) !== '')->all(),
            'online' => $provider !== null,
            'credential_fields' => ['sandbox' => $mode('sandbox'), 'live' => $mode('live')],
            'supported_currencies' => $this->gateways->providerCurrencies($g) ?? (array) config('nelsis.money.enabled_currencies'),
            'refunds_by_api' => $driver instanceof RefundsViaProvider, 'signs_notifications' => $provider?->signsNotifications(),
            'notification_url' => $provider ? url('/api/v1/payments/notifications/'.$g->code) : null,
            'health' => ['status' => $g->health_status, 'checked_at' => $g->health_checked_at?->toIso8601String(), 'detail' => $g->health_detail, 'failures' => $g->health_failures],
            'integration_verified_at' => $g->integration_verified_at?->toIso8601String(), 'live_enabled_at' => $g->live_enabled_at?->toIso8601String(),
            'live_allowed_here' => GatewayMode::liveAllowedHere(),
        ];
    }
}
