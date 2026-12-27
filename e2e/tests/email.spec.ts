import { execSync } from "node:child_process";
import { existsSync, readFileSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { expect, test, type Page } from "@playwright/test";
import { API_DIR, API_ENV, EMAIL_DNS_FILE } from "../env";
import { L, login, randomIp, totp, uniqueEmail } from "../helpers";

/* Phase 12: staff connect a mailbox platform (the local e2e fake that speaks the Mailcow API) and a customer orders
   business email, adds a domain, proves ownership by DNS, publishes the records, and creates, changes, suspends and
   deletes a mailbox. Nothing is believed until the platform confirms it, and the test reads the fake's own state to
   prove each change really happened there. DNS answers come from a file the test writes (FileDnsResolver). */

const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP";
const STAFF_PASSWORD = "Email-Admin-2026";
const PASSWORD = "Email-Tester-2026";
const MAILBOX_PASSWORD = "Sup3r-Secret-Mailbox-Pw!";
const env = { ...process.env, ...API_ENV };
const FAKE_STATE = `${tmpdir()}/nelsis-fake-mailcow.json`;
const fake = () => (existsSync(FAKE_STATE) ? JSON.parse(readFileSync(FAKE_STATE, "utf8")) : { domains: {}, mailboxes: {}, dkim: {} });

async function staffLogin(page: Page) {
  const email = uniqueEmail("emailadmin");
  execSync(`php artisan nelsis:staff:create ${email} --name="E2E Email" --role=super-admin --password='${STAFF_PASSWORD}'`, { cwd: API_DIR, env, stdio: "pipe" });
  execSync("php artisan tinker", { cwd: API_DIR, env, stdio: ["pipe", "pipe", "pipe"],
    input: `App\\Modules\\Identity\\Models\\StaffUser::where('email', '${email}')->first()->forceFill(['mfa_secret' => '${SECRET}', 'mfa_enabled_at' => now()])->save();` });
  await page.goto("/admin/login");
  await page.getByLabel(L("Work email")).fill(email);
  await page.getByLabel(L("Password")).fill(STAFF_PASSWORD);
  await page.getByRole("button", { name: "Continue" }).click();
  await page.getByLabel(L("Verification code")).fill(totp(SECRET));
  await page.getByRole("button", { name: "Verify" }).click();
  await expect(page).toHaveURL(/\/admin$/);
}

/* Operations at the mail platform are picked up by the scheduler (nelsis:email:dispatch, every minute in production).
   The e2e stack has no scheduler, so the test runs the same command, which only picks up operations that are due. */
const dispatch = () => { try { execSync("php artisan nelsis:email:dispatch 2>&1 | tail -c 200", { cwd: API_DIR, env, stdio: "pipe", shell: "/bin/bash" }); } catch (e) { console.log("dispatch failed:", String((e as { stderr?: Buffer }).stderr ?? e).slice(0, 400)); } };

type Dns = { txt: Record<string, string[]>; mx: Record<string, { priority: number; host: string }[]>; cname: Record<string, string[]> };
const publish = (dns: Dns) => writeFileSync(EMAIL_DNS_FILE, JSON.stringify(dns));

test.beforeEach(async ({ page }) => {
  await page.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() });
});

