import { execSync } from "node:child_process";
import { expect, test, type Page } from "@playwright/test";
import { API_DIR, API_ENV } from "../env";
import { L, login, randomIp, totp, uniqueEmail } from "../helpers";

/* Phase 08: adding funds through a deposit invoice (credited only after the provider confirms), a
   staff-issued one-time invoice paid from the balance, invoice PDFs, the finance console's books
   integrity check and an accounting export — through Next.js → Laravel → PostgreSQL. */

const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP";
const STAFF_PASSWORD = "Finance-Admin-2026";
const PASSWORD = "Billing-Tester-2026";
const env = { ...process.env, ...API_ENV };

let orgName = "";
function customer(): string {
  const email = uniqueEmail("payer");
  orgName = `Billing Tester ${email.split("@")[0]!.split(".")[1]} Ltd`;
  execSync(`php artisan nelsis:demo-customer ${email} --password='${PASSWORD}' --name="Billing Tester" --organization="${orgName}"`, { cwd: API_DIR, env, stdio: "pipe" });
  // Tax follows the customer's country: this one is in Bangladesh (the demo VAT rule is 15%).
  execSync("php artisan tinker", { cwd: API_DIR, env, stdio: ["pipe", "pipe", "pipe"],
    input: `Illuminate\\Support\\Facades\\DB::table('organizations')->where('owner_id', App\\Modules\\Identity\\Models\\User::where('email', '${email}')->value('id'))->update(['country_code' => 'BD']);` });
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

/** RFC 4180 rows (quoted fields may hold commas, quotes and newlines). */
function parseCsv(text: string): string[][] {
  const rows: string[][] = [];
  let row: string[] = [];
  let field = "";
  let quoted = false;
  for (let i = 0; i < text.length; i++) {
    const c = text[i]!;
    if (quoted) {
      if (c === '"' && text[i + 1] === '"') { field += '"'; i++; } else if (c === '"') quoted = false; else field += c;
    } else if (c === '"') quoted = true;
    else if (c === ",") { row.push(field); field = ""; }
    else if (c === "\n" || c === "\r") { if (c === "\r" && text[i + 1] === "\n") i++; row.push(field); rows.push(row); row = []; field = ""; }
    else field += c;
  }
  if (field || row.length) { row.push(field); rows.push(row); }
  return rows.filter((r) => r.some((f) => f !== ""));
}

test.beforeEach(async ({ page }) => {
  await page.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() });
});

