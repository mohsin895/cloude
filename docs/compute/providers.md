# Phase 10: Infrastructure control plane (VPS, VDS, GPU, dedicated)

One layer of code (`apps/api/app/Modules/Compute`) lets customers and staff order, run and change servers on several
kinds of backend, and decides in one place what is allowed, in what order, how often to retry and what gets recorded.
A provider adapter only translates between that layer and one provider's API.

## What has and has not been verified

* Each adapter was written from the provider's own published contract: the Hetzner Cloud OpenAPI document and the
  hcloud-python client, Hetzner's Robot documentation, SolusVM 2's OpenAPI document, the Proxmox VE API viewer and
  source, and Virtualizor's Admin API documentation. Where a contract could not be confirmed, the operation is **off**
  (see the matrix) rather than guessed.
* **No adapter has been run against a live provider.** The test suite checks that each adapter sends the requests the
  contract describes and reads the documented responses (faked HTTP), and the Playwright journey runs the Proxmox
  adapter against a local stand-in (`e2e/fake-proxmox`). That proves our side of the contract, not that a real
  Proxmox, Hetzner, SolusVM or Virtualizor accepts it. **Use "Test connection" on your own account first, and place a
  test order on a cheap plan, before selling.**

## Support matrix

✓ = implemented to the provider's documented contract. — = not offered (the customer never sees the button, and the API
refuses the action). The same table is shown live in the staff console (Servers & GPUs) from the code's own capability
flags, so it cannot drift from the code.

