<?php

declare(strict_types=1);

use App\Modules\Support\Services\TicketService;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    aiEnable();
    $this->c = supCustomer();
});

/** Has the assistant propose a ticket and returns the proposal id. */
function aiProposeTicket(array $c): string
{
    aiCall('draft_ticket', ['department_id' => supDept(), 'subject' => 'My site is slow', 'message' => 'The site has been slow since this morning. Token sk-abcdefghijklmnopqrstuvwxyz123456 was in my config.', 'priority' => 'high']);
    aiSay('I prepared a ticket for you to review.');
    $r = test()->postJson(aiUrl($c, 'chat'), ['message' => 'my site is slow, open a ticket'], H($c['token']))->assertOk();

    return $r->json('data.proposals.0.id');
}

it('creates only a proposal: no ticket exists until the customer confirms', function () {
    supSla();
    $id = aiProposeTicket($this->c);
    expect(DB::table('tickets')->count())->toBe(0);
    $p = DB::table('ai_tool_calls')->where('id', $id)->first();
    expect($p->status)->toBe('proposed')->and($p->risk)->toBe('proposal')->and((bool) $p->requires_confirmation)->toBeTrue()->and($p->action)->toBe('ticket.create');
    expect($p->result)->not->toContain('sk-abcdef'); // secrets never reach a stored proposal
});

it('opens the ticket as the confirming customer, once', function () {
    supSla();
    $id = aiProposeTicket($this->c);
    $r = test()->postJson(aiUrl($this->c, "proposals/{$id}/confirm"), [], H($this->c['token']))->assertOk();
    expect($r->json('data.status'))->toBe('executed');
    $t = DB::table('tickets')->first();
    expect($t->organization_id)->toBe($this->c['org']->id)->and($t->opened_by)->toBe($this->c['user']->id)->and($t->priority)->toBe('high');
    test()->postJson(aiUrl($this->c, "proposals/{$id}/confirm"), [], H($this->c['token']))->assertStatus(409)->assertJsonPath('code', 'ai.proposal_closed');
    expect(DB::table('tickets')->count())->toBe(1);
    expect(DB::table('audit_logs')->whereIn('event', ['ai.proposal_created', 'ai.action_executed'])->count())->toBe(2);
});

it('lets nobody else confirm or reject a customer proposal', function () {
    supSla();
    $id = aiProposeTicket($this->c);
    $other = supCustomer();
    test()->postJson(aiUrl($other, "proposals/{$id}/confirm"), [], H($other['token']))->assertStatus(404);
    test()->postJson(aiUrl($other, "proposals/{$id}/reject"), [], H($other['token']))->assertStatus(404);
    [, $tok] = supStaff('super-admin');
    test()->postJson('/api/v1/staff/ai/proposals/'.$id.'/approve', [], H($tok))->assertStatus(403); // staff approvals do not cover a customer's own ticket
    expect(DB::table('tickets')->count())->toBe(0);
});

it('rejecting leaves everything unchanged', function () {
    $id = aiProposeTicket($this->c);
    test()->postJson(aiUrl($this->c, "proposals/{$id}/reject"), ['note' => 'not needed'], H($this->c['token']))->assertOk()->assertJsonPath('data.status', 'rejected');
    test()->postJson(aiUrl($this->c, "proposals/{$id}/confirm"), [], H($this->c['token']))->assertStatus(409);
    expect(DB::table('tickets')->count())->toBe(0);
});

it('refuses an expired proposal', function () {
    supSla();
    $id = aiProposeTicket($this->c);
    DB::table('ai_tool_calls')->where('id', $id)->update(['expires_at' => now()->subMinute()]);
    test()->postJson(aiUrl($this->c, "proposals/{$id}/confirm"), [], H($this->c['token']))->assertStatus(410)->assertJsonPath('code', 'ai.proposal_expired');
    expect(DB::table('tickets')->count())->toBe(0);
});

it('does nothing when the execution policy is switched off, even for the customer who asked', function () {
    supSla();
    $id = aiProposeTicket($this->c);
    DB::table('ai_execution_policies')->where('action', 'ticket.create')->update(['enabled' => false]);
    test()->postJson(aiUrl($this->c, "proposals/{$id}/confirm"), [], H($this->c['token']))->assertStatus(403)->assertJsonPath('code', 'ai.action_disabled');
    expect(DB::table('tickets')->count())->toBe(0)->and(DB::table('ai_tool_calls')->where('id', $id)->value('status'))->toBe('proposed');
});

it('enforces the per-day cap of an action', function () {
    supSla();
    DB::table('ai_execution_policies')->where('action', 'ticket.create')->update(['max_per_day' => 1]);
    $a = aiProposeTicket($this->c);
    $b = aiProposeTicket($this->c);
    test()->postJson(aiUrl($this->c, "proposals/{$a}/confirm"), [], H($this->c['token']))->assertOk();
    test()->postJson(aiUrl($this->c, "proposals/{$b}/confirm"), [], H($this->c['token']))->assertStatus(429)->assertJsonPath('code', 'ai.action_cap_reached');
});

it('the database itself refuses an executed proposal that no human confirmed', function () {
    $id = aiProposeTicket($this->c);
    expect(fn () => DB::transaction(fn () => DB::table('ai_tool_calls')->where('id', $id)->update(['status' => 'executed', 'executed_at' => now()])))->toThrow(QueryException::class);
    expect(DB::table('ai_tool_calls')->where('id', $id)->value('status'))->toBe('proposed');
});

