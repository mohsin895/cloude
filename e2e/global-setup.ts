import { execSync } from "node:child_process";
import { rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { API_DIR, API_ENV, MAIL_LOG, STAFF } from "./env";

/* Fresh e2e database (reference data + demo catalog so the website renders), a staff account without MFA
   (the suite enrols it through the UI), an empty mail log and no leftover cache/rate-limit state. */
export default function globalSetup() {
  const env = { ...process.env, ...API_ENV };
  const run = (cmd: string) => execSync(cmd, { cwd: API_DIR, env, stdio: "pipe" });
  run("php artisan migrate:fresh --seed --force");
  run(`php artisan nelsis:staff:create ${STAFF.email} --name="E2E Root" --role=super-admin --password='${STAFF.password}'`);
  rmSync(MAIL_LOG, { force: true });
  rmSync(`${tmpdir()}/nelsis-fake-whm.json`, { force: true });
  rmSync(`${tmpdir()}/nelsis-fake-proxmox.json`, { force: true });
  rmSync(`${tmpdir()}/nelsis-fake-dnsimple.json`, { force: true });
  rmSync(`${tmpdir()}/nelsis-fake-mailcow.json`, { force: true });
  rmSync(`${tmpdir()}/nelsis-e2e-email-dns.json`, { force: true });
  execSync("redis-cli --scan --pattern 'nelsis_e2e_*' | xargs -r redis-cli del", { stdio: "pipe", shell: "/bin/bash" });
}
