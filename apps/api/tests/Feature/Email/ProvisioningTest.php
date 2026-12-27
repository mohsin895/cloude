<?php

declare(strict_types=1);

use App\Modules\EmailServices\Mailbox\MailboxFactory;
use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\EmailServices\Services\EmailProvisioningAdapter;
use App\Modules\EmailServices\Services\MailLifecycle;
use App\Modules\Provisioning\Adapters\AdapterRegistry;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Provisioning\Models\Service;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(DemoContentSeeder::class);
    $this->c = ordCustomer();
    $this->env = mailEnv($this->c);
    DB::table('services')->where('id', $this->env['service'])->update(['status' => 'provisioning', 'mail_account_id' => null]);
    $this->env['account']->forceFill(['last_check_ok' => true])->save();
    $this->svc = fn () => Service::query()->find($this->env['service']);
});

afterEach(fn () => MailboxFactory::flush());

it('is chosen for a plan that has an email package, and fulfils only after a live platform check', function () {
    expect(app(AdapterRegistry::class)->for(($this->svc)()))->toBeInstanceOf(EmailProvisioningAdapter::class);
    $r = app(EmailProvisioningAdapter::class)->create(($this->svc)(), new ProvisioningJob);
    expect($r['status'])->toBe('succeeded')->and($this->env['fake']->count('verify'))->toBe(1)
        ->and(DB::table('services')->where('id', $this->env['service'])->value('mail_account_id'))->toBe($this->env['account']->id);
});

it('hands the job to staff, and does not claim success, when the platform cannot be verified', function () {
    $this->env['fake']->fail['verify'] = MailException::config('The key was refused.');
    $r = app(EmailProvisioningAdapter::class)->create(($this->svc)(), new ProvisioningJob);
    expect($r['status'])->toBe('manual')->and(DB::table('services')->where('id', $this->env['service'])->value('mail_account_id'))->toBeNull();
    $this->env['fake']->fail['verify'] = MailException::transient('timeout');
    expect(app(EmailProvisioningAdapter::class)->create(($this->svc)(), new ProvisioningJob)['status'])->toBe('failed');
});

it('does not pick a platform that has never passed a check', function () {
    $this->env['account']->forceFill(['last_check_ok' => null])->save();
    expect(app(EmailProvisioningAdapter::class)->create(($this->svc)(), new ProvisioningJob)['status'])->toBe('manual')->and($this->env['fake']->count('verify'))->toBe(0);
});

it('adds a domain while fulfilling a provisioning service', function () {
    $d = app(MailLifecycle::class)->addDomain(($this->svc)(), 'ordered.test', null, true);
    expect($d->domain)->toBe('ordered.test')->and($d->provider_account_id)->toBeNull();
});

it('hands the job to staff when no platform exists or the plan has no package', function () {
    DB::table('provider_accounts')->where('id', $this->env['account']->id)->update(['status' => 'disabled']);
    expect(app(EmailProvisioningAdapter::class)->create(($this->svc)(), new ProvisioningJob)['status'])->toBe('manual');
    DB::table('email_packages')->delete();
    expect(app(EmailProvisioningAdapter::class)->create(($this->svc)(), new ProvisioningJob)['status'])->toBe('manual');
});

it('does not let a customer add a domain to a service that is still being provisioned', function () {
    mailPost($this->c, "services/{$this->env['service']}/domains", ['domain' => 'early.test'])->assertStatus(409)->assertJsonPath('code', 'email.service_inactive');
});
