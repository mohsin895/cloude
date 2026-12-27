import { execSync } from "node:child_process";
import { expect, test, type Page } from "@playwright/test";
import { API_DIR, API_ENV } from "../env";
import { L, login, randomIp, totp, uniqueEmail } from "../helpers";

/* Phase 15: the AI copilot end to end through Next.js → Laravel → PostgreSQL. Model answers come from the test-only "scripted"
   provider (refused in production) so the journey is deterministic: the point under test is the plumbing and the guard rails,
   not a vendor's model. A customer is helped, a ticket is only proposed until the customer confirms, and a staff triage
   proposal only changes the ticket after a person with approval rights approves it. */

test.describe.configure({ mode: "serial" });

const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP";
const STAFF_PASSWORD = "Ai-Admin-2026-Pass";
const PASSWORD = "Ai-Tester-2026-Pass";
const env = { ...process.env, ...API_ENV };

function tinker(code: string): string {
  return execSync("php artisan tinker", { cwd: API_DIR, env, stdio: ["pipe", "pipe", "pipe"], input: code }).toString();
}
const script = (r: Record<string, unknown>) => tinker(`App\\Modules\\Ai\\Providers\\ScriptedProvider::queue(json_decode('${JSON.stringify(r).replace(/'/g, "\\'")}', true));`);

