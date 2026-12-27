import { execSync } from "node:child_process";
import { expect, test, type Page } from "@playwright/test";
import { API_DIR, API_ENV } from "../env";
import { L, login, randomIp, totp, uniqueEmail } from "../helpers";

/* Phase 11: staff connect a registrar account (the local e2e fake that speaks the DNSimple v2 API), verify it
   and route an extension to it. A customer searches for a domain (availability comes from the registrar),
   pays, and the registration is made and read back at the registrar before the order turns active. The
   customer then manages the domain (name servers, transfer lock), and staff see the operation trail. */

const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP";
const STAFF_PASSWORD = "Domains-Admin-2026";
const PASSWORD = "Domains-Tester-2026";
const env = { ...process.env, ...API_ENV };

async function staffLogin(page: Page) {
  const email = uniqueEmail("domainsadmin");
  execSync(`php artisan nelsis:staff:create ${email} --name="E2E Domains" --role=super-admin --password='${STAFF_PASSWORD}'`, { cwd: API_DIR, env, stdio: "pipe" });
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

/* Registrar operations are polled by the scheduler (nelsis:domains:dispatch, every minute in production). The e2e
   stack has no scheduler, so the test runs the same command, which only picks up operations that are due. */
const opState = () => { try { return execSync(`psql -h 127.0.0.1 -U nelsis nelsis_e2e -tAc "select status||' polls='||polls||' next='||coalesce(next_attempt_at::text,'-')||' upd='||updated_at||' now='||now() from domain_operations order by created_at desc limit 1"`, { env: { ...process.env, PGPASSWORD: "nelsis" }, shell: "/bin/bash" }).toString().trim(); } catch { return "?"; } };
const dispatch = () => { try { console.log("dispatch:", opState(), "→", execSync("php artisan nelsis:domains:dispatch 2>&1 | tail -c 200", { cwd: API_DIR, env, stdio: "pipe", shell: "/bin/bash" }).toString().trim().slice(-80)); } catch (e) { console.log("dispatch failed:", String((e as { stderr?: Buffer }).stderr ?? e).slice(0, 600)); } };

test.beforeEach(async ({ page }) => {
  await page.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() });
});

