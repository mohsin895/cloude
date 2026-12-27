<?php

declare(strict_types=1);

use Database\Seeders\Demo\DemoCustomerBuilder;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    Notification::fake();
    RateLimiter::for('auth', fn () => Limit::none());
    $this->seed(DemoContentSeeder::class);
    [$this->user, $this->org] = $this->owner();
    $this->ids = (new DemoCustomerBuilder(withUsage: false))->build($this->org, $this->user);
    $this->token = $this->signIn($this->user);
    $this->h = fn () => $this->bearer($this->token);
    $this->p = fn (string $path) => api("organizations/{$this->org->id}/{$path}");
});

it('queues power actions as provisioning jobs and refuses overlapping ones', function () {
    $p = $this->p;
    $res = $this->postJson($p("services/{$this->ids['service_vps1']}/actions"), ['operation' => 'reboot'], ($this->h)())->assertAccepted();
    expect($res->json('data.status'))->toBe('queued');
    $job = DB::table('provisioning_jobs')->where('service_id', $this->ids['service_vps1'])->first();
    expect($job->action)->toBe('power')->and(json_decode($job->request, true)['operation'])->toBe('reboot');

    $this->postJson($p("services/{$this->ids['service_vps1']}/actions"), ['operation' => 'stop'], ($this->h)())->assertStatus(409)->assertJsonPath('code', 'service.job_pending');
    $this->postJson($p("services/{$this->ids['service_vps2']}/actions"), ['operation' => 'format-disk'], ($this->h)())->assertStatus(422);
    $this->postJson($p("services/{$this->ids['service_hosting']}/actions"), ['operation' => 'reboot'], ($this->h)())->assertStatus(422)->assertJsonPath('code', 'service.action_unsupported');
    $this->postJson($p("services/{$this->ids['service_dedicated']}/actions"), ['operation' => 'start'], ($this->h)())->assertStatus(409)->assertJsonPath('code', 'service.not_active');
    expect(DB::table('audit_logs')->where('event', 'service.power_requested')->count())->toBe(1);
});

it('schedules and withdraws a cancellation at the end of the paid period', function () {
    $p = $this->p;
    $id = $this->ids['service_vps2'];
    $res = $this->postJson($p("services/{$id}/cancellation"), ['reason' => 'Moving to a bigger plan'], ($this->h)())->assertOk();
    $sub = DB::table('subscriptions')->where('service_id', $id)->first();
    expect($res->json('data.cancel_requested_at'))->not->toBeNull()
        ->and($sub->auto_renew)->toBeFalse()
        ->and(substr((string) $sub->cancel_at, 0, 10))->toBe(substr((string) $sub->current_period_end, 0, 10));

    $this->patchJson($p("billing/subscriptions/{$sub->id}"), ['auto_renew' => true], ($this->h)())->assertStatus(409)->assertJsonPath('code', 'subscription.cancellation_pending');
    $this->deleteJson($p("services/{$id}/cancellation"), [], ($this->h)())->assertOk()->assertJsonPath('data.cancel_requested_at', null);
    expect(DB::table('subscriptions')->where('id', $sub->id)->value('cancel_at'))->toBeNull();
    $this->deleteJson($p("services/{$id}/cancellation"), [], ($this->h)())->assertStatus(409);
});

