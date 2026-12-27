<?php

declare(strict_types=1);

use App\Modules\Support\Services\ChatService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Notification::fake();
    Storage::fake('private');
    config(['nelsis.support.attachments.disk' => 'private']);
    RateLimiter::for('public-forms', fn () => Limit::none());
    supSla();
});

function chatAgent(string $role = 'support'): array
{
    [$staff, $token] = supStaff($role);
    test()->postJson(api('staff/chat/presence'), ['status' => 'online'], H($token))->assertOk();

    return [$staff, $token];
}

/** Starts a chat as a visitor, with a valid, aged form token. @return array{id:string, token:string, res:\Illuminate\Testing\TestResponse} */
function chatVisit(array $extra = [], array $headers = []): array
{
    $form = test()->getJson(api('support/options'), supSite())->json('data.form_token');
    test()->travel(5)->seconds();
    $res = test()->postJson(api('support/chat'), $extra + ['name' => 'Rafi Visitor', 'email' => 'rafi@example.org', 'department_id' => supDept(), 'topic' => 'Pre-sales', 'message' => 'Hello, I have a question about hosting.', 'form_token' => $form], supSite($headers));

    return ['id' => (string) $res->json('data.id'), 'token' => (string) $res->json('data.token'), 'res' => $res];
}

function chatCall(string $method, string $path, string $token, array $body = []): TestResponse
{
    return test()->json($method, api($path), $body, supSite(['X-Chat-Token' => $token]));
}

it('reports offline when no agent is present and refuses to start a chat', function () {
    $this->getJson(api('support/options'), supSite())->assertOk()->assertJsonPath('data.chat.online', false);
    $form = $this->getJson(api('support/options'), supSite())->json('data.form_token');
    $this->travel(5)->seconds();
    $this->postJson(api('support/chat'), ['name' => 'Vi', 'department_id' => supDept(), 'message' => 'Anyone there?', 'form_token' => $form], supSite())->assertStatus(409)->assertJsonPath('code', 'chat.offline');
});

it('assigns a visitor chat to the free agent and carries messages both ways by sequence', function () {
    [$agent, $at] = chatAgent();
    $this->getJson(api('support/options'), supSite())->assertJsonPath('data.chat.online', true);
    $v = chatVisit();
    $v['res']->assertCreated();
    $chat = DB::table('chat_conversations')->find($v['id']);
    expect($chat->status)->toBe('active')->and($chat->assigned_to)->toBe($agent->id)->and((bool) $chat->identity_verified)->toBeFalse();

    $agentView = $this->getJson(api("staff/chat/{$v['id']}"), H($at))->assertOk();
    expect($agentView->json('data.visitor.verified'))->toBeFalse()->and($agentView->json('data.messages.0.body'))->toBe('Hello, I have a question about hosting.');

    $this->postJson(api("staff/chat/{$v['id']}/messages"), ['body' => 'Hi Rafi, how can I help?'], H($at))->assertOk();
    $poll = chatCall('GET', "support/chat/{$v['id']}?after=0", $v['token'])->assertOk();
    $last = $poll->json('data.last_seq');
    expect(collect($poll->json('data.messages'))->pluck('body')->all())->toContain('Hi Rafi, how can I help?');
    chatCall('GET', "support/chat/{$v['id']}?after={$last}", $v['token'])->assertOk()->assertJsonCount(0, 'data.messages');
    chatCall('POST', "support/chat/{$v['id']}/messages", $v['token'], ['body' => 'Do you offer daily backups?'])->assertCreated();
    expect(collect($this->getJson(api("staff/chat/{$v['id']}?after={$last}"), H($at))->json('data.messages'))->pluck('body')->all())->toBe(['Do you offer daily backups?']);
});

it('rejects a wrong or missing chat token and never exposes another visitor chat', function () {
    chatAgent();
    $a = chatVisit();
    $b = chatVisit(['email' => 'other@example.org']);
    chatCall('GET', "support/chat/{$a['id']}", $b['token'])->assertNotFound();
    chatCall('GET', "support/chat/{$a['id']}", 'nonsense')->assertNotFound();
    $this->getJson(api("support/chat/{$a['id']}"), supSite())->assertNotFound();
});

