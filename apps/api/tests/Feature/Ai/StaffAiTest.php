<?php

declare(strict_types=1);

use App\Modules\Ai\Providers\ScriptedProvider;
use App\Modules\Support\Services\TicketService;
use Illuminate\Support\Facades\DB;

const AI_STAFF = '/api/v1/staff/ai/';

it('offers staff only the tools their own permissions allow', function () {
    aiEnable();
    [, $support] = supStaff('support'); // ai.use, support.view, services.view; no analytics.view, no security.view
    aiSay('Here is what I can see.');
    test()->postJson(AI_STAFF.'chat', ['message' => 'how is revenue?'], H($support))->assertOk();
    $names = collect(ScriptedProvider::seen()[0]['tools'])->pluck('name')->all();
    expect($names)->toContain('ticket_queue_stats')->toContain('infra_alerts')->not->toContain('sales_insights')->not->toContain('security_summary')->not->toContain('cost_analysis');
});

it('refuses a tool the model asks for that the staff member may not use', function () {
    aiEnable();
    [, $support] = supStaff('support');
    aiCall('sales_insights');
    aiSay('Sorry, I cannot see that.');
    test()->postJson(AI_STAFF.'chat', ['message' => 'show me MRR'], H($support))->assertOk();
    expect(DB::table('ai_tool_calls')->where('tool', 'sales_insights')->value('error_code'))->toBe('tool_not_available');
});

it('needs ai.use for chat and insights', function () {
    aiEnable();
    [, $ro] = supStaff('read-only');
    test()->postJson(AI_STAFF.'chat', ['message' => 'hello'], H($ro))->assertStatus(403);
    test()->postJson(AI_STAFF.'insights', ['kind' => 'sales'], H($ro))->assertStatus(403);
});

it('returns computed figures even when no model is available, and says they are not narrated', function () {
    [, $tok] = supStaff('super-admin');
    $r = test()->postJson(AI_STAFF.'insights', ['kind' => 'tickets'], H($tok))->assertOk();
    expect($r->json('data.narrated'))->toBeFalse()->and($r->json('data.summary'))->toBeNull()->and($r->json('data.metrics'))->toHaveKey('by_status');
    test()->postJson(AI_STAFF.'insights', ['kind' => 'nope'], H($tok))->assertStatus(422);
});

it('narrates an insight with the model when one is available and stores it', function () {
    aiEnable();
    [, $tok] = supStaff('super-admin');
    aiSay('No open tickets. Nothing needs attention.');
    $r = test()->postJson(AI_STAFF.'insights', ['kind' => 'tickets'], H($tok))->assertOk();
    expect($r->json('data.narrated'))->toBeTrue()->and($r->json('data.summary'))->toContain('No open tickets');
    expect(DB::table('ai_insights')->count())->toBe(1);
    $sent = json_encode(ScriptedProvider::seen()[0]['messages']);
    expect($sent)->toContain('metrics');
});

it('never lets a role without analytics.view read sales insight', function () {
    aiEnable();
    [, $support] = supStaff('support');
    test()->postJson(AI_STAFF.'insights', ['kind' => 'sales'], H($support))->assertStatus(403);
});

it('classifies a ticket into real departments and priorities and applies nothing', function () {
    aiEnable();
    supSla();
    $c = supCustomer();
    $t = app(TicketService::class)->open(['subject' => 'Server down', 'message' => 'My production server is unreachable since 10:00.', 'department_id' => supDept(), 'organization_id' => $c['org']->id], $c['user']);
    [, $tok] = supStaff('super-admin');
    aiSay(json_encode(['department' => 'support', 'priority' => 'urgent', 'category' => null, 'sentiment' => 'negative', 'summary' => 'Production server unreachable.', 'reason' => 'Outage of a production service.']));
    $r = test()->postJson(AI_STAFF."tickets/{$t->id}/classify", [], H($tok))->assertOk();
    expect($r->json('data.suggestion.priority'))->toBe('urgent')->and($r->json('data.suggestion.department_id'))->toBe(supDept())->and($r->json('data.applied'))->toBeFalse();
    expect(DB::table('tickets')->where('id', $t->id)->value('priority'))->toBe('normal');
});

