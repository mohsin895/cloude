<?php

declare(strict_types=1);

use App\Modules\Cms\Models\KbArticle;
use App\Modules\Cms\Models\KbCategory;
use App\Modules\Status\Notifications\StatusAnnouncement;
use App\Modules\Status\Services\StatusBoard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    RateLimiter::for('public-forms', fn () => Limit::none());
});

function stComponent(string $slug = 'hosting'): string
{
    return (string) DB::table('status_components')->where('slug', $slug)->value('id');
}

function stIncident(string $token, array $extra = []): string
{
    return test()->postJson(api('staff/status/incidents'), $extra + [
        'title' => 'Elevated errors on web hosting', 'kind' => 'incident', 'impact' => 'major', 'message' => 'We are investigating elevated error rates.',
        'components' => [['id' => stComponent(), 'impact' => 'partial_outage']], 'publish' => true,
    ], H($token))->assertCreated()->json('data.id');
}

it('shows operational by default with an honest note that it is not an automated check', function () {
    $res = $this->getJson(api('public/status'))->assertOk();
    expect($res->json('data.overall'))->toBe('operational')->and(collect($res->json('data.components'))->pluck('state')->unique()->all())->toBe(['operational'])->and($res->json('data.notice'))->toContain('not an automated');
});

it('reflects a published incident on its component and the overall state, then clears when resolved', function () {
    [, $t] = supStaff('support');
    $id = stIncident($t);
    $s = $this->getJson(api('public/status'))->json('data');
    expect($s['overall'])->toBe('partial_outage')->and(collect($s['components'])->firstWhere('slug', 'hosting')['state'])->toBe('partial_outage')->and(collect($s['components'])->firstWhere('slug', 'email')['state'])->toBe('operational');
    expect($s['incidents'])->toHaveCount(1);

    $this->postJson(api("staff/status/incidents/{$id}/updates"), ['status' => 'monitoring', 'message' => 'A fix is deployed; monitoring.'], H($t))->assertOk();
    expect($this->getJson(api('public/status'))->json('data.overall'))->toBe('partial_outage');
    $this->postJson(api("staff/status/incidents/{$id}/updates"), ['status' => 'resolved', 'message' => 'Resolved.'], H($t))->assertOk();
    expect($this->getJson(api('public/status'))->json('data.overall'))->toBe('operational');
    $hist = $this->getJson(api('public/status/history'))->json('data.incidents');
    expect($hist)->toHaveCount(1)->and($hist[0]['updates'])->toHaveCount(3)->and($hist[0]['resolved_at'])->not->toBeNull();
});

it('keeps unpublished incidents and scheduled maintenance off the live state', function () {
    [, $t] = supStaff('support');
    stIncident($t, ['publish' => false, 'title' => 'Draft incident']);
    expect($this->getJson(api('public/status'))->json('data.overall'))->toBe('operational');
    expect(collect($this->getJson(api('public/status/history'))->json('data.incidents'))->pluck('title')->all())->not->toContain('Draft incident');
    stIncident($t, ['kind' => 'maintenance', 'title' => 'Planned network work', 'started_at' => now()->addDay()->toIso8601String(), 'scheduled_end_at' => now()->addDay()->addHours(2)->toIso8601String(), 'components' => [['id' => stComponent('domains'), 'impact' => 'maintenance']]]);
    $s = $this->getJson(api('public/status'))->json('data');
    expect($s['overall'])->toBe('operational')->and($s['maintenance'])->toHaveCount(1);
});

it('restricts the incident console to staff with status.manage', function () {
    [, $ro] = supStaff('read-only');
    $this->postJson(api('staff/status/incidents'), ['title' => 'x'], H($ro))->assertForbidden();
    $this->postJson(api('staff/status/incidents'), ['title' => 'ab', 'kind' => 'incident', 'impact' => 'minor', 'message' => 'hi', 'components' => []], H(supStaff('support')[1]))->assertStatus(422);
});

