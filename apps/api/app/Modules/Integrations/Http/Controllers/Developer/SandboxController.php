<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Http\Controllers\Developer;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Companies\Services\OrganizationContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Fixed sample data for building and testing an integration. It is read-only apart from a simulated order, stores nothing,
 * touches no real service, and every response says so. It exists only for sandbox keys (see ApiTokenGuard).
 */
final class SandboxController
{
    private const SERVICES = [
        ['id' => 'sbx_svc_0001', 'name' => 'Sample shared hosting', 'type' => 'hosting', 'status' => 'active', 'billing_cycle' => 'monthly', 'price' => '4.9900', 'currency' => 'USD'],
        ['id' => 'sbx_svc_0002', 'name' => 'Sample cloud VPS', 'type' => 'vps', 'status' => 'active', 'billing_cycle' => 'monthly', 'price' => '12.0000', 'currency' => 'USD'],
        ['id' => 'sbx_svc_0003', 'name' => 'Sample domain', 'type' => 'domain', 'status' => 'pending', 'billing_cycle' => 'yearly', 'price' => '11.9900', 'currency' => 'USD'],
    ];

    private const INVOICES = [
        ['id' => 'sbx_inv_0001', 'number' => 'SBX-0001', 'status' => 'paid', 'total' => '4.9900', 'currency' => 'USD', 'issued_at' => '2027-01-01T00:00:00+00:00'],
        ['id' => 'sbx_inv_0002', 'number' => 'SBX-0002', 'status' => 'issued', 'total' => '12.0000', 'currency' => 'USD', 'issued_at' => '2027-01-15T00:00:00+00:00'],
    ];

    private const DOMAINS = [
        ['id' => 'sbx_dom_0001', 'name' => 'example-sandbox.test', 'status' => 'active', 'expires_at' => '2028-01-01T00:00:00+00:00', 'auto_renew' => true],
        ['id' => 'sbx_dom_0002', 'name' => 'sample-shop.test', 'status' => 'active', 'expires_at' => '2027-06-01T00:00:00+00:00', 'auto_renew' => false],
    ];

    public function dashboard(Request $request): JsonResponse
    {
        OrganizationContext::of($request)->authorize('org.view');

        return $this->ok(['services' => ['active' => 2, 'pending' => 1], 'invoices' => ['unpaid' => 1], 'domains' => ['active' => 2]]);
    }

    public function services(Request $request): JsonResponse
    {
        OrganizationContext::of($request)->authorize('services.view');

        return $this->ok(self::SERVICES);
    }

    public function service(Request $request, string $service): JsonResponse
    {
        OrganizationContext::of($request)->authorize('services.view');

        return $this->ok($this->find(self::SERVICES, $service));
    }

    public function invoices(Request $request): JsonResponse
    {
        OrganizationContext::of($request)->authorize('billing.view');

        return $this->ok(self::INVOICES);
    }

    public function invoice(Request $request, string $invoice): JsonResponse
    {
        OrganizationContext::of($request)->authorize('billing.view');

        return $this->ok($this->find(self::INVOICES, $invoice));
    }

    public function domains(Request $request): JsonResponse
    {
        OrganizationContext::of($request)->authorize('services.view');

        return $this->ok(self::DOMAINS);
    }

    /** Simulates placing an order so a client can exercise its error handling and idempotency. Nothing is created. */
    public function order(Request $request): JsonResponse
    {
        OrganizationContext::of($request)->authorize('services.manage');
        $d = $request->validate(['product' => ['required', 'string', 'max:60'], 'simulate' => ['sometimes', 'in:success,payment_failed,out_of_stock']]);
        $sim = $d['simulate'] ?? 'success';
        if ($sim === 'payment_failed') {
            throw ApiException::make('sandbox.payment_failed', 'Simulated: the payment was declined. (Sandbox)', 402);
        }
        if ($sim === 'out_of_stock') {
            throw ApiException::make('sandbox.out_of_stock', 'Simulated: this product is out of stock. (Sandbox)', 409);
        }

        return ApiResponse::created(['sandbox' => true, 'id' => 'sbx_ord_'.substr(hash('sha256', $d['product']), 0, 8), 'product' => $d['product'], 'status' => 'pending', 'note' => 'Sample order. Nothing was created or charged.']);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function find(array $rows, string $id): array
    {
        foreach ($rows as $r) {
            if ($r['id'] === $id) {
                return $r;
            }
        }
        throw ApiException::make('sandbox.not_found', 'No such sandbox record. Sample ids start with “sbx_”.', 404);
    }

    /** @param array<mixed> $data */
    private function ok(array $data): JsonResponse
    {
        return ApiResponse::ok($data, ['sandbox' => true, 'notice' => 'Sample data from the Nelsis sandbox. Not real.']);
    }
}