async function staffLogin(page: Page) {
  const email = uniqueEmail("aiadmin");
  execSync(`php artisan nelsis:staff:create ${email} --name="E2E AI" --role=super-admin --password='${STAFF_PASSWORD}'`, { cwd: API_DIR, env, stdio: "pipe" });
  tinker(`App\\Modules\\Identity\\Models\\StaffUser::where('email', '${email}')->first()->forceFill(['mfa_secret' => '${SECRET}', 'mfa_enabled_at' => now()])->save();`);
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

const email = uniqueEmail("aicust");
let ticketPath = "";
const subject = `E2E AI slow site ${Date.now().toString(36)}`;

test("without a configured model the assistant says it is unavailable and offers real alternatives", async ({ page }) => {
  execSync(`php artisan nelsis:demo-customer ${email} --password='${PASSWORD}' --name="AI Tester"`, { cwd: API_DIR, env, stdio: "pipe" });
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/account/assistant");
  await expect(page.getByText(/assistant is not available right now/i)).toBeVisible();
  await expect(page.getByRole("link", { name: "open a support ticket" }).first()).toBeVisible();
  await expect(page.getByLabel("Your message")).toHaveCount(0);
});

test("a customer is helped, and a drafted ticket exists only after they confirm it", async ({ page }) => {
  test.setTimeout(240_000);
  // An administrator-side setup: one verified, enabled scripted provider with a priced model, assigned to all three assistants.
  tinker(`
    $p = App\\Modules\\Ai\\Models\\AiProvider::query()->create(['slug' => 'e2e-scripted', 'label' => 'Scripted (e2e)', 'kind' => 'scripted', 'enabled' => true, 'test_ok' => true, 'tested_at' => now()]);
    $m = (string) Illuminate\\Support\\Str::ulid();
    Illuminate\\Support\\Facades\\DB::table('ai_models')->insert(['id' => strtolower($m), 'provider_id' => $p->id, 'model' => 'scripted-1', 'label' => 'Scripted 1', 'currency' => 'USD', 'input_per_million' => '3', 'output_per_million' => '15', 'max_output_tokens' => 1024, 'temperature' => 0.2, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    foreach (['customer', 'admin', 'infra'] as $a) { Illuminate\\Support\\Facades\\DB::table('ai_assignments')->updateOrInsert(['audience' => $a], ['model_id' => strtolower($m), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]); }
    App\\Modules\\Ai\\Providers\\ScriptedProvider::reset();
  `);
  const dept = tinker("echo 'DEPT:'.App\\Modules\\Support\\Models\\SupportDepartment::query()->orderBy('sort')->value('id');").match(/DEPT:([0-9a-z]{26})/)?.[1];
  expect(dept).toBeTruthy();

  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/account/assistant");
  await expect(page.getByLabel("Your message")).toBeVisible();

  script({ text: "A small VPS is usually enough for a single shop. Check the catalog for current prices.", tokens_in: 400, tokens_out: 60 });
  await page.getByLabel("Your message").fill("Which server plan fits a small online shop?");
  await page.getByRole("button", { name: "Send" }).click();
  await expect(page.getByTestId("ai-assistant").first()).toContainText("A small VPS is usually enough");

  script({ tool_calls: [{ name: "draft_ticket", arguments: { department_id: dept, subject, message: "My website has been slow since this morning and I do not know why.", priority: "high" } }], tokens_in: 500, tokens_out: 80 });
  script({ text: "I prepared a ticket for you. Please review it and submit it if it looks right.", tokens_in: 600, tokens_out: 40 });
  await page.getByLabel("Your message").fill("My website is slow since this morning, please open a ticket.");
  await page.getByRole("button", { name: "Send" }).click();
  const card = page.getByTestId("ai-proposal");
  await expect(card).toBeVisible();
  await expect(card).toContainText(subject);

  // Proposed, not created: in a second tab the ticket list has nothing with this subject yet.
  const other = await page.context().newPage();
  await other.goto("/account/support");
  await expect(other.getByText(subject)).toHaveCount(0);
  await other.close();
  await page.getByTestId("ai-confirm").click();
  await expect(page.getByText(/Ticket \S+ opened/)).toBeVisible();

  await page.goto("/account/support");
  const link = page.getByRole("link", { name: new RegExp(subject) }).first();
  await expect(link).toBeVisible();
  ticketPath = (await link.getAttribute("href")) ?? "";
  expect(ticketPath).toMatch(/\/account\/support\/[0-9a-z]{26}/);
});

test("staff: configuration shows the tested provider, an insight is narrated, and a triage proposal changes nothing until approved", async ({ browser }) => {
  test.setTimeout(240_000);
  const ticketId = ticketPath.match(/[0-9a-z]{26}/)?.[0];
  expect(ticketId).toBeTruthy();
  const admin = await (await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": randomIp() } })).newPage();
  await staffLogin(admin);

  await admin.goto("/admin/ai/config");
  await expect(admin.getByText("Scripted (e2e)").first()).toBeVisible();
  await expect(admin.getByText(/server\.reboot/).first()).toBeVisible();
  
  await admin.goto("/admin/ai");
  script({ text: "One ticket is waiting for staff. Nothing is overdue.", tokens_in: 300, tokens_out: 30 });
  await admin.getByLabel("Insight").selectOption("tickets");
  await admin.getByRole("button", { name: "Generate" }).click();
  await expect(admin.getByTestId("insight-summary")).toContainText("One ticket is waiting for staff");

  // The assistant proposes raising the priority; the ticket is untouched until a person approves.
  script({ tool_calls: [{ name: "propose_ticket_triage", arguments: { ticket_id: ticketId, priority: "urgent", reason: "Customer reports a production slowdown" } }] });
  script({ text: "I proposed raising the priority. A person has to approve it." });
  await admin.getByLabel("Your message").fill("Raise the priority of the slow-site ticket.");
  await admin.getByRole("button", { name: "Send" }).click();
  await expect(admin.getByTestId("staff-ai-proposal")).toBeVisible();

  await admin.goto("/admin/ai/approvals");
  const row = admin.getByTestId("proposal-row").filter({ hasText: "Change ticket priority" }).first();
  await expect(row).toBeVisible();
  await admin.goto(`/admin/support?search=${encodeURIComponent(subject)}`);
  await expect(admin.getByRole("row", { name: new RegExp(subject) })).not.toContainText(/urgent/i);

  await admin.goto("/admin/ai/approvals");
  admin.once("dialog", (d) => d.accept());
  const target = admin.getByTestId("proposal-row").filter({ hasText: "Change ticket priority" }).first();
  await target.getByRole("button", { name: "Approve" }).click();
  await expect(admin.getByTestId("proposal-row").filter({ hasText: "Change ticket priority" }).first()).toContainText(/executed/i);
  await admin.goto(`/admin/support?search=${encodeURIComponent(subject)}`);
  await expect(admin.getByRole("row", { name: new RegExp(subject) })).toContainText(/urgent/i);

  await admin.goto("/admin/ai/usage");
  await expect(admin.getByText("propose_ticket_triage")).toBeVisible();
  await expect(admin.getByText("draft_ticket").first()).toBeVisible();
});
