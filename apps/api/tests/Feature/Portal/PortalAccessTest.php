<?php

declare(strict_types=1);

use App\Modules\Companies\Services\OrganizationService;
use Database\Seeders\Demo\DemoCustomerBuilder;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    Notification::fake();
    RateLimiter::for('auth', fn () => Limit::none());
    $this->seed(DemoContentSeeder::class);
    [$this->user, $this->org] = $this->owner();
    $this->ids = (new DemoCustomerBuilder(withUsage: false))->build($this->org, $this->user);
});

/** Every organisation-scoped resource of the demo organisation, by URL. */
function portalResources(array $ids): array
{
    return [
        'services/'.$ids['service_vps1'], 'services/'.$ids['service_vps1'].'/usage?metric=cpu_percent', 'domains/'.$ids['domain_0'],
        'dns/zones/'.$ids['zone_0'].'/records', 'email/domains/'.$ids['mail_domain'].'/mailboxes', 'billing/invoices/'.$ids['invoice_1'], 'support/tickets/'.$ids['ticket_0'],
    ];
}

it('never shows one organisation’s resources to another organisation', function () {
    [$intruder, $theirOrg] = $this->owner();
    $h = $this->bearer($this->signIn($intruder));

    // Through the intruder's own organisation: the ids are unknown there.
    foreach (portalResources($this->ids) as $path) {
        $this->getJson(api("organizations/{$theirOrg->id}/{$path}"), $h)->assertNotFound();
    }
    // Through the victim organisation: not a member, so the organisation itself is hidden.
    foreach ([...portalResources($this->ids), 'dashboard', 'services', 'billing/summary'] as $path) {
        $this->getJson(api("organizations/{$this->org->id}/{$path}"), $h)->assertNotFound();
    }
    // Writes are refused the same way.
    $this->postJson(api("organizations/{$theirOrg->id}/services/{$this->ids['service_vps1']}/actions"), ['operation' => 'reboot'], $h)->assertNotFound();
    $this->postJson(api("organizations/{$theirOrg->id}/dns/zones/{$this->ids['zone_0']}/records"), ['type' => 'A', 'name' => 'x', 'content' => '203.0.113.9'], $h)->assertNotFound();
    $this->postJson(api("organizations/{$theirOrg->id}/support/tickets/{$this->ids['ticket_0']}/replies"), ['message' => 'hello'], $h)->assertNotFound();

    // Their own lists stay empty.
    $this->getJson(api("organizations/{$theirOrg->id}/services"), $h)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(api("organizations/{$theirOrg->id}/billing/invoices"), $h)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(api("organizations/{$theirOrg->id}/support/tickets"), $h)->assertOk()->assertJsonCount(0, 'data');
});

it('refuses staff tokens and anonymous callers', function () {
    $this->getJson(api("organizations/{$this->org->id}/dashboard"))->assertUnauthorized();
    $staff = $this->staffToken($this->staff());
    $this->getJson(api("organizations/{$this->org->id}/dashboard"), $this->bearer($staff))->assertForbidden();
});

it('applies team roles to every section', function () {
    $techToken = $this->signIn($this->addMember($this->org, 'technical'));
    $billingToken = $this->signIn($this->addMember($this->org, 'billing'));
    $p = fn (string $path) => api("organizations/{$this->org->id}/{$path}");

    // Technical: services yes, money no.
    $this->getJson($p('services'), $this->bearer($techToken))->assertOk();
    foreach (['billing/summary', 'billing/invoices', 'billing/payments', 'billing/wallet', 'billing/subscriptions', 'billing/spending'] as $path) {
        $this->getJson($p($path), $this->bearer($techToken))->assertForbidden()->assertJsonPath('code', 'organization.permission_denied');
    }
    $dash = $this->getJson($p('dashboard'), $this->bearer($techToken))->assertOk();
    expect($dash->json('data.billing'))->toBeNull()->and($dash->json('data.services.active'))->toBeGreaterThan(0);

    // Billing: money yes, services no.
    $this->getJson($p('billing/invoices'), $this->bearer($billingToken))->assertOk();
    $this->getJson($p('services'), $this->bearer($billingToken))->assertForbidden();
    $this->getJson($p('domains'), $this->bearer($billingToken))->assertForbidden();
    $this->postJson($p("services/{$this->ids['service_vps1']}/actions"), ['operation' => 'reboot'], $this->bearer($billingToken))->assertForbidden();
    $dash = $this->getJson($p('dashboard'), $this->bearer($billingToken))->assertOk();
    expect($dash->json('data.services'))->toBeNull()->and($dash->json('data.billing.outstanding.0.currency'))->toBe('BDT');

    // Technical cannot change subscriptions; billing can.
    $sub = DB::table('subscriptions')->where('service_id', $this->ids['service_vps1'])->value('id');
    $this->patchJson($p("billing/subscriptions/{$sub}"), ['auto_renew' => false], $this->bearer($techToken))->assertForbidden();
    $this->patchJson($p("billing/subscriptions/{$sub}"), ['auto_renew' => false], $this->bearer($billingToken))->assertOk()->assertJsonPath('data.auto_renew', false);
});

it('limits organisation API tokens to their scopes', function () {
    $session = $this->bearer($this->signIn($this->user));
    $token = $this->postJson(api("organizations/{$this->org->id}/api-tokens"), ['name' => 'Monitoring', 'scopes' => ['services.view'], 'expires_in_days' => 30], $session)
        ->assertCreated()->json('data.token');
    $h = $this->bearer($token);

    $this->getJson(api("organizations/{$this->org->id}/services"), $h)->assertOk();
    $this->getJson(api("organizations/{$this->org->id}/billing/invoices"), $h)->assertForbidden();
    $this->postJson(api("organizations/{$this->org->id}/services/{$this->ids['service_vps1']}/actions"), ['operation' => 'reboot'], $h)->assertForbidden();

    // A token for one organisation cannot be used against another one the user owns.
    $other = app(OrganizationService::class)->create($this->user, ['name' => 'Second']);
    $this->getJson(api("organizations/{$other->id}/services"), $h)->assertForbidden()->assertJsonPath('code', 'auth.token_scope');
});