it('rejects classification output that is not valid or names unknown departments', function () {
    aiEnable();
    supSla();
    $c = supCustomer();
    $t = app(TicketService::class)->open(['subject' => 'Hello there', 'message' => 'A normal question about invoices.', 'department_id' => supDept(), 'organization_id' => $c['org']->id], $c['user']);
    [, $tok] = supStaff('super-admin');
    aiSay('Sure! I think this is billing.');
    test()->postJson(AI_STAFF."tickets/{$t->id}/classify", [], H($tok))->assertStatus(502)->assertJsonPath('code', 'ai.invalid_output');
    aiSay(json_encode(['department' => 'made-up-dept', 'priority' => 'critical!!', 'summary' => 'x']));
    test()->postJson(AI_STAFF."tickets/{$t->id}/classify", [], H($tok))->assertStatus(502)->assertJsonPath('code', 'ai.invalid_output');
});

it('explains a log after redacting secrets and never runs anything', function () {
    aiEnable();
    [, $tok] = supStaff('super-admin');
    aiSay('The service ran out of memory. Check the limits. Suggested command for a human: free -m');
    $r = test()->postJson(AI_STAFF.'explain-log', ['excerpt' => "Dec 24 kernel: Out of memory: Killed process 411 (php-fpm)\nDB_PASSWORD=supersecretvalue12 token sk-abcdefghijklmnopqrstuvwxyz123456 from 203.0.113.9"], H($tok))->assertOk();
    expect($r->json('data.executed'))->toBeFalse()->and($r->json('data.redactions'))->toBeGreaterThanOrEqual(2);
    $sent = json_encode(ScriptedProvider::seen());
    expect($sent)->not->toContain('supersecretvalue12')->not->toContain('sk-abcdef');
});

it('keeps configuration, usage and audit views behind their own permissions', function () {
    [, $support] = supStaff('support');
    foreach (['config', 'usage', 'tool-calls', 'proposals'] as $p) {
        test()->getJson(AI_STAFF.$p, H($support))->assertStatus(403);
    }
    test()->putJson(AI_STAFF.'policies/server.reboot', ['enabled' => true], H($support))->assertStatus(403);
    test()->putJson(AI_STAFF.'limits', ['scope' => 'global', 'period' => 'day', 'max_requests' => 1], H($support))->assertStatus(403);
    [, $admin] = supStaff('super-admin');
    test()->getJson(AI_STAFF.'config', H($admin))->assertOk()->assertJsonPath('data.policies.0.action', 'server.reboot');
});

it('audits configuration changes: policies, limits, prompts and models', function () {
    [, $admin] = supStaff('super-admin');
    test()->putJson(AI_STAFF.'policies/server.reboot', ['enabled' => true, 'max_per_day' => 2], H($admin))->assertOk();
    test()->putJson(AI_STAFF.'limits', ['scope' => 'organization', 'scope_key' => '*', 'period' => 'day', 'max_requests' => 5], H($admin))->assertOk();
    test()->postJson(AI_STAFF.'prompts/customer.assistant', ['title' => 'v2', 'body' => "Short and friendly. Help customers of a cloud company.\n{{rules}}"], H($admin))->assertCreated();
    $events = DB::table('audit_logs')->where('event', 'like', 'ai.%')->pluck('event')->all();
    expect($events)->toContain('ai.policy_saved')->toContain('ai.limit_saved')->toContain('ai.prompt_drafted');
    expect(DB::table('ai_limits')->where('scope', 'organization')->where('scope_key', '*')->value('max_requests'))->toBe(5);
});

it('reports usage and cost and shows the tool-call audit trail with outcomes', function () {
    aiEnable();
    $c = supCustomer();
    aiCall('kb_search', ['query' => 'ssl certificate']);
    aiSay('No article found.', 2000, 1000);
    test()->postJson(aiUrl($c, 'chat'), ['message' => 'ssl help'], H($c['token']))->assertOk();
    [, $admin] = supStaff('super-admin');
    $u = test()->getJson(AI_STAFF.'usage', H($admin))->assertOk();
    expect($u->json('data.by_feature.0.requests'))->toBe(2)->and($u->json('data.by_status.ok'))->toBe(2);
    $calls = test()->getJson(AI_STAFF.'tool-calls', H($admin))->assertOk()->json('data');
    expect($calls[0]['tool'])->toBe('kb_search')->and($calls[0]['risk'])->toBe('read')->and($calls[0]['audience'])->toBe('customer');
    expect(json_encode($calls))->not->toContain('ssl certificate'); // reads store metadata, never a copy of the data
});

it('shows infrastructure anomalies and forecasts through the API for staff with services.view', function () {
    [, $admin] = supStaff('super-admin');
    $missing = strtolower((string) Str::ulid());
    test()->getJson(AI_STAFF."servers/{$missing}/anomalies", H($admin))->assertStatus(404);
    [, $ro] = supStaff('support');
    test()->getJson(AI_STAFF."servers/{$missing}/forecast?metric=disk", H($ro))->assertStatus(404);
});