it('validates and stores DNS records', function () {
    $p = $this->p;
    $zone = $this->ids['zone_0'];
    $url = $p("dns/zones/{$zone}/records");

    $created = $this->postJson($url, ['type' => 'A', 'name' => 'api', 'content' => '203.0.113.50', 'ttl' => 300], ($this->h)())->assertCreated();
    $this->postJson($url, ['type' => 'A', 'name' => 'api', 'content' => '203.0.113.50'], ($this->h)())->assertStatus(422); // duplicate
    $this->postJson($url, ['type' => 'A', 'name' => 'bad', 'content' => '999.1.1.1'], ($this->h)())->assertStatus(422);
    $this->postJson($url, ['type' => 'AAAA', 'name' => 'v6', 'content' => '203.0.113.1'], ($this->h)())->assertStatus(422);
    $this->postJson($url, ['type' => 'CNAME', 'name' => '@', 'content' => 'example.com'], ($this->h)())->assertStatus(422); // apex CNAME
    $this->postJson($url, ['type' => 'CNAME', 'name' => 'www', 'content' => 'example.com'], ($this->h)())->assertStatus(422); // www has an A record
    $this->postJson($url, ['type' => 'MX', 'name' => '@', 'content' => 'mx3.example.com'], ($this->h)())->assertStatus(422); // priority missing
    $this->postJson($url, ['type' => 'MX', 'name' => '@', 'content' => 'mx3.example.com', 'priority' => 30], ($this->h)())->assertCreated();
    $this->postJson($url, ['type' => 'TXT', 'name' => '_dmarc', 'content' => 'v=DMARC1; p=quarantine'], ($this->h)())->assertCreated();
    $this->postJson($url, ['type' => 'SPF', 'name' => '@', 'content' => 'x'], ($this->h)())->assertStatus(422); // unsupported type

    $recordId = $created->json('data.id');
    $this->patchJson($p("dns/zones/{$zone}/records/{$recordId}"), ['content' => '203.0.113.51'], ($this->h)())->assertOk()->assertJsonPath('data.content', '203.0.113.51');
    $this->deleteJson($p("dns/zones/{$zone}/records/{$recordId}"), [], ($this->h)())->assertNoContent();

    $ns = DB::table('dns_records')->where(['dns_zone_id' => $zone, 'type' => 'NS'])->value('id');
    $this->deleteJson($p("dns/zones/{$zone}/records/{$ns}"), [], ($this->h)())->assertStatus(422)->assertJsonPath('code', 'dns.ns_minimum');

    // A billing member can read nothing here and change nothing.
    $billing = $this->signIn($this->addMember($this->org, 'billing'));
    $this->postJson($url, ['type' => 'A', 'name' => 'x', 'content' => '203.0.113.9'], $this->bearer($billing))->assertForbidden();
    expect(DB::table('audit_logs')->where('event', 'like', 'dns_record.%')->count())->toBe(5);
});

it('changes domain auto-renew but refuses registrar operations without a registrar', function () {
    $p = $this->p;
    $d = $this->ids['domain_1'];
    $this->patchJson($p("domains/{$d}"), ['auto_renew' => true], ($this->h)())->assertOk()->assertJsonPath('data.auto_renew', true);
    $this->patchJson($p("domains/{$d}"), ['locked' => false], ($this->h)())->assertStatus(409)->assertJsonPath('code', 'domain.registrar_unavailable');
    $this->patchJson($p("domains/{$d}"), ['nameservers' => ['ns1.example.com', 'ns2.example.com']], ($this->h)())->assertStatus(409);
    expect(DB::table('domains')->where('id', $d)->value('locked'))->toBeTrue();

    $this->getJson($p('domains?expiring_within=30'), ($this->h)())->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.fqdn', 'nelsis-demo.net');
    $this->getJson($p('domains?status=expired'), ($this->h)())->assertOk()->assertJsonPath('data.0.fqdn', 'old-campaign.com');
});

