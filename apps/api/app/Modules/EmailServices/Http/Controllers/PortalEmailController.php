<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\EmailServices\Mailbox\MailboxFactory;
use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\EmailServices\Services\MailDnsPublisher;
use App\Modules\EmailServices\Services\MailEntitlements;
use App\Modules\EmailServices\Services\MailLifecycle;
use App\Modules\EmailServices\Services\MailSettings;
use App\Modules\EmailServices\Services\MailSetupGuide;
use App\Modules\EmailServices\Services\QuotaMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Customer email management (Phase 12). Reads need services.view, changes need services.manage. Every change at the mail platform is a
 * queued operation: the answer is 202 with the operation, and the mailbox or domain only changes state when the platform has confirmed.
 * Mailbox passwords are chosen by the customer, sent to the platform and never stored, logged or returned.
 */
final class PortalEmailController
{
    public function __construct(private readonly MailLifecycle $mail) {}

    public function services(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $rows = DB::table('services as s')->join('email_packages as p', 'p.plan_id', '=', 's.plan_id')->where('s.organization_id', $ctx->organization->id)
            ->whereIn('s.status', ['active', 'suspended'])->orderBy('s.created_at')->get(['s.id', 's.label', 's.status', 'p.name as package']);

        return ApiResponse::ok($rows->map(fn ($s) => ['id' => $s->id, 'label' => $s->label, 'status' => $s->status, 'package_name' => $s->package] + MailEntitlements::summary($s->id) + [
            'domains_list' => DB::table('mail_domains')->where('service_id', $s->id)->orderBy('domain')->get()->map(fn ($d) => $this->domainRow($d))->all(),
        ])->all(), ['can_manage' => $ctx->can('services.manage')]);
    }

    public function addDomain(Request $request, string $organization, string $service): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $in = $request->validate(['domain' => ['required', 'string', 'max:253']]);
        $svc = DB::table('services')->where(['organization_id' => $ctx->organization->id, 'id' => $service])->first() ?? throw ApiException::make('email.service_not_found', 'Email service not found.', 404);
        $d = $this->mail->addDomain($svc, $in['domain'], $this->actor($request));