test("registrar setup, registering a domain through it, and managing it", async ({ page, browser }) => {
  test.setTimeout(240_000);
  const domain = `e2e-${Date.now().toString(36)}.xyz`;

  // ---- Staff: connect the registrar, verify it, route .xyz to it -------------------------------------
  const admin = await (await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": randomIp() } })).newPage();
  await staffLogin(admin);
  await admin.goto("/admin/domains");
  await expect(admin.getByRole("heading", { name: "Domains and DNS" })).toBeVisible();
  await admin.getByLabel(L("Label")).fill("E2E DNSimple");
  await admin.getByLabel(L("API address")).fill("http://127.0.0.1:8008");
  await admin.getByLabel(L("API token")).fill("E2E-DNSIMPLE-TOKEN-0123456789");
  await admin.getByLabel(L("Account id")).fill("1010");
  await admin.getByRole("button", { name: "Add account" }).click();
  const row = admin.getByTestId("registrar-account").filter({ hasText: "E2E DNSimple" });
  await expect(row).toBeVisible();
  // Secrets are never shown back, only that they are set.
  await expect(row).toContainText("Credentials set: api_token, account_id");
  await expect(admin.getByText("E2E-DNSIMPLE-TOKEN-0123456789")).toHaveCount(0);
  await row.getByRole("button", { name: "Test connection" }).click();
  await expect(row).toContainText("Passed");

  await admin.goto("/admin/domains/tlds");
  const tld = admin.getByTestId("tld-row").filter({ has: admin.getByText(".xyz", { exact: true }) });
  await tld.getByLabel("Registrar for .xyz").selectOption({ label: "E2E DNSimple" });
  await tld.getByLabel("Lock").check();
  await tld.getByRole("button", { name: "Save" }).click();
  await expect(tld.getByLabel("Registrar for .xyz")).toHaveValue(/.+/);
  await expect(tld.getByRole("button", { name: "Save" })).toBeDisabled();

  // ---- Customer: search (answered by the registrar), pay, and wait for the registrar's confirmation --
  const email = uniqueEmail("domainbuyer");
  execSync(`php artisan nelsis:demo-customer ${email} --password='${PASSWORD}' --name="Domain Tester"`, { cwd: API_DIR, env, stdio: "pipe" });
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/domains");
  await page.getByRole("search", { name: "Domain availability" }).locator("input").first().fill(domain);
  await page.keyboard.press("Enter");
  await page.locator("li", { hasText: domain }).getByRole("button", { name: "Add to cart" }).click();
  await expect(page.getByText("In cart").first()).toBeVisible();
  await page.goto("/cart");
  await page.getByRole("combobox", { name: /Country/ }).selectOption("BD");
  await page.getByRole("link", { name: /Check ?out/i }).first().click();
  await expect(page).toHaveURL((u) => u.pathname === "/checkout");
  await page.getByRole("combobox", { name: /Country/ }).selectOption("BD");
  await page.getByRole("textbox", { name: L("Address") }).fill("House 1, Road 2");
  await page.getByRole("textbox", { name: L("City") }).fill("Dhaka");
  // The registry needs a reachable registrant, so checkout refuses to go on without these.
  await page.getByRole("radio", { name: /Test payment/ }).check();
  await page.getByLabel(/I agree to the Terms of Service/).check();
  await page.getByRole("button", { name: /Place order and pay/ }).click();
  await expect(page.getByText("A phone number is required to register or transfer a domain.")).toBeVisible();
  await page.getByRole("textbox", { name: L("Phone") }).fill("+8801711000000");
  await page.getByRole("textbox", { name: L("Postcode") }).fill("1207");
  await page.getByRole("button", { name: /Place order and pay/ }).click();
  await expect(page).toHaveURL(/\/payments\/sandbox\//);
  await page.getByRole("button", { name: "Approve payment" }).click();
  await expect(page.getByTestId("payment-result")).toHaveAttribute("data-status", "succeeded");
  await page.getByRole("link", { name: "View your order" }).click();
  await expect.poll(async () => { dispatch(); await page.reload(); return page.getByTestId("order-status").innerText(); }, { timeout: 90_000, intervals: [3_500] }).toBe("Active");

  // ---- Customer: the domain page --------------------------------------------------------------------
  await page.goto("/account/domains");
  await page.getByRole("link", { name: domain }).click();
  await expect(page.getByRole("heading", { name: domain })).toBeVisible();
  await expect(page.getByText("Your domains team", { exact: false })).toHaveCount(0);
  await page.getByRole("textbox", { name: L("Name servers") }).fill("ns1.example-dns.net\nns2.example-dns.net");
  await page.getByRole("button", { name: "Update name servers" }).click();
  await expect.poll(async () => { dispatch(); await page.reload(); return page.getByText("ns2.example-dns.net").count(); }, { timeout: 60_000, intervals: [3_500] }).toBeGreaterThan(0);
  await page.getByRole("button", { name: /Turn transfer lock off/i }).click();
  await expect.poll(async () => { dispatch(); await page.reload(); return page.getByRole("button", { name: /Turn transfer lock on/i }).count(); }, { timeout: 60_000, intervals: [3_500] }).toBeGreaterThan(0);

  // ---- Customer: renews the domain. The renewal is an order that must be paid; the registrar confirms it ----------------
  await page.getByRole("button", { name: "Add renewal to cart" }).click();
  await expect(page.getByText("In cart").first()).toBeVisible();   // the server confirmed the line before we leave the page
  await page.goto("/cart");
  await page.getByRole("combobox", { name: /Country/ }).selectOption("BD");
  await page.getByRole("link", { name: /Check ?out/i }).first().click();
  await expect(page).toHaveURL((u) => u.pathname === "/checkout");
  await page.getByRole("combobox", { name: /Country/ }).selectOption("BD");
  await page.getByRole("textbox", { name: L("Address") }).fill("House 1, Road 2");
  await page.getByRole("textbox", { name: L("City") }).fill("Dhaka");
  await page.getByRole("textbox", { name: L("Phone") }).fill("+8801711000000");
  await page.getByRole("textbox", { name: L("Postcode") }).fill("1207");
  await page.getByRole("radio", { name: /Test payment/ }).check();
  await page.getByLabel(/I agree to the Terms of Service/).check();
  await page.getByRole("button", { name: /Place order and pay/ }).click();
  await expect(page).toHaveURL(/\/payments\/sandbox\//);
  await page.getByRole("button", { name: "Approve payment" }).click();
  await expect(page.getByTestId("payment-result")).toHaveAttribute("data-status", "succeeded");
  await page.getByRole("link", { name: "View your order" }).click();
  await expect.poll(async () => { dispatch(); await page.reload(); return page.getByTestId("order-status").innerText(); }, { timeout: 90_000, intervals: [3_500] }).toBe("Active");

  // ---- Staff see the same domain and its operation trail ---------------------------------------------
  await admin.goto(`/admin/domains/portfolio?search=${domain}`);
  await expect(admin.getByTestId("staff-domain").filter({ hasText: domain })).toContainText("E2E DNSimple");
  await admin.goto(`/admin/domains/operations?search=${domain}`);
  await expect(admin.getByTestId("domain-operation").filter({ hasText: domain }).first()).toBeVisible();
  await expect(admin.getByTestId("domain-operation").filter({ hasText: domain }).filter({ hasText: "Register" }).first()).toContainText(/Succeeded|Done/i);
  await expect(admin.getByTestId("domain-operation").filter({ hasText: domain }).filter({ hasText: "Renew" }).first()).toContainText(/Succeeded|Done/i);
});
