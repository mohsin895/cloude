<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Hosting\Models\HostingAccount;
use App\Modules\Hosting\Models\HostingOperation;
use App\Modules\Hosting\Models\HostingServer;
use App\Modules\Hosting\Panels\AccountRef;
use App\Modules\Hosting\Panels\PanelFactory;
use App\Modules\Hosting\Services\HostingOperations;
use App\Modules\Hosting\Services\HostingProvisioningAdapter;
use App\Modules\Hosting\Services\HostingReader;
use App\Modules\Hosting\Services\HostingRules;
use App\Modules\Hosting\Services\Passwords;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The customer hosting dashboard: /organizations/{organization}/hosting/{account}/...
 * Reads (databases, FTP, DNS, backups, reseller accounts) are live from the panel. Changes are queued
 * operations returned with 202 and visible under /operations; they need services.manage and an
 * Idempotency-Key, so a double submit never creates two databases.
 */
final class PortalHostingController
{
    public function __construct(private readonly HostingOperations $ops, private readonly HostingReader $reader) {}

    public function index(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $rows = HostingAccount::query()->where('organization_id', $ctx->organization->id)->whereNotNull('service_id')->whereNot('status', 'terminated')->orderBy('primary_domain')->get();

        return ApiResponse::ok($rows->map(fn (HostingAccount $a) => $this->reader->account($a))->all());
    }

    public function show(Request $request, string $organization, string $account): JsonResponse
    {
        [$ctx, $a] = $this->account($request, $account, 'services.view');

        return ApiResponse::ok($this->reader->account($a) + ['can_manage' => $ctx->can('services.manage')]);
    }

    public function operations(Request $request, string $organization, string $account): JsonResponse
    {
        [, $a] = $this->account($request, $account, 'services.view');
        $ops = HostingOperation::query()->where('hosting_account_id', $a->id)->orderByDesc('created_at')->limit(50)->get();

        return ApiResponse::ok($ops->map(fn (HostingOperation $o) => $this->reader->operation($o))->all());
    }

    public function databases(Request $request, string $organization, string $account): JsonResponse
    {
        [, $a, $server] = $this->live($request, $account, 'databases', 'services.view');
        $panel = PanelFactory::for($server);

        return ApiResponse::ok(HostingReader::live(fn () => $panel->listDatabases(AccountRef::of($a))), ['prefix' => $panel->databasePrefix(AccountRef::of($a)), 'limit' => $a->limits['databases'] ?? null]);
    }

    public function createDatabase(Request $request, string $organization, string $account): JsonResponse
    {
        [$ctx, $a, $server] = $this->live($request, $account, 'databases', 'services.manage');
        $data = $request->validate(['name' => HostingRules::dbSuffix(), 'user' => ['nullable', 'string', 'regex:/^[a-z0-9_]{1,16}$/'], 'password' => HostingRules::password()]);
        $panel = PanelFactory::for($server);
        $ref = AccountRef::of($a);
        $prefix = $panel->databasePrefix($ref);
        if (isset($a->limits['databases']) && count(HostingReader::live(fn () => $panel->listDatabases($ref))) >= (int) $a->limits['databases']) {
            throw ApiException::make('hosting.limit', 'Your plan’s database limit is reached.', 409);
        }
        $name = $prefix.$data['name'];
        $user = $prefix.($data['user'] ?? $data['name']);

        return $this->queued($ctx, $a, $server, 'db_create', ['name' => $name, 'user' => $user], ['password' => $data['password']], $request);
    }

    public function deleteDatabase(Request $request, string $organization, string $account, string $name): JsonResponse
    {
        [$ctx, $a, $server] = $this->live($request, $account, 'databases', 'services.manage');
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Confirm that the database and its data should be deleted.']);
        $panel = PanelFactory::for($server);
        $db = collect(HostingReader::live(fn () => $panel->listDatabases(AccountRef::of($a))))->firstWhere('name', $name) ?? throw ApiException::make('hosting.not_found', 'Database not found.', 404);

        return $this->queued($ctx, $a, $server, 'db_delete', ['name' => $db['name'], 'user' => count($db['users']) === 1 ? $db['users'][0] : null], [], $request);
    }

    public function ftp(Request $request, string $organization, string $account): JsonResponse
    {
        [, $a, $server] = $this->live($request, $account, 'ftp', 'services.view');

        return ApiResponse::ok(HostingReader::live(fn () => PanelFactory::for($server)->listFtp(AccountRef::of($a))), ['limit' => $a->limits['ftp_accounts'] ?? null, 'domain' => $a->primary_domain]);
    }

