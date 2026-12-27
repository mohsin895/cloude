# Identity and access management

**Phase 04 · Status:** implemented and tested (API: Pest on PostgreSQL; end to end: Playwright through the website). Applies to `apps/api` (Laravel) and `apps/web` (Next.js).

## 1. Architecture

```
Browser ──cookie (httpOnly, SameSite=Lax)──▶ Next.js server (BFF) ──Bearer token + X-Site-Key──▶ Laravel API ──▶ PostgreSQL / Redis
```

* **Backend-for-frontend.** The browser never holds an API token.
  * Next.js Server Actions and Route Handlers call Laravel server to server and keep the Sanctum token in an httpOnly cookie.
  * Customer cookie: `ncl_session` (path `/`). Staff cookie: `ncl_admin` (path `/admin`).
  * Without "remember me", the cookie is a session cookie; the token also has its own expiry.
  * Laravel has no cookie or session auth at all (`sanctum.guard = []`), so CSRF against the API is not possible.
  * Next.js Server Actions check the request origin.
* **Visitor context.** Requests carrying the valid `X-Site-Key` may forward `X-Client-IP` and `X-Client-User-Agent`. Laravel then adopts these for rate limits, lockouts, login history and device labels. Without the key, these headers are ignored (`TrustWebsiteClientContext`).
* **Device id.** `ncl_device` is a random 256-bit value in an httpOnly cookie (400 days). Laravel stores only `HMAC-SHA256(id, APP_KEY)` (`user_devices`).
* **Separate privileged access.** Staff and customers differ in every layer:
  * table: `staff_users` vs `users`
  * routes: `/api/v1/staff/*` vs `/api/v1/auth/*`
  * token abilities: `staff`, `session` vs `customer`, `session`
  * cookie and UI: `/admin` vs `/account`
  * `EnsureActor` rejects a customer token on staff routes and the reverse.

## 2. Customer flows

| Flow | API | Website | Notes |
|---|---|---|---|
| Registration | `POST auth/register` | `/register` | Creates the user, an owned organisation and a profile. Requires accepting the terms. Sends a verification email. The first device is recorded without a "new device" alert |
| Email verification | `POST auth/email/verify`, `POST auth/email/resend` | `/verify-email` | HMAC-signed link (24 h) bound to the id, the current email and the expiry. Confirmation needs a button press (POST), so mail scanners cannot confirm on the user's behalf |
| Sign-in | `POST auth/login` | `/login` | Session lifetime is 24 h, or 30 days with "remember me". The idle timeout is 14 days |
| MFA step | `POST auth/login/mfa` | `/login/verify` | Accepts a TOTP code or a recovery code. "Trust this browser" lasts 30 days (TOTP only, never from a recovery code) |
| Sign-out | `POST auth/logout` | sidebar | Deletes the token |
| Password recovery | `POST auth/password/forgot`, `POST auth/password/reset` | `/forgot-password`, `/reset-password` | The response is identical whether or not the account exists. A reset ends a lockout, signs out every session and sends an alert |
| Change or set password | `POST auth/password/change` | `/account/security` | Needs the current password, unless the account is social-only. Reusing the current password is refused. Other sessions are signed out |
| MFA management | `GET auth/mfa`, `POST auth/mfa/{setup,confirm,disable,recovery-codes}` | `/account/security` | Setup shows a QR code (rendered on the server) and the key. Turning MFA off needs the password and a code, and clears trusted devices |
| Social sign-in (optional) | `GET auth/social/providers`, `POST auth/social/{p}/start`, `POST auth/social/{p}/callback` | `/auth/social/{p}/start`, `/auth/social/{p}/callback` | Google and GitHub through Socialite. A provider is offered only when its credentials are set. Linking rules are in §5 |
| Linked accounts | `GET auth/social-accounts`, `POST auth/social/{p}/link`, `DELETE auth/social-accounts/{id}` | `/account/security` | The last sign-in method cannot be removed |
| Session management | `GET/DELETE auth/sessions`, `DELETE auth/sessions/{id}` | `/account/sessions` | Shows device, IP, sign-in method and last activity |
| Device management | `GET auth/devices`, `PATCH/DELETE auth/devices/{id}`, `DELETE auth/devices/{id}/trust` | `/account/sessions` | Rename a device. Removing one signs out its sessions; its next sign-in counts as new |
| Login history | `GET auth/login-history`, `GET auth/security-events` | `/account/activity` | Every attempt and its outcome |
| Security notifications | `GET auth/notifications`, `POST auth/notifications/read` | `/account/security` | Mailed and stored. The events covered are listed in §4 |

