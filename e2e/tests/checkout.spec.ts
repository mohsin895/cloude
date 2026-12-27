import { execSync } from "node:child_process";
import { expect, test, type Page } from "@playwright/test";
import { API_DIR, API_ENV } from "../env";
import { L, login, randomIp, totp, uniqueEmail } from "../helpers";

/* Phase 07: cart → sign-in → checkout → payment (development sandbox) → verification → order →
   provisioning → activation, plus failed payments, retries, bank transfers and staff intervention,
   all through Next.js → Laravel → PostgreSQL. */

const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP";
const STAFF_PASSWORD = "Orders-Admin-2026";
const PASSWORD = "Checkout-Tester-2026";
const env = { ...process.env, ...API_ENV };

function customer(): string {
  const email = uniqueEmail("buyer");
  execSync(`php artisan nelsis:demo-customer ${email} --password='${PASSWORD}' --name="Checkout Tester"`, { cwd: API_DIR, env, stdio: "pipe" });
  return email;
}

function staff(role: string): string {
  const email = uniqueEmail(role);
  execSync(`php artisan nelsis:staff:create ${email} --name="E2E ${role}" --role=${role} --password='${STAFF_PASSWORD}'`, { cwd: API_DIR, env, stdio: "pipe" });
  execSync("php artisan tinker", { cwd: API_DIR, env, stdio: ["pipe", "pipe", "pipe"],
    input: `App\\Modules\\Identity\\Models\\StaffUser::where('email', '${email}')->first()->forceFill(['mfa_secret' => '${SECRET}', 'mfa_enabled_at' => now()])->save();` });
  return email;
}

async function staffLogin(page: Page, role: string) {
  await page.goto("/admin/login");
  await page.getByLabel(L("Work email")).fill(staff(role));
  await page.getByLabel(L("Password")).fill(STAFF_PASSWORD);
  await page.getByRole("button", { name: "Continue" }).click();
  await page.getByLabel(L("Verification code")).fill(totp(SECRET));
  await page.getByRole("button", { name: "Verify" }).click();
  await expect(page).toHaveURL(/\/admin$/);
}

async function addVps(page: Page) {
  await page.goto("/order/vps/vps-2?currency=BDT&location=sin&cycle=monthly");
  for (let i = 0; i < 3; i++) await page.getByRole("button", { name: "Continue" }).click();
  await page.getByRole("button", { name: "Add to cart" }).click();
  await expect(page).toHaveURL(/\/cart$/);
}

/** Fills the checkout form; the payment method is chosen by its visible name. */
async function fillCheckout(page: Page, method: RegExp) {
  await expect(page).toHaveURL((u) => u.pathname === "/checkout");
  await page.getByRole("combobox", { name: /Country/ }).selectOption("BD");
  await expect(page.getByTestId("checkout-total")).toHaveText(/৳/);
  await page.getByRole("textbox", { name: L("Address") }).fill("House 1, Road 2");
  await page.getByRole("textbox", { name: L("City") }).fill("Dhaka");
  // A domain in the cart needs a reachable registrant, so phone and postcode are required (they are optional otherwise).
  await page.getByRole("textbox", { name: L("Phone") }).fill("+8801711000000");
  await page.getByRole("textbox", { name: L("Postcode") }).fill("1207");
  await page.getByRole("radio", { name: method }).check();
  await page.getByLabel(/I agree to the Terms of Service/).check();
}

test.beforeEach(async ({ page }) => {
  await page.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() });
});