it('runs the support ticket flow without exposing internal notes', function () {
    $p = $this->p;
    $thread = $this->getJson($p("support/tickets/{$this->ids['ticket_0']}"), ($this->h)())->assertOk();
    expect(collect($thread->json('data.messages'))->pluck('body')->implode(' '))->not->toContain('Internal:')
        ->and($thread->json('data.messages.1.author'))->toStartWith('NELSIS Support')
        ->and($thread->json('data.messages.1.from_staff'))->toBeTrue();

    $dept = DB::table('support_departments')->where('slug', 'support')->value('id');
    $new = $this->postJson($p('support/tickets'), ['subject' => 'GPU driver version', 'department_id' => $dept, 'priority' => 'high', 'service_id' => $this->ids['service_gpu'],
        'message' => 'Which CUDA version is installed on ml-train-01?'], ($this->h)())->assertCreated();
    $id = $new->json('data.id');
    $this->getJson($p("support/tickets/{$id}"), ($this->h)())->assertOk()->assertJsonPath('data.status', 'awaiting_staff')->assertJsonPath('data.service.id', $this->ids['service_gpu']);

    // A service of another organisation cannot be attached.
    [, $other] = $this->owner();
    $foreign = (new DemoCustomerBuilder(withUsage: false))->build($other, $this->customer());
    $this->postJson($p('support/tickets'), ['subject' => 'Sneaky', 'department_id' => $dept, 'service_id' => $foreign['service_vps1'], 'message' => 'Attach someone else’s server'], ($this->h)())->assertStatus(422);

    $this->postJson($p("support/tickets/{$this->ids['ticket_0']}/replies"), ['message' => 'Yes, it is fast now. Thank you!'], ($this->h)())->assertOk()->assertJsonPath('data.status', 'awaiting_staff');
    $this->postJson($p("support/tickets/{$id}/close"), [], ($this->h)())->assertOk()->assertJsonPath('data.status', 'closed')->assertJsonPath('data.can_reply', false);
    $this->postJson($p("support/tickets/{$id}/replies"), ['message' => 'one more thing'], ($this->h)())->assertStatus(409)->assertJsonPath('code', 'ticket.closed');
});

it('exports filtered lists as CSV with formula injection neutralised', function () {
    $p = $this->p;
    DB::table('services')->where('id', $this->ids['service_vps1'])->update(['label' => '=HYPERLINK("http://evil")']);

    $res = $this->get($p('services?format=csv&type=vps'), ($this->h)())->assertOk();
    expect($res->headers->get('content-type'))->toContain('text/csv')
        ->and($res->headers->get('content-disposition'))->toContain('attachment');
    $csv = $res->streamedContent();
    expect($csv)->toStartWith("\u{FEFF}")->toContain("'=HYPERLINK")->not->toContain('ml-train-01');
    expect(count(array_filter(explode("\n", trim($csv)))))->toBe(3); // header + 2 VPS

    $invoices = $this->get($p('billing/invoices?format=csv'), ($this->h)())->assertOk()->streamedContent();
    expect($invoices)->toContain('DEMO-');
    $this->get($p('billing/payments?format=csv'), ($this->h)())->assertOk();
    $this->get($p('support/tickets?format=csv'), ($this->h)())->assertOk();
    $this->get($p('domains?format=csv'), ($this->h)())->assertOk();
});

it('paginates, sorts and rejects unknown sort fields', function () {
    $p = $this->p;
    $page = $this->getJson($p('billing/invoices?per_page=5&page=2&sort=-issued_at'), ($this->h)())->assertOk();
    expect($page->json('meta.pagination.page'))->toBe(2)->and($page->json('data'))->toHaveCount(5);
    $this->getJson($p('billing/invoices?sort=password'), ($this->h)())->assertStatus(422);
    expect($this->getJson($p('services?per_page=500'), ($this->h)())->assertOk()->json('meta.pagination.per_page'))->toBe(100); // clamped
    $overdue = $this->getJson($p('billing/invoices?status=overdue'), ($this->h)())->assertOk();
    expect($overdue->json('data'))->toHaveCount(1);
});

it('keeps the dashboard figures consistent with the underlying records', function () {
    $dash = $this->getJson(($this->p)('dashboard'), ($this->h)())->assertOk()->json('data');
    $expectedOutstanding = DB::table('invoices')->where('organization_id', $this->org->id)->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])->sum(DB::raw('total - amount_paid'));
    expect($dash['billing']['outstanding'][0]['amount_minor'])->toBe((int) round($expectedOutstanding * 100))
        ->and($dash['services']['active'])->toBe(DB::table('services')->where(['organization_id' => $this->org->id, 'status' => 'active'])->count())
        ->and($dash['support']['awaiting_you'])->toBe(1)
        ->and($dash['email']['mailboxes'])->toBe(6)
        ->and(collect($dash['domain_alerts'])->pluck('fqdn')->all())->toContain('old-campaign.com', 'nelsis-demo.net')
        ->and($dash['billing']['wallets'][0]['balance_minor'])->toBe(585000);
});