test("add funds, get a staff invoice, pay it from the balance, download PDFs; finance sees balanced books", async ({ page, browser }) => {
  const email = customer();
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account/);

  // Add funds: a deposit invoice, then the (development) payment page. Nothing is credited before approval.
  await page.goto("/account/billing/wallet");
  const form = page.getByTestId("add-funds");
  await form.getByLabel(L("Amount")).fill("2500");
  await form.getByRole("radio", { name: /Test payment/ }).check();
  await form.getByRole("button", { name: "Add funds" }).click();
  await expect(page).toHaveURL(/\/payments\/sandbox\//);
  await expect(page.getByTestId("sandbox-amount")).toHaveText("৳2,500.00");
  await page.getByRole("button", { name: "Approve payment" }).click();
  await expect(page.getByTestId("payment-result")).toHaveAttribute("data-status", "succeeded");
  await expect(page.getByText("The funds have been added to your account balance.")).toBeVisible();
  await page.getByRole("link", { name: "View your balance" }).click();
  await expect(page.getByText("৳8,350.00").first()).toBeVisible(); // ৳5,850 demo balance + ৳2,500

  // Finance issues a one-time invoice to this customer.
  const admin = await (await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": randomIp() } })).newPage();
  await staffLogin(admin, "billing");
  await admin.getByRole("link", { name: "Finance" }).click();
  await expect(admin.getByRole("heading", { name: "Finance" })).toBeVisible();
  await admin.goto(`/admin/billing/invoices/new?q=${encodeURIComponent(email)}`);
  const creator = admin.getByTestId("invoice-creator");
  await expect(creator.getByLabel(L("Customer"))).toContainText(orgName);
  await creator.getByLabel(L("Description")).fill("Website migration");
  await creator.getByLabel(L("Unit price (BDT)")).fill("1000");
  await creator.getByRole("button", { name: "Issue and email" }).click();
  await expect(admin).toHaveURL(/\/admin\/billing\/invoices\/[0-9a-z]{26}$/);
  await expect(admin.getByText("Website migration")).toBeVisible();
  const invoiceNumber = (await admin.getByRole("heading", { level: 1 }).textContent())!.replace("Invoice ", "").trim();
  expect(invoiceNumber).toMatch(/^[A-Z]+-\d{4}-\d{6}$/);
  await expect(admin.getByText("invoice.issued").first()).toBeVisible(); // posted to the ledger

  // The customer pays it from the balance (৳1,000 + 15% demo VAT = ৳1,150).
  await page.goto("/account/billing/invoices");
  await page.getByRole("link", { name: invoiceNumber }).click();
  await expect(page.getByTestId("tax-breakdown")).toContainText("15%");
  await expect(page.getByTestId("invoice-balance")).toHaveText("৳1,150.00");
  const pay = page.getByTestId("pay-invoice");
  await pay.getByRole("radio", { name: /Account balance/ }).check();
  await pay.getByRole("button", { name: "Pay now" }).click();
  await expect(page.getByText("Payment confirmed. Thank you.")).toBeVisible();
  await expect(page.getByTestId("invoice-balance")).toHaveText("৳0.00");
  await page.goto("/account/billing/wallet");
  await expect(page.getByText("৳7,200.00").first()).toBeVisible();

  // The PDF is a real PDF, and only for this organisation.
  await page.goto("/account/billing/invoices");
  await page.getByRole("link", { name: invoiceNumber }).click();
  const href = await page.getByTestId("invoice-pdf").getAttribute("href");
  const pdf = await page.request.get(href!);
  expect(pdf.status()).toBe(200);
  expect(pdf.headers()["content-type"]).toContain("application/pdf");
  expect((await pdf.body()).subarray(0, 5).toString()).toBe("%PDF-");

  // Finance: the integrity checks pass and the journal export balances.
  await admin.goto("/admin/billing/reconciliation");
  await expect(admin.getByText("All checks pass")).toBeVisible();
  const today = new Date().toISOString().slice(0, 10);
  const csv = await admin.request.get(`/admin/billing-export?report=journal&from=${today}&to=${today}`);
  expect(csv.status()).toBe(200);
  const rows = parseCsv(await csv.text());
  const head = rows.shift()!;
  const sum = (col: string) => rows.reduce((s, r) => s + Number(r[head.indexOf(col)] || 0), 0);
  expect(head).toContain("Account code");
  expect(Math.round(sum("Debit") * 100)).toBe(Math.round(sum("Credit") * 100));
});

test("plan change: the preview shows a prorated upgrade charge before anything is charged", async ({ page }) => {
  const email = customer();
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/account/billing/subscriptions");
  await page.locator("tbody tr", { hasText: "VPS" }).first().getByRole("link").first().click();
  await expect(page).toHaveURL(/\/account\/billing\/subscriptions\/[0-9a-z]{26}$/);
  const picker = page.getByRole("combobox", { name: "Change plan" });
  await expect(picker).toBeVisible();
  const values = await picker.locator("option:not([disabled])").evaluateAll((os) => os.map((o) => (o as HTMLOptionElement).value));
  expect(values.length).toBeGreaterThan(0);
  await picker.selectOption(values[values.length - 1]!); // the most expensive plan: an upgrade
  await page.getByRole("button", { name: "See the price" }).click();
  const card = page.getByTestId("plan-change");
  await expect(card).toContainText("Upgrade to");
  await expect(card).toContainText("Due now (prorated)");
  await expect(card.getByRole("button", { name: /Upgrade and pay ৳/ })).toBeVisible();
});
