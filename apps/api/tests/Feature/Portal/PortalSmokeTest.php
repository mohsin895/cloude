<?php

declare(strict_types=1);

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
    $this->ids = (new DemoCustomerBuilder)->build($this->org, $this->user);
    $this->h = $this->bearer($this->signIn($this->user));
    $this->p = fn (string $path) => api("organizations/{$this->org->id}/{$path}");
});

it('serves every portal read endpoint for the owner', function () {
    $p = $this->p;
    $paths = ['dashboard', 'services', 'services?type=vps', 'services?search=web&sort=-created_at', 'services/'.$this->ids['service_vps1'], 'services/'.$this->ids['service_hosting'],
        'services/'.$this->ids['service_vps1'].'/usage?metric=cpu_percent&range=7d', 'services/'.$this->ids['service_gpu'].'/usage?metric=gpu_percent&range=24h',
        'domains', 'domains?expiring_within=60', 'domains/'.$this->ids['domain_0'], 'dns/zones', 'dns/zones/'.$this->ids['zone_0'].'/records', 'dns/zones/'.$this->ids['zone_0'].'/records?type=MX',
        'email/domains', 'email/domains/'.$this->ids['mail_domain'].'/mailboxes', 'billing/summary', 'billing/spending', 'billing/spending?months=6', 'billing/invoices', 'billing/invoices?status=open',
        'billing/invoices/'.$this->ids['invoice_1'], 'billing/payments', 'billing/wallet', 'billing/subscriptions', 'support/departments', 'support/tickets', 'support/tickets?status=active',
        'support/tickets/'.$this->ids['ticket_0']];
    foreach ($paths as $path) {
        $res = $this->getJson($p($path), $this->h);
        expect($res->status())->toBe(200, $path.' → '.$res->getContent());
    }
});

it('builds demo data whose books reconcile', function () {
    billAssertBooksBalance();
});