it('never lets a model-chosen action name or an unknown tool become an action', function () {
    aiCall('draft_ticket', ['department_id' => supDept(), 'subject' => 'x y z w', 'message' => 'A long enough message for the validator.', 'action' => 'server.reboot']);
    aiSay('ok');
    $r = test()->postJson(aiUrl($this->c, 'chat'), ['message' => 'go'], H($this->c['token']))->assertOk();
    expect(DB::table('ai_tool_calls')->where('id', $r->json('data.proposals.0.id'))->value('action'))->toBe('ticket.create');
});

/** @return array{0: string, 1: array} a staff-proposed reboot for a real server */
function aiStaffRebootProposal(string $role = 'super-admin'): array
{
    Notification::fake();
    test()->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $ready = compReadyServer('web-ai');
    [, $tok] = supStaff($role);
    aiCall('propose_server_reboot', ['server_id' => $ready['server']->id, 'reason' => 'Memory leak, p95 memory is at 97%']);
    aiSay('I prepared a reboot proposal. A person has to approve it.');
    $r = test()->postJson('/api/v1/staff/ai/chat', ['message' => 'reboot web-ai', 'audience' => 'infra'], H($tok))->assertOk();

    return [$r->json('data.proposals.0.id'), $ready + ['token' => $tok]];
}

it('server reboot is disabled by default and an approval cannot run it', function () {
    [$id, $r] = aiStaffRebootProposal();
    expect(DB::table('ai_execution_policies')->where('action', 'server.reboot')->value('enabled'))->toBeFalse();
    test()->postJson("/api/v1/staff/ai/proposals/{$id}/approve", [], H($r['token']))->assertStatus(403)->assertJsonPath('code', 'ai.action_disabled');
    expect(DB::table('compute_operations')->where('action', 'reboot')->count())->toBe(0);
});

it('an approved reboot goes through the platform operation queue under the approver identity', function () {
    [$id, $r] = aiStaffRebootProposal();
    DB::table('ai_execution_policies')->where('action', 'server.reboot')->update(['enabled' => true]);
    $res = test()->postJson("/api/v1/staff/ai/proposals/{$id}/approve", ['note' => 'Checked the graph'], H($r['token']))->assertOk();
    expect($res->json('data.status'))->toBe('executed');
    $op = DB::table('compute_operations')->where('action', 'reboot')->first();
    expect($op)->not->toBeNull()->and($op->server_id)->toBe($r['server']->id);
    $call = DB::table('ai_tool_calls')->where('id', $id)->first();
    expect($call->status)->toBe('executed')->and($call->confirmed_by_type)->toBe('staff_users')->and($call->confirmed_at)->not->toBeNull();
});

it('refuses an approver without the approval permission', function () {
    [$id, $r] = aiStaffRebootProposal();
    DB::table('ai_execution_policies')->where('action', 'server.reboot')->update(['enabled' => true]);
    [, $support] = supStaff('support');
    test()->postJson("/api/v1/staff/ai/proposals/{$id}/approve", [], H($support))->assertStatus(403);
    expect(DB::table('compute_operations')->where('action', 'reboot')->count())->toBe(0);
    expect(DB::table('ai_tool_calls')->where('id', $id)->value('status'))->toBe('proposed');
});

it('rejecting a staff proposal changes nothing', function () {
    [$id, $r] = aiStaffRebootProposal();
    test()->postJson("/api/v1/staff/ai/proposals/{$id}/reject", ['note' => 'no'], H($r['token']))->assertOk()->assertJsonPath('data.status', 'rejected');
    expect(DB::table('compute_operations')->where('action', 'reboot')->count())->toBe(0);
});

it('applies a staff triage only after approval', function () {
    supSla();
    $t = app(TicketService::class)->open(['subject' => 'Triage me', 'message' => 'My database is down in production.', 'department_id' => supDept(), 'organization_id' => $this->c['org']->id], $this->c['user']);
    [, $tok] = supStaff('super-admin');
    aiCall('propose_ticket_triage', ['ticket_id' => $t->id, 'priority' => 'urgent', 'reason' => 'Production outage reported']);
    aiSay('Proposed.');
    $id = test()->postJson('/api/v1/staff/ai/chat', ['message' => 'triage it'], H($tok))->assertOk()->json('data.proposals.0.id');
    expect(DB::table('tickets')->where('id', $t->id)->value('priority'))->toBe('normal');
    test()->postJson("/api/v1/staff/ai/proposals/{$id}/approve", [], H($tok))->assertOk();
    expect(DB::table('tickets')->where('id', $t->id)->value('priority'))->toBe('urgent');
});

it('has no code path that runs commands: the AI module never touches a shell, process, eval or file write', function () {
    $bad = '/\b(shell_exec|exec|passthru|system|proc_open|popen|eval|assert|Process::|file_put_contents|unlink|ssh2_|Artisan::call)\s*\(|Illuminate\\\\Support\\\\Facades\\\\Process/';
    $hits = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Modules/Ai'))) as $f) {
        if ($f->isFile() && str_ends_with($f->getFilename(), '.php') && preg_match($bad, file_get_contents($f->getPathname()), $m)) {
            $hits[] = $f->getFilename().': '.$m[0];
        }
    }
    expect($hits)->toBe([]);
});