        return ApiResponse::created($this->domainDetail($d, $ctx));
    }

    public function domain(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');

        return ApiResponse::ok($this->domainDetail($this->find($ctx, $domain), $ctx));
    }

    public function check(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $r = $this->mail->checkDns($this->find($ctx, $domain), $this->actor($request));

        return ApiResponse::ok(['checks' => $r['checks'], 'lookup_failed' => $r['lookup_failed'], 'newly_verified' => $r['newly_verified'], 'domain' => $this->domainDetail($r['domain'], $ctx)]);
    }

    public function publishDns(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $ctx->authorize('domains.manage');
        $in = $request->validate(['replace' => ['sometimes', 'boolean'], 'include_mx' => ['sometimes', 'boolean']]);
        $d = $this->find($ctx, $domain);
        if (($in['include_mx'] ?? false) && $d->mx_mode === 'hosted' && DB::table('mailboxes')->where('mail_domain_id', $d->id)->where('status', 'active')->doesntExist()) {
            throw ApiException::make('email.no_mailboxes', 'Create a mailbox before moving incoming mail here, or the mail sent to you would have nowhere to go.', 409);
        }
        $report = $this->mail->publishDns($d, (bool) ($in['replace'] ?? false), (bool) ($in['include_mx'] ?? false));

        return ApiResponse::ok(['result' => $report, 'note' => 'DNS changes can take a few minutes to be visible. Use “Check now” to see what the internet sees.']);
    }

    public function restoreMx(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $ctx->authorize('domains.manage');

        return ApiResponse::ok(['restored' => $this->mail->restoreMx($this->find($ctx, $domain))]);
    }

    public function mxMode(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $in = $request->validate(['mode' => ['required', Rule::in(['hosted', 'external'])]]);
        $d = $this->find($ctx, $domain);
        $this->mail->setMxMode($d, $in['mode']);

        return ApiResponse::ok($this->domainDetail($this->find($ctx, $domain), $ctx));
    }

    public function dmarc(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $in = $request->validate(['policy' => ['required', Rule::in(['none', 'quarantine', 'reject'])], 'report_address' => ['nullable', 'email', 'max:255']]);
        $this->mail->setDmarc($this->find($ctx, $domain), $in['policy'], $in['report_address'] ?? null);

        return ApiResponse::ok($this->domainDetail($this->find($ctx, $domain), $ctx));
    }

    public function spam(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $in = $request->validate(['spam_level' => ['required', Rule::in(['relaxed', 'balanced', 'strict'])], 'phishing_protection' => ['required', 'boolean'],
            'allow_senders' => ['sometimes', 'array', 'max:100'], 'allow_senders.*' => ['string', 'max:254'], 'block_senders' => ['sometimes', 'array', 'max:100'], 'block_senders.*' => ['string', 'max:254']]);
        $op = $this->mail->updateSpam($this->find($ctx, $domain), $in['spam_level'], (bool) $in['phishing_protection'], $in['allow_senders'] ?? [], $in['block_senders'] ?? [], $this->actor($request));

        return ApiResponse::accepted($this->op($op));
    }

    public function deleteDomain(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $ctx->authorize('domains.manage');
        $op = $this->mail->deleteDomain($this->find($ctx, $domain), $this->actor($request));

        return $op ? ApiResponse::accepted($this->op($op)) : ApiResponse::noContent();
    }

    public function operations(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $d = $this->find($ctx, $domain);

        return ApiResponse::ok(DB::table('mail_operations')->where('mail_domain_id', $d->id)->orderByDesc('created_at')->limit(40)->get()->map(fn ($o) => $this->op($o))->all());
    }

    /** What the platform has quarantined for this domain, read live. Release and delete are not offered: staff do those after a check. */
    public function quarantine(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $d = $this->find($ctx, $domain);
        $account = MailLifecycle::account($d);
        if (! $account || $d->provider_state !== 'active' || ! MailboxFactory::supports((string) $account->provider?->adapter) || ! (MailboxFactory::for($account)->capabilities()['quarantine'] ?? false)) {
            return ApiResponse::ok([], ['available' => false, 'reason' => 'Quarantine is not available for this domain.']);
        }
        try {
            $items = MailboxFactory::for($account)->quarantine($d->domain, 50);
        } catch (MailException $e) {
            throw ApiException::make('email.platform_unavailable', 'The mail platform did not answer. Try again in a minute.', 503);
        }

        return ApiResponse::ok($items, ['available' => true]);
    }

    public function createMailbox(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $in = $request->validate(['local_part' => ['required', 'string', 'max:64'], 'name' => ['nullable', 'string', 'max:120'], 'password' => ['required', 'string', 'max:128'],
            'quota_mb' => ['nullable', 'integer', 'min:1', 'max:1048576'], 'force_password_change' => ['sometimes', 'boolean']]);
        [$box, $op] = $this->mail->createMailbox($this->find($ctx, $domain), $in['local_part'], $in['name'] ?? null, $in['password'], $in['quota_mb'] ?? null, (bool) ($in['force_password_change'] ?? false), $this->actor($request));

        return ApiResponse::accepted($this->op($op) + ['mailbox_id' => $box->id]);
    }

    public function mailbox(Request $request, string $organization, string $mailbox): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        [$b, $d] = $this->findBox($ctx, $mailbox);
        $account = MailLifecycle::account($d);
        $migs = DB::table('mail_migrations')->where('mailbox_id', $b->id)->orderByDesc('created_at')->get()->map(fn ($m) => ['id' => $m->id, 'source_host' => $m->source_host, 'source_port' => (int) $m->source_port, 'source_user' => $m->source_user,
            'encryption' => $m->encryption, 'interval_minutes' => (int) $m->interval_minutes, 'delete_from_source' => (bool) $m->delete_from_source, 'status' => $m->status, 'last_run_at' => $m->last_run_at, 'last_message' => $m->last_message])->all();

        return ApiResponse::ok($this->boxRow($b, $d) + ['domain' => ['id' => $d->id, 'domain' => $d->domain], 'client' => ($cl = MailSettings::client($d, (array) $account?->settings)) ? ['username' => $b->local_part.'@'.$d->domain] + $cl : null, 'migrations' => $migs,
            'operations' => DB::table('mail_operations')->where('mailbox_id', $b->id)->orderByDesc('created_at')->limit(15)->get()->map(fn ($o) => $this->op($o))->all()], ['can_manage' => $ctx->can('services.manage')]);
    }

    public function password(Request $request, string $organization, string $mailbox): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $in = $request->validate(['password' => ['required', 'string', 'max:128'], 'force_password_change' => ['sometimes', 'boolean']]);
        [$b, $d] = $this->findBox($ctx, $mailbox);

        return ApiResponse::accepted($this->op($this->mail->changePassword($d, $b, $in['password'], (bool) ($in['force_password_change'] ?? false), $this->actor($request))));
    }

    public function quota(Request $request, string $organization, string $mailbox): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $in = $request->validate(['quota_mb' => ['required', 'integer', 'min:1', 'max:1048576']]);
        [$b, $d] = $this->findBox($ctx, $mailbox);

        return ApiResponse::accepted($this->op($this->mail->changeQuota($d, $b, (int) $in['quota_mb'], $this->actor($request))));
    }

    public function suspend(Request $request, string $organization, string $mailbox): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        [$b, $d] = $this->findBox($ctx, $mailbox);

        return ApiResponse::accepted($this->op($this->mail->suspend($d, $b, true, $this->actor($request))));
    }

    public function unsuspend(Request $request, string $organization, string $mailbox): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        [$b, $d] = $this->findBox($ctx, $mailbox);

        return ApiResponse::accepted($this->op($this->mail->suspend($d, $b, false, $this->actor($request))));
    }

    public function deleteMailbox(Request $request, string $organization, string $mailbox): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $in = $request->validate(['confirm' => ['required', 'string', 'max:320']]);
        [$b, $d] = $this->findBox($ctx, $mailbox);
        if (strtolower(trim($in['confirm'])) !== strtolower($b->local_part.'@'.$d->domain)) {
            throw ApiException::make('validation.failed', 'Type the full address of the mailbox to confirm. Deleting it removes all its mail permanently.', 422, ['errors' => ['confirm' => ['Type the mailbox address to confirm.']]]);
        }

        return ApiResponse::accepted($this->op($this->mail->deleteMailbox($d, $b, $this->actor($request))));
    }

    public function startMigration(Request $request, string $organization, string $mailbox): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $in = $request->validate(['host' => ['required', 'string', 'max:253'], 'port' => ['required', 'integer'], 'user' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'max:255'],
            'encryption' => ['required', Rule::in(['ssl', 'tls'])], 'interval_minutes' => ['sometimes', 'integer', 'between:5,1440'], 'delete_from_source' => ['sometimes', 'boolean']]);
        [$b, $d] = $this->findBox($ctx, $mailbox);
        [$mig, $op] = $this->mail->startMigration($d, $b, ['host' => $in['host'], 'port' => (int) $in['port'], 'user' => $in['user'], 'password' => $in['password'], 'encryption' => $in['encryption'],
            'interval_minutes' => (int) ($in['interval_minutes'] ?? 20), 'delete_from_source' => (bool) ($in['delete_from_source'] ?? false)], $this->actor($request));

        return ApiResponse::accepted($this->op($op) + ['migration_id' => $mig->id]);
    }

    public function removeMigration(Request $request, string $organization, string $mailbox, string $migration): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        [$b, $d] = $this->findBox($ctx, $mailbox);
        $m = preg_match('/^[0-9a-z]{26}$/', $migration) ? DB::table('mail_migrations')->where(['id' => $migration, 'mailbox_id' => $b->id])->first() : null;
        $m ?? throw ApiException::make('email.migration_not_found', 'Migration not found.', 404);
        $op = $this->mail->removeMigration($d, $b, $m, $this->actor($request));

        return $op ? ApiResponse::accepted($this->op($op)) : ApiResponse::noContent();
    }

    // ------------------------------------------------------------------ presentation

    /** @return array<string, mixed> */
    private function domainDetail(object $d, OrganizationContext $ctx): array
    {
        $plan = $this->mail->dnsPlan($d);
        $account = MailLifecycle::account($d);
        $client = MailSettings::client($d, (array) $account?->settings);
        $boxes = DB::table('mailboxes')->where('mail_domain_id', $d->id)->orderBy('local_part')->get();
        $obs = (array) json_decode((string) $d->dns_observed, true);

        return $this->domainRow($d) + [
            'verification' => ['status' => $d->ownership_status, 'verified_at' => $d->verified_at, 'record' => collect($plan)->firstWhere('purpose', 'ownership')],
            'dns' => ['records' => $plan, 'observed' => $obs, 'checked_at' => $d->dns_checked_at, 'hosted_by_us' => MailDnsPublisher::zone($d) !== null, 'previous_mx_saved' => ! empty(json_decode((string) $d->previous_mx, true))],
            'dmarc' => ['policy' => $d->dmarc_policy, 'report_address' => $d->dmarc_report_address],
            'spam' => MailSettings::profile($d),
            'steps' => MailSetupGuide::steps($d, $plan, $client),
            'client' => $client,
            'mailboxes_list' => $boxes->map(fn ($b) => $this->boxRow($b, $d))->all(),
            'platform' => ['managed' => (bool) $account && MailboxFactory::supports((string) $account->provider?->adapter), 'state' => $d->provider_state, 'error' => $d->provider_error, 'synced_at' => $d->provider_synced_at,
                'quarantine_count' => $d->quarantine_count],
            'entitlements' => MailEntitlements::summary($d->service_id),
            'pending' => DB::table('mail_operations')->where('mail_domain_id', $d->id)->whereIn('status', ['queued', 'running', 'waiting'])->count(),
            'can_manage' => $ctx->can('services.manage'),
        ];
    }

    /** @return array<string, mixed> */
    private function domainRow(object $d): array
    {
        $agg = DB::table('mailboxes')->where('mail_domain_id', $d->id)->selectRaw('count(*) as n, coalesce(sum(quota_mb),0) as q, coalesce(sum(used_bytes),0) as u')->first();

        return ['id' => $d->id, 'domain' => $d->domain, 'service_id' => $d->service_id, 'status' => $d->status, 'ownership' => $d->ownership_status, 'provider_state' => $d->provider_state,
            'dns_status' => ['spf' => $d->spf_status, 'dkim' => $d->dkim_status, 'dmarc' => $d->dmarc_status, 'mx' => $d->mx_status], 'mx_mode' => $d->mx_mode,
            'mailboxes' => (int) $agg->n, 'quota_mb' => (int) $agg->q, 'used_mb' => $agg->u > 0 ? (int) round($agg->u / 1048576) : 0];
    }

    /** @return array<string, mixed> */
    private function boxRow(object $b, object $d): array
    {
        $pct = QuotaMonitor::percent($b);

        return ['id' => $b->id, 'address' => $b->local_part.'@'.$d->domain, 'local_part' => $b->local_part, 'name' => $b->display_name, 'status' => $b->status, 'quota_mb' => (int) $b->quota_mb,
            'used_mb' => $b->used_bytes === null ? null : (int) round(((int) $b->used_bytes) / 1048576), 'used_percent' => $pct, 'messages' => $b->message_count, 'usage_synced_at' => $b->usage_synced_at,
            'error' => $b->error, 'password_changed_at' => $b->password_changed_at, 'must_change_password' => (bool) $b->force_password_change,
            'pending' => DB::table('mail_operations')->where('mailbox_id', $b->id)->whereIn('status', ['queued', 'running', 'waiting'])->pluck('action')->unique()->values()->all()];
    }

    /** @return array<string, mixed> never includes params (they can hold encrypted secrets) */
    private function op(object $o): array
    {
        $label = ['domain_create' => 'Set up domain', 'domain_delete' => 'Remove domain', 'domain_sync' => 'Refresh domain', 'mailbox_create' => 'Create mailbox', 'mailbox_suspend' => 'Suspend mailbox',
            'mailbox_unsuspend' => 'Reactivate mailbox', 'mailbox_password' => 'Change password', 'mailbox_quota' => 'Change storage', 'mailbox_delete' => 'Delete mailbox', 'mailbox_sync' => 'Refresh mailbox',
            'spam_apply' => 'Apply spam settings', 'migration_create' => 'Start migration', 'migration_delete' => 'Remove migration'][$o->action] ?? $o->action;

        return ['id' => $o->id, 'action' => $o->action, 'label' => $label, 'subject' => $o->subject, 'status' => $o->status, 'message' => in_array($o->status, ['failed', 'needs_review'], true) ? $o->error : null,
            'created_at' => $o->created_at, 'finished_at' => $o->finished_at];
    }

    /** @return array{type:string, id:string} */
    private function actor(Request $request): array
    {
        return ['type' => 'users', 'id' => (string) $request->user()->id];
    }

    private function find(OrganizationContext $ctx, string $id): object
    {
        $d = preg_match('/^[0-9a-z]{26}$/', $id) ? DB::table('mail_domains')->where(['organization_id' => $ctx->organization->id, 'id' => $id])->first() : null;

        return $d ?? throw ApiException::make('email.domain_not_found', 'Mail domain not found.', 404);
    }

    /** @return array{0: object, 1: object} mailbox, its domain */
    private function findBox(OrganizationContext $ctx, string $id): array
    {
        $b = preg_match('/^[0-9a-z]{26}$/', $id) ? DB::table('mailboxes as m')->join('mail_domains as d', 'd.id', '=', 'm.mail_domain_id')->where('d.organization_id', $ctx->organization->id)->where('m.id', $id)->first(['m.*']) : null;
        $b ?? throw ApiException::make('email.mailbox_not_found', 'Mailbox not found.', 404);

        return [$b, DB::table('mail_domains')->where('id', $b->mail_domain_id)->first()];
    }
}