it('subscribes with double opt-in and answers identically for new and existing addresses', function () {
    $this->postJson(api('public/status/subscribers'), ['email' => 'Fan@Example.org'], supSite())->assertOk();
    $this->postJson(api('public/status/subscribers'), ['email' => 'fan@example.org'], supSite())->assertOk();
    expect(DB::table('status_subscribers')->count())->toBe(1)->and(DB::table('status_subscribers')->value('confirmed_at'))->toBeNull();
    Notification::assertSentOnDemandTimes(StatusAnnouncement::class, 2);
    $this->postJson(api('public/status/subscribers'), ['email' => 'not-an-email'], supSite())->assertStatus(422);
    $this->postJson(api('public/status/subscribers'), ['email' => 'x@example.org'])->assertStatus(401);
});

it('does not email unconfirmed subscribers and announces to confirmed ones exactly once per event', function () {
    $this->postJson(api('public/status/subscribers'), ['email' => 'wait@example.org'], supSite())->assertOk();
    DB::table('status_subscribers')->insert(['id' => strtolower((string) Str::ulid()), 'email' => 'ok@example.org', 'confirm_token_hash' => str_repeat('a', 64), 'unsubscribe_token_hash' => str_repeat('b', 64), 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    Notification::fake();
    [, $t] = supStaff('support');
    $id = stIncident($t);
    $this->artisan('nelsis:status:announce')->assertSuccessful();
    $this->artisan('nelsis:status:announce')->assertSuccessful();
    Notification::assertSentOnDemandTimes(StatusAnnouncement::class, 1);
    Notification::assertSentOnDemand(StatusAnnouncement::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'ok@example.org');

    $this->postJson(api("staff/status/incidents/{$id}/updates"), ['status' => 'resolved', 'message' => 'All clear.'], H($t))->assertOk();
    $this->artisan('nelsis:status:announce')->assertSuccessful();
    $this->artisan('nelsis:status:announce')->assertSuccessful();
    Notification::assertSentOnDemandTimes(StatusAnnouncement::class, 2); // one for the start, one for the resolution
});

it('confirms and unsubscribes with valid tokens only', function () {
    $this->postJson(api('public/status/subscribers/confirm/'.str_repeat('x', 48)), [], supSite())->assertNotFound();
    $this->postJson(api('public/status/subscribers/unsubscribe/not.valid'), [], supSite())->assertNotFound();
    $id = strtolower((string) Str::ulid());
    DB::table('status_subscribers')->insert(['id' => $id, 'email' => 'u@example.org', 'confirm_token_hash' => str_repeat('c', 64), 'unsubscribe_token_hash' => str_repeat('d', 64), 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $token = StatusBoard::unsubscribeToken($id);
    $this->postJson(api("public/status/subscribers/unsubscribe/{$token}"), [], supSite())->assertOk();
    expect(DB::table('status_subscribers')->find($id)->unsubscribed_at)->not->toBeNull();
    $this->postJson(api('public/status/subscribers/unsubscribe/'.substr($token, 0, -3).'abc'), [], supSite())->assertNotFound();
});

// ---- knowledge base ------------------------------------------------------------------------------

function kbArticle(array $o = []): KbArticle
{
    $cat = KbCategory::query()->firstOrCreate(['slug' => 'kb-test'], ['name' => 'KB test', 'description' => 'd', 'sort' => 0]);

    return KbArticle::query()->create($o + ['kb_category_id' => $cat->id, 'slug' => 'reset-your-password', 'title' => 'Reset your control panel password', 'summary' => 'How to reset a forgotten password.', 'body_md' => 'Open the dashboard and choose reset password.', 'status' => 'published', 'published_at' => now(), 'kind' => 'article', 'product_scope' => 'hosting']);
}

it('searches published articles by relevance and ignores drafts', function () {
    kbArticle();
    kbArticle(['slug' => 'ssh-refused', 'title' => 'SSH connection refused', 'summary' => 'Server does not accept SSH.', 'body_md' => 'Check the firewall allows port 22.', 'kind' => 'troubleshooting', 'product_scope' => 'vps']);
    kbArticle(['slug' => 'draft-pw', 'title' => 'Password draft', 'status' => 'draft']);
    $r = $this->getJson(api('public/kb/search?q=password'))->assertOk()->json('data');
    expect(collect($r)->pluck('slug')->all())->toBe(['reset-your-password']);
    expect(collect($this->getJson(api('public/kb/search?q=ssh&kind=troubleshooting'))->json('data'))->pluck('slug')->all())->toBe(['ssh-refused']);
    expect($this->getJson(api('public/kb/search?q=ssh&kind=article'))->json('data'))->toBe([]);
    $this->getJson(api('public/kb/search?q=a'))->assertStatus(422);
    $this->getJson(api('public/kb/search?q=%27%3B%20drop%20table%20kb_articles%3B--'))->assertOk(); // parameterised
});

it('counts views and keeps one helpful vote per visitor, changeable', function () {
    kbArticle();
    $this->getJson(api('public/kb/articles/reset-your-password'))->assertOk()->assertJsonPath('data.kind', 'article');
    expect((int) DB::table('kb_articles')->where('slug', 'reset-your-password')->value('views'))->toBe(1);
    $h = ['REMOTE_ADDR' => '203.0.113.5'];
    $this->postJson(api('public/kb/articles/reset-your-password/vote'), ['helpful' => true], supSite())->assertOk()->assertJsonPath('data.helpful.yes', 1);
    $this->postJson(api('public/kb/articles/reset-your-password/vote'), ['helpful' => true], supSite())->assertOk()->assertJsonPath('data.helpful.yes', 1);
    $this->postJson(api('public/kb/articles/reset-your-password/vote'), ['helpful' => false], supSite())->assertOk()->assertJsonPath('data.helpful.yes', 0)->assertJsonPath('data.helpful.no', 1);
    $this->postJson(api('public/kb/articles/reset-your-password/vote'), ['helpful' => true])->assertStatus(401);
    $this->postJson(api('public/kb/articles/nope/vote'), ['helpful' => true], supSite())->assertNotFound();
});

it('lets content editors manage articles and FAQs, and keeps others out', function () {
    [, $editor] = supStaff('content');
    $cat = KbCategory::query()->create(['slug' => 'guides', 'name' => 'Guides', 'description' => 'd', 'sort' => 0]);
    $body = ['kb_category_id' => $cat->id, 'slug' => 'fix-dns', 'title' => 'Fix DNS', 'summary' => 'DNS fixes', 'body_md' => 'Check your records.', 'status' => 'published', 'kind' => 'troubleshooting', 'product_scope' => 'domains'];
    $this->postJson(api('staff/knowledge/articles'), $body, H($editor))->assertOk();
    expect($this->getJson(api('public/kb/search?q=dns'))->json('data.0.slug'))->toBe('fix-dns');
    $id = KbArticle::query()->where('slug', 'fix-dns')->value('id');
    $this->putJson(api("staff/knowledge/articles/{$id}"), ['status' => 'draft'] + $body, H($editor))->assertOk();
    expect($this->getJson(api('public/kb/search?q=dns'))->json('data'))->toBe([]);
    $this->postJson(api('staff/knowledge/faqs'), ['scope' => 'support', 'question' => 'How do I reach you?', 'answer_md' => 'Open a ticket.', 'published' => true], H($editor))->assertOk();
    expect(collect($this->getJson(api('public/faqs?scope=support'))->json('data'))->pluck('question')->all())->toContain('How do I reach you?');
    [, $agent] = supStaff('support');
    $this->postJson(api('staff/knowledge/articles'), $body, H($agent))->assertForbidden();
});