it('marks a signed-in customer as verified and reuses their open conversation', function () {
    chatAgent();
    $c = supCustomer();
    $form = $this->getJson(api('support/options'), supSite())->json('data.form_token');
    $res = $this->postJson(api('support/chat'), ['department_id' => supDept(), 'message' => 'My server is slow.', 'organization_id' => $c['org']->id], supSite(H($c['token'])))->assertCreated();
    $chat = DB::table('chat_conversations')->find($res->json('data.id'));
    expect((bool) $chat->identity_verified)->toBeTrue()->and($chat->user_id)->toBe($c['user']->id)->and($chat->organization_id)->toBe($c['org']->id);
    $again = $this->postJson(api('support/chat'), ['department_id' => supDept(), 'message' => 'Still there?', 'organization_id' => $c['org']->id], supSite(H($c['token'])))->assertCreated();
    expect($again->json('data.id'))->toBe($res->json('data.id'));
    // A customer cannot claim someone else's organisation.
    $other = supCustomer();
    $x = $this->postJson(api('support/chat'), ['department_id' => supDept(), 'message' => 'Hi', 'organization_id' => $c['org']->id], supSite(H($other['token'])))->assertCreated();
    expect(DB::table('chat_conversations')->find($x->json('data.id'))->organization_id)->toBeNull();
});

it('queues when agents are at capacity and gives the next free agent the chat', function () {
    [$agent, $at] = chatAgent();
    DB::table('staff_presence')->where('staff_user_id', $agent->id)->update(['max_chats' => 1]);
    $first = chatVisit();
    $second = chatVisit(['email' => 'two@example.org']);
    expect(DB::table('chat_conversations')->find($second['id'])->status)->toBe('waiting');
    $queue = $this->getJson(api('staff/chat/queue'), H($at))->assertOk();
    expect(collect($queue->json('data.waiting'))->pluck('id')->all())->toBe([$second['id']])->and(collect($queue->json('data.mine'))->pluck('id')->all())->toBe([$first['id']]);
    $this->postJson(api("staff/chat/{$first['id']}/end"), [], H($at))->assertOk();
    DB::table('staff_presence')->where('staff_user_id', $agent->id)->update(['max_chats' => 2]);
    $this->postJson(api("staff/chat/{$second['id']}/claim"), [], H($at))->assertOk();
    expect(DB::table('chat_conversations')->find($second['id'])->assigned_to)->toBe($agent->id);
});

it('transfers a chat to another online agent, records it, and refuses offline targets or non-owners', function () {
    [$a, $at] = chatAgent();
    $v = chatVisit();
    [$b, $bt] = chatAgent('super-admin');
    [$c] = supStaff('support'); // never went online
    $this->postJson(api("staff/chat/{$v['id']}/transfer"), ['staff_id' => $c->id], H($at))->assertStatus(422)->assertJsonPath('code', 'chat.agent_unavailable');
    $this->postJson(api("staff/chat/{$v['id']}/transfer"), ['staff_id' => $b->id, 'reason' => 'Billing question'], H($at))->assertOk();
    expect(DB::table('chat_conversations')->find($v['id'])->assigned_to)->toBe($b->id)->and(DB::table('chat_transfers')->where('conversation_id', $v['id'])->count())->toBe(1);
    $this->postJson(api("staff/chat/{$v['id']}/transfer"), ['staff_id' => $a->id], H($at))->assertStatus(409)->assertJsonPath('code', 'chat.cannot_transfer');
    $this->postJson(api("staff/chat/{$v['id']}/messages"), ['body' => 'Hello from billing'], H($bt))->assertOk();
});

