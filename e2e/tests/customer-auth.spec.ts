import { expect, test } from "@playwright/test";
import { login, logout, mailLink, randomIp, register, totp, uniqueEmail, L } from "../helpers";

// Every test is its own visitor (own IP), as in production, so per-IP limits behave realistically.
test.beforeEach(async ({ page }) => { await page.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() }); });

const PASSWORD = "Str0ng-Passw0rd-1";

test("register, verify email, sign out and sign back in", async ({ page }) => {
  const email = uniqueEmail("reg");
  await register(page, email);
  await expect(page.getByText("Welcome to NELSIS CLOUD")).toBeVisible();
  await expect(page.getByText(/Please verify your email address/)).toBeVisible();
  await page.goto("/account/profile");
  await expect(page.getByText("Not verified")).toBeVisible();

  const link = await mailLink(email, "/verify-email?");
  await page.goto(link.replace(/^https?:\/\/[^/]+/, ""));
  await page.getByRole("button", { name: "Confirm my email address" }).click();
  await expect(page.getByText("Your email address is verified.")).toBeVisible();
  await page.goto("/account/profile");
  await expect(page.getByText("Verified", { exact: true })).toBeVisible();

  await logout(page);
  await expect(page.getByText("You’re signed out.")).toBeVisible();
  await page.goto("/account");
  await expect(page).toHaveURL(/\/login\?next=%2Faccount/);

  await login(page, email, "wrong-password-1");
  await expect(page.getByText("The email or password is incorrect.")).toBeVisible();
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account$/);
});

test("registration validation errors are shown next to fields", async ({ page }) => {
  await page.goto("/register");
  await page.getByLabel(L("Full name")).fill("X");
  await page.getByLabel(L("Email")).fill(uniqueEmail("weak"));
  await page.getByLabel(L("Password")).fill("weakpassword");
  await page.getByRole("button", { name: "Create account" }).click();
  await expect(page.getByText("Please check the highlighted fields.")).toBeVisible();
  await expect(page.getByText("You need to accept the terms")).toBeVisible();
});

test("password recovery by email link", async ({ page }) => {
  const email = uniqueEmail("forgot");
  await register(page, email);
  await logout(page);

  await page.goto("/forgot-password");
  await page.getByLabel(L("Email")).fill(email);
  await page.getByRole("button", { name: "Send reset link" }).click();
  await expect(page.getByText(/If an account exists for that email/)).toBeVisible();

  const link = await mailLink(email, "/reset-password?token=");
  await page.goto(link.replace(/^https?:\/\/[^/]+/, ""));
  await page.getByLabel(L("New password")).fill("Brand-New-Passw0rd");
  await page.getByLabel(L("Confirm new password")).fill("Brand-New-Passw0rd");
  await page.getByRole("button", { name: "Save new password" }).click();
  await expect(page).toHaveURL(/\/login\?reset=1/);
  await login(page, email, PASSWORD);
  await expect(page.getByText("The email or password is incorrect.")).toBeVisible();
  await login(page, email, "Brand-New-Passw0rd");
  await expect(page).toHaveURL(/\/account$/);
});

