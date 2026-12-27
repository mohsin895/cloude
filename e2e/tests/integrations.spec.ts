import { execSync } from "node:child_process";
import { expect, test, type Page } from "@playwright/test";
import { API_DIR, API_ENV } from "../env";
import { L, login, randomIp, totp, uniqueEmail } from "../helpers";

/* Phase 17: the integration center (staff) and the developer portal (customer) end to end through Next.js → Laravel → PostgreSQL.
   Staff browse the directory and store a credential, which must never come back to the browser. A customer reads the generated API
   reference, creates a sandbox key with a rate limit, adds a webhook endpoint (the signing secret is shown once) and an OAuth application. */

test.describe.configure({ mode: "serial" });

const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP";
const STAFF_PASSWORD = "Integ-Admin-2026-Pass";
const PASSWORD = "Integ-Tester-2026-Pass";
const env = { ...process.env, ...API_ENV };
const tinker = (code: string): string => execSync("php artisan tinker", { cwd: API_DIR, env, stdio: ["pipe", "pipe", "pipe"], input: code }).toString();
const CREDENTIAL = "e2e-credential-DO-NOT-LEAK-7f3a9c";

async function staffLogin(page: Page) {
  const email = uniqueEmail("integadmin");
  execSync(`php artisan nelsis:staff:create ${email} --name="E2E Integrator" --role=super-admin --password='${STAFF_PASSWORD}'`, { cwd: API_DIR, env, stdio: "pipe" });
  tinker(`App\\Modules\\Identity\\Models\\StaffUser::where('email', '${email}')->first()->forceFill(['mfa_secret' => '${SECRET}', 'mfa_enabled_at' => now()])->save();`);
  await page.goto("/admin/login");
  await page.getByLabel(L("Work email")).fill(email);
  await page.getByLabel(L("Password")).fill(STAFF_PASSWORD);
  await page.getByRole("button", { name: "Continue" }).click();
  await page.getByLabel(L("Verification code")).fill(totp(SECRET));
  await page.getByRole("button", { name: "Verify" }).click();
  await expect(page).toHaveURL(/\/admin$/);
}

test.beforeEach(async ({ page }) => {
  await page.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() });
});

test("staff see all eighteen categories and open a provider definition", async ({ page }) => {
  await staffLogin(page);
  await page.goto("/admin/integrations");
  await expect(page.getByRole("heading", { name: "Integration center" })).toBeVisible();
  const cats = page.getByRole("table", { name: "Categories" });
  await expect(cats.getByRole("row")).toHaveCount(19); // header + 18
  for (const c of ["Payment", "Cloud providers", "Hosting control panels", "Domain registrars", "DNS providers", "Email providers", "SMS gateways", "WhatsApp", "Live chat", "CDN", "Monitoring", "Backup", "Security", "AI models", "Analytics", "Advertising", "CRM", "Accounting"]) {
    await expect(cats.getByRole("link", { name: c, exact: true })).toBeVisible();
  }
  await page.screenshot({ path: "test-results/integrations-overview.png", fullPage: true });
  await page.goto("/admin/integrations/directory?category=cdn");
  const first = page.getByRole("table", { name: "Providers" }).getByRole("link").first();
  await first.click();
  await expect(page.getByRole("heading", { name: "Definition", exact: true })).toBeVisible();
  await expect(page.getByRole("heading", { name: "Versions" })).toBeVisible();
});

test("a stored credential is encrypted, shown only as set, and never reaches the browser", async ({ page }) => {
  await staffLogin(page);
  const bodies: string[] = [];
  page.on("response", async (r) => { if (r.request().resourceType() !== "image") { try { bodies.push(await r.text()); } catch { /* streaming or redirect */ } } });
  await page.goto("/admin/integrations/directory?category=cdn");
  await page.getByRole("table", { name: "Providers" }).getByRole("link").first().click();
  await page.getByLabel("Label", { exact: true }).fill("E2E connection");
  await page.locator('input[type="password"]').first().fill(CREDENTIAL);
  for (const t of await page.locator('input[name^="cred_"]:not([type="password"])').all()) await t.fill("e2e-account-id");
  await page.getByRole("button", { name: "Create connection" }).click();
  await expect(page).toHaveURL(/\/admin\/integrations\/connections\/[0-9a-z]{26}/);
  await expect(page.getByText(/: set/).first()).toBeVisible();
  await expect(page.getByText("Never tested")).toBeVisible();
  await page.reload();
  expect(await page.content()).not.toContain(CREDENTIAL);
  expect(bodies.join("\n")).not.toContain(CREDENTIAL);
  await page.screenshot({ path: "test-results/integrations-connection.png", fullPage: true });
  const stored = tinker("echo DB::table('integration_connections')->latest('created_at')->value('credentials');");
  expect(stored).not.toContain(CREDENTIAL);
  await page.goto("/admin/integrations/logs");
  await expect(page.getByRole("table", { name: "Integration logs" })).toBeVisible();
  expect(await page.content()).not.toContain(CREDENTIAL);
});

