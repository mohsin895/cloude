<?php

declare(strict_types=1);

use App\Modules\Hosting\Panels\AccountRef;
use App\Modules\Hosting\Panels\AccountSpec;
use App\Modules\Hosting\Panels\CpanelAdapter;
use App\Modules\Hosting\Panels\DirectAdminAdapter;
use App\Modules\Hosting\Panels\PanelException;
use App\Modules\Hosting\Panels\PleskAdapter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * Contract tests: each adapter against the request and response formats in the panel's documentation
 * (WHM API 1 / UAPI, Plesk REST API v2, DirectAdmin CMD_API). They prove what we send and how we read
 * answers. They are not a substitute for a test against a live server (see the server "Test" button).
 */

function whmOk(array $data = []): array
{
    return ['metadata' => ['result' => 1, 'reason' => 'OK', 'version' => 1], 'data' => $data];
}

function uapiOk(mixed $data = null): array
{
    return whmOk(['uapi' => ['status' => 1, 'errors' => null, 'data' => $data, 'messages' => null]]);
}

/** Decodes a form body without PHP's parse_str renaming "cpanel.user" to "cpanel_user". */
function sentForm(Request $r): array
{
    $out = [];
    foreach (array_filter(explode('&', $r->body())) as $pair) {
        [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
        $out[urldecode($k)] = urldecode($v);
    }

    return $out;
}

describe('cPanel / WHM', function () {
    beforeEach(function () {
        $this->server = hostServer('cpanel', ['hostname' => 'whm.example.test', 'credentials' => 'WHMTOKEN123']);
        $this->cp = new CpanelAdapter($this->server);
    });

    it('creates an account with createacct, POSTing the password in the body with a WHM token', function () {
        Http::fake(['whm.example.test:2087/json-api/createacct*' => Http::response(whmOk(['acct' => []])), 'whm.example.test:2087/*' => Http::response(whmOk())]);
        $this->cp->createAccount(new AccountSpec('rahmanxy', 'rahman.com', 'a@rahman.com', 'S3cret-Pass-123', 'nelsis_plus', ip: '192.0.2.10'));

        Http::assertSent(function (Request $r) {
            $f = sentForm($r);

            return $r->method() === 'POST' && str_starts_with($r->url(), 'https://whm.example.test:2087/json-api/createacct?api.version=1')
                && $r->header('Authorization')[0] === 'whm root:WHMTOKEN123' && ! str_contains($r->url(), 'S3cret')
                && $f === ['username' => 'rahmanxy', 'domain' => 'rahman.com', 'plan' => 'nelsis_plus', 'contactemail' => 'a@rahman.com', 'password' => 'S3cret-Pass-123', 'ip' => '192.0.2.10'];
        });
        $log = DB::table('hosting_operation_logs')->where('url', 'like', '/json-api/createacct%')->first();
        expect($log->request_excerpt)->toContain('[redacted]')->not->toContain('S3cret')->and($log->status_code)->toBe(200);
    });

    it('sets up a reseller with its account limit after creating it', function () {
        Http::fake(['*' => Http::response(whmOk())]);
        $this->cp->createAccount(new AccountSpec('resellab', 'r.com', 'a@r.com', 'S3cret-Pass-123', 'reseller_pkg', ['max_accounts' => 25], true));
        $calls = collect(Http::recorded())->map(fn ($p) => [parse_url($p[0]->url(), PHP_URL_PATH), sentForm($p[0])]);
        expect($calls->pluck(0)->all())->toBe(['/json-api/createacct', '/json-api/setupreseller', '/json-api/setresellerlimits'])
            ->and($calls[2][1])->toMatchArray(['user' => 'resellab', 'enable_account_limit' => '1', 'account_limit' => '25']);
    });

    it('reads accountsummary, and treats a missing account as absent', function () {
        Http::fakeSequence('whm.example.test:2087/*')
            ->push(whmOk(['acct' => [['user' => 'rahmanxy', 'domain' => 'rahman.com', 'plan' => 'nelsis_plus', 'suspended' => 1, 'diskused' => '512M', 'disklimit' => '10240M']]]))
            ->push(['metadata' => ['result' => 0, 'reason' => 'Account "ghost" does not exist.'], 'data' => null]);
        expect($this->cp->accountInfo(new AccountRef('rahmanxy', 'rahman.com')))->toBe(['suspended' => true, 'package' => 'nelsis_plus', 'domain' => 'rahman.com'])
            ->and($this->cp->accountInfo(new AccountRef('ghost', 'g.com')))->toBeNull();
    });

    it('maps WHM failures: metadata.result 0 is permanent, 401 is configuration, 503 and network errors are transient', function () {
        Http::fakeSequence('whm.example.test:2087/*')
            ->push(['metadata' => ['result' => 0, 'reason' => 'Sorry, a group for that username already exists.']])
            ->push('Unauthorized', 401)
            ->push('busy', 503);
        $kind = function (callable $f) {
            try {
                $f();
            } catch (PanelException $e) {
                return [$e->kind, $e->getMessage()];
            }

            return null;
        };
        $ref = new AccountRef('rahmanxy', 'rahman.com');
        expect($kind(fn () => $this->cp->suspend($ref, 'x')))->toBe(['permanent', 'cPanel: Sorry, a group for that username already exists.'])
            ->and($kind(fn () => $this->cp->suspend($ref, 'x'))[0])->toBe('config')
            ->and($kind(fn () => $this->cp->suspend($ref, 'x'))[0])->toBe('transient');
    });

    it('treats a network failure as transient and logs it', function () {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));
        try {
            $this->cp->unsuspend(new AccountRef('rahmanxy', 'rahman.com'));
            $this->fail('expected an exception');
        } catch (PanelException $e) {
            expect($e->kind)->toBe('transient');
        }
        expect(DB::table('hosting_operation_logs')->whereNull('status_code')->value('error'))->toContain('Connection failed');
    });

    it('calls UAPI through uapi_cpanel for databases and reads data.uapi errors', function () {
        Http::fakeSequence('whm.example.test:2087/*')
            ->push(uapiOk([]))->push(uapiOk([]))->push(uapiOk([]))
            ->push(whmOk(['uapi' => ['status' => 0, 'errors' => ['The database “rahmanxy_shop” already exists.'], 'data' => null]]));
        $ref = new AccountRef('rahmanxy', 'rahman.com');
        $this->cp->createDatabase($ref, 'rahmanxy_shop', 'rahmanxy_shop', 'Db-Pass-12345');
        $first = Http::recorded()[0][0];
        expect(sentForm($first))->toMatchArray(['cpanel.user' => 'rahmanxy', 'cpanel.module' => 'Mysql', 'cpanel.function' => 'create_database', 'name' => 'rahmanxy_shop'])
            ->and(collect(Http::recorded())->map(fn ($p) => sentForm($p[0])['cpanel.function'])->all())->toBe(['create_database', 'create_user', 'set_privileges_on_database']);
        expect(fn () => $this->cp->createDatabase($ref, 'rahmanxy_shop', 'u', 'p'))->toThrow(PanelException::class, 'already exists');
        expect(DB::table('hosting_operation_logs')->pluck('request_excerpt')->implode(' '))->not->toContain('Db-Pass-12345');
    });

    it('lists and edits DNS with dumpzone/addzonerecord/removezonerecord', function () {
        Http::fakeSequence('whm.example.test:2087/*')
            ->push(whmOk(['zone' => [['record' => [
                ['Line' => 1, 'type' => 'SOA', 'name' => 'rahman.com.'], ['Line' => 9, 'type' => 'A', 'name' => 'www.rahman.com.', 'address' => '203.0.113.7', 'ttl' => 600],
                ['Line' => 10, 'type' => 'MX', 'name' => 'rahman.com.', 'exchange' => 'mail.rahman.com', 'preference' => 5, 'ttl' => 3600],
            ]]]]))->push(whmOk())->push(whmOk());
        $ref = new AccountRef('rahmanxy', 'rahman.com');
        expect($this->cp->listDns($ref, 'rahman.com'))->toBe([
            ['id' => '9', 'type' => 'A', 'name' => 'www.rahman.com', 'value' => '203.0.113.7', 'ttl' => 600, 'priority' => null],
            ['id' => '10', 'type' => 'MX', 'name' => 'rahman.com', 'value' => 'mail.rahman.com', 'ttl' => 3600, 'priority' => 5],
        ]);
        $this->cp->addDnsRecord($ref, 'rahman.com', ['type' => 'TXT', 'name' => '@', 'value' => 'v=spf1 -all', 'ttl' => 3600, 'priority' => null]);
        $this->cp->deleteDnsRecord($ref, 'rahman.com', ['id' => '9', 'type' => 'A', 'name' => 'www', 'value' => '203.0.113.7']);
        expect(sentForm(Http::recorded()[1][0]))->toMatchArray(['domain' => 'rahman.com', 'name' => 'rahman.com.', 'type' => 'TXT', 'txtdata' => 'v=spf1 -all'])
            ->and(sentForm(Http::recorded()[2][0]))->toBe(['zone' => 'rahman.com', 'line' => '9']);
    });

    it('returns a one-time cPanel login link only when it is https', function () {
        Http::fakeSequence('whm.example.test:2087/*')->push(whmOk(['url' => 'https://whm.example.test:2083/cpsess1/login/?session=abc']))->push(whmOk(['url' => 'http://evil']));
        $ref = new AccountRef('rahmanxy', 'rahman.com');
        expect($this->cp->loginUrl($ref))->toStartWith('https://whm.example.test:2083/')->and($this->cp->loginUrl($ref))->toBeNull();
    });
});