    public function createFtp(Request $request, string $organization, string $account): JsonResponse
    {
        [$ctx, $a, $server] = $this->live($request, $account, 'ftp', 'services.manage');
        $data = $request->validate(['login' => HostingRules::ftpLogin(), 'password' => HostingRules::password(), 'directory' => HostingRules::directory(),
            'quota_mb' => ['nullable', 'integer', 'min:0', 'max:10000000']]);
        if (isset($a->limits['ftp_accounts']) && count(HostingReader::live(fn () => PanelFactory::for($server)->listFtp(AccountRef::of($a)))) >= (int) $a->limits['ftp_accounts']) {
            throw ApiException::make('hosting.limit', 'Your plan’s FTP account limit is reached.', 409);
        }

        return $this->queued($ctx, $a, $server, 'ftp_create', ['login' => $data['login'], 'directory' => $data['directory'] ?? 'public_html', 'quota_mb' => $data['quota_mb'] ?? null],
            ['password' => $data['password']], $request);
    }

    public function deleteFtp(Request $request, string $organization, string $account, string $login): JsonResponse
    {
        [$ctx, $a, $server] = $this->live($request, $account, 'ftp', 'services.manage');
        $found = collect(HostingReader::live(fn () => PanelFactory::for($server)->listFtp(AccountRef::of($a))))->first(fn ($f) => $f['login'] === $login || explode('@', $f['login'])[0] === $login);
        if (! $found) {
            throw ApiException::make('hosting.not_found', 'FTP account not found.', 404);
        }

        return $this->queued($ctx, $a, $server, 'ftp_delete', ['login' => $found['login']], [], $request);
    }

    public function dns(Request $request, string $organization, string $account): JsonResponse
    {
        [, $a, $server] = $this->live($request, $account, 'dns', 'services.view');
        $domain = HostingRules::ownDomain((string) ($request->query('domain') ?: $a->primary_domain), $a->primary_domain);

        return ApiResponse::ok(HostingReader::live(fn () => PanelFactory::for($server)->listDns(AccountRef::of($a), $domain)), ['domain' => $domain, 'types' => HostingRules::DNS_TYPES]);
    }

    public function addDns(Request $request, string $organization, string $account): JsonResponse
    {
        [$ctx, $a, $server] = $this->live($request, $account, 'dns', 'services.manage');
        $data = $request->validate(['domain' => ['nullable', 'string', 'max:253']] + HostingRules::dnsRecord());
        $domain = HostingRules::ownDomain((string) ($data['domain'] ?? $a->primary_domain), $a->primary_domain);
        $record = ['type' => strtoupper($data['type']), 'name' => strtolower($data['name']), 'value' => $data['value'], 'ttl' => (int) ($data['ttl'] ?? 3600),
            'priority' => isset($data['priority']) ? (int) $data['priority'] : null];

        return $this->queued($ctx, $a, $server, 'dns_add', ['domain' => $domain, 'record' => $record], [], $request);
    }

    public function deleteDns(Request $request, string $organization, string $account): JsonResponse
    {
        [$ctx, $a, $server] = $this->live($request, $account, 'dns', 'services.manage');
        $data = $request->validate(['domain' => ['nullable', 'string', 'max:253'], 'id' => ['required', 'string', 'max:500']]);
        $domain = HostingRules::ownDomain((string) ($data['domain'] ?? $a->primary_domain), $a->primary_domain);
        $record = collect(HostingReader::live(fn () => PanelFactory::for($server)->listDns(AccountRef::of($a), $domain)))->firstWhere('id', $data['id'])
            ?? throw ApiException::make('hosting.not_found', 'That record no longer exists. Reload the zone.', 404);

        return $this->queued($ctx, $a, $server, 'dns_delete', ['domain' => $domain, 'record' => $record], [], $request);
    }

    public function installSsl(Request $request, string $organization, string $account): JsonResponse
    {
        [$ctx, $a, $server] = $this->live($request, $account, 'ssl_install', 'services.manage');
        $data = $request->validate(['domain' => ['required', 'string', 'max:253'], 'certificate' => ['required', 'string', 'max:20000'], 'private_key' => ['required', 'string', 'max:20000'],
            'ca_bundle' => ['nullable', 'string', 'max:40000']]);
        $domain = HostingRules::ownDomain($data['domain'], $a->primary_domain);
        HostingRules::certificate($domain, $data['certificate'], $data['private_key']);

        return $this->queued($ctx, $a, $server, 'ssl_install', ['domain' => $domain], array_filter(['certificate' => $data['certificate'], 'private_key' => $data['private_key'],
            'ca_bundle' => $data['ca_bundle'] ?? null]), $request);
    }