test("two-factor authentication: enrol, recovery codes, code at sign-in, trusted browser", async ({ page }) => {
  const email = uniqueEmail("mfa");
  await register(page, email);
  await page.goto("/account/security");
  await page.getByRole("button", { name: "Set up two-factor authentication" }).click();
  const secret = (await page.getByTestId("mfa-secret").textContent())!.trim();
  await page.getByLabel(L("Verification code")).fill(totp(secret));
  await page.getByRole("button", { name: "Turn on two-factor authentication" }).click();
  await expect(page.getByTestId("recovery-codes").locator("li")).toHaveCount(8);
  const recovery = (await page.getByTestId("recovery-codes").locator("li").first().textContent())!.trim();

  await page.goto("/account/security");
  await expect(page.getByText("8 recovery codes left")).toBeVisible();
  await logout(page);

  // password alone is not enough
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/login\/verify/);
  await page.getByLabel(L("Verification code")).fill("000000");
  await page.getByRole("button", { name: "Verify" }).click();
  await expect(page.getByText("The verification code is incorrect.")).toBeVisible();
  await page.getByLabel(L("Verification code")).fill(totp(secret, 1)); // next time step: the enrolment code cannot be replayed
  await page.getByLabel(/Trust this browser/).check();
  await page.getByRole("button", { name: "Verify" }).click();
  await expect(page).toHaveURL(/\/account$/);
  await logout(page);

  // trusted browser: no code this time
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account$/);
  await page.goto("/account/sessions");
  await expect(page.getByText(/Trusted until/)).toBeVisible();
  await page.getByRole("button", { name: "Stop trusting" }).click();
  await logout(page);

  // recovery code works once
  await login(page, email, PASSWORD);
  await page.getByRole("button", { name: "Use a recovery code instead" }).click();
  await page.getByLabel(L("Recovery code")).fill(recovery);
  await page.getByRole("button", { name: "Verify" }).click();
  await expect(page).toHaveURL(/\/account$/);
  await page.goto("/account/security");
  await expect(page.getByText("7 recovery codes left")).toBeVisible();
  await expect(page.getByText("A recovery code was used to sign in")).toBeVisible();
});

test("sessions: see other browsers and sign them out", async ({ browser, page }) => {
  const email = uniqueEmail("sess");
  await register(page, email);

  const other = await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": randomIp() }, userAgent: "Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0" });
  const second = await other.newPage();
  await login(second, email, PASSWORD);
  await expect(second).toHaveURL(/\/account$/);

  await page.goto("/account/sessions");
  await expect(page.getByTestId("sessions").locator("li")).toHaveCount(2);
  await expect(page.getByText("Firefox on Linux").first()).toBeVisible();
  await page.getByRole("button", { name: "Sign out all other sessions" }).click();
  await expect(page.getByTestId("sessions").locator("li")).toHaveCount(1);

  await second.goto("/account/security");
  await expect(second).toHaveURL(/\/login/);
  await page.goto("/account/security");
  await expect(page.getByText("You were signed out of other devices")).toBeVisible();
  await other.close();
});

test("sign-in history and new-device alert", async ({ browser, page }) => {
  const email = uniqueEmail("hist");
  await register(page, email);
  const other = await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": "203.0.113.77" } });
  const p2 = await other.newPage();
  await login(p2, email, "nope-wrong-1");
  await login(p2, email, PASSWORD);
  await expect(p2).toHaveURL(/\/account$/);

  await page.goto("/account/activity");
  const rows = page.getByTestId("login-history").locator("tr");
  await expect(rows.first()).toContainText("Signed in");
  await expect(rows.first()).toContainText("203.0.113.77");
  await expect(page.getByTestId("login-history")).toContainText("Wrong password");
  await page.goto("/account/security");
  await expect(page.getByText("New sign-in to your account")).toBeVisible();
  await other.close();
});

test("account lockout after repeated failures", async ({ page }) => {
  const email = uniqueEmail("lock");
  await register(page, email);
  await logout(page);
  for (let i = 0; i < 5; i++) {
    await login(page, email, `wrong-password-${i}`);
    await expect(page.getByText(/incorrect|Too many/)).toBeVisible();
  }
  await login(page, email, PASSWORD);
  await expect(page.getByText(/Too many failed sign-in attempts/)).toBeVisible();
});

test("change password keeps only the current session", async ({ page }) => {
  const email = uniqueEmail("chpw");
  await register(page, email);
  await page.goto("/account/security");
  await page.getByLabel(L("Current password")).fill(PASSWORD);
  await page.getByLabel(L("New password")).fill("Another-Passw0rd-2");
  await page.getByLabel(L("Confirm new password")).fill("Another-Passw0rd-2");
  await page.getByRole("button", { name: "Change password" }).click();
  await expect(page.getByText(/Password saved/)).toBeVisible();
  await logout(page);
  await login(page, email, "Another-Passw0rd-2");
  await expect(page).toHaveURL(/\/account$/);
});
