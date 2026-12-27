<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\EmailServices\Mailbox\MailboxFactory;
use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\EmailServices\Services\MailEntitlements;
use App\Modules\EmailServices\Services\MailLifecycle;
use App\Modules\EmailServices\Services\MailOperations;
use App\Modules\EmailServices\Services\MailSync;
use App\Modules\EmailServices\Transactional\OutboundMail;
use App\Modules\EmailServices\Transactional\SuppressionList;
use App\Modules\EmailServices\Transactional\TransactionalFactory;
use App\Modules\Portal\Services\ListQuery;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Staff email console. Reading needs services.view; mailbox and domain actions need domains.manage; provider accounts, credentials,
 * packages and the suppression list need providers.manage. Credentials are write-only: the API says which keys are set, never their values.
 * Mailbox hosting accounts and transactional accounts are separate lists on purpose.
 */
final class EmailAdminController
{
    private const MAILBOX_CREDENTIALS = ['mailcow' => ['api_key']];

    private const TRANSACTIONAL_CREDENTIALS = ['postmark' => ['server_token'], 'smtp' => ['username', 'password']];

    public function __construct(private readonly AuditLogger $audit, private readonly MailOperations $ops, private readonly MailLifecycle $mail) {}

    public function overview(): JsonResponse
    {
        $day = now()->subDay();

        return ApiResponse::ok([
            'mailbox_accounts' => ['total' => $this->accounts('mailbox_hosting')->count(), 'healthy' => $this->accounts('mailbox_hosting')->filter(fn ($a) => $a->last_check_ok === true)->count()],
            'transactional_accounts' => ['total' => $this->accounts('transactional_email')->count(), 'healthy' => $this->accounts('transactional_email')->filter(fn ($a) => $a->last_check_ok === true)->count()],
            'domains' => DB::table('mail_domains')->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'provider_states' => DB::table('mail_domains')->selectRaw('provider_state, count(*) as n')->groupBy('provider_state')->pluck('n', 'provider_state'),
            'mailboxes' => DB::table('mailboxes')->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'operations' => DB::table('mail_operations')->whereIn('status', ['queued', 'running', 'waiting', 'failed', 'needs_review'])->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'transactional_24h' => DB::table('transactional_messages')->where('created_at', '>=', $day)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'suppressions' => DB::table('mail_suppressions')->count(),
            'queue' => DB::table('mail_queue_samples as q')->join('provider_accounts as a', 'a.id', '=', 'q.provider_account_id')->whereRaw('q.captured_at = (select max(captured_at) from mail_queue_samples where provider_account_id = q.provider_account_id)')
                ->get(['a.label', 'q.queue_size', 'q.deferred', 'q.quarantined', 'q.captured_at']),
        ]);
    }

    // ------------------------------------------------------------------ mailbox platforms

    public function mailboxAccounts(): JsonResponse
    {
        return ApiResponse::ok($this->accounts('mailbox_hosting')->map(fn ($a) => $this->account($a, 'mailbox'))->values()->all());
    }

    public function storeMailboxAccount(Request $request): JsonResponse
    {
        return $this->store($request, 'mailbox_hosting', MailboxFactory::adapters(), self::MAILBOX_CREDENTIALS, 'mailbox');
    }

    public function updateMailboxAccount(Request $request, string $account): JsonResponse
    {
        return $this->update($request, $this->find($account, 'mailbox_hosting'), self::MAILBOX_CREDENTIALS, 'mailbox');
    }

    public function verifyMailboxAccount(string $account): JsonResponse
    {
        $a = $this->find($account, 'mailbox_hosting');
        try {
            $r = MailboxFactory::for($a)->verify();
            $a->forceFill(['last_check_ok' => true, 'last_health_at' => now(), 'last_health_message' => 'OK: '.$r['detail'], 'status' => $a->status === 'error' ? 'active' : $a->status])->save();
        } catch (MailException $e) {
            $a->forceFill(['last_check_ok' => false, 'last_health_at' => now(), 'last_health_message' => $e->getMessage(), 'status' => $e->kind === 'config' && $a->status === 'active' ? 'error' : $a->status])->save();
        }

        return ApiResponse::ok($this->account($a->refresh()->load('provider'), 'mailbox'));
    }

    // ------------------------------------------------------------------ transactional providers

    public function transactionalAccounts(): JsonResponse
    {
        return ApiResponse::ok($this->accounts('transactional_email')->map(fn ($a) => $this->account($a, 'transactional'))->values()->all());
    }

    public function storeTransactionalAccount(Request $request): JsonResponse
    {
        return $this->store($request, 'transactional_email', TransactionalFactory::adapters(), self::TRANSACTIONAL_CREDENTIALS, 'transactional');
    }