test("guest cart to an active order: sign-in, checkout, verified payment, provisioning, activation", async ({ page, browser }) => {
  const email = customer();
  const domain = `e2e-${Date.now().toString(36)}.com`;
  await addVps(page);

  await page.goto("/domains");
  await page.getByRole("search", { name: "Domain availability" }).locator("input").first().fill(domain);
  await page.keyboard.press("Enter");
  await page.locator("li", { hasText: domain }).getByRole("button", { name: "Add to cart" }).click();
  await expect(page.getByText("In cart").first()).toBeVisible();

  await page.goto("/cart");
  await expect(page.getByTestId("cart-item")).toHaveCount(2);
  await page.getByRole("combobox", { name: /Country/ }).selectOption("BD");
  await expect(page.getByTestId("cart-total")).toHaveText("৳3,335.00"); // ৳1,450 VPS + ৳1,450 .com, + 15% demo VAT
  await page.getByRole("link", { name: "Sign in to check out" }).click();
  await page.getByLabel(L("Email")).fill(email);
  await page.getByLabel(L("Password")).fill(PASSWORD);
  await page.getByRole("button", { name: "Sign in" }).click();

  // The guest cart followed the customer through sign-in.
  await fillCheckout(page, /Test payment/);
  await expect(page.getByTestId("checkout-total")).toHaveText("৳3,335.00");
  // Double-clicking "Place order" still creates one order (the form keeps one Idempotency-Key).
  await page.getByRole("button", { name: /Place order and pay/ }).evaluate((b: HTMLButtonElement) => { b.form!.requestSubmit(b); b.form!.requestSubmit(b); });
  await expect(page).toHaveURL(/\/payments\/sandbox\//);
  await expect(page.getByText("TEST PAYMENT — development only")).toBeVisible();
  await expect(page.getByTestId("sandbox-amount")).toHaveText("৳3,335.00");
  await page.getByRole("button", { name: "Approve payment" }).click();

  await expect(page.getByTestId("payment-result")).toHaveAttribute("data-status", "succeeded");
  await page.getByRole("link", { name: "View your order" }).click();
  await expect(page.getByTestId("order-status")).toHaveText("Provisioning");
  await expect(page.getByTestId("order-item")).toHaveCount(2);
  const orderUrl = page.url();
  await page.goto("/account/orders");
  await expect(page.locator("tbody tr", { hasText: "Provisioning" })).toHaveCount(1);

  // Support sets the services up by hand (no provider automation yet) and completes each item.
  const admin = await (await browser.newContext()).newPage();
  await admin.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() });
  await staffLogin(admin, "support");
  await admin.goto(`/admin/orders/${orderUrl.split("/").pop()}`);
  for (const item of await admin.getByTestId("admin-order-item").all()) {
    await item.getByText("Complete provisioning").click();
    const ref = item.getByRole("textbox", { name: /Provider reference|Registrar reference/ });
    await ref.fill("E2E-REF-1");
    await item.getByLabel(/The service is set up and working/).check();
    await item.getByRole("button", { name: "Mark as set up" }).click();
    await expect(item.getByText("active", { exact: true }).first()).toBeVisible();
  }
  await expect(admin.getByTestId("admin-order-status")).toHaveText("Active");

  await page.goto(orderUrl);
  await expect(page.getByTestId("order-status")).toHaveText("Active");
  await expect(page.getByRole("link", { name: "Manage service" }).first()).toBeVisible();
});

test("a declined payment leaves the order open and a retry pays it", async ({ page }) => {
  const email = customer();
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await addVps(page);
  await page.getByRole("link", { name: "Checkout" }).click();
  await fillCheckout(page, /Test payment/);
  await page.getByRole("button", { name: /Place order and pay/ }).click();
  await page.getByRole("button", { name: /Decline/ }).click();

  await expect(page.getByTestId("payment-result")).toHaveAttribute("data-status", "failed");
  await expect(page.getByText("The test card was declined.")).toBeVisible();
  await page.getByRole("link", { name: "Try again" }).click();
  await expect(page.getByTestId("order-status")).toHaveText("Awaiting payment");
  await page.getByRole("button", { name: "Try again" }).click();
  await page.getByRole("button", { name: "Approve payment" }).click();
  await expect(page.getByTestId("payment-result")).toHaveAttribute("data-status", "succeeded");
  await page.getByRole("link", { name: "View your order" }).click();
  await expect(page.getByText("Failed").first()).toBeVisible(); // attempt 1 stays on record
  await expect(page.getByText("Confirmed", { exact: true })).toBeVisible();
});

test("bank transfer: reference shown, customer reports it, billing confirms against the statement", async ({ page, browser }) => {
  const email = customer();
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await addVps(page);
  await page.getByRole("link", { name: "Checkout" }).click();
  await fillCheckout(page, /Bank transfer/);
  await page.getByRole("button", { name: /Place order and pay/ }).click();

  await expect(page.getByTestId("order-status")).toHaveText("Awaiting payment");
  await expect(page.getByText("DEMO BANK DETAILS")).toBeVisible();
  const reference = (await page.getByTestId("payment-reference").textContent())!.trim();
  expect(reference).toMatch(/^NCL[A-Z0-9]{9}$/);
  await page.getByLabel(/Your bank’s transaction reference/).fill("DBBL-E2E-1");
  await page.getByRole("button", { name: "I’ve made the transfer" }).click();
  await expect(page.getByText("Transfer reported", { exact: true })).toBeVisible();
  const orderUrl = page.url().split("?")[0]!;

  const admin = await (await browser.newContext()).newPage();
  await admin.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() });
  await staffLogin(admin, "billing");
  await admin.goto("/admin/orders?queue=transfers");
  await admin.getByRole("textbox", { name: "Search" }).fill(reference);
  await admin.getByRole("button", { name: "Filter" }).click();
  await admin.locator("tbody a").first().click();
  const payment = admin.getByTestId("admin-payment").first();
  await expect(payment).toContainText("DBBL-E2E-1");
  await payment.getByRole("textbox", { name: "Bank statement reference" }).fill("STMT-0042");
  await payment.getByLabel(/I have checked the bank statement/).check();
  await payment.getByRole("button", { name: "Confirm payment" }).click();
  await expect(admin.getByTestId("admin-order-status")).toHaveText("Provisioning");

  await page.goto(orderUrl);
  await expect(page.getByTestId("order-status")).toHaveText("Provisioning");
});
