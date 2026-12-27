import { execSync } from "node:child_process";
import { expect, test, type Page } from "@playwright/test";
import { API_DIR, API_ENV } from "../env";
import { L, login, randomIp, uniqueEmail } from "../helpers";

/* The customer portal against real data: a customer filled with the labelled demo data set
   (nelsis:demo-customer), browsed through Next.js → Laravel → PostgreSQL. */

const PASSWORD = "Demo-Portal-2026";

function demoCustomer(): string {
  const email = uniqueEmail("portal");
  execSync(`php artisan nelsis:demo-customer ${email} --password='${PASSWORD}' --name="Portal Tester"`, { cwd: API_DIR, env: { ...process.env, ...API_ENV }, stdio: "pipe" });
  return email;
}

async function signIn(page: Page): Promise<string> {
  const email = demoCustomer();
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account$/);
  return email;
}

test.beforeEach(async ({ page }) => {
  await page.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() });
});

test("overview shows live figures from the API", async ({ page }) => {
  await signIn(page);
  await expect(page.getByRole("heading", { name: "Overview" })).toBeVisible();
  const kpis = page.getByTestId("kpis");
  await expect(kpis.getByText("Active services")).toBeVisible();
  await expect(kpis.getByText("Outstanding balance")).toBeVisible();
  await expect(kpis.getByText("Includes overdue invoices")).toBeVisible();
  await expect(page.getByTestId("server-status").getByText("web-01")).toBeVisible();
  await expect(page.getByRole("img", { name: /Monthly spending/ })).toBeVisible();
  await page.getByRole("button", { name: "Show table" }).first().click();
  await expect(page.getByRole("columnheader", { name: "Month" })).toBeVisible();
});

test("services: filter, open a server, queue a reboot, cancel and keep", async ({ page }) => {
  await signIn(page);
  await page.getByRole("link", { name: "VPS", exact: true }).click();
  await expect(page.getByRole("heading", { name: "VPS management" })).toBeVisible();
  await expect(page.getByRole("link", { name: "staging-01" })).toBeVisible();
  await page.getByPlaceholder("Search name, hostname or IP").fill("web");
  await page.getByRole("button", { name: "Apply" }).click();
  await expect(page.getByRole("link", { name: "staging-01" })).toHaveCount(0);
  await page.getByRole("link", { name: "web-01" }).click();

  await expect(page.getByRole("heading", { name: "web-01" })).toBeVisible();
  await expect(page.getByRole("img", { name: /CPU/ })).toBeVisible();
  await page.getByRole("button", { name: "Reboot" }).click();
  await page.getByRole("dialog").getByRole("button", { name: "Reboot" }).click();
  await expect(page.getByText(/queued|operations team/i).first()).toBeVisible();
  await page.reload();
  await expect(page.getByText("Power: reboot")).toBeVisible();
  await expect(page.getByText("An operation is in progress")).toBeVisible();

  await page.getByRole("button", { name: "Cancel service…" }).click();
  const dialog = page.getByRole("dialog");
  await dialog.getByLabel(L("Reason for cancelling")).fill("Moving to a larger plan");
  await dialog.getByRole("button", { name: "Cancel at period end" }).click();
  await expect(page.getByText(/Cancellation scheduled/)).toBeVisible();
  await page.reload();
  await expect(page.getByText(/This service is set to end on/)).toBeVisible();
  await page.getByRole("button", { name: "Keep this service" }).click();
  await expect(page.getByText(/Cancellation withdrawn/)).toBeVisible();
});

test("DNS: add, reject and delete records", async ({ page }) => {
  await signIn(page);
  await page.getByRole("link", { name: "DNS management" }).click();
  await expect(page.getByRole("heading", { name: "DNS management" })).toBeVisible();
  await page.getByRole("link", { name: /^nelsis-demo.*\.com$/ }).first().click();
  await expect(page.getByRole("heading", { name: "Add a record" })).toBeVisible();
  const form = page.getByTestId("dns-record-form").last();
  await form.getByLabel(L("Name")).fill("api");
  await form.getByLabel(L("Value")).fill("999.1.1.1");
  await form.getByRole("button", { name: "Add record" }).click();
  await expect(page.getByText("Enter an IPv4 address such as 203.0.113.10.")).toBeVisible();
  await expect(form.getByLabel(L("Name"))).toHaveValue("api"); // input survives a validation error
  await form.getByLabel(L("Value")).fill("192.0.2.200");
  await form.getByRole("button", { name: "Add record" }).click();
  await expect(page.getByText("Record added.")).toBeVisible();
  const row = page.getByRole("row", { name: /192\.0\.2\.200/ });
  await expect(row).toBeVisible();
  await row.getByRole("button", { name: /Delete A record api/ }).click();
  await page.getByRole("dialog").getByRole("button", { name: "Delete record" }).click();
  await expect(page.getByRole("row", { name: /192\.0\.2\.200/ })).toHaveCount(0);
});

