<?php

declare(strict_types=1);

use App\Modules\Administration\Models\NotificationTemplate;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\NotificationDelivery;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Notifications\Services\Preferences;
use App\Modules\Notifications\Services\Topics;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    Cache::flush();
    $this->seed(DemoContentSeeder::class);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    config(['nelsis.notifications.sms.driver' => 'none', 'nelsis.notifications.push.driver' => 'none', 'nelsis.notifications.whatsapp.driver' => 'none']);
});

function ntfPhone(User $u, string $phone = '+8801712345678', bool $verified = true): void
{
    $u->forceFill(['phone' => $phone])->save();
    DB::table('customer_profiles')->updateOrInsert(['user_id' => $u->id], ['id' => strtolower((string) Str::ulid()), 'phone_verified_at' => $verified ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
}

function ntfRows(string $topic, ?string $channel = null)
{
    return NotificationDelivery::query()->where('topic', $topic)->when($channel, fn ($q) => $q->where('channel', $channel))->get();
}

it('records unconfigured channels as skipped, never as sent', function () {
    [$user, $org] = $this->owner();
    config(['nelsis.notifications.sms.driver' => 'twilio']); // no credentials
    app(Notifier::class)->send($user, 'payment.received', ['amount' => 'BDT 100.00'], 'k1', $org->id, ['email', 'in_app', 'sms', 'push', 'whatsapp']);
    $byChannel = ntfRows('payment.received')->keyBy('channel');
    expect($byChannel['in_app']->status)->not->toBe('skipped');
    foreach (['sms', 'push', 'whatsapp'] as $ch) {
        expect($byChannel->get($ch)?->status)->toBeIn([null, 'skipped']);
    }
    if ($byChannel->has('sms')) {
        expect($byChannel['sms']->reason)->toBe('sms_not_configured');
    }
    expect(NotificationDelivery::query()->where('status', 'sent')->where('channel', 'sms')->count())->toBe(0);
});

it('never delivers the same notice twice on a channel', function () {
    [$user, $org] = $this->owner();
    $n = app(Notifier::class);
    $first = $n->send($user, 'payment.received', ['amount' => 'BDT 1.00'], 'same-key', $org->id);
    $second = $n->send($user, 'payment.received', ['amount' => 'BDT 1.00'], 'same-key', $org->id);
    expect($first)->not->toBe([])->and(array_unique(array_values($second)))->toBe(['duplicate']);
    expect(ntfRows('payment.received')->count())->toBe(count($first));
});

it('lets a customer pick channels but keeps important billing and security messages locked on', function () {
    $c = supCustomer();
    $show = $this->getJson(api('auth/notification-preferences'), H($c['token']))->assertOk();
    $groups = collect($show->json('data.groups'))->pluck('key')->all();
    expect($groups)->not->toBeEmpty();
    $matrix = $show->json('data.matrix');
    $lockedGroup = collect($matrix)->map(fn ($row, $g) => collect($row)->filter(fn ($cell) => $cell && ($cell['locked'] ?? false))->keys()->first() ? $g : null)->filter()->keys()->first();
    $openGroup = collect($matrix)->map(fn ($row, $g) => collect($row)->filter(fn ($cell) => $cell && ! ($cell['locked'] ?? false))->keys()->first())->filter()->first();
    expect($lockedGroup)->not->toBeNull();
    $lockedChannel = collect($matrix[$lockedGroup])->filter(fn ($c) => $c && $c['locked'])->keys()->first();
    $this->putJson(api('auth/notification-preferences'), ['preferences' => [['group' => $lockedGroup, 'channel' => $lockedChannel, 'enabled' => false]]], H($c['token']))->assertStatus(422)->assertJsonPath('code', 'notifications.locked');
    $this->putJson(api('auth/notification-preferences'), ['preferences' => [['group' => 'bogus', 'channel' => 'email', 'enabled' => false]]], H($c['token']))->assertStatus(422);
});

it('sends SMS through Twilio only to a verified number and records a provider reference', function () {
    config(['nelsis.notifications.sms.driver' => 'twilio', 'nelsis.notifications.sms.twilio' => ['sid' => 'ACtest', 'token' => 'tok', 'from' => '+15005550006', 'messaging_service_sid' => null]]);
    Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM123'], 201)]);
    [$user, $org] = $this->owner();
    app(Preferences::class)->set($user, 'billing', 'sms', true);

    ntfPhone($user, verified: false);
    app(Notifier::class)->send($user, 'payment.failed', ['amount' => 'BDT 5.00', 'reason' => 'declined'], 'sms-a', $org->id, ['sms']);
    Http::assertNothingSent();
    expect(ntfRows('payment.failed', 'sms')->first()->status)->toBe('skipped');

    ntfPhone($user);
    app(Notifier::class)->send($user, 'payment.failed', ['amount' => 'BDT 5.00', 'reason' => 'declined'], 'sms-b', $org->id, ['sms']);
    Http::assertSent(fn ($r) => str_contains($r->url(), '/Accounts/ACtest/Messages.json') && $r['To'] === '+8801712345678' && $r['From'] === '+15005550006');
    $row = ntfRows('payment.failed', 'sms')->firstWhere('dedupe_key', 'sms-b');
    expect($row->status)->toBe('sent')->and($row->provider_ref)->toBe('SM123');
});

it('treats a provider 4xx on SMS as a skipped message, not a retry loop', function () {
    config(['nelsis.notifications.sms.driver' => 'twilio', 'nelsis.notifications.sms.twilio' => ['sid' => 'ACtest', 'token' => 'tok', 'from' => '+15005550006', 'messaging_service_sid' => null]]);
    Http::fake(['api.twilio.com/*' => Http::response(['code' => 21610, 'message' => 'unsubscribed'], 400)]);
    [$user, $org] = $this->owner();
    ntfPhone($user);
    app(Preferences::class)->set($user, 'billing', 'sms', true);
    app(Notifier::class)->send($user, 'payment.failed', ['amount' => 'BDT 5.00', 'reason' => 'x'], 'sms-c', $org->id, ['sms']);
    $row = ntfRows('payment.failed', 'sms')->first();
    expect($row->status)->toBe('skipped')->and($row->reason)->toBe('sms_rejected_21610');
});

it('registers and revokes push devices and sends through FCM v1, revoking dead tokens', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $pem);
    config(['nelsis.notifications.push.driver' => 'fcm', 'nelsis.notifications.push.fcm' => ['project_id' => 'proj-1', 'client_email' => 'svc@proj-1.iam.gserviceaccount.com', 'private_key' => $pem]]);
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.fake'], 200),
        'fcm.googleapis.com/v1/projects/proj-1/messages:send' => Http::sequence()->push(['name' => 'projects/proj-1/messages/1'], 200)->push(['error' => ['details' => [['errorCode' => 'UNREGISTERED']]]], 404),
    ]);
    $c = supCustomer();
    $this->postJson(api('auth/push-devices'), ['token' => str_repeat('a', 40), 'platform' => 'web', 'label' => 'Chrome'], H($c['token']))->assertCreated();
    $this->postJson(api('auth/push-devices'), ['token' => str_repeat('b', 40), 'platform' => 'android'], H($c['token']))->assertCreated();
    expect(PushDevice::query()->where('user_id', $c['user']->id)->count())->toBe(2);

    app(Notifier::class)->send($c['user'], 'service.expiring', ['service' => 'VPS', 'days' => '3', 'date' => '2027-01-01', 'service_id' => 'x'], 'push-1', $c['org']->id, ['push']);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'messages:send') && $r->hasHeader('Authorization', 'Bearer ya29.fake') && isset($r['message']['notification']['title']));
    expect(ntfRows('service.expiring', 'push')->first()->status)->toBe('sent')->and(PushDevice::query()->where('user_id', $c['user']->id)->whereNotNull('revoked_at')->count())->toBe(1);
    $id = PushDevice::query()->whereNull('revoked_at')->value('id');
    $this->deleteJson(api("auth/push-devices/{$id}"), [], H($c['token']))->assertNoContent();
});