describe('Plesk', function () {
    beforeEach(function () {
        $this->server = hostServer('plesk', ['hostname' => 'plesk.example.test', 'credentials' => 'PLESK-KEY-1']);
        $this->plesk = new PleskAdapter($this->server);
    });

    it('creates a customer then a subscription with the service plan, using X-API-Key', function () {
        Http::fake([
            'plesk.example.test:8443/api/v2/clients' => Http::response(['id' => 12, 'guid' => 'g1']),
            'plesk.example.test:8443/api/v2/domains' => Http::response(['id' => 34, 'guid' => 'g2']),
        ]);
        $r = $this->plesk->createAccount(new AccountSpec('rahmanxy', 'rahman.com', 'a@rahman.com', 'S3cret-Pass-123', 'Business'));
        expect($r['panel_ref'])->toBe('client:12;domain:34');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://plesk.example.test:8443/api/v2/domains' && $r->header('X-API-Key')[0] === 'PLESK-KEY-1'
            && $r['plan'] === ['name' => 'Business'] && $r['owner_client'] === ['login' => 'rahmanxy'] && $r['hosting_type'] === 'virtual');
        expect(DB::table('hosting_operation_logs')->pluck('request_excerpt')->implode(' '))->not->toContain('S3cret');
    });

    it('removes the empty customer if the subscription cannot be created', function () {
        Http::fake([
            'plesk.example.test:8443/api/v2/clients' => Http::response(['id' => 12]),
            'plesk.example.test:8443/api/v2/domains' => Http::response(['code' => 1007, 'message' => 'Domain rahman.com already exists.'], 400),
            'plesk.example.test:8443/api/v2/clients/12' => Http::response([], 200),
        ]);
        expect(fn () => $this->plesk->createAccount(new AccountSpec('rahmanxy', 'rahman.com', 'a@rahman.com', 'S3cret-Pass-123', 'Business')))
            ->toThrow(PanelException::class, 'already exists');
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/api/v2/clients/12'));
    });

    it('suspends through the documented CLI bridge with an argument list, and reports CLI errors', function () {
        Http::fakeSequence('plesk.example.test:8443/*')->push(['code' => 0, 'stdout' => 'SUCCESS', 'stderr' => ''])->push(['code' => 1, 'stdout' => '', 'stderr' => 'Unable to find domain']);
        $ref = new AccountRef('rahmanxy', 'rahman.com', 'client:12;domain:34');
        $this->plesk->suspend($ref, 'overdue');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/v2/cli/subscription/call') && $r['params'] === ['--webspace-off', 'rahman.com']);
        expect(fn () => $this->plesk->unsuspend($ref))->toThrow(PanelException::class, 'Unable to find domain');
    });

    it('says plainly what it does not support', function () {
        expect($this->plesk->capabilities())->toMatchArray(['usage' => false, 'backups' => false, 'ssl_install' => false, 'databases' => true, 'dns' => true])
            ->and(fn () => $this->plesk->usage(new AccountRef('a', 'b')))->toThrow(PanelException::class, 'not available');
    });
});