test("billing: invoices filter, detail and CSV export", async ({ page }) => {
  await signIn(page);
  await page.goto("/account/billing/invoices?status=overdue");
  await expect(page.getByRole("row")).toHaveCount(2); // header + one overdue invoice
  await page.getByRole("row").nth(1).getByRole("link").click();
  await expect(page.getByRole("heading", { name: /Invoice DEMO-/ })).toBeVisible();
  // Phase 08: non-order invoices are paid online from the invoice itself.
  await expect(page.getByRole("button", { name: "Pay now" })).toBeVisible();
  await expect(page.getByText("Balance due")).toBeVisible();

  await page.goto("/account/billing/invoices");
  const download = page.waitForEvent("download");
  await page.getByRole("link", { name: "Export CSV" }).click();
  const file = await download;
  expect(file.suggestedFilename()).toMatch(/invoices.*\.csv$/);
  const text = await (await file.createReadStream()).toArray().then((c) => Buffer.concat(c).toString("utf8"));
  expect(text).toContain("DEMO-");

  await page.goto("/account/billing/wallet");
  await expect(page.getByText("Wallet top-up (demo)").first()).toBeVisible();
});

test("support: open a ticket and reply; internal notes stay hidden", async ({ page }) => {
  await signIn(page);
  await page.goto("/account/support");
  await page.getByRole("link", { name: "Website slow after migration" }).click();
  await expect(page.getByText(/OPcache/).first()).toBeVisible();
  await expect(page.getByText(/^Internal:/)).toHaveCount(0);

  await page.goto("/account/support/new");
  await page.getByLabel(L("Subject")).fill("Need a second IPv4 address");
  await page.getByLabel(L("Message")).fill("Please add one more IPv4 address to web-01 for a second site.");
  await page.getByRole("button", { name: "Open ticket" }).click();
  await expect(page.getByText("Ticket opened.")).toBeVisible();
  await page.getByLabel(L("Your reply")).fill("Reverse DNS should be mail.example.com, thanks.");
  await page.getByRole("button", { name: "Send reply" }).click();
  await expect(page.getByText("Reverse DNS should be mail.example.com, thanks.")).toBeVisible();
});

test("a technical member sees services but no billing", async ({ page }) => {
  // Inviting members through the UI is covered in organizations.spec; here the membership is created directly.
  const owner = demoCustomer();
  const tech = uniqueEmail("tech");
  const php = `$o = App\\Modules\\Identity\\Models\\User::where('email', '${owner}')->first()->memberships()->first();
$u = App\\Modules\\Identity\\Models\\User::create(['name' => 'Tech', 'email' => '${tech}', 'password' => '${PASSWORD}', 'status' => 'active', 'locale' => 'en']);
App\\Modules\\Companies\\Models\\OrganizationMember::create(['organization_id' => $o->organization_id, 'user_id' => $u->id, 'role_id' => App\\Modules\\Companies\\Services\\OrganizationService::role('technical')->id]);`;
  execSync("php artisan tinker", { cwd: API_DIR, env: { ...process.env, ...API_ENV }, input: php, stdio: ["pipe", "pipe", "pipe"] });
  await login(page, tech, PASSWORD);
  await expect(page).toHaveURL(/\/account$/);
  await expect(page.getByText("Active services")).toBeVisible();
  await expect(page.getByText("Outstanding balance")).toHaveCount(0);
  await expect(page.getByRole("link", { name: "Invoices" })).toHaveCount(0);
  await page.goto("/account/billing/invoices");
  await expect(page.getByText("You don’t have access to invoices")).toBeVisible();
});

test("mobile navigation opens the full menu", async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await signIn(page);
  await page.getByRole("button", { name: "Open menu" }).click();
  const menu = page.getByRole("dialog", { name: "Menu" });
  await expect(menu.getByRole("link", { name: "Wallet" })).toBeVisible();
  await menu.getByRole("link", { name: "Domain portfolio" }).click();
  await expect(page.getByRole("heading", { name: "Domain portfolio" })).toBeVisible();
});
