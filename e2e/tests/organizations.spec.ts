import { expect, test } from "@playwright/test";
import { logout, mailLink, randomIp, register, uniqueEmail, L } from "../helpers";

// Every test is its own visitor (own IP), as in production, so per-IP limits behave realistically.
test.beforeEach(async ({ page }) => { await page.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() }); });

test("team: create an organisation, invite, accept, change role, API token", async ({ browser, page }) => {
  const owner = uniqueEmail("owner");
  const invitee = uniqueEmail("dev");
  await register(page, owner, "Str0ng-Passw0rd-1", "Owner Person");

  await page.goto("/account/organizations");
  await page.getByLabel(L("Organisation name")).fill("Acme Hosting Ltd");
  await page.getByRole("button", { name: "Create" }).click();
  await expect(page.getByRole("heading", { name: "Acme Hosting Ltd" })).toBeVisible();
  const orgUrl = page.url();

  await page.getByLabel(L("Email address")).fill(invitee);
  await page.getByLabel(L("Role")).selectOption("billing");
  await page.getByRole("button", { name: "Send invitation" }).click();
  await expect(page.getByText(`Invitation sent to ${invitee}.`)).toBeVisible();
  await expect(page.getByTestId("invitations")).toContainText(invitee);

  // The invitee opens the emailed link in their own browser, registers and accepts.
  const link = await mailLink(invitee, "/invite?token=");
  const ctx = await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": randomIp() } });
  const p2 = await ctx.newPage();
  await p2.goto(link.replace(/^https?:\/\/[^/]+/, ""));
  await expect(p2.getByRole("heading", { name: "Join Acme Hosting Ltd" })).toBeVisible();
  await expect(p2.getByText("Owner Person invited")).toBeVisible();
  await p2.getByRole("link", { name: "Create an account" }).click();
  await p2.getByLabel(L("Full name")).fill("Dev Person");
  await p2.getByLabel(L("Email")).fill(invitee);
  await p2.getByLabel(L("Password")).fill("Str0ng-Passw0rd-2");
  await p2.getByLabel(/I agree to the Terms/).check();
  await p2.getByRole("button", { name: "Create account" }).click();
  await expect(p2).toHaveURL(/\/invite\?token=/);
  await p2.getByRole("button", { name: "Join Acme Hosting Ltd" }).click();
  await expect(p2.getByText("You joined Acme Hosting Ltd.")).toBeVisible();
  // billing members cannot manage the team
  await expect(p2.getByRole("button", { name: "Send invitation" })).toHaveCount(0);

  // The owner sees the member and promotes them.
  await page.goto(orgUrl);
  const row = page.getByTestId("members").locator("li", { hasText: invitee });
  await expect(row).toBeVisible();
  await row.getByLabel(/Role for/).selectOption("technical");
  await row.getByRole("button", { name: "Change role" }).click();
  await expect(page.getByText("Role updated.")).toBeVisible();

  // Scoped API token, shown once.
  await page.getByLabel(L("Token name")).fill("CI pipeline");
  await page.getByRole("checkbox", { name: /View services/ }).check();
  await page.getByRole("button", { name: "Create token" }).click();
  await expect(page.getByTestId("api-token")).toContainText("|ncl_api_");
  await expect(page.getByTestId("api-tokens")).toContainText("CI pipeline");
  await ctx.close();
  await logout(page);
});

test("an invitation cannot be accepted by a different account", async ({ browser, page }) => {
  const owner = uniqueEmail("own2");
  const invitee = uniqueEmail("inv2");
  await register(page, owner);
  await page.goto("/account/organizations");
  const first = page.getByTestId("organizations").locator("a").first();
  await first.click();
  await page.getByLabel(L("Email address")).fill(invitee);
  await page.getByRole("button", { name: "Send invitation" }).click();
  const link = await mailLink(invitee, "/invite?token=");

  const ctx = await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": randomIp() } });
  const p2 = await ctx.newPage();
  await register(p2, uniqueEmail("someoneelse"));
  await p2.goto(link.replace(/^https?:\/\/[^/]+/, ""));
  await p2.getByRole("button", { name: /^Join / }).click();
  await expect(p2.getByText(/sent to a different email address/)).toBeVisible();
  await ctx.close();
});