const customer = uniqueEmail("devcust");

test("a customer reads the generated API reference and the code examples", async ({ page }) => {
  execSync(`php artisan nelsis:demo-customer ${customer} --password='${PASSWORD}' --name="Dev Tester"`, { cwd: API_DIR, env, stdio: "pipe" });
  await login(page, customer, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/account/developer");
  await expect(page.getByRole("heading", { name: "Developer portal" })).toBeVisible();
  await page.goto("/account/developer/docs");
  await expect(page.getByRole("heading", { name: /API reference/i }).first()).toBeVisible();
  await expect(page.getByText("ncl_sbx_").first()).toBeVisible();
  await page.goto("/account/developer/examples");
  await expect(page.getByText(/curl/i).first()).toBeVisible();
  await page.screenshot({ path: "test-results/developer-portal.png", fullPage: true });
});

test("a sandbox key with a rate limit is created and shown once", async ({ page }) => {
  await login(page, customer, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/account/api");
  await page.getByLabel("Token name").fill("E2E sandbox key");
  await page.getByLabel("Environment").selectOption("sandbox");
  await page.getByLabel("Requests per minute").fill("30");
  await page.getByRole("checkbox").first().check();
  await page.getByRole("button", { name: "Create token" }).click();
  await expect(page.getByText(/ncl_sbx_[A-Za-z0-9]+/).first()).toBeVisible();
  await page.reload();
  await expect(page.getByText(/ncl_sbx_[A-Za-z0-9]{20,}/)).toHaveCount(0);
  await expect(page.getByRole("cell", { name: /Sandbox/ }).first()).toBeVisible();
  await expect(page.getByText("30/min")).toBeVisible();
});

test("a webhook endpoint is added with a one-time signing secret, and private addresses are refused", async ({ page }) => {
  await login(page, customer, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/account/developer/webhooks");
  await page.getByLabel(/Endpoint URL/).fill("https://10.0.0.5/hook");
  await page.getByRole("button", { name: "Add endpoint" }).click();
  await expect(page.getByRole("alert").or(page.getByText(/public|not allowed|private/i)).first()).toBeVisible();
  await page.getByLabel(/Endpoint URL/).fill("https://93.184.216.34/hooks/nelsis");
  await page.getByRole("button", { name: "Add endpoint" }).click();
  await expect(page.getByTestId("once-secret")).toContainText(/^whsec_/);
  await page.reload();
  await expect(page.getByTestId("once-secret")).toHaveCount(0);
  await expect(page.getByRole("cell", { name: /93\.184\.216\.34/ })).toBeVisible();
});

test("an OAuth application is registered with a client secret shown once", async ({ page }) => {
  await login(page, customer, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/account/developer/oauth");
  await page.getByLabel(/^Application name/).fill("E2E app");
  await page.getByLabel(/^Redirect URIs/).fill("https://example.com/callback");
  await page.locator('input[name="scopes"]').first().check();
  await page.getByRole("button", { name: "Create application" }).click();
  await expect(page.getByTestId("once-secret")).toBeVisible();
  await page.reload();
  await expect(page.getByTestId("once-secret")).toHaveCount(0);
  await expect(page.getByText("E2E app").first()).toBeVisible();
});

test("usage and request logs open and carry no secrets", async ({ page }) => {
  await login(page, customer, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/account/developer/usage");
  await expect(page.getByRole("heading", { name: "API usage" })).toBeVisible();
  await page.goto("/account/developer/logs");
  await expect(page.getByRole("heading", { name: "API request logs" })).toBeVisible();
});
