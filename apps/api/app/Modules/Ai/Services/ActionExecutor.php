<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Modules\Compute\Services\ComputeOperations;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use App\Modules\Servers\Models\Server;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Services\SpamGuard;
use App\Modules\Support\Services\TicketService;
use Illuminate\Support\Facades\DB;

/**
 * The only way an AI proposal becomes a real change. Each action kind below is a fixed handler that calls an existing,
 * validated platform service with the APPROVER's identity; the model's words are never executed and no handler accepts a command,
 * a script or a path. Before a handler runs, the proposal must be open and unexpired, the action's execution policy must be
 * switched on, the approver must be authorised for exactly this action and scope, the daily cap must not be used up, and the
 * approval is recorded (the database refuses "executed" without it). Handlers re-check the real state at execution time.
 */
final class ActionExecutor
{
    public function __construct(private readonly AuditLogger $audit, private readonly TicketService $tickets, private readonly SpamGuard $spam, private readonly ComputeOperations $compute) {}

    /** @return array<string, mixed> */
    public function decide(string $callId, AiContext $ctx, bool $approve, ?string $note = null): array
    {
        return DB::transaction(function () use ($callId, $ctx, $approve, $note) {
            $call = DB::table('ai_tool_calls')->where('id', $callId)->where('risk', 'proposal')->lockForUpdate()->first() ?? throw ApiException::make('ai.proposal_not_found', 'Proposal not found.', 404);
            $this->assertMayDecide($call, $ctx);
            if ($call->status !== 'proposed') {
                throw ApiException::make('ai.proposal_closed', 'This proposal has already been decided.', 409);
            }
            $decider = ['confirmed_by_type' => $ctx->actor->getMorphClass(), 'confirmed_by_id' => $ctx->actor->getKey(), 'updated_at' => now()];
            if (! $approve) {
                DB::table('ai_tool_calls')->where('id', $callId)->update($decider + ['status' => 'rejected', 'decision_note' => $note ? mb_substr($note, 0, 300) : null]);
                $this->audit->record('ai.proposal_rejected', null, null, null, ['tool_call_id' => $callId, 'action' => $call->action], $ctx->actor);

                return ['id' => $callId, 'status' => 'rejected'];
            }
            if ($call->expires_at && now()->greaterThan($call->expires_at)) {
                DB::table('ai_tool_calls')->where('id', $callId)->update(['status' => 'rejected', 'decision_note' => 'expired', 'updated_at' => now()]);

                return throw ApiException::make('ai.proposal_expired', 'This proposal has expired. Ask the assistant to prepare it again.', 410);
            }
            $policy = DB::table('ai_execution_policies')->where('action', $call->action)->first();
            if (! $policy || ! $policy->enabled || ! isset(self::HANDLERS[$call->action])) {
                throw ApiException::make('ai.action_disabled', 'This kind of action is switched off by policy. It cannot be executed.', 403);
            }
            $this->assertApproverAllowed($policy, $ctx);
            if (DB::table('ai_tool_calls')->where('action', $call->action)->where('status', 'executed')->where('executed_at', '>=', now()->subDay())->count() >= (int) $policy->max_per_day) {
                throw ApiException::make('ai.action_cap_reached', 'The daily limit for this kind of action has been reached.', 429);
            }

            DB::table('ai_tool_calls')->where('id', $callId)->update($decider + ['status' => 'confirmed', 'confirmed_at' => now(), 'decision_note' => $note ? mb_substr($note, 0, 300) : null]);
            $params = (array) (json_decode((string) $call->result, true)['params'] ?? []);
            try {
                $result = $this->{self::HANDLERS[$call->action]}($params, $ctx, $call);
            } catch (\Throwable $e) {
                $code = $e instanceof ApiException ? $e->errorCode : 'action_failed';
                DB::table('ai_tool_calls')->where('id', $callId)->update(['status' => 'failed', 'error_code' => $code, 'updated_at' => now()]);
                $this->audit->record('ai.action_failed', null, null, null, ['tool_call_id' => $callId, 'action' => $call->action, 'code' => $code], $ctx->actor);
                if ($e instanceof ApiException) {
                    throw $e;
                }
                report($e);
                throw ApiException::make('ai.action_failed', 'The action could not be carried out.', 500);
            }
            DB::table('ai_tool_calls')->where('id', $callId)->update(['status' => 'executed', 'executed_at' => now(), 'updated_at' => now(), 'result' => json_encode(['summary' => json_decode((string) $call->result, true)['summary'] ?? null, 'params' => $params, 'outcome' => $result])]);
            $this->audit->record('ai.action_executed', null, null, null, ['tool_call_id' => $callId, 'action' => $call->action, 'outcome' => $result, 'approved_by' => $ctx->actorType().':'.$ctx->actor->getKey()], $ctx->actor);

            return ['id' => $callId, 'status' => 'executed', 'outcome' => $result];
        });
    }