    public function autoSsl(Request $request, string $organization, string $account): JsonResponse
    {
        [$ctx, $a, $server] = $this->live($request, $account, 'autossl', 'services.manage');

        return $this->queued($ctx, $a, $server, 'autossl', [], [], $request);
    }

    public function backups(Request $request, string $organization, string $account): JsonResponse
    {
        [, $a, $server] = $this->live($request, $account, 'backups', 'services.view');

        return ApiResponse::ok(HostingReader::live(fn () => PanelFactory::for($server)->listBackups(AccountRef::of($a))));
    }

    public function createBackup(Request $request, string $organization, string $account): JsonResponse
    {
        [$ctx, $a, $server] = $this->live($request, $account, 'backups', 'services.manage');
        if (RateLimiter::tooManyAttempts('hosting-backup:'.$a->id, 2)) {
            throw ApiException::make('rate_limited', 'A backup was started recently. Try again later.', 429);
        }
        RateLimiter::hit('hosting-backup:'.$a->id, 6 * 3600);

        return $this->queued($ctx, $a, $server, 'backup_create', [], [], $request);
    }

    public function password(Request $request, string $organization, string $account): JsonResponse
    {
        [$ctx, $a, $server] = $this->live($request, $account, 'password', 'services.manage');
        $data = $request->validate(['password' => HostingRules::password()]);

        return $this->queued($ctx, $a, $server, 'password', [], ['password' => $data['password']], $request);
    }

    public function sso(Request $request, string $organization, string $account): JsonResponse
    {
        [, $a, $server] = $this->live($request, $account, 'sso', 'services.manage');
        $url = HostingReader::live(fn () => PanelFactory::for($server)->loginUrl(AccountRef::of($a)));

        return $url ? ApiResponse::ok(['url' => $url]) : throw ApiException::make('hosting.sso_unavailable', 'The panel did not return a sign-in link.', 502);
    }

    public function refresh(Request $request, string $organization, string $account): JsonResponse
    {
        [$ctx, $a, $server] = $this->live($request, $account, null, 'services.view');
        $op = $this->ops->enqueue($server, $a, 'sync', ['trigger' => 'customer'], [], "sync:{$a->id}:".now()->format('YmdHi'), $this->user($request));

        return ApiResponse::accepted($this->reader->operation($op));
    }

    // ---- Reseller ---------------------------------------------------------------------------------

    public function subAccounts(Request $request, string $organization, string $account): JsonResponse
    {
        [, $a] = $this->reseller($request, $account, 'services.view');
        $rows = HostingAccount::query()->where('parent_account_id', $a->id)->whereNot('status', 'terminated')->orderBy('primary_domain')->get();

        return ApiResponse::ok($rows->map(fn (HostingAccount $s) => $this->reader->account($s))->all(), ['limit' => $a->limits['max_accounts'] ?? null]);
    }

    public function createSubAccount(Request $request, string $organization, string $account): JsonResponse
    {
        [$ctx, $a, $server] = $this->reseller($request, $account, 'services.manage');
        $data = $request->validate(['domain' => HostingRules::domain(), 'email' => ['required', 'email:rfc', 'max:191'], 'package' => HostingRules::packageName()]);
        $limit = $a->limits['max_accounts'] ?? null;
        if ($limit !== null && HostingAccount::query()->where('parent_account_id', $a->id)->whereNotIn('status', ['terminated', 'failed'])->count() >= (int) $limit) {
            throw ApiException::make('hosting.limit', 'Your reseller plan’s account limit is reached.', 409);
        }
        $domain = strtolower($data['domain']);
        if (HostingAccount::query()->where(['hosting_server_id' => $server->id, 'primary_domain' => $domain])->whereNotIn('status', ['terminated', 'failed'])->exists()) {
            throw ApiException::make('hosting.domain_taken', "{$domain} is already hosted on this server.", 409);
        }

        return DB::transaction(function () use ($ctx, $a, $server, $data, $domain, $request) {
            $sub = HostingAccount::query()->create(['organization_id' => $ctx->organization->id, 'hosting_server_id' => $server->id, 'parent_account_id' => $a->id, 'panel' => $server->panel,
                'status' => 'provisioning', 'panel_username' => HostingProvisioningAdapter::username($domain, $server), 'primary_domain' => $domain,
                'package_ref' => $data['package'], 'contact_email' => $data['email']]);
            $op = $this->ops->enqueue($server, $sub, 'create', ['username' => $sub->panel_username, 'domain' => $domain, 'email' => $data['email'], 'package' => $data['package'],
                'owner' => $a->panel_username, 'ip' => $server->shared_ip], ['password' => Passwords::generate()], 'portal:'.$sub->id.':create', $this->user($request));

            return ApiResponse::accepted(['account' => $this->reader->account($sub), 'operation' => $this->reader->operation($op)]);
        });
    }