## 3. Admin flows

| Capability | API (all under `/api/v1/staff`) | Website |
|---|---|---|
| Sign-in + mandatory MFA | `auth/login`, `auth/login/mfa`. Without MFA, sign-in returns a 15-minute token limited to `auth/mfa/setup` and `auth/mfa/confirm` | `/admin/login`, `/admin/login/verify`, `/admin/enroll` |
| Sessions | `auth/sessions` (12 h maximum, 60 min idle) | `/admin/security` |
| RBAC | `permission:<name>` middleware. 30 code-defined permissions and 5 built-in roles. Custom roles via `roles` and `permissions` | `/admin/roles` |
| Staff accounts | `users` (list, create, update, revoke sessions, reset MFA) | `/admin/staff` |
| IP restrictions (where configured) | Global `STAFF_ALLOWED_IPS` (CIDR list) on every staff route including sign-in, plus a per-staff `allowed_ips` list | `/admin/staff` |
| Staff activity log | `activity` (permission `audit.view`). Every staff write request is recorded as `staff.request`, alongside model before/after audit entries. Append-only | `/admin/activity` |
| Session revocation | Own sessions, another staff member's (`users/{id}/sessions`), a customer's (`customers/{id}/sessions`) | `/admin/security`, `/admin/staff` |
| Customer support | `customers/{id}/sessions`, `customers/{id}/unlock` | — (support console in a later phase) |
| IP blocks | `security/ip-blocks`, `security/events` | `/admin/security` |

Guard rails:

* Nobody can change their own status, roles or IP rules, or reset their own MFA.
* Only a super-admin can grant super-admin.
* The last active super-admin cannot be demoted or suspended.
* The super-admin role always holds every permission.
* Built-in or in-use roles cannot be deleted.
* New staff receive a "set your password" link. Administrators never see or set passwords. There is no default administrator: create one with `php artisan nelsis:staff:create`.

## 4. Security controls