    public function updateTransactionalAccount(Request $request, string $account): JsonResponse
    {
        return $this->update($request, $this->find($account, 'transactional_email'), self::TRANSACTIONAL_CREDENTIALS, 'transactional');
    }

    public function verifyTransactionalAccount(string $account): JsonResponse
    {
        $a = $this->find($account, 'transactional_email');
        try {
            $r = TransactionalFactory::for($a)->verify();
            $a->forceFill(['last_check_ok' => true, 'last_health_at' => now(), 'last_health_message' => 'OK: '.$r['detail'], 'status' => $a->status === 'error' ? 'active' : $a->status])->save();
        } catch (MailException $e) {
            $a->forceFill(['last_check_ok' => false, 'last_health_at' => now(), 'last_health_message' => $e->getMessage(), 'status' => $e->kind === 'config' && $a->status === 'active' ? 'error' : $a->status])->save();
        }

        return ApiResponse::ok($this->account($a->refresh()->load('provider'), 'transactional'));
    }

    /** Sends one real message through exactly this account, so "connected" is proven by a message arriving, not by a green tick. */
    public function testSend(Request $request, string $account): JsonResponse
    {
        $a = $this->find($account, 'transactional_email');
        $in = $request->validate(['to' => ['required', 'email', 'max:254']]);
        $s = (array) $a->settings;
        $from = (string) ($s['from_address'] ?? '');
        if ($from === '') {
            throw ApiException::make('email.from_missing', 'Set the sender address (from_address) on this account first.', 422);
        }
        $id = strtolower((string) Str::ulid());
        $row = ['id' => $id, 'provider_account_id' => $a->id, 'category' => 'test', 'to_address' => strtolower($in['to']), 'from_address' => $from, 'subject' => 'NELSIS CLOUD test message', 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()];
        DB::table('transactional_messages')->insert($row);
        try {
            $r = TransactionalFactory::for($a)->send(new OutboundMail(strtolower($in['to']), $from, $s['from_name'] ?? 'NELSIS CLOUD', 'NELSIS CLOUD test message',
                "This is a test message from the NELSIS CLOUD email console for the account “{$a->label}”. If you can read it, the provider accepted it and delivered it to you.", null, null, 'test'));
            DB::table('transactional_messages')->where('id', $id)->update(['status' => 'accepted', 'provider_message_id' => $r['id'], 'accepted_at' => now(), 'updated_at' => now()]);
        } catch (MailException $e) {
            DB::table('transactional_messages')->where('id', $id)->update(['status' => 'failed', 'detail' => Str::limit($e->getMessage(), 500, ''), 'updated_at' => now()]);
            throw ApiException::make('email.test_failed', $e->getMessage(), 422);
        }
        $this->audit->record('email.test_message_sent', $a, null, ['to' => $in['to']]);

        return ApiResponse::ok(['id' => $id, 'status' => 'accepted', 'note' => 'The provider accepted the message. Confirm that it arrived; “accepted” does not prove delivery.']);
    }

    public function rotateWebhook(string $account): JsonResponse
    {
        $a = $this->find($account, 'transactional_email');
        $secret = Str::random((int) config('nelsis.email.webhook_secret_bytes', 32) * 2);
        $a->forceFill(['credentials' => array_merge((array) $a->credentials, ['webhook_secret' => $secret])])->save();
        $this->audit->record('email.webhook_rotated', $a, null, ['account' => $a->label]);
        $base = rtrim((string) config('app.url'), '/');

        return ApiResponse::ok(['url' => "{$base}/api/v1/webhooks/email/{$a->id}/{$secret}", 'note' => 'Register this HTTPS URL as the delivery, bounce and spam-complaint webhook at the provider. It is shown once.']);
    }

    public function sendingDomains(string $account): JsonResponse
    {
        $a = $this->find($account, 'transactional_email');

        return ApiResponse::ok(DB::table('transactional_domains')->where('provider_account_id', $a->id)->orderBy('domain')->get()->map(fn ($d) => $this->sendingDomain($d))->all());
    }

