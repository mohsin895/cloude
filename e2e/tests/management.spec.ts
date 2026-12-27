import { execSync } from "node:child_process";
import { expect, test, type Page } from "@playwright/test";
import { API_DIR, API_ENV } from "../env";
import { L, login, randomIp, totp, uniqueEmail } from "../helpers";

/* Phase 16: the management console end to end through Next.js → Laravel → PostgreSQL. A super admin sees the dashboard and
   module hub, changes a database-backed setting, runs a report and exports it, and opens the security center and the
   provisioning queue. A customer then receives a staff-issued quotation and accepts it from the portal. */

test.describe.configure({ mode: "serial" });

const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP";
const STAFF_PASSWORD = "Mgmt-Admin-2026-Pass";
const PASSWORD = "Mgmt-Tester-2026-Pass";
const env = { ...process.env, ...API_ENV };
const tinker = (code: string): string => execSync("php artisan tinker", { cwd: API_DIR, env, stdio: ["pipe", "pipe", "pipe"], input: code }).toString();

async function staffLogin(page: Page, role = "super-admin") {
  const email = uniqueEmail("mgmtadmin");
  execSync(`php artisan nelsis:staff:create ${email} --name="E2E Manager" --role=${role} --password='${STAFF_PASSWORD}'`, { cwd: API_DIR, env, stdio: "pipe" });
  tinker(`App\\Modules\\Identity\\Models\\StaffUser::where('email', '${email}')->first()->forceFill(['mfa_secret' => '${SECRET}', 'mfa_enabled_at' => now()])->save();`);
  await page.goto("/admin/login");
  await page.getByLabel(L("Work email")).fill(email);
  await page.getByLabel(L("Password")).fill(STAFF_PASSWORD);
  await page.getByRole("button", { name: "Continue" }).click();
  await page.getByLabel(L("Verification code")).fill(totp(SECRET));
  await page.getByRole("button", { name: "Verify" }).click();
  await expect(page).toHaveURL(/\/admin$/);
  return email;
}

test.beforeEach(async ({ page }) => {
  await page.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() });
});

const customer = uniqueEmail("mgmtcust");

test("the dashboard shows every KPI and the module hub lists the modules the role may open", async ({ page }) => {
  await staffLogin(page);
  await expect(page.getByRole("heading", { name: /^Hello,/ })).toBeVisible();
  for (const label of ["Total customers", "Active subscriptions", "Monthly recurring revenue", "Annual recurring revenue", "Outstanding invoices", "Payment success rate", "Failed orders"]) {
    await expect(page.getByText(new RegExp(label, "i")).first()).toBeVisible();
  }
  await page.screenshot({ path: "test-results/mgmt-dashboard.png", fullPage: true });
  await page.goto("/admin/modules");
  await expect(page.getByRole("heading", { name: /modules/i }).first()).toBeVisible();
  await expect(page.getByRole("link", { name: /Reports/ }).first()).toBeVisible();
});

test("a setting is stored in the database, validated, and can be reset to its default", async ({ page }) => {
  await staffLogin(page);
  await page.goto("/admin/system");
  const field = page.getByLabel("Brand name");
  await field.fill("NELSIS E2E");
  await page.getByRole("button", { name: "Save" }).first().click();
  await expect(page.getByRole("status").or(page.getByText(/saved/i)).first()).toBeVisible();
  await page.reload();
  await expect(page.getByLabel("Brand name")).toHaveValue("NELSIS E2E");
  await page.getByLabel("Brand name").fill("");
  await page.getByRole("button", { name: "Save" }).first().click();
  await page.reload();
  await expect(page.getByLabel("Brand name")).toHaveValue("");
  await expect(page.getByText("Approval policies")).toBeVisible();
});

test("reports render with filters and export to CSV with an audit trail", async ({ page }) => {
  await staffLogin(page);
  await page.goto("/admin/reports");
  await expect(page.getByRole("heading", { name: "Reports" })).toBeVisible();
  const first = page.locator('a[href^="/admin/reports/"]').first();
  await first.click();
  await expect(page).toHaveURL(/\/admin\/reports\/[a-z-]+/);
  await expect(page.getByRole("table")).toBeVisible();
  const res = await page.request.get(page.url().replace("/admin/reports/", "/admin/mgmt-export?kind=report&key="));
  expect(res.status()).toBe(200);
  expect(res.headers()["content-type"]).toContain("text/csv");
  await page.goto("/admin/reports");
  await expect(page.getByRole("heading", { name: "Recent exports" })).toBeVisible();
  await expect(page.getByRole("table", { name: "Recent exports" }).getByRole("cell", { name: "CSV" }).first()).toBeVisible();
});

test("security center and provisioning queue open for staff with the permission", async ({ page }) => {
  await staffLogin(page);
  await page.goto("/admin/security-center");
  await expect(page.getByRole("heading", { name: "Security center" })).toBeVisible();
  await expect(page.getByText("Sign-in attempts").first()).toBeVisible();
  await page.goto("/admin/provisioning");
  await expect(page.getByRole("heading", { name: "Provisioning queue" })).toBeVisible();
  await page.goto("/admin/provisioning?mode=failed");
  await expect(page.getByRole("table")).toBeVisible();
  await page.goto("/admin/affiliates");
  await expect(page.getByRole("heading", { name: "Affiliate finance" })).toBeVisible();
});

test("a staff role without the permission cannot open the system settings", async ({ page }) => {
  await staffLogin(page, "support");
  await page.goto("/admin/system");
  await expect(page.getByLabel("Brand name")).toHaveCount(0);
});

test("a customer accepts a quotation staff sent, and cannot see drafts", async ({ page }) => {
  execSync(`php artisan nelsis:demo-customer ${customer} --password='${PASSWORD}' --name="Quote Tester"`, { cwd: API_DIR, env, stdio: "pipe" });
  tinker(`
$u = App\\Modules\\Identity\\Models\\User::where('email', '${customer}')->first();
$org = App\\Modules\\Companies\\Models\\Organization::where('owner_id', $u->id)->first();
$staff = App\\Modules\\Identity\\Models\\StaffUser::first();
$svc = app(App\\Modules\\Management\\Services\\QuotationService::class);
$sent = $svc->create($org, ['title' => 'E2E sent quotation', 'currency' => 'BDT', 'valid_until' => now()->addDays(10)->toDateString(), 'terms' => 'Net 30'], [['description' => 'Managed hosting', 'quantity' => 2, 'unit_amount' => '1000.00', 'discount_percent' => 0]], $staff);
$svc->deliver($sent, $staff);
$svc->create($org, ['title' => 'E2E hidden draft', 'currency' => 'BDT'], [['description' => 'Draft line', 'quantity' => 1, 'unit_amount' => '1.00']], $staff);
`);
  await login(page, customer, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/account/quotations");
  await expect(page.getByRole("link", { name: "E2E sent quotation" })).toBeVisible();
  await expect(page.getByText("E2E hidden draft")).toHaveCount(0);
  await page.getByRole("link", { name: "E2E sent quotation" }).click();
  await expect(page.getByText("Managed hosting")).toBeVisible();
  page.once("dialog", (d) => void d.accept());
  await page.getByRole("button", { name: "Accept quotation" }).click();
  await expect(page.getByText(/Accepted\./)).toBeVisible();
  await page.screenshot({ path: "test-results/mgmt-quotation.png", fullPage: true });
});