| Control | Implementation |
|---|---|
| Password hashing | Argon2id (64 MiB, t=4). Legacy bcrypt hashes are upgraded at the next sign-in |
| Password policy | 12 or more characters with mixed case and a number. In production, the password is also checked against known breaches (HIBP k-anonymity, `uncompromised()`) |
| Credential protection | Tokens stored as SHA-256. MFA secrets, provider credentials and payout details are stored encrypted. Recovery codes are stored as HMAC-SHA256 keyed with `APP_KEY`. Secrets are redacted from audit logs. Timing is equalised for unknown accounts (a dummy Argon2id check) |
| Rate limiting | `throttle:auth`: 20/min per IP and 10/min per email (above the lockout threshold, so the person sees the specific lockout message). Invitations: 30 per hour. Domain and contact limits are unchanged |
| Account lockout | 5 failed password or MFA attempts within 15 min lock the account for 15 min. The lock doubles with each repeat in 24 h, up to 6 h. Unknown emails behave the same, so lockout cannot be used to discover accounts. The owner is notified. A password reset or a staff unlock ends the lock |
| Brute-force detection | From one IP, 30 failures or 10 distinct accounts within 10 min trigger an automatic IP block (1 h), recorded as a critical security event. Blocks are enforced on every API route (PostgreSQL `inet`/`cidr` containment, cached for 30 s). Staff can review and lift them |
| MFA challenge protection | Encrypted single-use challenge with a 5-minute expiry and at most 5 attempts. TOTP codes accept ±1 step and are never accepted twice. Failures count towards the lockout |
| Recovery-code protection | Single use. Wrong guesses are limited to 5 per hour per account. Each use triggers an alert, and fewer than 3 remaining triggers a warning. Regenerating needs a valid TOTP code |
| Sessions | Absolute expiry plus an idle timeout (checked by Sanctum's token validation hook). Remote revocation is available. The device, IP and authentication method are recorded |
| Notifications | `new_device`, `password_changed`, `password_set`, `mfa_enabled`, `mfa_disabled`, `mfa_reset`, `recovery_code_used`, `recovery_codes_low`, `recovery_codes_regenerated`, `account_locked`, `social_linked`, `social_unlinked`, `sessions_revoked`, `ownership_transferred` |

## 5. Social sign-in linking rules

1. A known provider identity signs in to the account it is linked to. MFA still applies.
2. A new identity with a provider-verified email that matches no account creates an account. The account has no password and a verified email.
3. A new identity whose email matches an existing account is **refused** (`social.account_exists`). The person signs in normally and links the provider from Security settings. Automatic linking would let anyone who controls a provider account with that address take over the NELSIS account.
4. Identities without a verified email are refused.
5. State is generated and stored by the API (single use, 10 min). The redirect URI is fixed in configuration.

## 6. Organisations (enterprise accounts)

* **Ownership.** Each organisation has exactly one owner (`organizations.owner_id` and the owner role).
  * Ownership moves only by transfer: owner only, re-authenticated with the password (or a TOTP code for accounts without a password). Both people are notified.
  * The owner cannot leave or be removed.
* **Team roles.**
  * `owner`: everything.
  * `admin`: everything except ownership and closing the organisation.
  * `billing`: billing and support.
  * `technical`: services, domains and support.
  * Only the owner manages admins; admins manage billing and technical members. Nobody changes their own role.
* **Invitations.**
  * Sent by email with a random 48-character token. Only its SHA-256 is stored. Valid for 7 days.
  * At most one open invitation per email per organisation.
  * Resending rotates the token, so old links stop working. A single invitation can be sent at most 5 times. Invitations can be withdrawn.
  * Accepting requires being signed in with the invited address, which also marks that address as verified.
  * The public preview masks the email.
* **Scoped access.**
  * `org.member` resolves membership for every `/organizations/{id}` route.
  * Non-members get 404, so ids cannot be probed.
  * Permissions come from the role.
* **API tokens** (organisation-scoped, kind `api`):
  * bound to one organisation by a database constraint
  * scopes are a subset of the creator's permissions, and never `members.manage`, ownership or token management
  * always expire (365 days maximum)
  * cannot reach account or session routes
  * deleted automatically when their creator leaves or is removed

## 7. SSO architecture (optional, not yet active)

Prepared, but deliberately not switched on, because no protocol adapter has been implemented and reviewed:

* **Schema.**
  * `organization_domains`: domain claims, verified by a DNS TXT record `nelsis-verification=<token>`. A domain can be verified by only one organisation (partial unique index).
  * `organization_sso_connections`: OIDC (issuer, client id, encrypted secret) or SAML (entity id, SSO URL, X.509 certificate).
  * Connection fields: `status` (draft, testing, active, disabled), `enforced`, `jit_provisioning` and a default role.
  * CHECK constraints: an enforced connection must be active, and a connection beyond draft must have its protocol fields set.
* **Discovery.** `POST auth/sso/discover {email}` returns whether the email's verified domain belongs to an organisation with an active connection. Today it always answers "password", because nothing can be active.
* **Planned flow (next increment).**
  1. The sign-in page calls discovery after the email step.
  2. If SSO applies, the browser is redirected through the BFF to the identity provider: OIDC authorisation code with PKCE, or a SAML AuthnRequest.
  3. The API validates the response: signature, audience, issuer, nonce or InResponseTo, clock skew, and email domain equal to a verified domain.
  4. The API then issues a normal session with `auth_method = sso:<org>`.
  5. When `enforced`, password sign-in for members whose email is in the domain is refused (owners keep a break-glass password with MFA).
  6. JIT provisioning creates members with the default role.
  7. SCIM deprovisioning is a later option.
* **Adapter interface.** `authorizationUrl(connection, state, nonce)` and `handleCallback(connection, request): VerifiedIdentity`. Each protocol gets its own reviewed implementation and test vectors before any connection can be set to `active`.

## 8. Testing

* **API** (`apps/api`, `composer test`). 110 Pest tests on real PostgreSQL cover every flow in §2–§6:
  * registration, verification, sign-in, lifetimes, inactive and social-only accounts, hash upgrade
  * lockout and its doubling, unknown-email parity, unlock by reset and by staff, request rate limits, IP auto-block and unblock
  * MFA enrolment, replay refusal, challenge single use and attempt limit, recovery codes and their limit, trusted devices, turning MFA off
  * sessions, revocation, idle expiry, devices, new-device alerts, stored notifications
  * reset and change password, social sign-in (mocked provider): creation, refusals, linking and the last-method rule
  * staff MFA enrolment, staff IP allowlists, RBAC, staff administration rules, activity log, customer session revocation
  * organisations, roles, invitations, ownership transfer, scoped API tokens
* **End to end** (`npm run e2e`). Playwright drives Chrome through the website, the BFF and the API:
  * registration with email verification, password recovery from the emailed link
  * MFA enrolment and sign-in with a code, trusted browser and recovery code
  * cross-browser session revocation, login history and new-device alert, lockout, change password
  * team invitation accepted from the emailed link, role change, scoped API token, invitation refused for another account
  * staff MFA enrolment, staff sign-in, staff and role management, activity log, customer session refused on `/admin`
