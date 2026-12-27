import { execSync } from "node:child_process";
import { expect, test, type Page } from "@playwright/test";
import { API_DIR, API_ENV } from "../env";
import { L, login, randomIp, totp, uniqueEmail } from "../helpers";

/* Phase 09: a staff member adds a cPanel/WHM server (here the local e2e fake that speaks WHM API 1),
   tests it and maps a plan; a customer orders shared hosting, pays, and the account is created on the
   panel through the real cPanel adapter before the order turns active; the customer then uses the
   hosting dashboard (databases, DNS, activity) and sees a staff suspension. */

const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP";
const STAFF_PASSWORD = "Hosting-Admin-2026";
const PASSWORD = "Hosting-Tester-2026";
const WHM_TOKEN = "E2E-WHM-TOKEN-0123456789";
const env = { ...process.env, ...API_ENV };

async function staffLogin(page: Page) {
  const email = uniqueEmail("hostadmin");
  execSync(`php artisan nelsis:staff:create ${email} --name="E2E Hosting" --role=super-admin --password='${STAFF_PASSWORD}'`, { cwd: API_DIR, env, stdio: "pipe" });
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

test.beforeEach(async ({ page }) => {
  await page.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() });
});

test("server setup, automated hosting provisioning on the panel, and the customer hosting dashboard", async ({ page, browser }) => {
  test.setTimeout(180_000);
  // ---- Staff: add the panel server, test it, use it, map the plan ---------------------------------
  const admin = await (await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": randomIp() } })).newPage();
  await staffLogin(admin);
  await admin.getByRole("link", { name: "Hosting panels" }).click();
  await expect(admin.getByRole("heading", { name: "Hosting panels" })).toBeVisible();
  await admin.getByLabel(L("Name")).fill("E2E WHM");
  await admin.getByLabel(L("Hostname")).fill("127.0.0.1");
  await admin.getByLabel(L("Port (blank = panel default)")).fill("2087");
  await admin.getByLabel(L("API token / key")).fill(WHM_TOKEN);
  await admin.getByRole("button", { name: "Add and test" }).click();
  await expect(admin.getByRole("link", { name: "E2E WHM" })).toBeVisible();
  await admin.getByRole("link", { name: "E2E WHM" }).click();
  await expect(admin.getByTestId("test-message")).toContainText("Connected: Cpanel 11.126");
  await admin.getByRole("button", { name: "Use for new accounts" }).click();
  await expect(admin.getByText("active", { exact: true }).first()).toBeVisible();

  await admin.goto("/admin/hosting/packages");
  await admin.getByLabel(L("Catalogue plan")).selectOption({ label: "Shared Hosting — Plus" });
  await admin.getByLabel(L("Package name on the panel")).fill("nelsis_plus");
  await admin.getByLabel(L("Databases")).fill("3");
  await admin.getByRole("button", { name: "Save mapping" }).click();
  await expect(admin.locator("tbody tr", { hasText: "nelsis_plus" })).toBeVisible();

  // ---- Customer: order shared hosting and pay -----------------------------------------------------
  const email = uniqueEmail("hoster");
  execSync(`php artisan nelsis:demo-customer ${email} --password='${PASSWORD}' --name="Hosting Tester"`, { cwd: API_DIR, env, stdio: "pipe" });
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  const domain = `e2e-${Date.now().toString(36)}.com`;
  await page.goto("/order/shared-hosting/plus?currency=BDT&location=sin&cycle=monthly");
  for (let i = 0; i < 4 && !(await page.getByLabel(L("Domain for this service")).isVisible()); i++) await page.getByRole("button", { name: "Continue" }).click();
  await page.getByLabel(L("Domain for this service")).fill(domain);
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
  // The panel created and confirmed the account during fulfilment, so the order is active.
  await expect(page.getByTestId("order-status")).toHaveText("Active");

  // ---- Customer: the hosting dashboard -------------------------------------------------------------
  await page.goto("/account/services/hosting");
  await page.getByRole("link", { name: domain }).click();
  await page.getByTestId("open-hosting").click();
  await expect(page.getByRole("heading", { name: domain })).toBeVisible();
  await expect(page.getByText("Active").first()).toBeVisible();
  const username = (await page.getByTestId("panel-username").textContent())!.trim();
  expect(username).toMatch(/^[a-z][a-z0-9]{7}$/);
  await expect(page.getByTestId("usage")).toContainText("Disk");

  await page.getByRole("navigation", { name: "Hosting" }).getByRole("link", { name: "Databases", exact: true }).click();
  const db = page.getByTestId("create-database");
  await db.getByLabel(L("Database name")).fill("shop");
  await db.getByRole("button", { name: "Generate" }).click();
  await db.getByRole("button", { name: "Create database" }).click();
  await expect(page.getByText("Sent to the control panel")).toBeVisible();
  await expect(page.locator("tbody tr", { hasText: `${username}_shop` })).toBeVisible();

  await page.getByRole("navigation", { name: "Hosting" }).getByRole("link", { name: "DNS", exact: true }).click();
  const dns = page.getByTestId("add-dns");
  await dns.getByLabel(L("Name")).fill("www");
  await dns.getByLabel(L("IPv4 address")).fill("203.0.113.77");
  await dns.getByRole("button", { name: "Add record" }).click();
  await expect(page.locator("tbody tr", { hasText: "203.0.113.77" })).toBeVisible();

  await page.getByRole("navigation", { name: "Hosting" }).getByRole("link", { name: "Activity", exact: true }).click();
  await expect(page.getByTestId("operation").filter({ hasText: "Create database" })).toContainText("Succeeded");

  // ---- Staff suspends at the panel; the customer sees it ------------------------------------------
  await admin.goto("/admin/hosting/accounts");
  await admin.getByRole("link", { name: domain }).click();
  await admin.getByLabel(L("Reason (recorded)")).first().fill("Abuse report under review");
  await admin.getByRole("button", { name: "Suspend at the panel" }).click();
  await expect(admin.getByText("suspended").first()).toBeVisible();
  await page.goto("/account/services/hosting");
  await page.getByRole("link", { name: domain }).click();
  await page.getByTestId("open-hosting").click();
  await expect(page.getByText("This account is suspended on the control panel.")).toBeVisible();
});
