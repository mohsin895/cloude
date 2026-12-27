import { execSync } from "node:child_process";
import { expect, test, type Page } from "@playwright/test";
import { API_DIR, API_ENV } from "../env";
import { L, login, randomIp, totp, uniqueEmail } from "../helpers";

/* Phase 13: a customer pays through the development sandbox gateway (the one provider that needs no external account),
   then staff review that payment, the provider notification that confirmed it and the customer's payment history.
   The payment methods console is checked for what it must never allow: a provider cannot be switched live from
   here without a confirmed sandbox payment, live credentials and a production environment. Provider adapters are
   tested against fakes in Pest; none of them talks to a real provider from this suite. */

const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP";
const STAFF_PASSWORD = "Payments-Admin-2026";
const PASSWORD = "Payments-Tester-2026";
const env = { ...process.env, ...API_ENV };

function customer(): string {
  const email = uniqueEmail("payer");
  execSync(`php artisan nelsis:demo-customer ${email} --password='${PASSWORD}' --name="Payments Tester"`, { cwd: API_DIR, env, stdio: "pipe" });
  return email;
}

async function staffLogin(page: Page, role: string) {
  const email = uniqueEmail(role);
  execSync(`php artisan nelsis:staff:create ${email} --name="E2E ${role}" --role=${role} --password='${STAFF_PASSWORD}'`, { cwd: API_DIR, env, stdio: "pipe" });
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

test("a sandbox payment shows up for staff with its notification, and the customer sees their history", async ({ page, browser }) => {
  test.setTimeout(240_000);
  const email = customer();
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/order/vps/vps-2?currency=BDT&location=sin&cycle=monthly");
  for (let i = 0; i < 3; i++) await page.getByRole("button", { name: "Continue" }).click();
  await page.getByRole("button", { name: "Add to cart" }).click();
  await page.getByRole("link", { name: "Checkout" }).click();
  await page.getByRole("combobox", { name: /Country/ }).selectOption("BD");
  await expect(page.getByTestId("checkout-total")).toHaveText(/৳/);
  await page.getByRole("textbox", { name: L("Address") }).fill("House 1, Road 2");
  await page.getByRole("textbox", { name: L("City") }).fill("Dhaka");
  await page.getByRole("textbox", { name: L("Phone") }).fill("+8801711000000");
  await page.getByRole("textbox", { name: L("Postcode") }).fill("1207");
  await page.getByRole("radio", { name: /Test payment/ }).check();
  await page.getByLabel(/I agree to the Terms of Service/).check();
  await page.getByRole("button", { name: /Place order and pay/ }).click();
  await page.getByRole("button", { name: "Approve payment" }).click();
  await expect(page.getByTestId("payment-result")).toHaveAttribute("data-status", "succeeded");

  // Customer: payment history.
  await page.goto("/account/billing/payments");
  const mine = page.locator("tbody tr").first();
  await expect(mine).toContainText("Succeeded");
  const reference = (await mine.locator("td").nth(3).innerText()).trim();
  expect(reference.length).toBeGreaterThan(6);

  // Staff: the payment, what confirmed it, and the notification behind it.
  const admin = await (await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": randomIp() } })).newPage();
  await staffLogin(admin, "billing");
  await admin.goto(`/admin/payments?search=${encodeURIComponent(reference)}`);
  await expect(admin.getByRole("heading", { name: "Payments" })).toBeVisible();
  const row = admin.getByTestId("payment-row");
  await expect(row).toHaveCount(1);
  await expect(row).toContainText("Succeeded");
  await row.getByRole("link").first().click();
  await expect(admin.getByRole("heading", { name: /^Payment / })).toBeVisible();
  await expect(admin.getByText(reference).first()).toBeVisible();
  await expect(admin.getByText("Webhook").first()).toBeVisible();
  await expect(admin.getByText("Accepted").first()).toBeVisible();
  await expect(admin.getByText("No refunds on this payment.")).toBeVisible();
  // Finance cannot change payment methods.
  await admin.goto("/admin/settings/payments");
  await expect(admin).toHaveURL(/\/admin\?denied=system\.settings/);

  await admin.goto("/admin/payments/events");
  await expect(admin.getByRole("heading", { name: "Provider notifications" })).toBeVisible();
  await expect(admin.getByTestId("event-row").first()).toBeVisible();
  await admin.goto("/admin/payments?review=1");
  await expect(admin.getByRole("heading", { name: "Payments" })).toBeVisible();
});

test("payment methods: every provider starts in the sandbox and cannot go live from here", async ({ browser }) => {
  test.setTimeout(180_000);
  const admin = await (await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": randomIp() } })).newPage();
  await staffLogin(admin, "super-admin");
  await admin.goto("/admin/settings/payments");
  await expect(admin.getByRole("heading", { name: "Payment methods" })).toBeVisible();
  for (const name of ["aamarPay", "shurjoPay", "Card payment (Stripe)", "PayPal"]) await expect(admin.getByRole("heading", { name })).toBeVisible();

  const stripe = admin.locator("section", { has: admin.getByRole("heading", { name: "Card payment (Stripe)" }) });
  await expect(stripe.getByText("Sandbox", { exact: true }).first()).toBeVisible();
  // A live key cannot be saved as the sandbox key, and the form says why.
  await stripe.getByLabel(/Secret key.*\n?/).first().fill("sk_live_not_allowed_here");
  await stripe.getByRole("button", { name: "Save" }).click();
  await expect(stripe.getByRole("status").or(stripe.getByRole("alert")).first()).toBeVisible();

  const controls = admin.getByTestId("gateway-controls-stripe");
  await expect(controls.getByText("A sandbox payment confirmed by the provider — none yet")).toBeVisible();
  const go = controls.getByRole("button", { name: "Go live" });
  await expect(go).toBeDisabled();
  await controls.getByLabel(/Type “stripe” to confirm/).fill("stripe");
  await expect(go).toBeEnabled();
  await go.click();
  await expect(controls.getByText(/not allowed to take live payments/)).toBeVisible();
  await expect(stripe.getByText("Sandbox", { exact: true }).first()).toBeVisible();
});
