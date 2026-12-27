<?php

declare(strict_types=1);

namespace App\Modules\Management\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Services\FxRates;
use App\Modules\Billing\Services\WalletService;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Management\Models\ApprovalPolicy;
use App\Modules\Management\Models\ApprovalRequest;
use App\Modules\Management\Models\Quotation;
use App\Modules\Management\Models\ResellerAccount;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Four-eyes approval for sensitive staff actions. A policy row says whether an action needs approval (and above what
 * amount); when it does, the action does not run: a request is stored and a *different* staff member who holds the
 * policy's approver permission must approve it. Execution happens here, inside the approver's request, through the same
 * platform services the direct path uses. The database also refuses a decision by the requester and refuses "approved"
 * without a decision.
 *
 * Whitelisted actions only: wallet.credit, quotation.send, reseller.apply_discount. There is no generic "run this".
 */
final class ApprovalWorkflow
{
    public const ACTIONS = ['wallet.credit', 'quotation.send', 'reseller.apply_discount'];

    public function __construct(private readonly AuditLogger $audit, private readonly WalletService $wallets, private readonly QuotationService $quotations, private readonly ResellerService $resellers) {}

    /** Does this action, at this amount, have to go through approval? No policy row means no approval is configured. */
    public function requires(string $action, ?int $amountMinor = null, ?string $currency = null): bool
    {
        $p = ApprovalPolicy::query()->find($action);
        if (! $p || ! $p->enabled) {
            return false;
        }
        if ($p->threshold_amount === null || $p->threshold_currency === null) {
            return true;
        }
        if ($amountMinor === null || $currency === null) {
            return true;
        }
        $amount = MoneyMath::toDecimalString(MoneyMath::fromMinor($amountMinor, $currency));
        $converted = $currency === $p->threshold_currency ? $amount : FxRates::convert($amount, $currency, $p->threshold_currency);
        if ($converted === null) {
            return true;   // no exchange rate: take the safe side
        }

        return BigDecimal::of($converted)->isGreaterThanOrEqualTo((string) $p->threshold_amount);
    }

    /** @param  array<string, mixed>  $payload */
    public function request(string $action, array $payload, string $summary, StaffUser $staff, ?string $organizationId = null, ?int $amountMinor = null, ?string $currency = null, ?string $subjectType = null, ?string $subjectId = null): ApprovalRequest
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw ApiException::make('approval.unknown_action', 'That action cannot be approved through workflows.', 422);
        }
        $policy = ApprovalPolicy::query()->find($action);
        if (! $policy || ! $policy->enabled) {
            throw ApiException::make('approval.not_required', 'No approval is configured for this action. Run it directly.', 409);
        }
        $hours = $policy->expires_hours ?: SettingsRegistry::int('management', 'approval_default_expiry_hours');
        $req = ApprovalRequest::query()->create([
            'action' => $action, 'status' => 'pending', 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'organization_id' => $organizationId,
            'summary' => mb_substr($summary, 0, 300), 'payload' => $payload, 'currency' => $currency, 'requested_by' => $staff->id, 'expires_at' => now()->addHours($hours),
            'amount' => $amountMinor !== null && $currency ? MoneyMath::toDecimalString(MoneyMath::fromMinor($amountMinor, $currency)) : null,
        ]);
        $this->audit->record('approval.requested', $req, null, ['action' => $action], [], $staff);

        return $req;
    }

    public function decide(string $id, StaffUser $staff, bool $approve, ?string $note): ApprovalRequest
    {
        /** @var ApprovalRequest $req */
        $req = DB::transaction(function () use ($id, $staff, $approve, $note) {
            $req = ApprovalRequest::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($req->status !== 'pending') {
                throw ApiException::make('approval.state', 'This request has already been decided.', 409);
            }
            if ($req->expires_at->isPast()) {
                $req->forceFill(['status' => 'expired'])->save();

                return $req;
            }
            if ($req->requested_by === $staff->id) {
                throw ApiException::make('approval.self', 'You cannot decide your own request. Another person must.', 403);
            }
            $policy = ApprovalPolicy::query()->find($req->action);
            if (! $policy || ! $staff->hasPermission($policy->approver_permission)) {
                throw ApiException::make('approval.forbidden', 'You do not have the permission needed to approve this action.', 403, ['permission' => $policy?->approver_permission]);
            }
            if (! $approve) {
                $req->forceFill(['status' => 'rejected', 'decided_by' => $staff->id, 'decided_at' => now(), 'decision_note' => $note])->save();
                $this->audit->record('approval.rejected', $req, null, null, ['note' => $note], $staff);

                return $req;
            }
            $req->forceFill(['status' => 'approved', 'decided_by' => $staff->id, 'decided_at' => now(), 'decision_note' => $note])->save();
            $this->audit->record('approval.approved', $req, null, null, ['note' => $note], $staff);

            return $req;
        });
        if ($req->status === 'expired') {
            throw ApiException::make('approval.expired', 'This request expired before it was decided. Ask for a new one.', 410);
        }
        if ($req->status === 'approved') {
            $this->execute($req, $staff);
        }

        return $req->refresh();
    }

    public function cancel(string $id, StaffUser $staff): ApprovalRequest
    {
        $req = ApprovalRequest::query()->whereKey($id)->firstOrFail();
        if ($req->status !== 'pending' || $req->requested_by !== $staff->id) {
            throw ApiException::make('approval.state', 'Only the requester can withdraw a pending request.', 409);
        }
        $req->forceFill(['status' => 'cancelled'])->save();
        $this->audit->record('approval.cancelled', $req, null, null, [], $staff);

        return $req;
    }

    /** Run an approved request. A failure is recorded on the request; an approved request is never silently dropped. */
    private function execute(ApprovalRequest $req, StaffUser $approver): void
    {
        try {
            $result = DB::transaction(fn () => match ($req->action) {
                'wallet.credit' => $this->walletCredit($req, $approver),
                'quotation.send' => $this->quotations->deliver(Quotation::query()->findOrFail($req->payload['quotation_id']), $approver, viaApproval: true),
                'reseller.apply_discount' => $this->resellers->applyDiscount(ResellerAccount::query()->findOrFail($req->payload['reseller_account_id']), $approver),
                default => throw ApiException::make('approval.unknown_action', 'Unknown action.', 422),
            });
            $req->forceFill(['status' => 'executed', 'executed_at' => now(), 'result' => $result])->save();
            $this->audit->record('approval.executed', $req, null, ['result' => $result], [], $approver);
        } catch (Throwable $e) {
            $req->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)])->save();
            $this->audit->record('approval.failed', $req, null, ['error' => $req->error], [], $approver);
        }
    }

    /** @return array<string, mixed> */
    private function walletCredit(ApprovalRequest $req, StaffUser $approver): array
    {
        $p = $req->payload;
        $org = Organization::query()->findOrFail($p['organization_id']);
        $tx = $this->wallets->grantCredit($org, (string) $p['currency'], (int) $p['amount_minor'], $p['reason'].' (approval '.$req->id.')', $approver, 'approval:'.$req->id);

        return ['ledger_transaction_id' => $tx->id];
    }

    public function expireStale(): int
    {
        return ApprovalRequest::query()->where('status', 'pending')->where('expires_at', '<', CarbonImmutable::now())->update(['status' => 'expired']);
    }
}