    /** Creates the sending domain at the provider (where it has a domain API) and returns the DKIM and return-path records to publish. */
    public function addSendingDomain(Request $request, string $account): JsonResponse
    {
        $a = $this->find($account, 'transactional_email');
        $in = $request->validate(['domain' => ['required', 'string', 'max:253', 'regex:/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i']]);
        $domain = strtolower($in['domain']);
        try {
            $r = TransactionalFactory::for($a)->createSendingDomain($domain);
        } catch (MailException $e) {
            throw ApiException::make('email.sending_domain', $e->getMessage(), $e->kind === 'permanent' ? 422 : 409);
        }
        DB::table('transactional_domains')->updateOrInsert(['provider_account_id' => $a->id, 'domain' => $domain], ['id' => DB::table('transactional_domains')->where(['provider_account_id' => $a->id, 'domain' => $domain])->value('id') ?? strtolower((string) Str::ulid()),
            'provider_ref' => $r['ref'], 'dkim_host' => $r['dkim_host'], 'dkim_value' => $r['dkim_value'], 'return_path_host' => $r['return_path_host'], 'return_path_value' => $r['return_path_value'],
            'dkim_verified' => $r['dkim_verified'], 'return_path_verified' => $r['return_path_verified'], 'created_at' => now(), 'updated_at' => now()]);
        $this->audit->record('email.sending_domain_added', $a, null, ['domain' => $domain]);

        return ApiResponse::created($this->sendingDomain(DB::table('transactional_domains')->where(['provider_account_id' => $a->id, 'domain' => $domain])->first()));
    }

    public function verifySendingDomain(string $account, string $domain): JsonResponse
    {
        $a = $this->find($account, 'transactional_email');
        $d = DB::table('transactional_domains')->where(['provider_account_id' => $a->id, 'id' => $domain])->first() ?? throw ApiException::make('email.sending_domain_not_found', 'Sending domain not found.', 404);
        try {
            $r = TransactionalFactory::for($a)->verifySendingDomain((string) $d->provider_ref);
            DB::table('transactional_domains')->where('id', $d->id)->update(['dkim_verified' => $r['dkim_verified'], 'return_path_verified' => $r['return_path_verified'], 'checked_at' => now(), 'last_error' => null, 'updated_at' => now()]);
        } catch (MailException $e) {
            DB::table('transactional_domains')->where('id', $d->id)->update(['checked_at' => now(), 'last_error' => Str::limit($e->getMessage(), 300, ''), 'updated_at' => now()]);
        }

        return ApiResponse::ok($this->sendingDomain(DB::table('transactional_domains')->where('id', $d->id)->first()));
    }

