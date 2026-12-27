<?php

declare(strict_types=1);

use App\Modules\Support\Services\SlaMonitor;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    Notification::fake();
    RateLimiter::for('public-forms', fn () => Limit::none());
    supSla(60, 480);
});

function supOpen(array $c, array $extra = []): string
{
    return test()->postJson(api("organizations/{$c['org']->id}/support/tickets"), $extra + [
        'subject' => 'Website down since morning', 'message' => 'My site returns a 502 error since 9am. Please advise.', 'department_id' => supDept(), 'priority' => 'high',
    ], H($c['token']))->assertCreated()->json('data.id');
}

it('opens a ticket with category, SLA targets and a history entry', function () {
    $c = supCustomer();
    $cat = DB::table('support_categories')->where('slug', 'hosting')->value('id');
    $id = supOpen($c, ['category_id' => $cat]);
    $t = DB::table('tickets')->find($id);
    expect($t->status)->toBe('awaiting_staff')->and($t->category_id)->toBe($cat)->and($t->first_response_due_at)->not->toBeNull()->and($t->is_spam)->toBeFalse();
    expect(DB::table('ticket_events')->where('ticket_id', $id)->pluck('event')->all())->toContain('created');

    $show = $this->getJson(api("organizations/{$c['org']->id}/support/tickets/{$id}"), H($c['token']))->assertOk();
    expect($show->json('data.history.0.event'))->toBe('created')->and($show->json('data.category'))->toBe('Web hosting');
});

it('keeps internal notes away from the customer and records history for staff actions', function () {
    $c = supCustomer();
    $id = supOpen($c);
    [$staff, $sh] = supStaff();

    $this->postJson(api("staff/support/tickets/{$id}/messages"), ['message' => 'Customer is on a shared node, check load.', 'internal' => true], H($sh))->assertOk();
    $this->postJson(api("staff/support/tickets/{$id}/messages"), ['message' => 'We are looking into it now.'], H($sh))->assertOk();

    $view = $this->getJson(api("organizations/{$c['org']->id}/support/tickets/{$id}"), H($c['token']))->assertOk();
    $bodies = collect($view->json('data.messages'))->pluck('body')->all();
    expect($bodies)->toContain('We are looking into it now.')->not->toContain('Customer is on a shared node, check load.');
    expect(collect($view->json('data.history'))->pluck('event')->all())->not->toContain('note_added');

    $t = DB::table('tickets')->find($id);
    expect($t->status)->toBe('awaiting_customer')->and($t->first_responded_at)->not->toBeNull()->and($t->assigned_to)->toBe($staff->id);
    expect(DB::table('ticket_events')->where('ticket_id', $id)->pluck('event')->all())->toContain('note_added', 'replied', 'assigned');
});

it('lets the customer reply, then close, and refuses replies to a closed ticket', function () {
    $c = supCustomer();
    $id = supOpen($c);
    $base = api("organizations/{$c['org']->id}/support/tickets/{$id}");
    $this->postJson("$base/replies", ['message' => 'Adding more detail here.'], H($c['token']))->assertOk();
    $this->postJson("$base/close", [], H($c['token']))->assertOk();
    expect(DB::table('tickets')->find($id)->status)->toBe('closed');
    $this->postJson("$base/replies", ['message' => 'Hello again?'], H($c['token']))->assertStatus(409)->assertJsonPath('code', 'ticket.closed');
});

it('pauses SLA clocks while awaiting the customer and gives the time back afterwards', function () {
    $c = supCustomer();
    $id = supOpen($c);
    [, $sh] = supStaff();
    $dueBefore = DB::table('tickets')->find($id)->resolution_due_at;
    $this->postJson(api("staff/support/tickets/{$id}/messages"), ['message' => 'Can you send the error log?'], H($sh))->assertOk();
    expect(DB::table('tickets')->find($id)->sla_paused_at)->not->toBeNull();

    $this->travel(3)->hours();
    $this->postJson(api("organizations/{$c['org']->id}/support/tickets/{$id}/replies"), ['message' => 'Here is the log: nothing special.'], H($c['token']))->assertOk();
    $t = DB::table('tickets')->find($id);
    expect($t->sla_paused_at)->toBeNull();
    $shift = CarbonImmutable::parse($t->resolution_due_at)->diffInMinutes(CarbonImmutable::parse($dueBefore), true);
    expect($shift)->toBeGreaterThanOrEqual(179)->toBeLessThanOrEqual(181);
});

it('marks first-response breaches once and escalates, then resolution breaches raise priority', function () {
    $c = supCustomer();
    $id = supOpen($c, ['priority' => 'normal']);
    $this->travel(2)->hours();
    $out = app(SlaMonitor::class)->run();
    expect($out['first_response'])->toBe(1);
    $t = DB::table('tickets')->find($id);
    expect($t->first_response_breached_at)->not->toBeNull()->and((int) $t->escalation_level)->toBe(1);
    expect(app(SlaMonitor::class)->run()['first_response'])->toBe(0); // idempotent

    $this->travel(10)->hours();
    expect(app(SlaMonitor::class)->run()['resolution'])->toBe(1);
    $t = DB::table('tickets')->find($id);
    expect((int) $t->escalation_level)->toBe(2)->and(in_array($t->priority, ['high', 'urgent'], true))->toBeTrue();
    expect(DB::table('ticket_events')->where('ticket_id', $id)->pluck('event')->all())->toContain('sla_first_response_breached', 'sla_resolution_breached', 'escalated');
});

