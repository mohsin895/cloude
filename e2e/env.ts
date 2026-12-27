/* Shared settings for the end-to-end suite. */
export const API_PORT = 8001;
export const WEB_PORT = 3100;
export const API_URL = `http://127.0.0.1:${API_PORT}`;
export const WEB_URL = `http://localhost:${WEB_PORT}`;
export const SITE_KEY = "e2e-site-key";
export const API_DIR = new URL("../apps/api/", import.meta.url).pathname;
export const MAIL_LOG = `${API_DIR}storage/logs/mail.log`;

/** Environment for the Laravel process: its own database, synchronous queue, mail written to a log file. */
export const API_ENV: Record<string, string> = {
  APP_ENV: "local",
  APP_DEBUG: "true",
  DB_DATABASE: "nelsis_e2e",
  QUEUE_CONNECTION: "sync",
  CACHE_STORE: "redis",
  REDIS_PREFIX: "nelsis_e2e_",
  MAIL_MAILER: "log",
  MAIL_LOG_CHANNEL: "mail",
  LOG_CHANNEL: "single",
  NELSIS_SITE_KEY: SITE_KEY,
  WEBSITE_URL: WEB_URL,
  WEBSITE_REVALIDATE_SECRET: "",
  PORTAL_URL: WEB_URL,
  ADMIN_URL: WEB_URL,
  PHP_CLI_SERVER_WORKERS: "6",
  PAYMENTS_SANDBOX: "true",
  // Hosting (Phase 09): the local fake WHM in e2e/fake-whm speaks plain HTTP on loopback.
  HOSTING_PANEL_SCHEME: "http",
  HOSTING_ALLOW_PRIVATE_HOSTS: "true",
  // Compute (Phase 10): the local fake Proxmox in e2e/fake-proxmox speaks plain HTTP on loopback.
  COMPUTE_SCHEME: "http",
  COMPUTE_ALLOW_PRIVATE_HOSTS: "true",
  // Email (Phase 12): DNS answers come from a file, and the mailbox platform is the local fake Mailcow.
  EMAIL_DNS_FIXTURE: "/tmp/nelsis-e2e-email-dns.json",
};

export const FAKE_WHM_PORT = 2087;
export const FAKE_PVE_PORT = 8007;
export const FAKE_DNSIMPLE_PORT = 8008;
export const FAKE_MAILCOW_PORT = 8009;
/** The DNS the email checks see in e2e: a JSON file the test writes, in place of the internet (see FileDnsResolver). */
export const EMAIL_DNS_FILE = "/tmp/nelsis-e2e-email-dns.json";

export const STAFF = { email: "root@nelsis.e2e", password: "E2e-Admin-Passw0rd" };
