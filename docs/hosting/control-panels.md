# Hosting control panels and automation (Phase 09)

NELSIS CLOUD creates and manages hosting accounts on **cPanel & WHM**, **Plesk** and **DirectAdmin**
servers.

- Customers manage databases, FTP, DNS, SSL, backups, their panel password and (for resellers) client
  accounts from the hosting dashboard at `/account/hosting/<id>`.
- Staff manage servers, packages, accounts, the retry queue, webhooks and server moves at
  `/admin/hosting`.
- Code: `apps/api/app/Modules/Hosting`.

## The rule this phase is built around

**An account is shown as active only after the panel has confirmed it.** After every create, the
account is read back through the panel API. In detail:

- The order item, the service and the subscription become active only when the account is confirmed
  this way.
- A refusal, an error, or a panel that answers "OK" but does not list the account leaves the service
  `failed` (or retrying). The customer sees a plain message; staff see the panel's own reason.
- Suspension, reactivation and termination are likewise recorded after the panel confirms the new
  state.

## Panels and what each adapter does

Each adapter implements `Panels/PanelAdapter` and is built on the panel's documented API:

| | cPanel & WHM | Plesk | DirectAdmin |
|---|---|---|---|
| API | WHM API 1 `https://host:2087/json-api/<fn>?api.version=1`; cPanel features through WHM `uapi_cpanel` | REST API v2 `https://host:8443/api/v2/…`; CLI bridge `/api/v2/cli/<utility>/call` | `https://host:2222/CMD_API_*` |
| Auth | `Authorization: whm <user>:<API token>` | `X-API-Key` | HTTP Basic with a login key; acting as a user with `admin\|user` |
| Create | createacct (+ setupreseller, setresellerlimits) | POST /clients, POST /domains with the service plan; the client is removed if the domain fails | CMD_API_ACCOUNT_USER / _RESELLER |
| Suspend / reactivate | suspendacct / unsuspendacct | CLI `subscription --webspace-off` / `--webspace-on` | CMD_API_SELECT_USERS (reads the state first, because the command toggles) |
| Terminate | removeacct | DELETE /domains/{id}, DELETE /clients/{id} | CMD_API_SELECT_USERS delete |
| Package / limits | changepackage / modifyacct | CLI `--switch-subscription` / — | CMD_API_MODIFY_USER package / customize |
| Panel password | passwd | PUT /clients/{id} | CMD_API_USER_PASSWD |
| Sign-in link | create_user_session | — | — |
| Usage | accountsummary, showbw | — | CMD_API_SHOW_USER_USAGE / _CONFIG |
| Databases | UAPI Mysql | /databases, /dbusers | CMD_API_DATABASES |
| FTP | UAPI Ftp | /ftpusers, CLI `ftpsubaccount` | CMD_API_FTP |
| DNS (A, AAAA, CNAME, MX, TXT) | dumpzone / addzonerecord / removezonerecord | /dns/records | CMD_API_DNS_CONTROL |
| SSL | UAPI SSL::install_ssl; start_autossl_check_for_one_user | — | — |
| Backups | UAPI Backup (full backup to home) | — | — |
| Reseller client accounts | createacct owner=, listaccts | /clients | CMD_API_SHOW_USERS reseller= |

"—" means the adapter does not offer the feature. `capabilities()` reports it, so the dashboard hides
the feature and the API refuses it with `409 hosting.unsupported`. "Compatible alternatives" (for
example a panel that copies the WHM API) can be added as another adapter.

**What has been verified, and how.**

- `tests/Feature/Hosting/PanelAdapterContractTest.php` checks each adapter against the documented
  formats: the exact requests it sends (URL, method, auth header, form/JSON body) and how it reads
  answers and errors.
- The end-to-end test drives the real cPanel adapter over HTTP against a local stand-in WHM
  (`e2e/fake-whm`).
- **None of the adapters has been run against a live panel server from this environment.** Before going
  live:
  1. Add each server.
  2. Pass its connection test (a real read-only call with your credentials: `version` + `listpkgs`,
     `GET /api/v2/server`, `CMD_API_LOGIN_TEST` + `CMD_API_SHOW_USERS`).
  3. Then create and delete a test account through the console.

## Operations, retries and logs

Every change at a panel is a `hosting_operations` row, run by the queued job `RunHostingOperation`.

- **Idempotent.** Each operation has a unique key: `create:{account}:{n}`, `pjob:{provisioning job}`,
  `portal:{account}:{action}:{hash of the Idempotency-Key}`, `sync:{account}:{hour}`, and so on. A
  repeated request returns the existing operation.
- **Retried.** Failures are classified:
  - *transient* (network errors, timeouts, HTTP 408/429/5xx, an account not yet listed): retried after
    30 s, 2 min, 10 min, 30 min and 2 h (5 attempts), then `dead`;
  - *permanent* (the panel refused: name taken, validation): `failed` at once;
  - *config* (401/403, redirects, unsupported feature, a disabled server): `failed` at once.

  `nelsis:hosting:dispatch` runs every minute and re-dispatches due retries in case a delayed job is
  lost.
- **Safe on retry.** A create that timed out after the panel actually created the account is confirmed
  by reading the account rather than creating it twice.
- **Secrets.** Passwords, private keys and certificates are stored only encrypted on the operation and
  are wiped when it ends. An initial account password is random and never shown. Customers set their
  own password from the dashboard; cPanel customers can also use the sign-in link.
- **Logs.** `hosting_operation_logs` (append-only) records one row per HTTP attempt: method, URL,
  status, duration, and request/response excerpts. Credentials, passwords, keys and PEM blocks are
  redacted before they are written.