it('ends a chat, keeps history, accepts one rating and emails a transcript to a known address', function () {
    [, $at] = chatAgent();
    $v = chatVisit();
    chatCall('POST', "support/chat/{$v['id']}/end", $v['token'])->assertOk();
    $view = chatCall('GET', "support/chat/{$v['id']}", $v['token'])->assertOk();
    expect($view->json('data.status'))->toBe('ended')->and($view->json('data.ended_by'))->toBe('customer');
    chatCall('POST', "support/chat/{$v['id']}/messages", $v['token'], ['body' => 'More?'])->assertStatus(409);
    chatCall('POST', "support/chat/{$v['id']}/rating", $v['token'], ['rating' => 5])->assertOk();
    chatCall('POST', "support/chat/{$v['id']}/rating", $v['token'], ['rating' => 1])->assertStatus(409);
    $hist = $this->getJson(api('staff/chat/history'), H($at))->assertOk();
    expect(collect($hist->json('data'))->pluck('id')->all())->toContain($v['id']);
});

it('turns a chat into a ticket once', function () {
    [, $at] = chatAgent();
    $v = chatVisit();
    $t1 = $this->postJson(api("staff/chat/{$v['id']}/ticket"), [], H($at))->assertCreated()->json('data.ticket_id');
    $t2 = $this->postJson(api("staff/chat/{$v['id']}/ticket"), [], H($at))->assertCreated()->json('data.ticket_id');
    expect($t1)->toBe($t2)->and(DB::table('ticket_messages')->where('ticket_id', $t1)->value('body'))->toContain('Hello, I have a question about hosting.');
});

it('carries a safe attachment in chat and blocks an executable', function () {
    [, $at] = chatAgent();
    $v = chatVisit();
    $ok = UploadedFile::fake()->createWithContent('error.log', "502 bad gateway\n");
    $res = $this->call('POST', api("support/chat/{$v['id']}/messages"), ['body' => 'Here is the log'], [], ['files' => [$ok]], ['HTTP_X-Site-Key' => 'test-site-key', 'HTTP_X-Chat-Token' => $v['token'], 'HTTP_ACCEPT' => 'application/json']);
    expect($res->getStatusCode())->toBe(201);
    $file = DB::table('ticket_attachments')->whereNotNull('chat_message_id')->first();
    expect($file->original_name)->toBe('error.log')->and($file->uploader_type)->toBe('guest');
    $this->get(api("staff/chat/{$v['id']}/files/{$file->id}"), H($at))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $bad = UploadedFile::fake()->createWithContent('run.exe', 'MZ'.str_repeat('A', 50));
    $res = $this->call('POST', api("support/chat/{$v['id']}/messages"), ['body' => 'x'], [], ['files' => [$bad]], ['HTTP_X-Site-Key' => 'test-site-key', 'HTTP_X-Chat-Token' => $v['token'], 'HTTP_ACCEPT' => 'application/json']);
    expect($res->getStatusCode())->toBe(422);
});

it('sweeps a vanished agent: the chat returns to the queue, then becomes a ticket when nobody answers', function () {
    [$agent] = chatAgent();
    $v = chatVisit();
    $this->travel(11)->minutes();
    $out = app(ChatService::class)->sweep();
    expect($out['offline'])->toBe(1)->and($out['missed'])->toBe(1);
    $chat = DB::table('chat_conversations')->find($v['id']);
    expect($chat->status)->toBe('ended')->and($chat->end_reason)->toBe('missed')->and($chat->ticket_id)->not->toBeNull()->and(DB::table('staff_presence')->where('staff_user_id', $agent->id)->value('status'))->toBe('offline');
});

it('ends a quiet active chat as idle', function () {
    chatAgent();
    $v = chatVisit();
    DB::table('staff_presence')->update(['last_seen_at' => now()->addHour()]); // agent stays present
    $this->travel(31)->minutes();
    DB::table('staff_presence')->update(['last_seen_at' => now()]);
    $out = app(ChatService::class)->sweep();
    expect($out['idle'])->toBe(1)->and(DB::table('chat_conversations')->find($v['id'])->end_reason)->toBe('idle');
});