| Operation | Proxmox VE | Hetzner Cloud | Hetzner Robot (dedicated) | SolusVM 2 | Virtualizor |
|---|---|---|---|---|---|
| Create from an image | ✓ (full clone of a cloud-init template) | ✓ | — (staff order or link) | ✓ | — (staff link an existing VPS) |
| Start | ✓ | ✓ | ✓ (Wake-on-LAN, only if the server reports it) | ✓ | ✓ |
| Shut down (graceful) | ✓ | ✓ | — | ✓ | ✓ |
| Power off (force) | ✓ | ✓ | — | ✓ | ✓ |
| Reboot (graceful) | ✓ | ✓ | ✓ (software reset) | ✓ | ✓ |
| Hard reset | ✓ | ✓ | ✓ (hardware reset) | ✓ | — |
| Reinstall | ✓ (destroy and re-clone) | ✓ (rebuild) | ✓ (Linux install) | ✓ | — |
| Rescue mode | — | ✓ | ✓ | ✓ | — |
| Resize | ✓ (cores, memory, grow disk) | ✓ (type change; disk upgrade optional) | — | ✓ (plan change) | — |
| Snapshot create | ✓ | ✓ | — | ✓ | — |
| Snapshot delete | ✓ | ✓ | — | — | — |
| Snapshot restore | ✓ (rollback) | ✓ (rebuild from image) | — | — | — |
| Backup create / delete | ✓ (vzdump to the account's backup storage) | — (provider schedule only) | — | ✓ | — |
| Backup restore | ✓ | ✓ | — | ✓ | — |
| Automatic backups on/off | — | ✓ | — | — | — |
| Firewall (inbound allow-list) | ✓ (VM firewall rules) | ✓ (Cloud Firewall) | — | — | — |
| Reverse DNS | — | ✓ | ✓ | — | — |
| CPU / memory / disk / network metrics | ✓ (rrddata) | ✓ (metrics API; CPU, disk, network) | — | — | — |
| Bandwidth usage | ✓ | ✓ | ✓ (traffic API) | — | — |
| Console | — | ✓ (VNC over WebSocket, see below) | — | — | — |
| Suspend / unsuspend | ✓ (stop / start) | ✓ (power off / on; Hetzner has no suspend) | — | ✓ | ✓ |
| Terminate | ✓ | ✓ | ✓ (cancellation, staff confirmed) | ✓ | ✓ |
| SSH keys | ✓ (cloud-init) | ✓ | — | ✓ | — |
| GPU attach / detach | ✓ (PCI hostpci mapping, PVE 8) | — | — | — | — |
| IPv6 shown | ✓ (guest agent) | ✓ | ✓ | ✓ | — |
| Image list sync | ✓ (templates) | ✓ | — | — | — |
| Hardware ordering | — | — | ✓ (staff only) | — | — |

Notes that matter when you sell these:

* **Proxmox** has no IP address management. The address a server gets is whatever the template's cloud-init gives it
  (DHCP, or `spec.ipconfig0` on the plan profile), and we read it back through the QEMU guest agent after boot. The
  guest agent must be installed in the template. No rescue, reverse DNS or console.
* **Hetzner Robot** reports no power state; a reset is confirmed by the server answering "ready" afterwards. It cannot
  stop a server, take snapshots, or store SSH keys through our adapter. Three failed logins make Hetzner block the
  calling IP for ten minutes, so a 401 stops all further calls on that account until staff fix the credential.
* **SolusVM 2:** tasks have no documented status list, so a task counts as finished only when `finished_at` is set.
  Snapshot delete and restore, firewall, reverse DNS and console are not in the document and are not offered.
* **Virtualizor:** only the calls documented with their parameters are used. Credentials travel in the query string
  by Virtualizor's design; every log row is redacted before it is stored. The power state is parsed defensively; if
  the response cannot be understood the state stays "unknown" and the operation goes to staff instead of being called
  done.
* **Console** is the provider's VNC WebSocket (Hetzner Cloud only): the dashboard shows a short-lived URL and password
  for a viewer such as noVNC. There is no embedded viewer, and we do not proxy the stream.

## How a change flows

1. A request (customer, staff, billing or system) becomes a `compute_operations` row after **authorization**: the
   caller must belong to the server's organization with `services.manage`, the action must be in the list for that
   caller and server status, and destructive actions need a human and the hostname typed back. Staff need
   `compute.manage`.
2. The runner executes the adapter's **plan**, a list of steps, in three stages per step: perform → wait (poll the
   provider's task) → confirm (read the server back with `info()`). A server's status changes only after the
   provider confirms it; a browser redirect, a callback or our own request never does.
3. **Create is never blindly re-sent.** Before creating, the runner asks the provider whether a server with our name
   already exists and adopts it (event `adopted_existing`).
4. **One open exclusive operation per server.** A second change gets 409 "Another change is already in progress".

### Provisioning state machine

`pending → provisioning → active ⇄ rescue`, `active → reinstalling | resizing → active`,
`active → suspended → active`, `→ terminating → terminated`, and `failed` from anywhere that can fail. Transitions
outside the table in `ServerStateMachine` throw; every transition writes an append-only event with who caused it.

### Retries, rate limits, failures

| Situation | What happens |
|---|---|
| Transient error (network, timeout, 5xx, provider "locked") | Retry with backoff 30 s, 2 min, 10 min, 30 min, 2 h (5 attempts), then `dead` for staff |
| Provider rate limit (429, or Robot's 403 RATE_LIMIT_EXCEEDED) | The account is paused until the provider's reset time; the wait **does not use up an attempt** |
| Our own per-account budget (`requests_per_minute`, default 60) | Same: the caller waits, no attempt used |
| Permanent refusal (invalid request, quota, not found) | `failed`, shown to the customer in plain words and to staff in full |
| Configuration error (bad credentials, missing node or storage) | `failed`, never retried; staff fix the account and press Retry |
| Outcome cannot be confirmed before the deadline | `failed` with `error_kind=ambiguous`; **never repeated automatically** (a repeated terminate or order could do harm twice) |

Provider tasks are polled by the scheduler; polling waits 3, 5, 10, 20, 30, then 60 seconds.

### Audit trail

* `compute_operations`: who asked (type, id, IP), parameters (secrets redacted), result, attempts, stage, deadline.
* `compute_operation_logs`: every provider request: method, URL, status, duration, rate-limit headers and redacted
  request and response excerpts.
* `server_events` (append-only): status changes and notable steps with the actor.
* Staff actions also reach the platform audit log.

## Security model

* Provider credentials are encrypted at rest, accepted write-only, and never returned: the staff API lists only the
  **names** of the credentials that are set. Browsers never see them; only the Laravel API talks to providers.
* There is no endpoint, parameter or action that runs a command on a host. The action list is a fixed allow-list
  (`ComputeRules::FEATURE`); customers get a smaller subset (`CUSTOMER`). Terminate, resize and suspend return 404 for
  customers.
* Hostnames, image ids, SSH keys and rules are validated against strict patterns; an SSH key field containing a line
  break is refused (so a pasted list cannot smuggle a second key or option).
* Provider endpoints that resolve to private or loopback addresses are refused outside local development, and
  production always uses HTTPS.
* Root passwords are stored encrypted, shown once, then erased; they expire after `secret_ttl_hours` (168).
* The monitoring agent token (`nca_…`, only its SHA-256 is stored) can write samples for its own server and nothing
  else; the response never carries instructions.
* Billing never activates a server on a payment redirect: fulfilment waits for the paid order and then for the
  provider's confirmation.

## Ordering and billing

* Customers order a server plan with a name, an image and optional SSH keys (**Server details** step of the order
  wizard). The plan needs an active **profile** (staff console → Plan profiles) naming the provider account and what
  to create. Server orders are one per cart line so each has its own name.
* **Dedicated hardware** is staff-only through Hetzner Robot: a dry run (`test=true`), or a real order that needs an
  Idempotency-Key and the product id typed back. A transient failure on a real order is marked ambiguous and is not
  repeated. Customers can also be given a dedicated server staff already hold ("Link an existing server").
* **Hourly billing** for servers uses the existing hourly accrual. **GPU** servers add `gpu_hours` (allocated GPU-hours,
  count × hours active) and, if the monitoring agent reports, `gpu_busy_hours`, as usage records with source
  `hourly_accrual`. Prices come from the catalogue, never from this module.

## GPU management

* **Models** (vendor, name, VRAM) and **devices** (a physical card on a node, e.g. PCI mapping `0000:01:00.0`) are
  registered by staff (Servers & GPUs → GPU inventory). Allocation is a locked database step, so two orders cannot
  take the same card; a device is `free`, `allocated`, `maintenance` or `retired`.
* A GPU plan's profile names the GPU model and count. Only a Proxmox account can attach GPUs today.
* **Driver images** are images of kind `gpu_driver` (driver and CUDA version shown). The customer picks one at order
  time and when reinstalling a GPU server; non-GPU servers never see them.
* **Utilisation:** providers do not report GPU load or guest memory, so the optional agent
  (`docs/compute/nelsis-agent.sh`) pushes CPU, memory, disk, network and `nvidia-smi` figures.

### Installing the monitoring agent (optional)

1. Server dashboard → GPU (or Monitoring) → **Create an agent token**. It is shown once.
2. On the server: `sudo install -m 0755 nelsis-agent.sh /usr/local/bin/nelsis-agent`, then save
   `NELSIS_AGENT_TOKEN=nca_…` (and, if your API address differs, `NELSIS_AGENT_ENDPOINT`) in a root-only
   `/etc/nelsis-agent.env`.
3. Add a cron entry that runs it every minute: `* * * * * . /etc/nelsis-agent.env; /usr/local/bin/nelsis-agent`.
4. The script only sends numbers (`POST /api/v1/agent/report`). Revoke the token on the dashboard at any time.

## Running it

* Scheduler (cron `* * * * * php artisan schedule:run`): `nelsis:compute:dispatch` every minute (retries and
  polling), `nelsis:compute:sync` hourly (reads servers back and pulls provider metrics), `nelsis:compute:meter-gpu`
  hourly, `nelsis:compute:prune` daily. **Without the scheduler, orders sit in "provisioning".**
* Config: `config/nelsis.php` → `compute` (timeouts, retry delays, poll intervals, deadlines, secret lifetime).
  `COMPUTE_SCHEME=http` and `COMPUTE_ALLOW_PRIVATE_HOSTS=true` exist for the end-to-end stand-in only; production
  ignores `http`.
* Staff roles: `compute.manage` (super-admin only by default) to change anything; `services.view` to look.

## Known limitations

* No adapter has run against a live provider (see above).
* Proxmox: no IP management; the address comes from the guest agent. Console, rescue and reverse DNS are not offered.
* Hetzner Robot: no SSH keys or firewall through our adapter; orders and links are staff work, not customer self-service.
* Virtualizor: create and most changes are not offered; its status response is parsed defensively.
* Non-create steps are not individually guarded against a repeat after a lost response; the runner re-reads the
  server first and treats an unconfirmable result as ambiguous, but a rare double-send of an idempotent power or
  snapshot call is possible.
* Console is a URL and password for a VNC client, not an embedded viewer.
* Token and secret routes share a 6-per-minute limit per user.
