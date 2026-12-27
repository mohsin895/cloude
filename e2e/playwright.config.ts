import { defineConfig, devices } from "@playwright/test";
import { API_ENV, API_PORT, API_URL, FAKE_PVE_PORT, FAKE_DNSIMPLE_PORT, FAKE_MAILCOW_PORT, FAKE_WHM_PORT, SITE_KEY, WEB_PORT, WEB_URL } from "./env";

/*
 * End-to-end tests of every authentication flow through the real stack:
 * browser → Next.js (BFF, httpOnly cookies) → Laravel API → PostgreSQL / Redis.
 * Run: npm run e2e   (builds the website against the e2e API first; see e2e/run.sh)
 */
export default defineConfig({
  testDir: "./tests",
  globalSetup: "./global-setup.ts",
  timeout: 60_000,
  expect: { timeout: 10_000 },
  fullyParallel: false,
  workers: 2,
  reporter: [["list"]],
  use: {
    baseURL: WEB_URL,
    channel: process.env.PW_CHANNEL ?? "chrome",
    trace: "retain-on-failure",
    ...devices["Desktop Chrome"],
  },
  webServer: [
    {
      // Stand-in cPanel & WHM server for the hosting spec (WHM API 1 over local HTTP).
      command: `php -S 127.0.0.1:${FAKE_WHM_PORT} router.php`,
      cwd: "./fake-whm",
      port: FAKE_WHM_PORT,
      reuseExistingServer: false,
      timeout: 20_000,
    },
    {
      // Stand-in Proxmox VE API for the compute spec.
      command: `php -S 127.0.0.1:${FAKE_PVE_PORT} router.php`,
      cwd: "./fake-proxmox",
      port: FAKE_PVE_PORT,
      reuseExistingServer: false,
      timeout: 20_000,
    },
    {
      // Stand-in DNSimple v2 API for the domains spec.
      command: `php -S 127.0.0.1:${FAKE_DNSIMPLE_PORT} router.php`,
      cwd: "./fake-dnsimple",
      port: FAKE_DNSIMPLE_PORT,
      reuseExistingServer: false,
      timeout: 20_000,
    },
    {
      // Stand-in Mailcow API for the email spec.
      command: `php -S 127.0.0.1:${FAKE_MAILCOW_PORT} router.php`,
      cwd: "./fake-mailcow",
      port: FAKE_MAILCOW_PORT,
      reuseExistingServer: false,
      timeout: 20_000,
    },
    {
      command: `php artisan serve --host=127.0.0.1 --port=${API_PORT}`,
      cwd: "../apps/api",
      env: API_ENV,
      url: `${API_URL}/up`,
      reuseExistingServer: false,
      timeout: 60_000,
    },
    {
      command: `npx next start -p ${WEB_PORT}`,
      cwd: "../apps/web",
      env: { NELSIS_API_URL: API_URL, NELSIS_API_SITE_KEY: SITE_KEY, NEXT_PUBLIC_SITE_URL: WEB_URL },
      url: `${WEB_URL}/login`,
      reuseExistingServer: false,
      timeout: 60_000,
    },
  ],
});