describe('DirectAdmin', function () {
    beforeEach(function () {
        $this->server = hostServer('directadmin', ['hostname' => 'da.example.test', 'username' => 'admin', 'credentials' => 'LOGINKEY99']);
        $this->da = new DirectAdminAdapter($this->server);
    });

    it('creates a user with CMD_API_ACCOUNT_USER and basic auth', function () {
        Http::fake(['da.example.test:2222/CMD_API_ACCOUNT_USER' => Http::response('error=0&text=User%20created&details=')]);
        $this->da->createAccount(new AccountSpec('rahmanxy', 'rahman.com', 'a@rahman.com', 'S3cret-Pass-123', 'basic'));
        Http::assertSent(function (Request $r) {
            $f = sentForm($r);

            return $r->header('Authorization')[0] === 'Basic '.base64_encode('admin:LOGINKEY99') && $f['action'] === 'create' && $f['add'] === 'Submit'
                && $f['passwd'] === 'S3cret-Pass-123' && $f['passwd2'] === 'S3cret-Pass-123' && $f['package'] === 'basic' && $f['notify'] === 'no';
        });
    });

    it('reads error=1 as a refusal and an HTML page as a configuration problem', function () {
        Http::fakeSequence('da.example.test:2222/*')->push('error=1&text=Cannot%20create%20user&details=That%20domain%20already%20exists')->push('<html><body>Login</body></html>');
        $spec = new AccountSpec('rahmanxy', 'rahman.com', 'a@rahman.com', 'S3cret-Pass-123', 'basic');
        expect(fn () => $this->da->createAccount($spec))->toThrow(PanelException::class, 'That domain already exists');
        try {
            $this->da->createAccount($spec);
        } catch (PanelException $e) {
            expect($e->kind)->toBe('config');
        }
    });

    it('suspends only when not already suspended (the command toggles) and confirms afterwards', function () {
        Http::fakeSequence('da.example.test:2222/*')
            ->push('suspended=no&package=basic&domain=rahman.com&username=rahmanxy')   // before
            ->push('', 302, ['Location' => '/CMD_SELECT_USERS'])                       // the select command redirects on success
            ->push('suspended=yes&package=basic&domain=rahman.com&username=rahmanxy')  // after
            ->push('suspended=yes&package=basic&domain=rahman.com&username=rahmanxy'); // second suspend: already suspended
        $ref = new AccountRef('rahmanxy', 'rahman.com');
        $this->da->suspend($ref, 'x');
        $this->da->suspend($ref, 'x');
        $paths = collect(Http::recorded())->map(fn ($p) => parse_url($p[0]->url(), PHP_URL_PATH))->all();
        expect($paths)->toBe(['/CMD_API_SHOW_USER_CONFIG', '/CMD_API_SELECT_USERS', '/CMD_API_SHOW_USER_CONFIG', '/CMD_API_SHOW_USER_CONFIG'])
            ->and(sentForm(Http::recorded()[1][0]))->toMatchArray(['suspend' => 'Suspend', 'select0' => 'rahmanxy']);
    });

    it('treats a redirect to the login page as a credentials problem', function () {
        Http::fake(['da.example.test:2222/*' => Http::response('', 302, ['Location' => '/CMD_LOGIN'])]);
        try {
            $this->da->terminate(new AccountRef('rahmanxy', 'rahman.com'));
            $this->fail('expected an exception');
        } catch (PanelException $e) {
            expect($e->kind)->toBe('config');
        }
    });

    it('acts as the user with "admin|user" for databases and strips the prefix DirectAdmin adds itself', function () {
        Http::fake(['da.example.test:2222/CMD_API_DATABASES' => Http::response('error=0&text=Database%20Created')]);
        $this->da->createDatabase(new AccountRef('rahmanxy', 'rahman.com'), 'rahmanxy_shop', 'rahmanxy_shop', 'Db-Pass-12345');
        Http::assertSent(fn (Request $r) => $r->header('Authorization')[0] === 'Basic '.base64_encode('admin|rahmanxy:LOGINKEY99')
            && sentForm($r)['name'] === 'shop' && sentForm($r)['user'] === 'shop');
    });

    it('parses usage and the zone file', function () {
        Http::fakeSequence('da.example.test:2222/*')
            ->push('quota=812.5&bandwidth=1024&mysql=3&ftp=1&nemails=4')->push('quota=10000&bandwidth=unlimited&suspended=no')
            ->push("rahman.com.\t14400\tIN\tA\t203.0.113.7\nwww\t14400\tIN\tCNAME\trahman.com.\nrahman.com.\t14400\tIN\tMX\t10 mail.rahman.com.\n");
        $ref = new AccountRef('rahmanxy', 'rahman.com');
        expect($this->da->usage($ref))->toMatchArray(['disk_mb' => 812.5, 'disk_limit_mb' => 10000.0, 'bandwidth_mb' => 1024.0, 'bandwidth_limit_mb' => null, 'databases' => 3, 'email_accounts' => 4]);
        $zone = $this->da->listDns($ref, 'rahman.com');
        expect(collect($zone)->map(fn ($r) => [$r['type'], $r['name'], $r['value'], $r['priority']])->all())->toBe([
            ['A', '@', '203.0.113.7', null], ['CNAME', 'www', 'rahman.com', null], ['MX', '@', 'mail.rahman.com', 10],
        ]);
    });
});