    public function subAccountAction(Request $request, string $organization, string $account, string $sub, string $action): JsonResponse
    {
        [$ctx, $a, $server] = $this->reseller($request, $account, 'services.manage');
        $child = HostingAccount::query()->where(['parent_account_id' => $a->id, 'id' => $sub])->first() ?? throw ApiException::make('hosting.not_found', 'Account not found.', 404);
        $allowed = ['suspend' => ['active'], 'unsuspend' => ['suspended'], 'terminate' => ['active', 'suspended']];
        if (! isset($allowed[$action]) || ! in_array($child->status, $allowed[$action], true)) {
            throw ApiException::make('hosting.state', 'That action is not possible for this account now.', 409);
        }
        if ($action === 'terminate') {
            $request->validate(['confirm' => ['accepted'], 'domain' => ['required', 'in:'.$child->primary_domain]],
                ['confirm.accepted' => 'Confirm that the account and all its data will be deleted.', 'domain.in' => 'Type the account’s domain to confirm.']);
        }

        return $this->queued($ctx, $child, $server, $action, ['reason' => 'Requested by the reseller'], [], $request);
    }

    // ---- Helpers ----------------------------------------------------------------------------------

    /** @return array{0: OrganizationContext, 1: HostingAccount} */
    private function account(Request $request, string $id, string $permission): array
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize($permission);
        $a = preg_match('/^[0-9a-z]{26}$/', $id) ? HostingAccount::query()->where(['organization_id' => $ctx->organization->id, 'id' => $id])->whereNotNull('service_id')->first() : null;

        return [$ctx, $a ?? throw ApiException::make('hosting.not_found', 'Hosting account not found.', 404)];
    }

    /** @return array{0: OrganizationContext, 1: HostingAccount, 2: HostingServer} */
    private function live(Request $request, string $id, ?string $feature, string $permission): array
    {
        [$ctx, $a] = $this->account($request, $id, $permission);
        if (! $a->managed()) {
            throw ApiException::make('hosting.unmanaged', 'This account is not connected to a control panel server.', 409);
        }
        $writes = $permission === 'services.manage';
        if ($a->status !== 'active' && ! ($a->status === 'suspended' && ! $writes)) {
            throw ApiException::make('hosting.state', $a->status === 'suspended' ? 'This account is suspended.' : 'This account is not active yet.', 409);
        }
        $server = HostingServer::query()->findOrFail($a->hosting_server_id);
        if ($feature && ! (HostingReader::capabilities($server)[$feature] ?? false)) {
            throw ApiException::make('hosting.unsupported', 'This feature is not available for your hosting account’s control panel.', 409);
        }

        return [$ctx, $a, $server];
    }

    /** @return array{0: OrganizationContext, 1: HostingAccount, 2: HostingServer} */
    private function reseller(Request $request, string $id, string $permission): array
    {
        [$ctx, $a, $server] = $this->live($request, $id, 'reseller', $permission === 'services.manage' ? 'services.manage' : 'services.view');
        if (! $a->is_reseller) {
            throw ApiException::make('hosting.not_reseller', 'This is not a reseller account.', 409);
        }

        return [$ctx, $a, $server];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $secrets
     */
    private function queued(OrganizationContext $ctx, HostingAccount $a, HostingServer $server, string $action, array $params, array $secrets, Request $request): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key');
        $op = $this->ops->enqueue($server, $a, $action, $params, $secrets, "portal:{$a->id}:{$action}:".hash('sha256', $key), $this->user($request));

        return ApiResponse::accepted($this->reader->operation($op));
    }

    private function user(Request $request): User
    {
        /** @var User $u */
        $u = $request->user();

        return $u;
    }
}
