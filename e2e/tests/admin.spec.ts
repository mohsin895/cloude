import { expect, test } from "@playwright/test";
import { STAFF } from "../env";
import { randomIp, totp, uniqueEmail, L } from "../helpers";

// Every test is its own visitor (own IP), as in production, so per-IP limits behave realistically.
test.beforeEach(async ({ page }) => { await page.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() }); });
test.describe.configure({ mode: "serial" });

let secret = "";

test("staff must enrol two-factor before using the console", async ({ page }) => {
  await page.goto("/admin");
  await expect(page).toHaveURL(/\/admin\/login/);
  await page.getByLabel(L("Work email")).fill(STAFF.email);
  await page.getByLabel(L("Password")).fill(STAFF.password);
  await page.getByRole("button", { name: "Continue" }).click();
  await expect(page).toHaveURL(/\/admin\/enroll/);
  await page.getByRole("button", { name: "Begin setup" }).click();
  secret = (await page.getByTestId("mfa-secret").textContent())!.trim();
  await page.getByLabel(L("Verification code")).fill(totp(secret));
  await page.getByRole("button", { name: "Confirm and turn on" }).click();
  await expect(page.getByTestId("recovery-codes").locator("li")).toHaveCount(8);
  await page.getByRole("link", { name: /continue to sign in/ }).click();
  await expect(page.getByText("Two-factor authentication is set up")).toBeVisible();
});

test("staff sign in with a code, manage staff and roles, and see the activity log", async ({ page }) => {
  await page.goto("/admin/login");
  await page.getByLabel(L("Work email")).fill(STAFF.email);
  await page.getByLabel(L("Password")).fill(STAFF.password);
  await page.getByRole("button", { name: "Continue" }).click();
  await expect(page).toHaveURL(/\/admin\/login\/verify/);
  await page.getByLabel(L("Verification code")).fill(totp(secret, 1));
  await page.getByRole("button", { name: "Verify" }).click();
  await expect(page).toHaveURL(/\/admin$/);
  // Since the Phase 16 dashboard the permission list is only shown to roles without analytics access; the Staff menu entry proves staff.manage.
  await expect(page.getByRole("link", { name: "Staff", exact: true }).first()).toBeVisible();

  // create a support agent (they receive a link to set their own password)
  const agent = uniqueEmail("agent");
  await page.goto("/admin/staff");
  await page.getByLabel(L("Full name")).fill("Support Agent");
  await page.getByLabel(L("Work email")).fill(agent);
  await page.getByRole("checkbox", { name: "Support" }).check();
  await page.getByRole("button", { name: /Create account/ }).click();
  await expect(page.getByText(`will receive a link to set a password`)).toBeVisible();
  await expect(page.getByTestId("staff-list")).toContainText(agent);

  // create a custom role
  await page.goto("/admin/roles");
  const create = page.locator("section", { hasText: "Create a role" });
  await create.getByLabel(L("Identifier")).fill("auditor");
  await create.getByLabel(L("Name")).fill("Auditor");
  await create.getByRole("checkbox", { name: /View the audit log/ }).check();
  await create.getByRole("button", { name: "Create role" }).click();
  await expect(page.getByText("Role created.")).toBeVisible();

  // both actions are in the append-only activity log
  await page.goto("/admin/activity");
  await expect(page.getByTestId("activity")).toContainText("api.v1.staff.roles.store");
  await expect(page.getByTestId("activity")).toContainText("api.v1.staff.users.store");

  await page.goto("/admin/security");
  await expect(page.getByText("This session")).toBeVisible();
  await page.getByRole("complementary").getByRole("button", { name: "Sign out" }).click();
  await expect(page).toHaveURL(/\/admin\/login\?signed_out=1/);
});

test("a customer session gives no access to the admin console", async ({ page }) => {
  await page.goto("/register");
  await page.getByLabel(L("Full name")).fill("Curious Customer");
  await page.getByLabel(L("Email")).fill(uniqueEmail("curious"));
  await page.getByLabel(L("Password")).fill("Str0ng-Passw0rd-1");
  await page.getByLabel(/I agree to the Terms/).check();
  await page.getByRole("button", { name: "Create account" }).click();
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/admin");
  await expect(page).toHaveURL(/\/admin\/login/);
});
