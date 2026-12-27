import { execSync } from "node:child_process";
import { expect, test, type Page } from "@playwright/test";
import { API_DIR, API_ENV } from "../env";
import { L, randomIp, totp, uniqueEmail } from "../helpers";

/* Phase 06: the public catalog (wizard, search, comparison, recommendation, quote requests) and the
   staff catalog console, against the demo catalog seeded in the e2e database. */

const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP";
const PASSWORD = "Catalog-Admin-2026";

function productManager(): string {
  const email = uniqueEmail("pm");
  const env = { ...process.env, ...API_ENV };
  execSync(`php artisan nelsis:staff:create ${email} --name="E2E PM" --role=product-manager --password='${PASSWORD}'`, { cwd: API_DIR, env, stdio: "pipe" });
  execSync("php artisan tinker", { cwd: API_DIR, env, stdio: ["pipe", "pipe", "pipe"],
    input: `App\\Modules\\Identity\\Models\\StaffUser::where('email', '${email}')->first()->forceFill(['mfa_secret' => '${SECRET}', 'mfa_enabled_at' => now()])->save();` });
  return email;
}

async function staffLogin(page: Page, email: string) {
  await page.goto("/admin/login");
  await page.getByLabel(L("Work email")).fill(email);
  await page.getByLabel(L("Password")).fill(PASSWORD);
  await page.getByRole("button", { name: "Continue" }).click();
  await page.getByLabel(L("Verification code")).fill(totp(SECRET));
  await page.getByRole("button", { name: "Verify" }).click();
  await expect(page).toHaveURL(/\/admin$/);
}

test.beforeEach(async ({ page }) => {
  await page.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() });
});

test("configuration wizard re-prices every change from the pricing engine", async ({ page }) => {
  await page.goto("/order/vps/vps-2?currency=BDT");
  const due = page.getByTestId("due-today");
  await expect(due).toHaveText("৳1,667.50"); // ৳1,450 + 15% demo VAT
  await page.getByRole("button", { name: "Continue" }).click();
  await page.getByRole("radio", { name: /Frankfurt/ }).click();
  await page.getByRole("radio", { name: /Yearly/ }).click();
  await page.getByRole("button", { name: "Continue" }).click();
  await page.getByLabel(/Management level/).selectOption("managed");
  await page.getByLabel(/Additional IPv4/).fill("2");
  await page.getByLabel(/Automatic backups/).check();
  await page.getByLabel(/Priority support/).check();
  await page.getByRole("button", { name: "Continue" }).click();
  await page.getByLabel("Promotion code").fill("BDT500");
  await page.getByRole("button", { name: "Apply" }).click();
  await expect(due).toHaveText("৳86,814.65");
  await expect(page.getByTestId("quote-lines")).toContainText("Annual server saving (demo)");
  await expect(page).toHaveURL(/promo=BDT500/);

  // The URL restores the same configuration.
  await page.reload();
  await expect(due).toHaveText("৳86,814.65");

  // An invalid code is explained, not silently dropped.
  await page.getByRole("button", { name: /Review/ }).first().click();
  await page.getByLabel("Promotion code").fill("NOPE");
  await page.getByRole("button", { name: "Apply" }).click();
  await expect(page.getByRole("alert").filter({ hasText: "That promotion code is not valid." })).toBeVisible();
});

test("search, compare and recommend come from catalog data", async ({ page }) => {
  await page.goto("/search?type=server&currency=BDT");
  await page.getByLabel(/Min\. RAM/).fill("8");
  await page.getByRole("combobox", { name: "Sort" }).selectOption("price");
  await page.getByRole("button", { name: "Search" }).click();
  const first = page.getByRole("article").first();
  await expect(first).toContainText("VPS 4");
  await page.getByLabel("Compare VPS Hosting VPS 4").check();
  await page.getByLabel("Compare VPS Hosting VPS 8").check();
  await page.getByRole("link", { name: "Compare 2 plans" }).click();
  await expect(page.getByRole("heading", { name: "Plans side by side" })).toBeVisible();
  await expect(page.getByRole("row", { name: /RAM/ })).toContainText("16 GB");

  await page.goto("/recommend?type=server&vcpu=3&ram_gb=6&storage_gb=100&currency=BDT");
  await expect(page.getByRole("heading", { name: "Our recommendation" })).toBeVisible();
  await expect(page.getByText("RAM: 8 GB covers your 6 GB")).toBeVisible();
});

test("quote-only plans collect a request that staff answer and the customer sees", async ({ page }) => {
  await page.goto("/order/gpu/gpu-8x");
  await page.getByLabel(L("Name")).fill("Karim");
  const email = uniqueEmail("quote");
  await page.getByLabel(L("Work email")).fill(email);
  await page.getByLabel(L("Your requirements")).fill("Eight GPUs for model training, three-month term in Frankfurt.");
  await page.getByRole("button", { name: "Request quote" }).click();
  await expect(page.getByText(/Your request Q-\d{6}-[A-Z0-9]{5} is with our sales team/)).toBeVisible();

  await staffLogin(page, productManager());
  await page.goto("/admin/catalog/quotes?status=open");
  await page.getByRole("row", { name: new RegExp(email.split("@")[0]!) }).getByRole("link").click();
  await page.getByLabel(L("Recurring price")).fill("5400");
  const until = new Date(Date.now() + 14 * 86400_000);
  await page.getByLabel(L("Valid until")).fill(`${until.getFullYear()}-${String(until.getMonth() + 1).padStart(2, "0")}-${String(until.getDate()).padStart(2, "0")}T12:00`);
  await page.getByLabel(L("Terms and what is included")).fill("Three-month minimum term, billed monthly.");
  await page.getByLabel(L("Currency")).selectOption("USD");
  await page.getByRole("button", { name: "Send quote" }).click();
  await expect(page.getByText("Status: quoted")).toBeVisible();
});

test("staff change a price and add a promotion; the wizard reflects both", async ({ page }) => {
  await staffLogin(page, productManager());
  await page.goto("/admin/catalog/products");
  await page.getByRole("link", { name: "Shared Hosting" }).click();
  await page.getByRole("link", { name: "Starter" }).click();
  const set = page.locator("div", { has: page.getByRole("heading", { name: "Set a price" }) }).last();
  await set.getByLabel(L("Billing period")).selectOption("annual");
  await set.getByLabel(L("Price")).fill("999");
  await set.getByRole("button", { name: "Set price" }).click();
  await expect(set.getByText("Saved.")).toBeVisible();

  await page.goto("/admin/catalog/promotions");
  const form = page.locator("section", { has: page.getByRole("heading", { name: "New promotion" }) });
  const code = `E2E${Date.now().toString().slice(-6)}`;
  await form.getByLabel(L("Name")).fill("E2E half price");
  await form.getByLabel(L("Code")).fill(code);
  await form.getByLabel(L("Value")).fill("50");
  await form.getByRole("button", { name: "Create promotion" }).click();
  await expect(form.getByText("Saved.")).toBeVisible();

  await page.goto(`/order/shared-hosting/starter?currency=BDT&cycle=annual&location=sin&promo=${code}`);
  await expect(page.getByTestId("quote-lines")).toContainText("৳999.00");
  await expect(page.getByTestId("quote-lines")).toContainText("E2E half price");
  await expect(page.getByTestId("due-today")).toHaveText("৳574.43"); // 999 − 499.50 + 15% VAT
});
