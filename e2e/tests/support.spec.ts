import { execSync } from "node:child_process";
import { expect, test, type Page } from "@playwright/test";
import { API_DIR, API_ENV } from "../env";
import { L, login, randomIp, totp, uniqueEmail } from "../helpers";

/* Phase 14: a customer opens a ticket with an attachment and gets the staff reply, then talks to an agent in live chat;
   the public knowledge base and status page render from the API. Everything runs through Next.js → Laravel → PostgreSQL. */

const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP";
const STAFF_PASSWORD = "Support-Admin-2026";
const PASSWORD = "Support-Tester-2026";
const env = { ...process.env, ...API_ENV };

async function staffLogin(page: Page) {
  const email = uniqueEmail("supportadmin");
  execSync(`php artisan nelsis:staff:create ${email} --name="E2E Support" --role=super-admin --password='${STAFF_PASSWORD}'`, { cwd: API_DIR, env, stdio: "pipe" });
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

test("a customer opens a ticket with an attachment, staff reply, and the customer sees it", async ({ page, browser }) => {
  test.setTimeout(240_000);
  const email = uniqueEmail("ticketcust");
  execSync(`php artisan nelsis:demo-customer ${email} --password='${PASSWORD}' --name="Ticket Tester"`, { cwd: API_DIR, env, stdio: "pipe" });
  const subject = `E2E site is slow ${Date.now().toString(36)}`;

  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/account/support/new");
  await page.getByLabel(L("Subject")).fill(subject);
  await page.getByLabel(L("Message")).fill("My website has been slow since this morning. The attached note has the timings I measured.");
  await page.locator('input[type="file"][name="files"]').setInputFiles({ name: "timings.txt", mimeType: "text/plain", buffer: Buffer.from("home 4.1s\ncheckout 6.3s\n") });
  await page.getByRole("button", { name: "Open ticket" }).click();
  await expect(page).toHaveURL(/\/account\/support\/[0-9a-z]{26}(\?created=1)?$/);
  await expect(page.getByText("timings.txt").first()).toBeVisible();
  const ticketUrl = page.url();

  // Staff reply and an internal note.
  const admin = await (await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": randomIp() } })).newPage();
  await staffLogin(admin);
  await admin.goto(`/admin/support?search=${encodeURIComponent(subject)}`);
  await admin.getByRole("row", { name: new RegExp(subject) }).getByRole("link").first().click();
  await expect(admin.getByText("timings.txt").first()).toBeVisible();
  await admin.getByLabel(/Reply to customer/).fill("Thanks, we found a busy node and are moving your site now.");
  await admin.getByRole("button", { name: "Send reply" }).click();
  await expect(admin.getByText("Thanks, we found a busy node").first()).toBeVisible();
  await expect(admin.getByText("Reply sent to the customer.")).toBeVisible();
  await admin.getByRole("checkbox", { name: /Internal note/ }).check();
  await admin.getByRole("textbox", { name: /Internal note \(never shown/ }).fill("Customer is on node 7, check IO wait.");
  await admin.getByRole("button", { name: "Add note" }).click();
  await expect(admin.getByText("Customer is on node 7").first()).toBeVisible();

  // The customer sees the reply but never the internal note.
  await page.goto(ticketUrl);
  await expect(page.getByText("Thanks, we found a busy node").first()).toBeVisible();
  await expect(page.getByText("Customer is on node 7")).toHaveCount(0);
});

test("live chat: a visitor starts a chat, an agent takes it and they exchange messages", async ({ page, browser }) => {
  test.setTimeout(240_000);
  const admin = await (await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": randomIp() } })).newPage();
  await staffLogin(admin);
  await admin.goto("/admin/chat");
  await admin.getByTestId("presence").selectOption("online");
  await expect(admin.getByTestId("presence")).toHaveValue("online");
  // The agent heartbeat is what makes chat available to visitors; wait until the public API reports it.
  await expect.poll(async () => (await (await page.request.get("/api/support/options")).json()).data?.chat?.online, { timeout: 30_000 }).toBe(true);

  await page.goto("/");
  await page.getByRole("button", { name: /chat/i }).last().click();
  const panel = page.getByTestId("chat-panel");
  await expect(panel).toBeVisible();
  await panel.getByLabel(L("Your name")).fill("Visitor Vee");
  await panel.getByLabel(L("Email")).fill(uniqueEmail("chatvisitor"));
  await panel.getByLabel(L("How can we help?")).fill("Hello, can you help me with my DNS records?");
  await expect(panel.getByRole("button", { name: "Start chat" })).toBeEnabled({ timeout: 15_000 });
  await panel.getByRole("button", { name: "Start chat" }).click();
  await expect(panel.getByText("Hello, can you help me with my DNS records?")).toBeVisible();

  // Staying on the console keeps the agent online. With an agent free, the chat is assigned automatically.
  await admin.getByRole("button", { name: /Visitor Vee/ }).first().click();
  await expect(admin.getByRole("button", { name: "End chat" })).toBeVisible({ timeout: 20_000 });
  await admin.getByTestId("agent-reply").fill("Of course, which domain is it?");
  await admin.getByRole("button", { name: "Send" }).click();
  await expect(panel.getByText("Of course, which domain is it?")).toBeVisible({ timeout: 20_000 });

  await panel.getByRole("textbox", { name: "Message", exact: true }).fill("It is example.org");
  await panel.getByRole("button", { name: "Send" }).click();
  await expect(admin.getByText("It is example.org")).toBeVisible({ timeout: 20_000 });
});

test("the public knowledge base and status page render from the API", async ({ page }) => {
  await page.goto("/knowledge-base");
  await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
  await page.goto("/status");
  await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
  await expect(page.getByText(/subscribe/i).first()).toBeVisible();
});