- **Staff.** The operations page lists every operation; staff can retry a failed or dead one, or
  cancel a waiting one. Retrying a failed create for an order goes back through order fulfilment, so
  the order item, the service and the account move together.

## How it connects to orders and billing

- A plan is automated when it has an active **hosting package** (plan → panel, panel package name,
  limits, reseller flag, optional server list). `AdapterRegistry` then uses `HostingProvisioningAdapter`.
- **Choosing a server and a username.** The adapter picks an *active, tested* server of that panel
  with free capacity (preferring the order's location). It generates a username: 8 characters,
  starting with a letter, unique on the server (DirectAdmin's limit). It records the account as
  `provisioning` and queues the create. With no usable server, or no domain on the order, the job
  becomes a manual task for staff instead.
- **Billing suspensions, reactivations and plan changes** (from late payment and plan changes) are
  sent to the panel automatically when the service has a managed account.
- **Termination is never automatic.** Billing and cancellations queue a terminate job; a staff member
  confirms it by typing the panel username, and only then is the panel asked to delete the account.

## Webhooks

`POST /api/v1/hosting/webhooks/{server}` accepts signed notifications from hook scripts on the panel
server. Scripts and installation notes for each panel are in `docs/hosting/hooks`.

- **Headers:** `X-Nelsis-Event-Id`, `X-Nelsis-Timestamp`, and `X-Nelsis-Signature` (hex HMAC-SHA256
  of `"<timestamp>.<raw body>"` with the server's webhook secret).
- **Rejected:** stale timestamps (more than 5 minutes off) and bad signatures. A replayed event id is
  ignored.
- **Effect:** an event only queues a `sync`, which reads the account from the panel API. What the panel
  says is what we record (for example an account suspended directly in WHM shows as suspended).
- **Secret handling:** staff with `hosting.manage` can view or rotate the secret; both are audited.

## Usage statistics

`nelsis:hosting:sync` runs hourly (at :20). It queues one refresh per active account on servers whose
adapter reports usage (cPanel and DirectAdmin). A new account gets a refresh as soon as it is
confirmed. Customers can refresh on demand (rate-limited).

## Server moves (account migration)

A move is run by staff from the account page:

1. **Create on the target** (automated, same panel type). The account is created on the new server
   with the same username and domain.
2. **Copy data** (staff). Files, databases and mail are copied with the panel's own tools (WHM
   Transfer Tool, Plesk Migrator, DirectAdmin backup/restore). The staff member confirms with a note.
3. **Switch** (staff). After DNS points to the new server, the account record moves to it.
4. **Remove from the old server** (optional, staff). A separate, confirmed terminate operation on the
   old server.

Automated data transfer is not built: it depends on panel versions and server-to-server access that
have not been verified.

## Security

- **Credentials.** Server credentials are encrypted at rest (`encrypted` cast). They are write-only
  in the API and console, and never sent to the browser.
- **TLS.** TLS verification is always on. Turning it off for a server is refused unless
  `HOSTING_ALLOW_INSECURE_TLS=true`. Redirects are not followed.
- **SSRF.** Server hostnames must resolve to public addresses unless `HOSTING_ALLOW_PRIVATE_HOSTS`
  is on, which is meant for development and tests only.
- **Input validation.** Customer input that goes to a panel is validated against narrow patterns:
  - database and FTP names; FTP folders must stay inside the home directory;
  - DNS records: types A/AAAA/CNAME/MX/TXT, values checked per type, only the account's own domain
    and its subdomains;
  - certificates: must match the private key, cover the domain and be in date;
  - passwords: 12–64 printable characters.

  Plesk CLI calls send argument lists, never shell strings. Nothing customer-supplied is run as a
  command.
- **Permissions.**
  - Customers: `services.view` to read, `services.manage` to change.
  - Staff: `services.view` / `services.manage` for accounts and operations, `hosting.manage` for
    servers, packages, linking, moves and webhook secrets.
- **Idempotency.** Every customer change needs an `Idempotency-Key`. Destructive customer actions (delete a
  database, delete a client account) need explicit confirmation.

## Configuration

```
HOSTING_PANEL_TIMEOUT=60            # seconds per panel request
HOSTING_ALLOW_PRIVATE_HOSTS=false   # true only in development/tests
HOSTING_ALLOW_INSECURE_TLS=false
HOSTING_CONTACT_FALLBACK=hosting@your-domain   # contact email when an organisation has none
# HOSTING_PANEL_SCHEME=http is honoured only outside production (used by the e2e fake WHM)
```

Run a queue worker for the `provisioning` queue (Horizon), and the scheduler.

## Setting up a server (checklist)

1. **Create API credentials on the panel.**
   - cPanel: WHM → *Manage API Tokens* (root, or a reseller with the account functions).
   - Plesk: `plesk bin secret_key -c -ip-address <our API server IP>`.
   - DirectAdmin: *Login Keys* with the commands listed above.
2. **Create the panel packages / service plans** your catalogue plans will use.
3. **Add the server** in Admin → Hosting panels. The connection test runs immediately.
4. **Use it for new accounts** once the test passes.
5. **Map plans** in Admin → Hosting panels → Packages.
6. **Optional:** install the hook scripts for webhooks.
7. **Place a test order.** Check the account on the panel, then terminate it from the console.

## Tests

```bash
cd apps/api && php artisan test tests/Feature/Hosting   # orchestration, dashboard, adapter contracts
bash ../../e2e/run.sh tests/hosting.spec.ts             # browser → Next.js → Laravel → cPanel adapter → fake WHM
```
