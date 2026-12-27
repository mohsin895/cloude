<?php

declare(strict_types=1);

use App\Core\Exceptions\ApiException;
use App\Modules\Support\Models\SpamRule;
use App\Modules\Support\Services\SpamGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    Notification::fake();
    Cache::flush();
    RateLimiter::for('public-forms', fn () => Limit::none());
    $this->guard = app(SpamGuard::class);
    $this->body = fn (array $extra = []) => $extra + ['name' => 'Real Person', 'email' => 'real@example.org', 'department_id' => supDept(), 'subject' => 'Question about my plan', 'message' => 'I would like to know how backups work on the starter plan, thanks.'];
});

function spamToken(): string
{
    return test()->getJson(api('support/options'), supSite())->json('data.form_token');
}

it('accepts a human-paced submission with a fresh token and holds nothing back', function () {
    $t = spamToken();
    $this->travel(6)->seconds();
    $this->postJson(api('support/messages'), ($this->body)(['form_token' => $t]), supSite())->assertCreated();
    expect(DB::table('tickets')->where('requester_email', 'real@example.org')->value('is_spam'))->toBeFalse();
});

it('rejects a filled honeypot without telling the sender why', function () {
    $t = spamToken();
    $this->travel(6)->seconds();
    $res = $this->postJson(api('support/messages'), ($this->body)(['form_token' => $t, 'website' => 'http://spam.example']), supSite())->assertStatus(422);
    expect($res->json('code'))->toBe('support.not_accepted')->and(json_encode($res->json()))->not->toContain('honeypot');
    expect(DB::table('tickets')->count())->toBe(0);
});

it('flags a bot-speed or tokenless submission: accepted quietly, held, no alert', function () {
    $this->postJson(api('support/messages'), ($this->body)(), supSite())->assertCreated(); // no token => score 5 => flagged
    $t = DB::table('tickets')->first();
    expect((bool) $t->is_spam)->toBeTrue()->and((int) $t->spam_score)->toBeGreaterThanOrEqual(4);
    expect(DB::table('notification_deliveries')->whereIn('topic', ['staff.ticket_new', 'support.ticket_created'])->count())->toBe(0);
    Notification::assertNothingSent();
});

it('treats a form token as single-use and expiring', function () {
    $t = spamToken();
    $this->travel(6)->seconds();
    $this->postJson(api('support/messages'), ($this->body)(['form_token' => $t, 'email' => 'one@example.org']), supSite())->assertCreated();
    $this->postJson(api('support/messages'), ($this->body)(['form_token' => $t, 'email' => 'two@example.org', 'subject' => 'Another question entirely']), supSite())->assertCreated();
    expect((bool) DB::table('tickets')->where('requester_email', 'one@example.org')->value('is_spam'))->toBeFalse()->and((bool) DB::table('tickets')->where('requester_email', 'two@example.org')->value('is_spam'))->toBeTrue();
    $old = spamToken();
    $this->travel(2)->hours();
    $this->postJson(api('support/messages'), ($this->body)(['form_token' => $old, 'email' => 'three@example.org', 'subject' => 'Late question here']), supSite())->assertCreated();
    expect((bool) DB::table('tickets')->where('requester_email', 'three@example.org')->value('is_spam'))->toBeTrue();
    $tampered = spamToken().'x';
    expect($this->guard->assess('offline', 'hello there friend', '1.1.1.1', ['form_token' => $tampered])['reasons'])->toContain('form_token_missing_or_replayed');
});

it('scores links, shorteners, shouting, disposable domains and staff-defined rules', function () {
    $links = $this->guard->assess('ticket', 'see http://a.com http://b.com http://c.com http://d.com http://e.com http://f.com', '1.1.1.1', ['user_id' => 'u'])['reasons'];
    expect($links)->toContain('many_links');
    expect($this->guard->assess('ticket', 'click bit.ly/abc now', '1.1.1.1', ['user_id' => 'u'])['reasons'])->toContain('link_shortener');
    expect($this->guard->assess('ticket', 'FREE MONEY CLICK NOW TO WIN A BIG PRIZE TODAY', '1.1.1.1', ['user_id' => 'u'])['reasons'])->toContain('shouting');
    expect($this->guard->assess('offline', 'hi', '1.1.1.1', ['email' => 'x@mailinator.com', 'user_id' => 'u'])['reasons'])->toContain('disposable_email');
    SpamRule::query()->create(['kind' => 'term', 'pattern' => 'cheap pills', 'weight' => 9, 'active' => true]);
    SpamRule::query()->create(['kind' => 'domain', 'pattern' => 'bad.example', 'weight' => 10, 'active' => true]);
    expect($this->guard->assess('ticket', 'buy Cheap Pills here', '1.1.1.1', ['user_id' => 'u'])['verdict'])->toBe('reject');
    expect($this->guard->assess('ticket', 'hello', '1.1.1.1', ['user_id' => 'u', 'email' => 'someone@bad.example'])['verdict'])->toBe('reject');
    expect($this->guard->assess('ticket', 'A perfectly ordinary support question about DNS.', '1.1.1.1', ['user_id' => 'u'])['verdict'])->toBe('ok');
});

it('does not penalise short repeated greetings but does catch repeated long text', function () {
    expect($this->guard->assess('chat', 'hello', '1.1.1.1', ['user_id' => 'u'])['reasons'])->toBe([]);
    expect($this->guard->assess('chat', 'hello', '1.1.1.2', ['user_id' => 'u'])['reasons'])->toBe([]);
    $long = str_repeat('Buy our amazing product now and earn money fast. ', 3);
    $this->guard->assess('ticket', $long, '1.1.1.1', ['user_id' => 'u']);
    expect($this->guard->assess('ticket', $long, '2.2.2.2', ['user_id' => 'u'])['reasons'])->toContain('repeated_text');
});

it('rate-limits a visitor by IP and by e-mail, and a customer by account', function () {
    for ($i = 0; $i < 4; $i++) {
        $this->guard->limit('offline', '9.9.9.9', "p{$i}@example.org");
    }
    try {
        $this->guard->limit('offline', '9.9.9.9', 'p9@example.org');
        throw new RuntimeException('limit not enforced');
    } catch (ApiException $e) {
        expect($e->getMessage())->toContain('too quickly');
    }
    for ($i = 0; $i < 4; $i++) {
        $this->guard->limit('offline', "8.8.8.{$i}", 'same@example.org');
    }
    expect(fn () => $this->guard->limit('offline', '8.8.8.99', 'same@example.org'))->toThrow(ApiException::class);
    $this->guard->limit('offline', '7.7.7.7', 'fresh@example.org'); // unaffected
});

it('stops a signed-in customer from flooding tickets', function () {
    supSla();
    $c = supCustomer();
    $codes = [];
    for ($i = 0; $i < 14; $i++) {
        $codes[] = $this->postJson(api("organizations/{$c['org']->id}/support/tickets"), ['subject' => "Distinct question number {$i} about hosting", 'message' => "This is a different message body number {$i} with enough text.", 'department_id' => supDept()], H($c['token']))->getStatusCode();
    }
    expect(array_count_values($codes)[201] ?? 0)->toBe(12)->and($codes)->toContain(429);
});