it('uses WhatsApp only with confirmed consent and an approved template, and honours STOP', function () {
    config(['nelsis.notifications.whatsapp.driver' => 'cloud', 'nelsis.notifications.whatsapp.phone_number_id' => '555', 'nelsis.notifications.whatsapp.access_token' => 'EAAtest', 'nelsis.notifications.whatsapp.app_secret' => 'appsecret', 'nelsis.notifications.whatsapp.verify_token' => 'vt']);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]], 200)]);
    $c = supCustomer();
    ntfPhone($c['user']);
    app(Preferences::class)->set($c['user'], 'billing', 'whatsapp', true);
    $send = fn (string $key) => app(Notifier::class)->send($c['user'], 'payment.failed', ['amount' => 'BDT 9.00', 'reason' => 'declined'], $key, $c['org']->id, ['whatsapp']);

    $send('wa-1'); // no opt-in
    expect(ntfRows('payment.failed', 'whatsapp')->firstWhere('dedupe_key', 'wa-1')->reason)->toBe('no_whatsapp_opt_in');
    $this->postJson(api('auth/whatsapp'), [], H($c['token']))->assertStatus(422); // consent box required
    $this->postJson(api('auth/whatsapp'), ['consent' => true], H($c['token']))->assertOk();
    $send('wa-2'); // opted in, but no approved template yet
    expect(ntfRows('payment.failed', 'whatsapp')->firstWhere('dedupe_key', 'wa-2')->reason)->toBe('no_approved_whatsapp_template');
    Http::assertNothingSent();

    NotificationTemplate::query()->create(['key' => 'payment.failed', 'channel' => 'whatsapp', 'locale' => 'en', 'subject' => null, 'body' => 'amount,reason', 'active' => true, 'provider_template' => 'payment_failed_v1', 'approval_status' => 'approved']);
    $send('wa-3');
    Http::assertSent(fn ($r) => str_contains($r->url(), '/555/messages') && $r['type'] === 'template' && $r['template']['name'] === 'payment_failed_v1' && $r['to'] === '8801712345678'
        && $r['template']['components'][0]['parameters'][0]['text'] === 'BDT 9.00');
    expect(ntfRows('payment.failed', 'whatsapp')->firstWhere('dedupe_key', 'wa-3')->status)->toBe('sent');

    // webhook: handshake, signature, STOP
    $this->get(api('webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=vt&hub_challenge=12345'))->assertOk()->assertSee('12345');
    $this->get(api('webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=1'))->assertForbidden();
    $payload = json_encode(['entry' => [['changes' => [['value' => ['messages' => [['from' => '8801712345678', 'text' => ['body' => 'stop']]]]]]]]]);
    $this->call('POST', api('webhooks/whatsapp'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X-Hub-Signature-256' => 'sha256=bad'], $payload)->assertStatus(401);
    expect(DB::table('whatsapp_opt_ins')->where('user_id', $c['user']->id)->value('status'))->toBe('confirmed');
    $sig = 'sha256='.hash_hmac('sha256', $payload, 'appsecret');
    $this->call('POST', api('webhooks/whatsapp'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X-Hub-Signature-256' => $sig], $payload)->assertOk();
    expect(DB::table('whatsapp_opt_ins')->where('user_id', $c['user']->id)->value('status'))->toBe('revoked');
});

it('notifies the organisation when a payment succeeds and a service becomes ready, once each', function () {
    $c = ordCustomer();
    billSubscription($c);
    expect(ntfRows('payment.received', 'in_app')->count())->toBeGreaterThanOrEqual(1)->and(ntfRows('provisioning.completed', 'in_app')->count())->toBeGreaterThanOrEqual(1);
    $perUser = ntfRows('payment.received', 'in_app')->groupBy('notifiable_id')->map->count();
    expect($perUser->max())->toBe(1);
});

it('sends expiry and renewal notices by stage and never repeats a stage on re-scan', function () {
    $c = ordCustomer();
    $sub = billSubscription($c);
    DB::table('notification_deliveries')->delete();
    DB::table('subscriptions')->where('id', $sub->id)->update(['auto_renew' => false, 'current_period_end' => now()->addDays(3)]);
    $this->artisan('nelsis:notifications:scan')->assertSuccessful();
    $first = ntfRows('service.expiring', 'in_app')->count();
    expect($first)->toBe(1);
    $this->artisan('nelsis:notifications:scan')->assertSuccessful();
    expect(ntfRows('service.expiring', 'in_app')->count())->toBe($first);

    // a later stage is a new notice
    DB::table('subscriptions')->where('id', $sub->id)->update(['current_period_end' => now()->addHours(20)]);
    $this->artisan('nelsis:notifications:scan')->assertSuccessful();
    expect(ntfRows('service.expiring', 'in_app')->count())->toBe($first + 1);

    // auto-renewing services get a renewal notice instead of an expiry warning
    DB::table('subscriptions')->where('id', $sub->id)->update(['auto_renew' => true, 'current_period_end' => now()->addDays(6)]);
    $this->artisan('nelsis:notifications:scan')->assertSuccessful();
    expect(ntfRows('renewal.upcoming', 'in_app')->count())->toBe(1);
});

it('lets admins review deliveries while agents cannot see the channel configuration', function () {
    [, $admin] = supStaff('super-admin');
    $this->getJson(api('staff/notifications/channels'), H($admin))->assertOk();
    $this->getJson(api('staff/notifications/deliveries'), H($admin))->assertOk();
    [, $agent] = supStaff('support');
    $this->getJson(api('staff/notifications/channels'), H($agent))->assertForbidden();
});

it('refuses to mark a WhatsApp template approved without the provider template name', function () {
    [, $admin] = supStaff('super-admin');
    $topic = collect(Topics::ALL)->filter(fn ($d) => in_array('whatsapp', $d['channels'], true))->keys()->first();
    expect($topic)->not->toBeNull();

    $this->putJson(api("staff/notifications/templates/{$topic}/whatsapp"), ['body' => 'Hello {name}', 'approval_status' => 'approved'], H($admin))
        ->assertStatus(422)->assertJsonPath('code', 'notifications.template_name_required');
    $this->putJson(api("staff/notifications/templates/{$topic}/whatsapp"), ['body' => 'Hello {name}', 'approval_status' => 'approved', 'provider_template' => 'nelsis_notice_v1'], H($admin))->assertOk();
    expect(DB::table('notification_templates')->where(['key' => $topic, 'channel' => 'whatsapp'])->value('approval_status'))->toBe('approved');
});