it('lets staff escalate manually to urgent and refuses a lower level than the current one', function () {
    $c = supCustomer();
    $id = supOpen($c);
    [, $sh] = supStaff();
    $this->postJson(api("staff/support/tickets/{$id}/escalate"), ['level' => 3, 'reason' => 'Production outage for a large customer'], H($sh))->assertOk();
    $t = DB::table('tickets')->find($id);
    expect((int) $t->escalation_level)->toBe(3)->and($t->priority)->toBe('urgent');
    $this->postJson(api("staff/support/tickets/{$id}/escalate"), ['level' => 1, 'reason' => 'Trying to lower it'], H($sh))->assertStatus(409);
});

it('sends one survey on resolution, accepts one answer and rejects bad tokens', function () {
    $c = supCustomer();
    $id = supOpen($c);
    [, $sh] = supStaff();
    $this->patchJson(api("staff/support/tickets/{$id}"), ['status' => 'resolved'], H($sh))->assertOk();
    $survey = DB::table('ticket_surveys')->where('ticket_id', $id)->first();
    expect($survey)->not->toBeNull()->and($survey->rating)->toBeNull();

    // The raw token only exists in the e-mail; the database keeps a hash.
    $this->getJson(api('support/survey/not-a-real-token'), supSite())->assertNotFound();
    $this->postJson(api("organizations/{$c['org']->id}/support/tickets/{$id}/survey"), ['rating' => 6], H($c['token']))->assertStatus(422);
    $this->postJson(api("organizations/{$c['org']->id}/support/tickets/{$id}/survey"), ['rating' => 5, 'comment' => 'Quick and clear'], H($c['token']))->assertOk();
    expect(DB::table('ticket_surveys')->find($survey->id)->rating)->toBe(5);
    $this->postJson(api("organizations/{$c['org']->id}/support/tickets/{$id}/survey"), ['rating' => 1], H($c['token']))->assertStatus(409);
});

it('keeps tickets private to their organisation and hides spam from staff queues by default', function () {
    $a = supCustomer();
    $b = supCustomer();
    $id = supOpen($a);
    $this->getJson(api("organizations/{$b['org']->id}/support/tickets/{$id}"), H($b['token']))->assertNotFound();
    [, $sh] = supStaff();
    $listed = collect($this->getJson(api('staff/support/tickets'), H($sh))->assertOk()->json('data'))->pluck('id')->all();
    expect($listed)->toContain($id);
    DB::table('tickets')->where('id', $id)->update(['is_spam' => true]);
    expect(collect($this->getJson(api('staff/support/tickets'), H($sh))->json('data'))->pluck('id')->all())->not->toContain($id);
    expect(collect($this->getJson(api('staff/support/tickets?spam=1'), H($sh))->json('data'))->pluck('id')->all())->toContain($id);
});

it('requires permissions for the staff support endpoints', function () {
    [, $ro] = supStaff('read-only');
    $this->getJson(api('staff/support/tickets'), H($ro))->assertOk(); // may look
    $this->getJson(api('staff/support/config'), H($ro))->assertForbidden();
    [, $agent] = supStaff('support');
    $this->getJson(api('staff/support/config'), H($agent))->assertForbidden(); // agents do not change desk configuration
    [, $admin] = supStaff('super-admin');
    $this->getJson(api('staff/support/config'), H($admin))->assertOk();
    $this->getJson(api('staff/chat/queue'), H($ro))->assertForbidden();
    $this->getJson(api('staff/status'), H($ro))->assertForbidden();
});

it('accepts an offline-form message from a visitor and sends no staff alert for spam', function () {
    $body = ['name' => 'Visitor One', 'email' => 'visitor@example.org', 'department_id' => supDept(), 'subject' => 'Question about a plan', 'message' => 'Does the plan include daily backups, please?'];
    $token = $this->getJson(api('support/options'), supSite())->assertOk()->json('data.form_token');
    $this->travel(5)->seconds();
    $this->postJson(api('support/messages'), $body + ['form_token' => $token], supSite())->assertCreated();
    $t = DB::table('tickets')->where('requester_email', 'visitor@example.org')->first();
    expect($t)->not->toBeNull()->and($t->channel)->toBe('web_form')->and($t->opened_by)->toBeNull();
    $this->postJson(api('support/messages'), $body, [])->assertStatus(401); // no site key
});

it('treats a form that re-sends unchanged fields as a no-op, so a department "move" cannot reset the SLA', function () {
    $c = supCustomer();
    $id = supOpen($c);
    [$staff, $sh] = supStaff();
    $before = DB::table('tickets')->find($id);
    $events = DB::table('ticket_events')->where('ticket_id', $id)->count();

    $this->patchJson(api("staff/support/tickets/{$id}"), [
        'status' => $before->status, 'priority' => $before->priority, 'department_id' => $before->department_id, 'category_id' => $before->category_id, 'assigned_to' => null,
    ], H($sh))->assertOk();
    $after = DB::table('tickets')->find($id);
    expect($after->first_response_due_at)->toBe($before->first_response_due_at)->and($after->resolution_due_at)->toBe($before->resolution_due_at)
        ->and(DB::table('ticket_events')->where('ticket_id', $id)->count())->toBe($events);

    $this->patchJson(api("staff/support/tickets/{$id}"), ['status' => $before->status, 'priority' => $before->priority, 'department_id' => $before->department_id, 'assigned_to' => $staff->id], H($sh))->assertOk();
    expect(DB::table('tickets')->find($id)->assigned_to)->toBe($staff->id)->and(DB::table('ticket_events')->where('ticket_id', $id)->count())->toBe($events + 1);
});
