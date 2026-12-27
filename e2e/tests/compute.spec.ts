import { execSync } from "node:child_process";
import { expect, test, type Page } from "@playwright/test";
import { API_DIR, API_ENV } from "../env";
import { L, login, randomIp, totp, uniqueEmail } from "../helpers";

/* Phase 10: staff connect a Proxmox VE account (the local e2e fake that speaks the Proxmox REST API),
   verify it, offer an image and map a plan. A customer orders a VPS with a name and an image, pays, and
   the server is cloned, configured and started through the real Proxmox adapter before the order turns
   active. The customer then uses the server dashboard (reboot, snapshot, firewall, monitoring, activity,
   a refused reinstall without the typed name), and staff see the same server and its operation trail. */

const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP";
const STAFF_PASSWORD = "Compute-Admin-2026";
const PASSWORD = "Compute-Tester-2026";
const env = { ...process.env, ...API_ENV };

async function staffLogin(page: Page) {
  const email = uniqueEmail("computeadmin");
  execSync(`php artisan nelsis:staff:create ${email} --name="E2E Compute" --role=super-admin --password='${STAFF_PASSWORD}'`, { cwd: API_DIR, env, stdio: "pipe" });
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

/* Provider tasks are polled by the scheduler (nelsis:compute:dispatch, every minute in production). The e2e stack
   has no scheduler, so the test plays that part: it runs the same command, which only picks up operations that are due. */
const dispatch = () => execSync("php artisan nelsis:compute:dispatch", { cwd: API_DIR, env, stdio: "pipe" });

test.beforeEach(async ({ page }) => {
  await page.setExtraHTTPHeaders({ "X-Forwarded-For": randomIp() });
});

test("Proxmox setup, ordering and provisioning a VPS, and managing it from the dashboard", async ({ page, browser }) => {
  test.setTimeout(240_000);
  const hostname = `e2e-vps-${Date.now().toString(36)}`;

  // ---- Staff: connect the provider, verify it, offer an image, map the plan ------------------------
  const admin = await (await browser.newContext({ extraHTTPHeaders: { "X-Forwarded-For": randomIp() } })).newPage();
  await staffLogin(admin);
  await admin.getByRole("link", { name: "Servers & GPUs" }).click();
  await expect(admin.getByRole("heading", { name: "Servers and GPUs" })).toBeVisible();
  await admin.getByLabel(L("Label")).fill("E2E Proxmox");
  await admin.getByLabel(L("API address")).fill("http://127.0.0.1:8007");
  await admin.getByLabel(L("Proxmox token id")).fill("root@pam!nelsis");
  await admin.getByLabel(L("Proxmox token secret")).fill("E2E-PVE-SECRET-0123456789");
  await admin.getByLabel(L("Proxmox node")).fill("pve1");
  await admin.getByLabel(L("Proxmox storage for clones")).fill("local-lvm");
  await admin.getByRole("button", { name: "Add account" }).click();
  const row = admin.getByTestId("compute-account").filter({ hasText: "E2E Proxmox" });
  await expect(row).toBeVisible();
  // Secrets are never shown back, only that they are set.
  await expect(row).toContainText("Credentials set: token_id, token_secret");
  await expect(admin.getByText("E2E-PVE-SECRET-0123456789")).toHaveCount(0);
  await row.getByRole("button", { name: "Test connection" }).click();
  await expect(row).toContainText("Passed");
  await row.getByRole("button", { name: "Sync images" }).click();

  await admin.goto("/admin/compute/images");
  const image = admin.getByTestId("compute-image").filter({ hasText: "ubuntu-2404-cloudinit" });
  await expect(image).toContainText("no");
  await image.getByRole("button", { name: "Offer" }).click();
  await expect(image).toContainText("yes");

  await admin.goto("/admin/compute/profiles");
  await admin.getByLabel(L("Catalogue plan")).selectOption({ label: await admin.getByLabel(L("Catalogue plan")).locator("option", { hasText: "VPS 1" }).first().innerText() });
  await admin.getByLabel(L("Provider account")).selectOption({ label: "E2E Proxmox" });
  await admin.getByLabel(L("vCPU")).fill("1");
  await admin.getByLabel(L("RAM (MB)")).fill("1024");
  await admin.getByLabel(L("Disk (GB)")).fill("20");
  await admin.getByRole("button", { name: "Save profile" }).click();
  await expect(admin.getByTestId("compute-profile").filter({ hasText: "VPS 1" })).toContainText("1 vCPU");

  // ---- Customer: order the VPS, choosing a name and an image ---------------------------------------
  const email = uniqueEmail("vpsbuyer");
  execSync(`php artisan nelsis:demo-customer ${email} --password='${PASSWORD}' --name="VPS Tester"`, { cwd: API_DIR, env, stdio: "pipe" });
  await login(page, email, PASSWORD);
  await expect(page).toHaveURL(/\/account/);
  await page.goto("/order/vps/vps-1?currency=BDT&location=sin&cycle=monthly");
  const next = page.getByRole("button", { name: "Continue" });
  for (let i = 0; i < 5; i++) { await next.waitFor({ state: "visible", timeout: 5_000 }).catch(() => undefined); if (!(await next.isVisible())) break; await next.click(); }
  await expect(page.getByLabel(L("Server name"))).toBeVisible();
  // A bad name is refused before anything is sent.
  await page.getByLabel(L("Server name")).fill("-bad name-");
  await expect(page.getByText("Use letters, digits and hyphens only")).toBeVisible();
  await page.getByLabel(L("Server name")).fill(hostname);
  const os = page.getByLabel(L("Operating system"));
  await os.selectOption(await os.locator("option", { hasText: "ubuntu-2404" }).first().getAttribute("value") as string);
  await page.getByRole("button", { name: "Add to cart" }).click();
  await expect(page).toHaveURL(/\/cart$/);
  await page.getByRole("combobox", { name: /Country/ }).selectOption("BD");
  await page.getByRole("link", { name: /Check ?out/i }).first().click();
  await expect(page).toHaveURL((u) => u.pathname === "/checkout");
  await page.getByRole("combobox", { name: /Country/ }).selectOption("BD");
  await page.getByRole("textbox", { name: L("Address") }).fill("House 1, Road 2");
  await page.getByRole("textbox", { name: L("City") }).fill("Dhaka");
  await page.getByRole("radio", { name: /Test payment/ }).check();
  await page.getByLabel(/I agree to the Terms of Service/).check();
  await page.getByRole("button", { name: /Place order and pay/ }).click();
  await expect(page).toHaveURL(/\/payments\/sandbox\//);
  await page.getByRole("button", { name: "Approve payment" }).click();
  await expect(page.getByTestId("payment-result")).toHaveAttribute("data-status", "succeeded");
  await page.getByRole("link", { name: "View your order" }).click();
  // The server was cloned and started, and the provider confirmed it, before the order became active.
  await expect.poll(async () => { dispatch(); await page.reload(); return page.getByTestId("order-status").innerText(); }, { timeout: 90_000, intervals: [3_500] }).toBe("Active");

  // ---- Customer: the server dashboard ---------------------------------------------------------------
  await page.goto("/account/services/vps");
  await page.locator('a[href^="/account/service/"]').first().click();
  await page.getByTestId("open-server").click();
  await expect(page.getByRole("heading", { name: hostname })).toBeVisible();
  await expect(page.getByTestId("server-hostname")).toHaveText(hostname);
  await expect(page.getByTestId("server-ip")).toHaveText(/^203\.0\.113\.\d+$/);
  await expect(page.getByText("1 vCPU")).toBeVisible();
  const dash = page.url();

  await page.goto(`${dash}?tab=activity`);
  await expect(page.getByTestId("operation").first()).toContainText("Create server");

  page.on("dialog", (d) => d.accept()); // the dashboard asks before reboots
  await page.goto(dash);
  await page.getByTestId("action-reboot").click();
  await expect.poll(async () => { dispatch(); await page.goto(`${dash}?tab=activity`); return page.getByTestId("operation").filter({ hasText: "Reboot" }).first().innerText().catch(() => ""); }, { timeout: 60_000, intervals: [3_500] }).toContain("Succeeded");

  await page.goto(`${dash}?tab=snapshots`);
  await page.getByTestId("create-snapshots").getByLabel(L("Name")).fill("before-upgrade");
  await page.getByRole("button", { name: "Create snapshot" }).click();
  await expect.poll(async () => { dispatch(); await page.goto(`${dash}?tab=snapshots`); return page.getByTestId("snapshot-row").first().innerText().catch(() => ""); }, { timeout: 60_000, intervals: [3_500] }).toMatch(/before-upgrade[\s\S]*ready/i); // the row exists at once; the provider confirms it later

  await page.goto(`${dash}?tab=firewall`);
  await page.getByRole("button", { name: "Add a rule" }).click();
  await page.getByLabel(L("Port or range")).first().fill("22");
  await page.getByRole("button", { name: "Save firewall" }).click();

  execSync("php artisan nelsis:compute:sync", { cwd: API_DIR, env, stdio: "pipe" }); // the hourly job that reads provider status and metrics
  await page.goto(`${dash}?tab=monitoring`);
  await expect(page.getByText("Figures come from provider")).toBeVisible();

  // Reinstall is refused until the server name is typed back.
  await page.goto(`${dash}?tab=reinstall`);
  await expect(page.getByRole("button", { name: "Reinstall server" })).toBeDisabled();
  await page.getByLabel(L(`Type ${hostname} to confirm`)).fill(hostname);
  await expect(page.getByRole("button", { name: "Reinstall server" })).toBeEnabled();

  // ---- Staff see the same server and its provider-call trail -------------------------------------
  await admin.goto("/admin/compute/servers");
  await admin.getByRole("link", { name: hostname }).click();
  await expect(admin.getByRole("heading", { name: hostname })).toBeVisible();
  await expect(admin.getByText("pve1").first()).toBeVisible();
  await admin.goto("/admin/compute/operations");
  await expect(admin.getByTestId("compute-operation").filter({ hasText: "Create server" }).first()).toContainText("Succeeded");
});