    private const HANDLERS = ['ticket.create' => 'createTicket', 'ticket.triage' => 'triageTicket', 'server.reboot' => 'rebootServer'];

    /** Who may even see or reject a proposal: the customer who was talking to the assistant, or staff entitled to approve. */
    private function assertMayDecide(object $call, AiContext $ctx): void
    {
        $conv = DB::table('ai_messages as m')->join('ai_conversations as c', 'c.id', '=', 'm.ai_conversation_id')->where('m.id', $call->ai_message_id)->first(['c.user_id', 'c.staff_user_id', 'c.organization_id']);
        if ($ctx->isStaff()) {
            if (! $ctx->can('ai.tools.approve')) {
                throw ApiException::make('forbidden', 'You are not allowed to decide AI proposals.', 403);
            }

            return;
        }
        if (! $conv || $conv->user_id !== $ctx->actor->getKey() || $conv->organization_id !== $ctx->organizationId || $call->organization_id !== $ctx->organizationId) {
            throw ApiException::make('ai.proposal_not_found', 'Proposal not found.', 404);
        }
    }

    private function assertApproverAllowed(object $policy, AiContext $ctx): void
    {
        if ($policy->approver === 'customer' && ! $ctx->isStaff()) {
            return;
        }
        if ($policy->approver === 'staff' && $ctx->isStaff() && $ctx->can('ai.tools.approve') && ($policy->staff_permission === null || $ctx->can($policy->staff_permission))) {
            return;
        }
        throw ApiException::make('forbidden', 'You are not authorised to approve this kind of action.', 403);
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function createTicket(array $p, AiContext $ctx, object $call): array
    {
        /** @var User $user */
        $user = $ctx->actor;
        if (! $ctx->can('support.manage')) {
            throw ApiException::make('organization.permission_denied', 'Your role in this organisation does not allow opening tickets.', 403);
        }
        abort_unless(DB::table('support_departments')->where('id', $p['department_id'] ?? '')->where('active', true)->exists(), 422, 'The department no longer exists.');
        if (! empty($p['service_id'])) {
            abort_unless(DB::table('services')->where('id', $p['service_id'])->where('organization_id', $ctx->organizationId)->exists(), 422, 'The service is not in this organisation.');
        }
        $this->spam->limit('ticket', (string) $ctx->ip, $user->email, $user->id);
        $assessment = $this->spam->assess('ticket', $p['subject']."\n".$p['message'], (string) $ctx->ip, ['email' => $user->email, 'user_id' => $user->id]);
        $this->spam->enforce($assessment);
        $ticket = $this->tickets->open(['subject' => $p['subject'], 'message' => $p['message'], 'department_id' => $p['department_id'], 'priority' => $p['priority'] ?? 'normal', 'service_id' => $p['service_id'] ?? null,
            'organization_id' => $ctx->organizationId, 'channel' => 'portal', 'spam' => $assessment], $user, []);

        return ['ticket_id' => $ticket->id, 'number' => $ticket->number];
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function triageTicket(array $p, AiContext $ctx, object $call): array
    {
        /** @var StaffUser $staff */
        $staff = $ctx->actor;
        $t = Ticket::query()->find($p['ticket_id']) ?? throw ApiException::make('not_found', 'Ticket not found.', 404);
        $changed = [];
        if (! empty($p['priority']) && $p['priority'] !== $t->priority) {
            $t = $this->tickets->setPriority($t, $p['priority'], $staff);
            $changed[] = 'priority';
        }
        if (! empty($p['department_id']) && $p['department_id'] !== $t->department_id) {
            $t = $this->tickets->moveDepartment($t, $p['department_id'], null, $staff);
            $changed[] = 'department';
        }

        return ['ticket' => $t->number, 'changed' => $changed];
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function rebootServer(array $p, AiContext $ctx, object $call): array
    {
        $staff = $ctx->actor;
        $server = Server::query()->find($p['server_id']) ?? throw ApiException::make('not_found', 'Server not found.', 404);
        // The platform's own rules decide whether a reboot is valid right now (state machine, provider capability, idempotency).
        $op = $this->compute->enqueue($server, 'reboot', [], [], 'ai-'.$call->id, $staff, $ctx->ip);

        return ['operation_id' => $op->id, 'status' => $op->status];
    }
}