test("mailbox platform setup, ordering business email, verifying a domain and managing a mailbox", async ({ page, browser }) => {
  test.setTimeout(300_000);
  const domain = `e2e-${Date.now().toString(36)}.example.org`;

  // ---- Staff: connect the mailbox platform and test it ---------------------------------------------------
  const admin = await (await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": randomIp() } })).newPage();
  await staffLogin(admin);
  await admin.goto("/admin/email");
  await expect(admin.getByRole("heading", { name: "Business email" })).toBeVisible();
  await admin.getByLabel(L("Label")).fill("E2E Mailcow");
  await admin.getByLabel(L("API address")).fill("http://127.0.0.1:8009");
  await admin.getByLabel(L("API key")).fill("E2E-MAILCOW-KEY-0123456789");
  await admin.getByLabel(L("Mail host shown to customers")).fill("mail.nelsis-e2e.org");
  await admin.getByLabel(L("SPF include")).fill("spf.nelsis-e2e.org");
  await admin.getByRole("button", { name: "Add MX host" }).click();
  await admin.getByLabel(L("Host")).fill("mail.nelsis-e2e.org");
  await admin.getByLabel(L("Priority")).first().fill("10");
  await admin.getByRole("button", { name: "Add platform" }).click();
  const account = admin.getByTestId("mail-account").filter({ hasText: "E2E Mailcow" });
  await expect(account).toBeVisible();
  // The key is write-only: only its name is shown back.
  await expect(account).toContainText("Credentials set: api_key");
  await expect(admin.getByText("E2E-MAILCOW-KEY-0123456789")).toHaveCount(0);
  await account.getByRole("button", { name: "Test connection" }).click();
  await expect(account).toContainText("Passed");

  // A transactional provider is a different family: it is added on its own page and never offered mailbox platforms.
  await admin.goto("/admin/email/transactional");
  await expect(admin.getByRole("heading", { name: "Transactional email" })).toBeVisible();
  await expect(admin.getByRole("option", { name: "Mailcow" })).toHaveCount(0);
  await expect(admin.getByRole("option", { name: "Postmark" })).toHaveCount(1);

  // ---- Customer: order business email -----------------------------------------------------------------
  const email = uniqueEmail("mailbuyer");
  execSync(`php artisan nelsis:demo-customer ${email} --password='${PASSWORD}' --name="Mail Tester"`, { cwd: API_DIR, env, stdio: "pipe" });
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/order/business-email/mail-basic?currency=BDT&cycle=monthly");
  const next = page.getByRole("button", { name: "Continue" });
  for (let i = 0; i < 5; i++) { await next.waitFor({ state: "visible", timeout: 5_000 }).catch(() => undefined); if (!(await next.isVisible())) break; await next.click(); }
  await page.getByRole("button", { name: "Add to cart" }).click();
  await expect(page).toHaveURL(/\/cart$/);
  await page.getByRole("combobox", { name: /Country/ }).selectOption("BD");
  await page.getByRole("link", { name: /Check ?out/i }).first().click();
  await expect(page).toHaveURL((u) => u.pathname === "/checkout");
  await page.getByRole("combobox", { name: /Country/ }).selectOption("BD");
  await page.getByRole("textbox", { name: L("Address") }).fill("House 1, Road 2");
  await page.getByRole("textbox", { name: L("City") }).fill("Dhaka");
  await page.getByRole("radio", { name: /Test payment/ }).check();
  await page.getByLabel(/I agree to the Terms of Service/).check();
  await page.getByRole("button", { name: /Place order and pay/ }).click();
  await expect(page).toHaveURL(/\/payments\/sandbox\//);
  await page.getByRole("button", { name: "Approve payment" }).click();
  await expect(page.getByTestId("payment-result")).toHaveAttribute("data-status", "succeeded");
  await page.getByRole("link", { name: "View your order" }).click();
  await expect.poll(async () => { dispatch(); await page.reload(); return page.getByTestId("order-status").innerText({ timeout: 3_000 }).catch(() => ""); }, { timeout: 90_000, intervals: [3_500] }).toBe("Active");

  // ---- Customer: add a domain; nothing is created at the platform until DNS proves ownership ---------------
  await page.goto("/account/email");
  const service = page.getByTestId("email-service").filter({ has: page.getByRole("heading", { name: "Mail Basic" }) });
  await expect(service).toBeVisible();
  await expect(service).toContainText("Mail Basic");
  await service.getByLabel(L("Domain")).fill(domain);
  await service.getByRole("button", { name: "Add domain" }).click();
  await expect(page.getByRole("heading", { level: 1, name: domain })).toBeVisible();
  expect(Object.keys(fake().domains)).not.toContain(domain);
  // The page shows names the way a DNS panel does: "@" for the domain itself, otherwise relative to it. The DNS file holds full names.
  const fqdn = (n: string) => (n === "@" ? domain : n === domain || n.endsWith(`.${domain}`) ? n : `${n}.${domain}`);
  const records = async () => {
    const rows = page.getByTestId("dns-record");
    const n = await rows.count();
    const out: { type: string; name: string; value: string; priority: number | null }[] = [];
    for (let i = 0; i < n; i++) {
      const cells = rows.nth(i).locator("td");
      const [type, prio] = (await cells.nth(1).innerText()).split("·").map((x) => x.trim());
      out.push({ type, name: fqdn((await cells.nth(2).innerText()).trim().toLowerCase().replace(/\.$/, "")), value: (await cells.nth(3).innerText()).trim(), priority: prio ? Number(prio) : null });
    }
    return out;
  };
  const toDns = (rs: Awaited<ReturnType<typeof records>>): Dns => {
    const dns: Dns = { txt: {}, mx: {}, cname: {} };
    for (const r of rs) {
      if (r.type === "TXT") (dns.txt[r.name] ??= []).push(r.value);
      else if (r.type === "MX") (dns.mx[r.name] ??= []).push({ priority: r.priority ?? 10, host: r.value.replace(/\.$/, "") });
      else if (r.type === "CNAME") (dns.cname[r.name] ??= []).push(r.value);
    }
    return dns;
  };

  // Before the record is published the check honestly says it is missing, and still nothing is created.
  publish({ txt: {}, mx: {}, cname: {} });
  const ownership = await records();
  expect(ownership.length).toBeGreaterThan(0);
  await page.getByRole("button", { name: "Check now" }).click();
  await expect(page.getByText("Needs verification").first()).toBeVisible();
  expect(Object.keys(fake().domains)).not.toContain(domain);

  // The customer publishes exactly what the page shows; the next check verifies and then the platform is set up.
  publish(toDns(ownership));
  await page.getByRole("button", { name: "Check now" }).click();
  await expect.poll(async () => { dispatch(); await page.reload(); return Object.keys(fake().domains).includes(domain); }, { timeout: 60_000, intervals: [3_000] }).toBe(true);
  await expect.poll(async () => { dispatch(); await page.reload(); return page.getByRole("heading", { name: `Mailboxes on ${domain}` }).count(); }, { timeout: 60_000, intervals: [3_000] }).toBeGreaterThan(0);

  // The signing key only exists once the platform has made it, so the DKIM record appears now (it was not offered before).
  const dkim = await records();
  expect(dkim.some((r) => r.type === "TXT" && r.name.startsWith("nelsis._domainkey.") && r.value.startsWith("v=DKIM1"))).toBe(true);
  expect(Object.keys(fake().dkim)).toContain(domain);
  publish(toDns([...ownership, ...dkim]));
  await page.getByRole("button", { name: "Check now" }).click();
  await expect(page.getByTestId("dns-record")).toHaveCount(0);
  await page.goto("/account/email");
  const card = page.getByTestId("mail-domain-card").filter({ hasText: domain });
  await expect(card).toContainText("DKIM");
  await expect(card.getByText("OK")).toHaveCount(4);

  // ---- Customer: create a mailbox --------------------------------------------------------------------
  await card.click();
  await expect(page.getByRole("heading", { level: 1, name: domain })).toBeVisible();
  const form = page.getByTestId("create-mailbox");
  await form.getByLabel(/Address \(before @/).fill("sales");
  await form.getByLabel(L("Display name")).fill("Sales team");
  await form.getByLabel(L("Password")).fill("short");
  await form.getByRole("button", { name: "Create mailbox" }).click();
  // A weak password is refused before anything reaches the platform.
  await expect(form.getByText("Please check the highlighted fields.")).toBeVisible();
  expect(Object.keys(fake().mailboxes)).toHaveLength(0);
  // The browser clears a form once its action ends; what was typed (not the password) is handed back, so only the password is typed again.
  await expect(form.getByLabel(/Address \(before @/)).toHaveValue("sales");
  await form.getByLabel(L("Password")).fill(MAILBOX_PASSWORD);
  await form.getByRole("button", { name: "Create mailbox" }).click();
  const address = `sales@${domain}`;
  await expect.poll(async () => { dispatch(); await page.reload(); return page.getByTestId("mailbox-row").filter({ hasText: address }).innerText({ timeout: 2_000 }).catch(() => ""); }, { timeout: 60_000, intervals: [3_000] }).toContain("Active");
  // It exists at the platform, and the password is never shown anywhere.
  expect(Object.keys(fake().mailboxes)).toContain(address);
  expect(await page.content()).not.toContain(MAILBOX_PASSWORD);
  await expect(page.getByText("Use these in Outlook")).toBeVisible();
  await expect(page.getByText("mail.nelsis-e2e.org").first()).toBeVisible();

  // ---- Customer: the mailbox page ---------------------------------------------------------------------
  await page.getByTestId("mailbox-row").filter({ hasText: address }).getByRole("link", { name: "Manage" }).click();
  await expect(page.getByRole("heading", { level: 1, name: address })).toBeVisible();
  await expect(page.getByTestId("change-password").getByLabel(L("New password"))).toBeVisible();
  await page.getByTestId("change-password").getByLabel(L("New password")).fill("Violet-Harbor-Quartz-2026!");
  await page.getByTestId("change-password").getByLabel(L("Repeat the new password")).fill("Violet-Harbor-Quartz-2026!");
  await page.getByTestId("change-password").getByRole("button", { name: "Change password" }).click();
  await expect.poll(async () => { dispatch(); return fake().mailboxes[address]?.pw_changed ?? 0; }, { timeout: 60_000, intervals: [3_000] }).toBe(1);
  await page.reload();
  expect(await page.content()).not.toContain("Violet-Harbor-Quartz-2026!");

  page.once("dialog", (d) => d.accept());
  await page.getByRole("button", { name: "Suspend mailbox" }).click();
  await expect.poll(async () => { dispatch(); await page.reload(); return fake().mailboxes[address]?.active; }, { timeout: 60_000, intervals: [3_000] }).toBe(0);
  await expect(page.getByText("Suspended").first()).toBeVisible();
  await page.getByRole("button", { name: "Reactivate mailbox" }).click();
  await expect.poll(async () => { dispatch(); await page.reload(); return fake().mailboxes[address]?.active; }, { timeout: 60_000, intervals: [3_000] }).toBe(1);

  // ---- Customer: deleting needs the address typed ----------------------------------------------------------
  const del = page.getByTestId("delete-mailbox");
  await del.getByLabel(L("Mailbox address")).fill("someone-else@example.org");
  await del.getByRole("button", { name: "Delete mailbox permanently" }).click();
  await expect(del.getByRole("alert")).toBeVisible();
  expect(Object.keys(fake().mailboxes)).toContain(address);
  await del.getByLabel(L("Mailbox address")).fill(address);
  await del.getByRole("button", { name: "Delete mailbox permanently" }).click();
  await expect.poll(async () => { dispatch(); return Object.keys(fake().mailboxes).includes(address); }, { timeout: 60_000, intervals: [3_000] }).toBe(false);

  // ---- Staff see the domain, its operation trail and no passwords --------------------------------------------
  await admin.goto(`/admin/email/domains?search=${domain}`);
  await expect(admin.getByTestId("staff-mail-domain").filter({ hasText: domain })).toContainText("E2E Mailcow");
  await admin.goto(`/admin/email/operations?search=${domain}`);
  await expect(admin.getByTestId("mail-operation").filter({ hasText: "Create mailbox" }).first()).toContainText(/Succeeded|Done/i);
  expect(await admin.content()).not.toContain(MAILBOX_PASSWORD);
});