    public function messages(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['sometimes', 'nullable', 'string', 'max:16'], 'search' => ['sometimes', 'nullable', 'string', 'max:100'], 'category' => ['sometimes', 'nullable', 'string', 'max:40']]);
        $q = DB::table('transactional_messages as m')->leftJoin('provider_accounts as a', 'a.id', '=', 'm.provider_account_id')
            ->when($f['status'] ?? null, fn ($w, $s) => $w->where('m.status', $s))->when($f['category'] ?? null, fn ($w, $s) => $w->where('m.category', $s))
            ->when($f['search'] ?? null, fn ($w, $s) => $w->where('m.to_address', 'ilike', ListQuery::like($s)))->orderByDesc('m.created_at')
            ->select('m.id', 'm.category', 'm.to_address', 'm.subject', 'm.status', 'm.detail', 'm.created_at', 'm.accepted_at', 'm.delivered_at', 'a.label as account');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request)));
    }

    public function events(Request $request): JsonResponse
    {
        $q = DB::table('transactional_events as e')->join('provider_accounts as a', 'a.id', '=', 'e.provider_account_id')->orderByDesc('e.created_at')
            ->select('e.id', 'e.event', 'e.recipient', 'e.hard', 'e.detail', 'e.status', 'e.occurred_at', 'e.created_at', 'a.label as account');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request)));
    }

    public function suppressions(Request $request): JsonResponse
    {
        $q = DB::table('mail_suppressions')->when($request->query('search'), fn ($w, $s) => $w->where('address', 'ilike', ListQuery::like((string) $s)))->orderByDesc('created_at');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request)));
    }

    public function addSuppression(Request $request): JsonResponse
    {
        $in = $request->validate(['address' => ['required', 'email', 'max:254'], 'note' => ['nullable', 'string', 'max:300']]);
        SuppressionList::add($in['address'], 'manual', null, $in['note'] ?? null);
        $this->audit->record('email.suppression_added', null, null, ['address' => $in['address']]);

        return ApiResponse::created(['address' => strtolower($in['address'])]);
    }

    public function removeSuppression(string $suppression): JsonResponse
    {
        $row = preg_match('/^[0-9a-z]{26}$/', $suppression) ? DB::table('mail_suppressions')->where('id', $suppression)->first() : null;
        $row ?? throw ApiException::make('email.suppression_not_found', 'Not on the suppression list.', 404);
        DB::table('mail_suppressions')->where('id', $row->id)->delete();
        $this->audit->record('email.suppression_removed', null, null, ['address' => $row->address, 'reason' => $row->reason]);

        return ApiResponse::noContent();
    }

    // ------------------------------------------------------------------ packages

    public function packages(): JsonResponse
    {
        return ApiResponse::ok(DB::table('email_packages as p')->leftJoin('plans as pl', 'pl.id', '=', 'p.plan_id')->orderBy('p.name')->get(['p.*', 'pl.name as plan_name'])
            ->map(fn ($p) => $this->package($p))->all());
    }

    public function storePackage(Request $request): JsonResponse
    {
        $d = $this->packageInput($request, null);
        $id = strtolower((string) Str::ulid());
        DB::table('email_packages')->insert($d + ['id' => $id, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit->record('email.package_created', null, null, ['name' => $d['name']]);

        return ApiResponse::created($this->package(DB::table('email_packages')->where('id', $id)->first()));
    }

    public function updatePackage(Request $request, string $package): JsonResponse
    {
        $p = (preg_match('/^[0-9a-z]{26}$/', $package) ? DB::table('email_packages')->where('id', $package)->first() : null) ?? throw ApiException::make('email.package_not_found', 'Package not found.', 404);
        $d = $this->packageInput($request, $p);
        DB::table('email_packages')->where('id', $p->id)->update($d + ['updated_at' => now()]);
        $this->audit->record('email.package_updated', null, null, ['name' => $p->name] + array_diff_key($d, ['features' => 1]));

        return ApiResponse::ok($this->package(DB::table('email_packages')->where('id', $p->id)->first()));
    }

    // ------------------------------------------------------------------ domains, mailboxes, operations

    public function domains(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['sometimes', 'nullable', 'string', 'max:24'], 'search' => ['sometimes', 'nullable', 'string', 'max:100']]);
        $q = DB::table('mail_domains as d')->join('organizations as o', 'o.id', '=', 'd.organization_id')->leftJoin('provider_accounts as a', 'a.id', '=', 'd.provider_account_id')
            ->when($f['status'] ?? null, fn ($w, $s) => $w->where('d.status', $s))->when($f['search'] ?? null, fn ($w, $s) => $w->where('d.domain', 'ilike', ListQuery::like($s)))
            ->orderBy('d.domain')->select('d.*', 'o.name as organization_name', 'a.label as account_label');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn ($d) => $this->domainRow($d)));
    }

    public function domain(string $domain): JsonResponse
    {
        $d = $this->domainOf($domain);
        $org = DB::table('organizations')->where('id', $d->organization_id)->value('name');

        return ApiResponse::ok($this->domainRow($d) + ['organization_name' => $org, 'dns_observed' => json_decode((string) $d->dns_observed, true), 'provider_error' => $d->provider_error, 'entitlements' => MailEntitlements::summary($d->service_id),
            'mailboxes_list' => DB::table('mailboxes')->where('mail_domain_id', $d->id)->orderBy('local_part')->get()->map(fn ($b) => $this->boxRow($b, $d))->all(),
            'operations' => DB::table('mail_operations')->where('mail_domain_id', $d->id)->orderByDesc('created_at')->limit(30)->get()->map(fn ($o) => $this->operation($o))->all()]);
    }

    public function domainAction(string $domain, string $action): JsonResponse
    {
        $d = $this->domainOf($domain);
        switch ($action) {
            case 'check':
                $r = $this->mail->checkDns($d);

                return ApiResponse::ok(['checks' => $r['checks'], 'lookup_failed' => $r['lookup_failed']]);
            case 'sync':
                return ApiResponse::accepted($this->operation($this->ops->enqueue($d, 'domain_sync', [], null, null, null)));
            case 'provision':
                if ($d->ownership_status !== 'verified') {
                    throw ApiException::make('email.domain_unverified', 'The domain is not verified yet; do not set it up on the platform.', 409);
                }
                $op = $this->mail->provisionOnPlatform($d);

                return ApiResponse::accepted($op ? $this->operation($op) : ['note' => 'Already set up or in progress.']);
        }
        throw ApiException::make('email.action_unknown', 'Unknown action.', 404);
    }

    public function mailboxes(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['sometimes', 'nullable', 'string', 'max:16'], 'search' => ['sometimes', 'nullable', 'string', 'max:100']]);
        $q = DB::table('mailboxes as m')->join('mail_domains as d', 'd.id', '=', 'm.mail_domain_id')->when($f['status'] ?? null, fn ($w, $s) => $w->where('m.status', $s))
            ->when($f['search'] ?? null, fn ($w, $s) => $w->whereRaw("m.local_part || '@' || d.domain ilike ?", [ListQuery::like($s)]))->orderBy('d.domain')->orderBy('m.local_part')->select('m.*', 'd.domain', 'd.id as domain_id');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn ($b) => $this->boxRow($b, (object) ['domain' => $b->domain]) + ['domain_id' => $b->domain_id]));
    }

    public function mailboxAction(string $mailbox, string $action): JsonResponse
    {
        $b = (preg_match('/^[0-9a-z]{26}$/', $mailbox) ? DB::table('mailboxes')->where('id', $mailbox)->first() : null) ?? throw ApiException::make('email.mailbox_not_found', 'Mailbox not found.', 404);
        $d = DB::table('mail_domains')->where('id', $b->mail_domain_id)->first();
        $actor = ['type' => 'staff_users', 'id' => (string) request()->user()->id];
        $op = match ($action) {
            'suspend' => $this->mail->suspend($d, $b, true, $actor),
            'unsuspend' => $this->mail->suspend($d, $b, false, $actor),
            'sync' => $this->ops->enqueue($d, 'mailbox_sync', [], $b, null, $actor),
            default => throw ApiException::make('email.action_unknown', 'Unknown action.', 404),
        };

        return ApiResponse::accepted($this->operation($op));
    }

    public function operations(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['sometimes', 'nullable', 'string', 'max:20'], 'action' => ['sometimes', 'nullable', 'string', 'max:40'], 'search' => ['sometimes', 'nullable', 'string', 'max:100']]);
        $q = DB::table('mail_operations')->when($f['status'] ?? null, fn ($w, $s) => $w->where('status', $s))->when($f['action'] ?? null, fn ($w, $s) => $w->where('action', $s))
            ->when($f['search'] ?? null, fn ($w, $s) => $w->where('subject', 'ilike', ListQuery::like($s)))->orderByDesc('created_at');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn ($o) => $this->operation($o)));
    }

    public function operationShow(string $operation): JsonResponse
    {
        $o = $this->op($operation);
        $logs = DB::table('mail_operation_logs')->where('mail_operation_id', $o->id)->orderBy('created_at')->limit(100)->get(['attempt', 'method', 'url', 'status_code', 'duration_ms', 'request_excerpt', 'response_excerpt', 'error', 'created_at']);
        $p = (array) json_decode((string) $o->params, true);
        unset($p['password_enc'], $p['source_password_enc']);

        return ApiResponse::ok($this->operation($o) + ['logs' => $logs, 'params' => $p, 'result' => json_decode((string) $o->result, true)]);
    }

    public function retry(string $operation): JsonResponse
    {
        $o = $this->op($operation);
        $this->ops->retry($o->id);
        $this->audit->record('email.operation_retried', null, null, ['operation' => $o->id, 'subject' => $o->subject]);

        return ApiResponse::ok($this->operation($this->op($operation)));
    }

    public function recheck(string $operation): JsonResponse
    {
        $o = $this->op($operation);
        $this->ops->recheck($o->id);
        $this->audit->record('email.operation_rechecked', null, null, ['operation' => $o->id, 'subject' => $o->subject]);

        return ApiResponse::ok($this->operation($this->op($operation)));
    }

    public function abandon(Request $request, string $operation): JsonResponse
    {
        $o = $this->op($operation);
        $in = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']]);
        $this->ops->abandon($o->id, $in['note']);

        return ApiResponse::ok($this->operation($this->op($operation)));
    }

    /** Staff attach a business email service to a mail platform account when automatic fulfilment could not. */
    public function attachService(Request $request, string $service): JsonResponse
    {
        $in = $request->validate(['account_id' => ['required', 'string', 'size:26']]);
        $svc = (preg_match('/^[0-9a-z]{26}$/', $service) ? DB::table('services')->where('id', $service)->first() : null) ?? throw ApiException::make('email.service_not_found', 'Service not found.', 404);
        $a = $this->find($in['account_id'], 'mailbox_hosting');
        if (! MailEntitlements::package($svc->id)) {
            throw ApiException::make('email.no_package', 'The service’s plan has no email package. Map one first.', 409);
        }
        if (DB::table('mail_domains')->where('service_id', $svc->id)->exists() && $svc->mail_account_id && $svc->mail_account_id !== $a->id) {
            throw ApiException::make('email.service_in_use', 'This service already has domains on another platform. Moving them is a migration, not a setting.', 409);
        }
        DB::table('services')->where('id', $svc->id)->update(['mail_account_id' => $a->id, 'updated_at' => now()]);
        DB::table('mail_domains')->where('service_id', $svc->id)->whereNull('provider_account_id')->update(['provider_account_id' => $a->id, 'updated_at' => now()]);
        $this->audit->record('email.service_attached', null, null, ['service' => $svc->id, 'account' => $a->label]);

        return ApiResponse::ok(['service_id' => $svc->id, 'account_id' => $a->id]);
    }

    public function sync(): JsonResponse
    {
        return ApiResponse::ok(app(MailSync::class)->run());
    }

    // ------------------------------------------------------------------ helpers

    /** @param list<string> $adapters @param array<string, list<string>> $creds */
    private function store(Request $request, string $type, array $adapters, array $creds, string $family): JsonResponse
    {
        $d = $request->validate(['adapter' => ['required', Rule::in($adapters)], 'label' => ['required', 'string', 'max:120'], 'endpoint' => ['nullable', 'string', 'max:255'], 'credentials' => ['required', 'array'],
            'settings' => ['sometimes', 'array'], 'requests_per_minute' => ['nullable', 'integer', 'min:1', 'max:6000'], 'verify_tls' => ['nullable', 'boolean']]);
        $this->checkCredentials($creds, $d['adapter'], (array) $d['credentials']);
        $settings = $this->settings($d['adapter'], (array) ($d['settings'] ?? []), $family);
        $provider = DB::table('providers')->where(['adapter' => $d['adapter'], 'type' => $type])->first() ?? throw ApiException::make('email.provider_missing', 'Run the providers seeder first.', 409);
        $a = ProviderAccount::query()->create(['provider_id' => $provider->id, 'label' => $d['label'], 'endpoint' => $d['endpoint'] ?? null, 'credentials' => $this->clean($creds, (array) $d['credentials']), 'settings' => $settings,
            'requests_per_minute' => $d['requests_per_minute'] ?? 60, 'verify_tls' => $d['verify_tls'] ?? true, 'status' => 'active']);
        $this->audit->record('email.account_created', $a, null, ['label' => $a->label, 'adapter' => $d['adapter'], 'family' => $family]);

        return ApiResponse::created($this->account($a->load('provider'), $family));
    }

    /** @param array<string, list<string>> $creds */
    private function update(Request $request, ProviderAccount $a, array $creds, string $family): JsonResponse
    {
        $d = $request->validate(['label' => ['sometimes', 'string', 'max:120'], 'endpoint' => ['sometimes', 'nullable', 'string', 'max:255'], 'credentials' => ['sometimes', 'array'], 'settings' => ['sometimes', 'array'],
            'requests_per_minute' => ['sometimes', 'integer', 'min:1', 'max:6000'], 'verify_tls' => ['sometimes', 'boolean'], 'status' => ['sometimes', Rule::in(['active', 'disabled'])]]);
        $adapter = (string) $a->provider?->adapter;
        if (isset($d['credentials'])) {
            $merged = array_merge((array) $a->credentials, array_filter((array) $d['credentials'], fn ($v) => $v !== null && $v !== ''));
            $this->checkCredentials($creds, $adapter, $merged);
            $d['credentials'] = $this->clean($creds, $merged, (array) $a->credentials);
        }
        if (isset($d['settings'])) {
            $d['settings'] = $this->settings($adapter, array_merge((array) $a->settings, $d['settings']), $family);
        }
        $a->forceFill($d + (isset($d['credentials']) ? ['last_check_ok' => null] : []))->save();
        $this->audit->record('email.account_updated', $a, null, array_diff_key($d, ['credentials' => 1]) + (isset($d['credentials']) ? ['credentials' => 'changed'] : []));

        return ApiResponse::ok($this->account($a->refresh()->load('provider'), $family));
    }

    /** @param array<string, mixed> $s @return array<string, mixed> only the settings each family understands */
    private function settings(string $adapter, array $s, string $family): array
    {
        if ($family === 'mailbox') {
            $v = validator($s, ['mail_host' => ['nullable', 'regex:/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i'], 'mx_hosts' => ['sometimes', 'array', 'max:5'], 'mx_hosts.*.host' => ['required', 'regex:/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i'],
                'mx_hosts.*.priority' => ['required', 'integer', 'between:0,65535'], 'spf_include' => ['nullable', 'regex:/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i'], 'webmail_url' => ['nullable', 'url', 'max:255'],
                'imap_port' => ['nullable', 'integer', 'between:1,65535'], 'pop_port' => ['nullable', 'integer', 'between:1,65535'], 'smtp_port' => ['nullable', 'integer', 'between:1,65535'], 'submission_port' => ['nullable', 'integer', 'between:1,65535'],
                'priority' => ['nullable', 'integer', 'between:0,1000']]);

            return array_filter($v->validate(), fn ($x) => $x !== null && $x !== '');
        }
        $v = validator($s, ['from_address' => ['nullable', 'email', 'max:254'], 'from_name' => ['nullable', 'string', 'max:120'], 'priority' => ['nullable', 'integer', 'between:0,1000'], 'message_stream' => ['nullable', 'regex:/^[a-z0-9-]{1,40}$/i']]);

        return array_filter($v->validate(), fn ($x) => $x !== null && $x !== '');
    }

    /** @param array<string, list<string>> $creds @param array<string, mixed> $c */
    private function checkCredentials(array $creds, string $adapter, array $c): void
    {
        foreach ($creds[$adapter] ?? [] as $k) {
            if (! isset($c[$k]) || ! is_string($c[$k]) || trim($c[$k]) === '') {
                throw ApiException::make('email.credentials', "The credential {$k} is required for this provider.", 422);
            }
        }
    }

    /** @param array<string, list<string>> $creds @param array<string, mixed> $c @param array<string, mixed> $existing @return array<string, string> */
    private function clean(array $creds, array $c, array $existing = []): array
    {
        $keys = array_unique(array_merge(['account_token'], ...array_values($creds)));
        $out = array_map(fn ($v) => trim((string) $v), array_intersect_key($c, array_flip($keys)));
        if (! empty($existing['webhook_secret'])) {
            $out['webhook_secret'] = (string) $existing['webhook_secret'];
        }

        return $out;
    }

    /** @return Collection<int, ProviderAccount> */
    private function accounts(string $type)
    {
        return ProviderAccount::query()->with('provider')->whereHas('provider', fn ($q) => $q->where('type', $type))->orderBy('label')->get();
    }

    private function find(string $id, string $type): ProviderAccount
    {
        $a = preg_match('/^[0-9a-z]{26}$/', $id) ? ProviderAccount::query()->with('provider')->whereHas('provider', fn ($q) => $q->where('type', $type))->find($id) : null;

        return $a ?? throw ApiException::make('email.account_not_found', 'Provider account not found.', 404);
    }

    private function domainOf(string $id): object
    {
        return (preg_match('/^[0-9a-z]{26}$/', $id) ? DB::table('mail_domains')->where('id', $id)->first() : null) ?? throw ApiException::make('email.domain_not_found', 'Mail domain not found.', 404);
    }

    private function op(string $id): object
    {
        return (preg_match('/^[0-9a-z]{26}$/', $id) ? DB::table('mail_operations')->where('id', $id)->first() : null) ?? throw ApiException::make('email.operation_not_found', 'Operation not found.', 404);
    }

    /** @return array<string, mixed> */
    private function account(ProviderAccount $a, string $family): array
    {
        $adapter = (string) $a->provider?->adapter;
        $caps = $family === 'mailbox' ? (MailboxFactory::supports($adapter) ? MailboxFactory::for($a)->capabilities() : []) : (TransactionalFactory::supports($adapter) ? TransactionalFactory::for($a)->capabilities() : []);
        $base = ['id' => $a->id, 'label' => $a->label, 'adapter' => $adapter, 'provider' => $a->provider?->name, 'endpoint' => $a->endpoint, 'status' => $a->status, 'verify_tls' => $a->verify_tls,
            'requests_per_minute' => $a->requests_per_minute, 'credentials_set' => array_keys(array_filter((array) $a->credentials, fn ($v) => $v !== '' && $v !== null && $v !== 'webhook_secret')), 'settings' => (array) $a->settings,
            'last_check_ok' => $a->last_check_ok, 'last_health_at' => $a->last_health_at?->toIso8601String(), 'last_health_message' => $a->last_health_message, 'features' => array_keys(array_filter($caps))];
        if ($family === 'mailbox') {
            return $base + ['domains' => DB::table('mail_domains')->where('provider_account_id', $a->id)->count(), 'services' => DB::table('services')->where('mail_account_id', $a->id)->count()];
        }

        return $base + ['webhook_configured' => ! empty(((array) $a->credentials)['webhook_secret']), 'messages_24h' => DB::table('transactional_messages')->where('provider_account_id', $a->id)->where('created_at', '>=', now()->subDay())->count()];
    }

    /** @return array<string, mixed> */
    private function sendingDomain(object $d): array
    {
        return ['id' => $d->id, 'domain' => $d->domain, 'dkim' => ['host' => $d->dkim_host, 'value' => $d->dkim_value, 'verified' => (bool) $d->dkim_verified],
            'return_path' => ['host' => $d->return_path_host, 'value' => $d->return_path_value, 'verified' => (bool) $d->return_path_verified], 'checked_at' => $d->checked_at, 'last_error' => $d->last_error];
    }

    /** @return array<string, mixed> */
    private function package(object $p): array
    {
        return ['id' => $p->id, 'name' => $p->name, 'plan_id' => $p->plan_id, 'plan_name' => $p->plan_name ?? null, 'mailboxes_included' => (int) $p->mailboxes_included, 'domains_included' => (int) $p->domains_included,
            'storage_per_mailbox_mb' => (int) $p->storage_per_mailbox_mb, 'max_mailbox_quota_mb' => (int) $p->max_mailbox_quota_mb, 'storage_pool_mb' => (int) $p->storage_pool_mb,
            'send_limit_per_hour' => (int) $p->send_limit_per_hour, 'features' => json_decode((string) $p->features, true), 'active' => (bool) $p->active,
            'services' => $p->plan_id ? DB::table('services')->where('plan_id', $p->plan_id)->count() : 0];
    }

    /** @return array<string, mixed> */
    private function packageInput(Request $request, ?object $existing): array
    {
        $req = $existing ? 'sometimes' : 'required';
        $d = $request->validate(['name' => [$req, 'string', 'max:120'], 'plan_id' => ['sometimes', 'nullable', 'string', 'size:26', Rule::exists('plans', 'id'), Rule::unique('email_packages', 'plan_id')->ignore($existing?->id)],
            'mailboxes_included' => [$req, 'integer', 'min:1', 'max:100000'], 'domains_included' => ['sometimes', 'integer', 'min:1', 'max:1000'], 'storage_per_mailbox_mb' => [$req, 'integer', 'min:100', 'max:1048576'],
            'max_mailbox_quota_mb' => [$req, 'integer', 'min:100', 'max:1048576'], 'storage_pool_mb' => [$req, 'integer', 'min:100', 'max:104857600'], 'send_limit_per_hour' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'features' => ['sometimes', 'array'], 'active' => ['sometimes', 'boolean']]);
        $m = $d + ($existing ? (array) $existing : []);
        if ((int) $m['max_mailbox_quota_mb'] < (int) $m['storage_per_mailbox_mb'] || (int) $m['storage_pool_mb'] < (int) $m['storage_per_mailbox_mb']) {
            throw ApiException::make('validation.failed', 'The largest mailbox and the storage pool must each be at least the default mailbox size.', 422, ['errors' => ['storage_pool_mb' => ['Pool and maximum must be at least the default mailbox size.']]]);
        }
        if (isset($d['features'])) {
            $d['features'] = json_encode($d['features']);
        }

        return $d;
    }

    /** @return array<string, mixed> */
    private function domainRow(object $d): array
    {
        return ['id' => $d->id, 'domain' => $d->domain, 'organization_id' => $d->organization_id, 'organization_name' => $d->organization_name ?? null, 'service_id' => $d->service_id, 'status' => $d->status, 'ownership' => $d->ownership_status,
            'provider_state' => $d->provider_state, 'account' => $d->account_label ?? null, 'dns_status' => ['spf' => $d->spf_status, 'dkim' => $d->dkim_status, 'dmarc' => $d->dmarc_status, 'mx' => $d->mx_status], 'dns_checked_at' => $d->dns_checked_at,
            'provider_synced_at' => $d->provider_synced_at, 'queue_size' => $d->queue_size, 'quarantine_count' => $d->quarantine_count, 'mailboxes' => DB::table('mailboxes')->where('mail_domain_id', $d->id)->count()];
    }

    /** @return array<string, mixed> */
    private function boxRow(object $b, object $d): array
    {
        return ['id' => $b->id, 'address' => $b->local_part.'@'.$d->domain, 'status' => $b->status, 'quota_mb' => (int) $b->quota_mb, 'used_mb' => $b->used_bytes === null ? null : (int) round(((int) $b->used_bytes) / 1048576),
            'usage_synced_at' => $b->usage_synced_at, 'error' => $b->error, 'password_changed_at' => $b->password_changed_at];
    }

    /** @return array<string, mixed> */
    private function operation(object $o): array
    {
        return ['id' => $o->id, 'mail_domain_id' => $o->mail_domain_id, 'mailbox_id' => $o->mailbox_id, 'subject' => $o->subject, 'action' => $o->action, 'status' => $o->status, 'phase' => $o->phase, 'attempts' => (int) $o->attempts,
            'polls' => (int) $o->polls, 'error' => $o->error, 'error_kind' => $o->error_kind, 'next_attempt_at' => $o->next_attempt_at, 'created_at' => $o->created_at, 'finished_at' => $o->finished_at];
    }
}
